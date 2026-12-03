<?php
/**
 * Saved Builds management and WooCommerce My Account integration.
 *
 * Implements Part 5: Registered Customer Saved Builds, Account CRUD,
 * Private CPT Storage, and Automatic Guest-to-Account Transfer.
 *
 * @package TaktikGunBuilder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class TGB_Saved_Builds
 */
class TGB_Saved_Builds {

	/**
	 * Post type identifier for customer saved builds.
	 */
	const POST_TYPE = 'tgb_saved_build';

	/**
	 * Meta key constants.
	 */
	const META_SCHEMA_VERSION = '_tgb_build_schema_version';
	const META_BASE_PRODUCT_ID = '_tgb_base_product_id';
	const META_RAILS           = '_tgb_rails';
	const META_PARTS           = '_tgb_parts';
	const META_SOURCE_GUEST_ID = '_tgb_source_guest_id';
	const META_GUEST_IMPORT_FINGERPRINT = '_tgb_guest_import_fingerprint';
	const META_REVISION        = '_tgb_build_revision';

	/**
	 * Maximum permanently saved builds allowed per registered customer.
	 */
	const MAX_ACCOUNT_BUILDS = 10;

	/**
	 * WooCommerce My Account endpoint slug.
	 */
	const ACCOUNT_ENDPOINT = 'gun-builder-builds';

	/**
	 * Maximum raw JSON body size (bytes) for single build create/update endpoints.
	 */
	const MAX_BUILD_BODY_BYTES = 65536;

	/**
	 * Maximum raw JSON body size (bytes) for guest build import requests.
	 */
	const MAX_IMPORT_BODY_BYTES = 131072;

	/**
	 * Maximum character length for client-supplied identifiers (instanceId, sourceGuestId).
	 */
	const MAX_IDENTIFIER_LENGTH = 64;

	/**
	 * Supported logical canvas coordinate bounds (prevents unbounded canvas bounding-box math).
	 */
	const MIN_COORDINATE = -10000;
	const MAX_COORDINATE = 10000;

	/**
	 * Resolves a publicly visible WooCommerce product or variation.
	 *
	 * Rejects missing, draft, private, pending, trashed, and password-protected products.
	 * For variations, also verifies the parent variable product is published and not password-protected.
	 *
	 * @param int $product_id WooCommerce product or variation ID.
	 * @return WC_Product|null Public product object, or null if unavailable.
	 */
	private static function get_public_product( $product_id ) {
		if ( class_exists( 'TGB_Rail_Compatibility' ) && method_exists( 'TGB_Rail_Compatibility', 'get_public_product' ) ) {
			return TGB_Rail_Compatibility::get_public_product( $product_id );
		}

		$product_id = absint( $product_id );
		if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product || ! ( $product instanceof WC_Product ) ) {
			return null;
		}

		if ( 'publish' !== $product->get_status() ) {
			return null;
		}

		if ( '' !== (string) get_post_field( 'post_password', $product->get_id() ) ) {
			return null;
		}

		$parent_id = absint( $product->get_parent_id() );
		if ( $product->is_type( 'variation' ) || $parent_id > 0 ) {
			if ( $parent_id <= 0 ) {
				return null;
			}
			$parent = wc_get_product( $parent_id );
			if ( ! $parent || ! ( $parent instanceof WC_Product ) ) {
				return null;
			}
			if ( 'publish' !== $parent->get_status() ) {
				return null;
			}
			if ( '' !== (string) get_post_field( 'post_password', $parent->get_id() ) ) {
				return null;
			}
		}

		return $product;
	}

	/**
	 * Logs an internal persistence error or exception when WordPress debug logging is enabled
	 * without exposing internal details to clients.
	 *
	 * @param string           $context Method context label.
	 * @param int              $user_id Authenticated user ID.
	 * @param Throwable|string $error   Caught exception, error, or internal detail message.
	 */
	private static function log_internal_exception( $context, $user_id, $error ) {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			$detail = ( $error instanceof Throwable ) ? $error->getMessage() : (string) $error;
			error_log(
				sprintf(
					'[TGB Saved Builds] %s failed for user %d: %s',
					sanitize_key( (string) $context ),
					absint( $user_id ),
					$detail
				)
			);
		}
	}

	/**
	 * Builds a preserved-reference context map from an existing saved build record.
	 *
	 * Allows legitimate non-destructive updates to an existing build when a previously valid
	 * product later becomes unavailable, while preventing injection of new unavailable products
	 * or increasing the count of unavailable references beyond what is already stored.
	 *
	 * @param int $build_id Saved build post ID.
	 * @return array Existing stored product reference context.
	 */
	private static function build_existing_reference_context( $build_id ) {
		$existing_base_id = absint( get_post_meta( $build_id, self::META_BASE_PRODUCT_ID, true ) );
		$existing_rails   = get_post_meta( $build_id, self::META_RAILS, true );
		$existing_parts   = get_post_meta( $build_id, self::META_PARTS, true );

		$rail_counts = array();
		if ( is_array( $existing_rails ) ) {
			foreach ( $existing_rails as $r ) {
				if ( is_array( $r ) && ! empty( $r['productId'] ) ) {
					$r_pid                 = absint( $r['productId'] );
					$rail_counts[ $r_pid ] = ( $rail_counts[ $r_pid ] ?? 0 ) + 1;
				}
			}
		}

		$part_counts = array();
		if ( is_array( $existing_parts ) ) {
			foreach ( $existing_parts as $p ) {
				if ( is_array( $p ) && ! empty( $p['productId'] ) ) {
					$p_pid                 = absint( $p['productId'] );
					$part_counts[ $p_pid ] = ( $part_counts[ $p_pid ] ?? 0 ) + 1;
				}
			}
		}

		return array(
			'baseProductId' => $existing_base_id,
			'railCounts'    => $rail_counts,
			'partCounts'    => $part_counts,
		);
	}

	/**
	 * Initialize hooks and subsystems.
	 */
	public static function init() {
		// 1. Post type registration.
		add_action( 'init', array( __CLASS__, 'register_post_type' ), 5 );

		// 2. REST API endpoints.
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );

		// 3. WooCommerce My Account integration.
		add_action( 'init', array( __CLASS__, 'add_account_endpoint' ), 10 );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'add_account_menu_item' ), 20 );
		add_action( 'woocommerce_account_' . self::ACCOUNT_ENDPOINT . '_endpoint', array( __CLASS__, 'render_account_endpoint' ) );

		// 4. Scoped query var for rewrite rule.
		add_filter( 'query_vars', array( __CLASS__, 'add_query_vars' ), 10 );
	}

	/**
	 * Registers the private custom post type for saved builds.
	 *
	 * Strictly non-public: no public single URL, no search, no archive,
	 * no UI, and no generic REST exposure.
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Saved Gun Builds', 'part-selector' ),
					'singular_name' => __( 'Saved Gun Build', 'part-selector' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'show_in_nav_menus'   => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => true,
				'delete_with_user'    => true,
				'supports'            => array( 'title', 'author' ),
			)
		);
	}

	/**
	 * Registers WooCommerce My Account rewrite endpoint.
	 */
	public static function add_account_endpoint() {
		add_rewrite_endpoint( self::ACCOUNT_ENDPOINT, EP_ROOT | EP_PAGES );

		// Flush rules once if endpoint not yet recognized.
		if ( 'yes' !== get_option( 'tgb_saved_builds_endpoint_flushed', 'no' ) ) {
			flush_rewrite_rules( false );
			update_option( 'tgb_saved_builds_endpoint_flushed', 'yes' );
		}
	}

	/**
	 * Registers endpoint query variable.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public static function add_query_vars( $vars ) {
		$vars[] = self::ACCOUNT_ENDPOINT;
		return $vars;
	}

	/**
	 * Adds "My Gun Builds" to WooCommerce My Account menu.
	 *
	 * @param array $items Existing account menu items.
	 * @return array Modified menu items.
	 */
	public static function add_menu_item( $items ) {
		return self::add_account_menu_item( $items );
	}

	/**
	 * Adds "My Gun Builds" to WooCommerce My Account menu.
	 *
	 * @param array $items Existing account menu items.
	 * @return array Modified menu items.
	 */
	public static function add_account_menu_item( $items ) {
		$new_items = array();

		foreach ( $items as $key => $label ) {
			// Insert right before customer logout, or after orders.
			if ( 'customer-logout' === $key ) {
				$new_items[ self::ACCOUNT_ENDPOINT ] = __( 'My Gun Builds', 'part-selector' );
			}
			$new_items[ $key ] = $label;
		}

		if ( ! isset( $new_items[ self::ACCOUNT_ENDPOINT ] ) ) {
			$new_items[ self::ACCOUNT_ENDPOINT ] = __( 'My Gun Builds', 'part-selector' );
		}

		return $new_items;
	}

	/**
	 * Renders the WooCommerce My Account "My Gun Builds" tab.
	 */
	public static function render_account_endpoint() {
		if ( ! is_user_logged_in() ) {
			echo '<div class="woocommerce-error" role="alert">' . esc_html__( 'Please sign in to view your saved gun builds.', 'part-selector' ) . '</div>';
			return;
		}

		TGB_Assets::enqueue();

		$user_id      = get_current_user_id();
		$builds       = self::get_user_builds( $user_id );
		$builder_url  = TGB_Shortcode::get_builder_page_url();
		$total_count  = count( $builds );
		$max_builds   = self::MAX_ACCOUNT_BUILDS;

		$template_path = TGB_PLUGIN_DIR . 'templates/myaccount/saved-builds.php';
		if ( file_exists( $template_path ) ) {
			include $template_path;
		} else {
			self::render_fallback_account_ui( $builds, $builder_url, $total_count, $max_builds );
		}
	}

	/**
	 * Fallback renderer if template file is missing.
	 *
	 * @param array  $builds Array of build summaries.
	 * @param string $builder_url URL to builder page.
	 * @param int    $total_count Total builds.
	 * @param int    $max_builds Maximum builds.
	 */
	private static function render_fallback_account_ui( $builds, $builder_url, $total_count, $max_builds ) {
		?>
		<div class="tgb-my-account-builds">
			<h2><?php esc_html_e( 'My Saved Gun Builds', 'part-selector' ); ?></h2>
			<p><?php printf( esc_html__( 'You have %1$d of %2$d saved builds.', 'part-selector' ), $total_count, $max_builds ); ?></p>
			<?php if ( empty( $builds ) ) : ?>
				<p><?php esc_html_e( "You don't have any saved gun builds yet.", 'part-selector' ); ?></p>
				<?php if ( $builder_url ) : ?>
					<p><a href="<?php echo esc_url( $builder_url ); ?>" class="button"><?php esc_html_e( 'Launch Gun Builder', 'part-selector' ); ?></a></p>
				<?php else : ?>
					<p><?php esc_html_e( 'The Gun Builder page is currently unavailable.', 'part-selector' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	// =========================================================================
	// REST API ROUTE REGISTRATION & HANDLERS
	// =========================================================================

	/**
	 * Registers REST API endpoints under namespace 'tgb/v1'.
	 */
	public static function register_rest_routes() {
		// 1. List current customer's saved builds.
		register_rest_route(
			'tgb/v1',
			'/saved-builds',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'rest_get_builds' ),
					'permission_callback' => array( __CLASS__, 'rest_auth_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_create_build' ),
					'permission_callback' => array( __CLASS__, 'rest_auth_check' ),
				),
			)
		);

		// 2. Import temporary guest drafts into authenticated account.
		register_rest_route(
			'tgb/v1',
			'/saved-builds/import-guest',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_import_guest_builds' ),
				'permission_callback' => array( __CLASS__, 'rest_auth_check' ),
			)
		);

		// 3. Single build CRUD operations.
		register_rest_route(
			'tgb/v1',
			'/saved-builds/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'rest_get_single_build' ),
					'permission_callback' => array( __CLASS__, 'rest_auth_check' ),
					'args'                => array(
						'id' => array(
							'validate_callback' => function( $param ) {
								return is_numeric( $param ) && $param > 0;
							},
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE, // PUT and PATCH
					'callback'            => array( __CLASS__, 'rest_update_build' ),
					'permission_callback' => array( __CLASS__, 'rest_auth_check' ),
					'args'                => array(
						'id' => array(
							'validate_callback' => function( $param ) {
								return is_numeric( $param ) && $param > 0;
							},
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'rest_delete_build' ),
					'permission_callback' => array( __CLASS__, 'rest_auth_check' ),
					'args'                => array(
						'id' => array(
							'validate_callback' => function( $param ) {
								return is_numeric( $param ) && $param > 0;
							},
						),
					),
				),
			)
		);

		// 4. Duplicate single saved build.
		register_rest_route(
			'tgb/v1',
			'/saved-builds/(?P<id>\d+)/duplicate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_duplicate_build' ),
				'permission_callback' => array( __CLASS__, 'rest_auth_check' ),
				'args'                => array(
					'id' => array(
						'validate_callback' => function( $param ) {
							return is_numeric( $param ) && $param > 0;
						},
					),
				),
			)
		);
	}

	/**
	 * Universal permission check: customer must be authenticated.
	 *
	 * @param WP_REST_Request $request
	 * @return bool|WP_Error
	 */
	public static function rest_auth_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'tgb_rest_authentication_required',
				__( 'You must be logged in to manage saved builds.', 'part-selector' ),
				array( 'status' => 401 )
			);
		}
		return true;
	}

	/**
	 * REST: List all saved builds belonging to the authenticated customer.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response
	 */
	public static function rest_get_builds( $request ) {
		$user_id = get_current_user_id();
		$builds  = self::get_user_builds( $user_id );

		$response = new WP_REST_Response(
			array(
				'total'      => count( $builds ),
				'max_builds' => self::MAX_ACCOUNT_BUILDS,
				'items'      => $builds,
				'builds'     => $builds,
			),
			200
		);

		// Strictly prevent caching of private customer configurations.
		$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate, private' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'Expires', '0' );

		return $response;
	}

	/**
	 * Programmatically creates a saved build for a user.
	 *
	 * Enforces validation, customer mutex locking, and 10-build limit atomically.
	 *
	 * @param int   $user_id User ID.
	 * @param array $data Raw build configuration payload.
	 * @return int|WP_Error Created post ID on success, WP_Error on failure.
	 */
	public static function create_build( $user_id, $data ) {
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return new WP_Error(
				'tgb_invalid_user',
				__( 'Invalid user ID.', 'part-selector' ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $data ) || ! is_array( $data ) ) {
			return new WP_Error(
				'tgb_invalid_payload',
				__( 'Invalid or empty build configuration payload.', 'part-selector' ),
				array( 'status' => 400 )
			);
		}

		$validated = self::validate_build_data( $data );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		return self::persist_build_record( $user_id, $validated );
	}

	/**
	 * REST: Create a new permanently saved build.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_create_build( $request ) {
		if ( strlen( (string) $request->get_body() ) > self::MAX_BUILD_BODY_BYTES ) {
			return new WP_Error(
				'tgb_payload_too_large',
				__( 'Build payload exceeds maximum allowed size.', 'part-selector' ),
				array( 'status' => 400 )
			);
		}

		$user_id = get_current_user_id();
		$body    = $request->get_json_params();

		$created_id = self::create_build( $user_id, $body );
		if ( is_wp_error( $created_id ) ) {
			return $created_id;
		}

		$detail  = self::get_build_detail( $created_id, $user_id );
		$payload = $detail;
		$payload['message'] = __( 'Build saved successfully to your account.', 'part-selector' );
		$payload['build']   = $detail;

		$response = new WP_REST_Response( $payload, 201 );
		$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate, private' );
		return $response;
	}

	/**
	 * REST: Load a single saved build.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_get_single_build( $request ) {
		$user_id  = get_current_user_id();
		$build_id = (int) $request->get_param( 'id' );

		$detail = self::get_build_detail( $build_id, $user_id );
		if ( ! $detail ) {
			return new WP_Error(
				'tgb_build_not_found',
				__( 'Saved build not found or you do not have permission to view it.', 'part-selector' ),
				array( 'status' => 404 )
			);
		}

		$response = new WP_REST_Response( $detail, 200 );
		$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate, private' );
		return $response;
	}

	/**
	 * REST: Update an existing saved build.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_update_build( $request ) {
		$user_id  = get_current_user_id();
		$build_id = (int) $request->get_param( 'id' );

		$post = self::get_user_build_post( $build_id, $user_id );
		if ( ! $post ) {
			return new WP_Error(
				'tgb_build_not_found',
				__( 'Saved build not found or you do not have permission to modify it.', 'part-selector' ),
				array( 'status' => 404 )
			);
		}

		if ( strlen( (string) $request->get_body() ) > self::MAX_BUILD_BODY_BYTES ) {
			return new WP_Error(
				'tgb_payload_too_large',
				__( 'Build payload exceeds maximum allowed size.', 'part-selector' ),
				array( 'status' => 400 )
			);
		}

		$body = $request->get_json_params();
		if ( empty( $body ) || ! is_array( $body ) ) {
			return new WP_Error(
				'tgb_invalid_payload',
				__( 'Invalid or empty build configuration payload.', 'part-selector' ),
				array( 'status' => 400 )
			);
		}

		// Optional concurrency conflict check (strictly validated to avoid PHP 8 TypeError on malformed timestamps).
		$current_rev = (int) get_post_meta( $build_id, self::META_REVISION, true );
		if ( array_key_exists( 'expected_revision', $body ) && null !== $body['expected_revision'] && '' !== $body['expected_revision'] ) {
			if ( ! is_numeric( $body['expected_revision'] ) || (int) $body['expected_revision'] < 0 ) {
				return new WP_Error(
					'tgb_invalid_payload',
					__( 'Invalid revision number.', 'part-selector' ),
					array( 'status' => 400 )
				);
			}
			$expected_rev = (int) $body['expected_revision'];
			if ( $expected_rev > 0 && $current_rev > $expected_rev ) {
				return new WP_Error(
					'tgb_concurrency_conflict',
					__( 'This build has been modified elsewhere. Please reload the latest version or save as a new build.', 'part-selector' ),
					array(
						'status'           => 409,
						'current_revision' => $current_rev,
					)
				);
			}
		} elseif ( array_key_exists( 'lastModified', $body ) && null !== $body['lastModified'] && '' !== $body['lastModified'] ) {
			if ( ! is_scalar( $body['lastModified'] ) || is_bool( $body['lastModified'] ) ) {
				return new WP_Error(
					'tgb_invalid_payload',
					__( 'Invalid lastModified timestamp.', 'part-selector' ),
					array( 'status' => 400 )
				);
			}

			$post_modified_ts = get_post_modified_time( 'U', false, $post );
			if ( is_numeric( $body['lastModified'] ) ) {
				$raw_num = (float) $body['lastModified'];
				if ( ! is_finite( $raw_num ) || $raw_num <= 0 ) {
					return new WP_Error(
						'tgb_invalid_payload',
						__( 'Invalid lastModified timestamp.', 'part-selector' ),
						array( 'status' => 400 )
					);
				}
				$client_ts = (int) round( $raw_num );
			} else {
				$parsed_ts = strtotime( (string) $body['lastModified'] );
				if ( false === $parsed_ts || $parsed_ts <= 0 ) {
					return new WP_Error(
						'tgb_invalid_payload',
						__( 'Invalid lastModified timestamp.', 'part-selector' ),
						array( 'status' => 400 )
					);
				}
				$client_ts = (int) $parsed_ts;
			}

			if ( $client_ts > 2000000000 ) {
				$client_ts = (int) round( $client_ts / 1000 );
			}
			if ( $client_ts > 0 && $post_modified_ts > ( $client_ts + 2 ) ) {
				return new WP_Error(
					'tgb_concurrency_conflict',
					__( 'This build has been modified elsewhere. Please reload the latest version or save as a new build.', 'part-selector' ),
					array( 'status' => 409 )
				);
			}
		}

		// If only renaming:
		if ( isset( $body['name'] ) && ! isset( $body['baseProductId'] ) && ! isset( $body['rails'] ) && ! isset( $body['parts'] ) ) {
			if ( ! is_scalar( $body['name'] ) ) {
				return new WP_Error( 'tgb_invalid_name', __( 'Build name must be text.', 'part-selector' ), array( 'status' => 400 ) );
			}
			$name = sanitize_text_field( trim( (string) $body['name'] ) );
			if ( empty( $name ) ) {
				return new WP_Error( 'tgb_empty_name', __( 'Build name cannot be empty.', 'part-selector' ), array( 'status' => 400 ) );
			}
			if ( mb_strlen( $name ) > 100 ) {
				$name = mb_substr( $name, 0, 100 );
			}
			$renamed = wp_update_post(
				array(
					'ID'         => $build_id,
					'post_title' => $name,
				),
				true
			);
			if ( is_wp_error( $renamed ) || ! $renamed ) {
				self::log_internal_exception(
					'rest_update_build_rename',
					$user_id,
					is_wp_error( $renamed ) ? $renamed->get_error_message() : 'wp_update_post returned 0'
				);
				return new WP_Error(
					'tgb_update_failed',
					__( 'Unable to rename the build at this time. Please try again.', 'part-selector' ),
					array( 'status' => 500 )
				);
			}
			update_post_meta( $build_id, self::META_REVISION, $current_rev + 1 );
			$detail = self::get_build_detail( $build_id, $user_id );
			$payload = $detail;
			$payload['message'] = __( 'Build renamed successfully.', 'part-selector' );
			$payload['build']   = $detail;
			return new WP_REST_Response( $payload, 200 );
		}

		// Full build update: pass existing stored references so unchanged legacy unavailable products remain preserved,
		// while still rejecting any newly supplied unavailable product ID.
		$existing_context = self::build_existing_reference_context( $build_id );
		$validated        = self::validate_build_data( $body, $existing_context );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$updated = self::update_build_record( $build_id, $validated, $current_rev + 1 );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		$detail = self::get_build_detail( $build_id, $user_id );
		$payload = $detail;
		$payload['message'] = __( 'Build updated successfully.', 'part-selector' );
		$payload['build']   = $detail;

		$response = new WP_REST_Response( $payload, 200 );
		$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate, private' );
		return $response;
	}

	/**
	 * REST: Delete a saved build.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_delete_build( $request ) {
		$user_id  = get_current_user_id();
		$build_id = (int) $request->get_param( 'id' );

		$post = self::get_user_build_post( $build_id, $user_id );
		if ( ! $post ) {
			return new WP_Error(
				'tgb_build_not_found',
				__( 'Saved build not found or you do not have permission to delete it.', 'part-selector' ),
				array( 'status' => 404 )
			);
		}

		// Force permanent deletion without moving to trash.
		$result = wp_delete_post( $build_id, true );
		if ( ! $result ) {
			return new WP_Error(
				'tgb_delete_failed',
				__( 'Unable to delete the saved build.', 'part-selector' ),
				array( 'status' => 500 )
			);
		}

		return new WP_REST_Response(
			array(
				'message'     => __( 'Build deleted successfully.', 'part-selector' ),
				'deleted_id'  => $build_id,
				'total_count' => self::count_user_builds( $user_id ),
			),
			200
		);
	}

	/**
	 * REST: Duplicate an existing saved build.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_duplicate_build( $request ) {
		$user_id  = get_current_user_id();
		$build_id = (int) $request->get_param( 'id' );

		$post = self::get_user_build_post( $build_id, $user_id );
		if ( ! $post ) {
			return new WP_Error(
				'tgb_build_not_found',
				__( 'Saved build not found or you do not have permission to duplicate it.', 'part-selector' ),
				array( 'status' => 404 )
			);
		}

		$current_count = self::count_user_builds( $user_id );
		if ( $current_count >= self::MAX_ACCOUNT_BUILDS ) {
			return new WP_Error(
				'tgb_build_limit_reached',
				__( 'You have reached the maximum of 10 saved builds. Delete an existing build to duplicate.', 'part-selector' ),
				array( 'status' => 403 )
			);
		}

		$source_detail = self::get_build_detail( $build_id, $user_id );
		if ( ! $source_detail ) {
			return new WP_Error( 'tgb_build_not_found', __( 'Unable to load build for duplication.', 'part-selector' ), array( 'status' => 404 ) );
		}

		$dup_name = sprintf( __( '%s (Copy)', 'part-selector' ), $source_detail['name'] );
		if ( mb_strlen( $dup_name ) > 100 ) {
			$dup_name = mb_substr( $dup_name, 0, 100 );
		}

		$duplicate_data = array(
			'schemaVersion' => 2,
			'name'          => $dup_name,
			'baseProductId' => $source_detail['baseProductId'],
			'rails'         => $source_detail['rails'],
			'parts'         => $source_detail['parts'],
		);

		$new_id = self::persist_build_record( $user_id, $duplicate_data );
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}

		$new_detail = self::get_build_detail( $new_id, $user_id );
		$payload = $new_detail;
		$payload['message'] = __( 'Build duplicated successfully.', 'part-selector' );
		$payload['build']   = $new_detail;

		return new WP_REST_Response( $payload, 201 );
	}

	/**
	 * REST: Imports guest drafts into the authenticated customer's account.
	 *
	 * Enforces the 10-build limit, supports partial capacity, deduplicates by guest ID,
	 * and returns explicit per-build status.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_import_guest_builds( $request ) {
		if ( strlen( (string) $request->get_body() ) > self::MAX_IMPORT_BODY_BYTES ) {
			return new WP_Error(
				'tgb_payload_too_large',
				__( 'Guest import payload exceeds maximum allowed size.', 'part-selector' ),
				array( 'status' => 400 )
			);
		}

		$user_id = get_current_user_id();
		$body    = $request->get_json_params();

		if ( ! is_array( $body ) ) {
			return new WP_Error(
				'tgb_invalid_payload',
				__( 'Invalid guest import payload.', 'part-selector' ),
				array( 'status' => 400 )
			);
		}

		if ( array_key_exists( 'builds', $body ) ) {
			if ( ! is_array( $body['builds'] ) ) {
				return new WP_Error(
					'tgb_invalid_payload',
					__( 'Guest builds field must be a list.', 'part-selector' ),
					array( 'status' => 400 )
				);
			}
			$guest_builds = $body['builds'];
		} else {
			$guest_builds = $body;
		}

		// Require sequential list (reject associative objects submitted directly as builds).
		if ( ! empty( $guest_builds ) && array_keys( $guest_builds ) !== range( 0, count( $guest_builds ) - 1 ) ) {
			return new WP_Error(
				'tgb_invalid_payload',
				__( 'Guest builds payload must be a list of build drafts.', 'part-selector' ),
				array( 'status' => 400 )
			);
		}

		if ( count( $guest_builds ) > self::MAX_ACCOUNT_BUILDS ) {
			return new WP_Error(
				'tgb_too_many_guest_builds',
				__( 'Cannot import more than 10 guest builds in a single request.', 'part-selector' ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $guest_builds ) ) {
			return new WP_REST_Response(
				array(
					'imported_count'         => 0,
					'skipped_count'          => 0,
					'failed_count'           => 0,
					'already_imported_count' => 0,
					'results'                => array(),
					'imported'               => array(),
					'skipped_limit'          => array(),
					'already_imported'       => array(),
					'failed'                 => array(),
					'message'                => __( 'No guest builds were provided for import.', 'part-selector' ),
					'total_count'            => self::count_user_builds( $user_id ),
				),
				200
			);
		}

		$locked = self::acquire_customer_lock( $user_id, 10 );
		if ( ! $locked ) {
			return new WP_Error(
				'tgb_lock_timeout',
				__( 'Could not acquire lock to process guest import. Please try again.', 'part-selector' ),
				array( 'status' => 409 )
			);
		}

		try {
			$imported         = array();
			$skipped_limit    = array();
			$already_imported = array();
			$failed           = array();
			$results          = array();

			foreach ( $guest_builds as $idx => $draft ) {
				if ( ! is_array( $draft ) ) {
					$failed[]  = '';
					$results[] = array(
						'guest_id' => '',
						'index'    => $idx,
						'status'   => 'invalid',
						'message'  => __( 'Malformed guest build entry.', 'part-selector' ),
					);
					continue;
				}

				if ( ! isset( $draft['id'] ) || ! is_string( $draft['id'] ) ) {
					$failed[]  = '';
					$results[] = array(
						'guest_id' => '',
						'index'    => $idx,
						'status'   => 'invalid',
						'message'  => __( 'Guest build ID is missing or invalid.', 'part-selector' ),
					);
					continue;
				}

				$raw_guest_id = $draft['id'];
				$guest_id     = sanitize_text_field( $raw_guest_id );
				if ( '' === $guest_id || strlen( $raw_guest_id ) > self::MAX_IDENTIFIER_LENGTH || $guest_id !== $raw_guest_id ) {
					$failed[]  = $guest_id;
					$results[] = array(
						'guest_id' => $guest_id,
						'index'    => $idx,
						'status'   => 'invalid',
						'message'  => __( 'Guest build ID is invalid or exceeds 64 characters.', 'part-selector' ),
					);
					continue;
				}

				$validated   = self::validate_build_data( $draft );
				$fingerprint = wp_json_encode( $draft );
				if ( is_wp_error( $validated ) || false === $fingerprint ) {
					$failed[]  = $guest_id;
					$results[] = array(
						'guest_id' => $guest_id,
						'index'    => $idx,
						'status'   => 'invalid',
						'message'  => is_wp_error( $validated ) ? $validated->get_error_message() : __( 'Invalid guest build.', 'part-selector' ),
					);
					continue;
				}

				// A browser-local ID can be reused. Only an exact, completed import can acknowledge a retry.
				$validated['sourceGuestId'] = $guest_id;
				$new_id = self::persist_build_record( $user_id, $validated, hash( 'sha256', $fingerprint ) );
				$result = array( 'guest_id' => $guest_id, 'index' => $idx );

				if ( ! is_wp_error( $new_id ) ) {
					$imported[]         = $guest_id;
					$result['status']   = 'imported';
					$result['build_id'] = $new_id;
					$result['name']     = $validated['name'];
				} else {
					$result['message'] = $new_id->get_error_message();
					switch ( $new_id->get_error_code() ) {
						case 'tgb_already_imported':
							$already_imported[] = $guest_id;
							$result['status']   = 'already_imported';
							break;
						case 'tgb_build_limit_reached':
							$skipped_limit[]  = $guest_id;
							$result['status'] = 'skipped_limit';
							break;
						default:
							$failed[]         = $guest_id;
							$result['status'] = 'error';
							break;
					}
				}
				$results[] = $result;
			}
		} catch ( Throwable $t ) {
			self::log_internal_exception( 'rest_import_guest_builds', $user_id, $t );
			return new WP_Error(
				'tgb_import_error',
				__( 'Unable to import guest builds at this time. Please try again.', 'part-selector' ),
				array( 'status' => 500 )
			);
		} finally {
			self::release_customer_lock( $user_id );
		}

		$imported_count         = count( $imported );
		$skipped_count          = count( $skipped_limit );
		$failed_count           = count( $failed );
		$already_imported_count = count( $already_imported );

		if ( $imported_count > 0 && ( $skipped_count > 0 || $failed_count > 0 ) ) {
			$parts_msg = array(
				sprintf(
					_n(
						'%d guest build was saved to your account.',
						'%d guest builds were saved to your account.',
						$imported_count,
						'part-selector'
					),
					$imported_count
				),
			);
			if ( $skipped_count > 0 ) {
				$parts_msg[] = sprintf(
					__( '%d build(s) could not be imported because your account reached the 10-build limit.', 'part-selector' ),
					$skipped_count
				);
			}
			if ( $failed_count > 0 ) {
				$parts_msg[] = sprintf(
					__( '%d build(s) could not be imported because one or more items are invalid or no longer available.', 'part-selector' ),
					$failed_count
				);
			}
			$msg = implode( ' ', $parts_msg );
		} elseif ( $imported_count > 0 ) {
			$msg = sprintf(
				_n(
					'%d guest build was saved to your account.',
					'%d guest builds were saved to your account.',
					$imported_count,
					'part-selector'
				),
				$imported_count
			);
		} elseif ( $failed_count > 0 && $skipped_count > 0 ) {
			$msg = sprintf(
				__( '%1$d build(s) could not be imported due to unavailable or invalid items, and %2$d build(s) exceeded the 10-build account limit.', 'part-selector' ),
				$failed_count,
				$skipped_count
			);
		} elseif ( $failed_count > 0 ) {
			$msg = sprintf(
				_n(
					'%d guest build could not be imported because one or more items are invalid or no longer available.',
					'%d guest builds could not be imported because one or more items are invalid or no longer available.',
					$failed_count,
					'part-selector'
				),
				$failed_count
			);
		} elseif ( $skipped_count > 0 ) {
			$msg = __( 'Your guest builds could not be imported because your account has already reached the maximum of 10 saved builds.', 'part-selector' );
		} else {
			$msg = __( 'All guest builds have already been imported.', 'part-selector' );
		}

		return new WP_REST_Response(
			array(
				'imported_count'         => $imported_count,
				'skipped_count'          => $skipped_count,
				'failed_count'           => $failed_count,
				'already_imported_count' => $already_imported_count,
				'results'                => $results,
				'imported'               => $imported,
				'skipped_limit'          => $skipped_limit,
				'already_imported'       => $already_imported,
				'failed'                 => $failed,
				'message'                => $msg,
				'total_count'            => self::count_user_builds( $user_id ),
			),
			200
		);
	}

	// =========================================================================
	// DATABASE & CRUD OPERATIONS
	// =========================================================================

	/**
	 * Counts active saved builds for a customer.
	 *
	 * @param int $user_id
	 * @return int
	 */
	public static function count_user_builds( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return 0;
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_author = %d AND post_status = 'publish'",
				self::POST_TYPE,
				$user_id
			)
		);
	}

	/**
	 * Retrieves list of saved builds for a customer.
	 *
	 * @param int $user_id
	 * @return array Array of formatted summary items.
	 */
	public static function get_user_builds( $user_id ) {
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return array();
		}

		$posts = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'author'         => $user_id,
				'posts_per_page' => self::MAX_ACCOUNT_BUILDS,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);

		$items = array();
		foreach ( $posts as $p ) {
			$items[] = self::format_build_summary( $p );
		}

		return $items;
	}

	/**
	 * Retrieves single saved build post ensuring ownership.
	 *
	 * @param int $build_id
	 * @param int $user_id
	 * @return WP_Post|null
	 */
	public static function get_user_build_post( $build_id, $user_id ) {
		$build_id = absint( $build_id );
		$user_id  = absint( $user_id );

		if ( $build_id <= 0 || $user_id <= 0 ) {
			return null;
		}

		$post = get_post( $build_id );
		if ( ! $post || self::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}

		if ( (int) $post->post_author !== $user_id ) {
			return null;
		}

		return $post;
	}

	/**
	 * Retrieves full build details for editing and restoration.
	 *
	 * @param int $build_id
	 * @param int $user_id
	 * @return array|null
	 */
	public static function get_build_detail( $build_id, $user_id ) {
		$post = self::get_user_build_post( $build_id, $user_id );
		if ( ! $post ) {
			return null;
		}

		$base_pid = (int) get_post_meta( $post->ID, self::META_BASE_PRODUCT_ID, true );
		$rails    = get_post_meta( $post->ID, self::META_RAILS, true );
		$parts    = get_post_meta( $post->ID, self::META_PARTS, true );
		$revision = (int) get_post_meta( $post->ID, self::META_REVISION, true );

		if ( ! is_array( $rails ) ) {
			$rails = array();
		}
		if ( ! is_array( $parts ) ) {
			$parts = array();
		}

		$base_product = null;
		if ( $base_pid > 0 ) {
			$p = self::get_public_product( $base_pid );
			if ( $p ) {
				$base_product = array(
					'id'        => $base_pid,
					'name'      => $p->get_name(),
					'available' => $p->is_purchasable() && $p->is_in_stock(),
				);
			} else {
				$base_product = array(
					'id'        => $base_pid,
					'name'      => __( 'Unavailable Product', 'part-selector' ),
					'available' => false,
				);
			}
		}

		return array(
			'id'            => (int) $post->ID,
			'name'          => $post->post_title,
			'schemaVersion' => (int) get_post_meta( $post->ID, self::META_SCHEMA_VERSION, true ) ?: 2,
			'baseProductId' => $base_pid ?: null,
			'baseProduct'   => $base_product,
			'rails'         => $rails,
			'parts'         => $parts,
			'revision'      => $revision ?: 1,
			'createdAt'     => get_post_time( 'U', true, $post ) * 1000,
			'updatedAt'     => get_post_modified_time( 'U', true, $post ) * 1000,
		);
	}

	/**
	 * Retrieves array of guest source IDs already imported by a user.
	 *
	 * @param int $user_id
	 * @return array
	 */
	public static function get_user_imported_guest_ids( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return array();
		}

		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT pm.meta_value FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE p.post_type = %s AND p.post_author = %d AND p.post_status = 'publish' AND pm.meta_key = %s AND pm.meta_value != ''",
				self::POST_TYPE,
				$user_id,
				self::META_SOURCE_GUEST_ID
			)
		);

		return is_array( $results ) ? array_unique( $results ) : array();
	}

	/**
	 * Formats a WP_Post object into an account summary array.
	 *
	 * @param WP_Post $post
	 * @return array
	 */
	private static function format_build_summary( $post ) {
		$base_pid = (int) get_post_meta( $post->ID, self::META_BASE_PRODUCT_ID, true );
		$rails    = get_post_meta( $post->ID, self::META_RAILS, true );
		$parts    = get_post_meta( $post->ID, self::META_PARTS, true );

		$base_gun_name    = __( 'None selected', 'part-selector' );
		$base_gun_image   = '';
		$pdata            = null;
		$base_unavailable = false;

		if ( $base_pid > 0 ) {
			$p = self::get_public_product( $base_pid );
			if ( $p ) {
				$base_gun_name = $p->get_name();
				// Use the builder first gallery image if available, else thumbnail.
				$pdata = TGB_Product_Data::get_product_data( $base_pid );
				if ( ! empty( $pdata['builder_image']['url'] ) ) {
					$base_gun_image = $pdata['builder_image']['url'];
				} else {
					$img_id = $p->get_image_id();
					if ( $img_id ) {
						$base_gun_image = wp_get_attachment_image_url( $img_id, 'thumbnail' ) ?: '';
					}
				}
			} else {
				$base_gun_name    = __( 'Unavailable Product', 'part-selector' );
				$base_gun_image   = '';
				$base_unavailable = true;
			}
		}

		$enriched_rails = array();
		if ( is_array( $rails ) ) {
			foreach ( $rails as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$r_pid   = ! empty( $r['productId'] ) ? absint( $r['productId'] ) : 0;
				$r_pub   = $r_pid > 0 ? self::get_public_product( $r_pid ) : null;
				$r_pdata = $r_pub ? TGB_Product_Data::get_product_data( $r_pid ) : null;
				if ( $r_pub ) {
					$enriched_rails[] = array_merge(
						$r,
						array(
							'name'          => $r_pdata ? $r_pdata['name'] : $r_pub->get_name(),
							'reference_mm'  => ( $r_pdata && ! empty( $r_pdata['reference_mm'] ) ) ? (float) $r_pdata['reference_mm'] : 100.0,
							'builder_image' => $r_pdata ? $r_pdata['builder_image'] : null,
						)
					);
				} else {
					$enriched_rails[] = array_merge(
						$r,
						array(
							'name'          => __( 'Unavailable Product', 'part-selector' ),
							'reference_mm'  => 100.0,
							'builder_image' => null,
							'unavailable'   => true,
						)
					);
				}
			}
		}

		$enriched_parts = array();
		if ( is_array( $parts ) ) {
			foreach ( $parts as $part ) {
				if ( ! is_array( $part ) ) {
					continue;
				}
				$p_pid   = ! empty( $part['productId'] ) ? absint( $part['productId'] ) : 0;
				$p_pub   = $p_pid > 0 ? self::get_public_product( $p_pid ) : null;
				$p_pdata = $p_pub ? TGB_Product_Data::get_product_data( $p_pid ) : null;
				if ( $p_pub ) {
					$enriched_parts[] = array_merge(
						$part,
						array(
							'name'          => $p_pdata ? $p_pdata['name'] : $p_pub->get_name(),
							'reference_mm'  => ( $p_pdata && ! empty( $p_pdata['reference_mm'] ) ) ? (float) $p_pdata['reference_mm'] : 100.0,
							'builder_image' => $p_pdata ? $p_pdata['builder_image'] : null,
						)
					);
				} else {
					$enriched_parts[] = array_merge(
						$part,
						array(
							'name'          => __( 'Unavailable Product', 'part-selector' ),
							'reference_mm'  => 100.0,
							'builder_image' => null,
							'unavailable'   => true,
						)
					);
				}
			}
		}

		$base_gun_preview = array(
			'productId'     => $base_pid,
			'name'          => $base_gun_name,
			'reference_mm'  => ( is_array( $pdata ) && ! empty( $pdata['reference_mm'] ) ) ? (float) $pdata['reference_mm'] : 800.0,
			'builder_image' => ( is_array( $pdata ) && ! empty( $pdata['builder_image'] ) ) ? $pdata['builder_image'] : null,
		);
		if ( $base_unavailable ) {
			$base_gun_preview['unavailable'] = true;
		}

		$preview_data = array(
			'name'    => $post->post_title,
			'baseGun' => $base_gun_preview,
			'rails'   => $enriched_rails,
			'parts'   => $enriched_parts,
		);

		return array(
			'id'             => (int) $post->ID,
			'name'           => $post->post_title,
			'baseProductId'  => $base_pid ?: null,
			'baseGunName'    => $base_gun_name,
			'baseGunImage'   => $base_gun_image,
			'railsCount'     => is_array( $rails ) ? count( $rails ) : 0,
			'partsCount'     => is_array( $parts ) ? count( $parts ) : 0,
			'createdAt'      => get_post_time( 'U', true, $post ) * 1000,
			'updatedAt'      => get_post_modified_time( 'U', true, $post ) * 1000,
			'dateFormatted'  => get_the_modified_date( 'M j, Y', $post ),
			'rails'          => is_array( $rails ) ? $rails : array(),
			'parts'          => is_array( $parts ) ? $parts : array(),
			'preview'        => $preview_data,
		);
	}

	/**
	 * Validates raw submitted build JSON against schema limits.
	 *
	 * When $existing_context is provided (during an update to an already-owned saved build),
	 * unchanged product references that were already persisted remain allowed even if those
	 * products later became unavailable, while any newly supplied unavailable product ID is rejected.
	 *
	 * @param array      $data             Raw build configuration payload.
	 * @param array|null $existing_context Optional existing stored references map for legacy updates.
	 * @return array|WP_Error Sanitized data structure.
	 */
	public static function validate_build_data( $data, $existing_context = null ) {
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'tgb_invalid_payload', __( 'Payload must be an object.', 'part-selector' ), array( 'status' => 400 ) );
		}

		$existing_base_id    = ( is_array( $existing_context ) && ! empty( $existing_context['baseProductId'] ) )
			? absint( $existing_context['baseProductId'] )
			: 0;
		$preserved_rail_pool = ( is_array( $existing_context ) && isset( $existing_context['railCounts'] ) && is_array( $existing_context['railCounts'] ) )
			? $existing_context['railCounts']
			: array();
		$preserved_part_pool = ( is_array( $existing_context ) && isset( $existing_context['partCounts'] ) && is_array( $existing_context['partCounts'] ) )
			? $existing_context['partCounts']
			: array();

		if ( array_key_exists( 'name', $data ) && null !== $data['name'] && ! is_scalar( $data['name'] ) ) {
			return new WP_Error( 'tgb_invalid_name', __( 'Build name must be text.', 'part-selector' ), array( 'status' => 400 ) );
		}
		$name = ( isset( $data['name'] ) && is_scalar( $data['name'] ) ) ? sanitize_text_field( trim( (string) $data['name'] ) ) : '';
		if ( empty( $name ) ) {
			$name = __( 'My Custom Build', 'part-selector' );
		}
		if ( mb_strlen( $name ) > 100 ) {
			$name = mb_substr( $name, 0, 100 );
		}

		if ( ! isset( $data['baseProductId'] ) || ! is_numeric( $data['baseProductId'] ) || absint( $data['baseProductId'] ) <= 0 ) {
			return new WP_Error( 'tgb_invalid_payload', __( 'A valid base weapon product ID is required.', 'part-selector' ), array( 'status' => 400 ) );
		}
		$base_product_id = absint( $data['baseProductId'] );
		$base_is_public  = ( null !== self::get_public_product( $base_product_id ) );
		$base_preserved  = ( $existing_base_id > 0 && $base_product_id === $existing_base_id );
		if ( ! $base_is_public && ! $base_preserved ) {
			return new WP_Error(
				'tgb_unavailable_product',
				__( 'The selected base weapon is not available.', 'part-selector' ),
				array( 'status' => 400 )
			);
		}

		if ( isset( $data['rails'] ) && ! is_array( $data['rails'] ) ) {
			return new WP_Error( 'tgb_invalid_payload', __( 'Rails must be an array.', 'part-selector' ), array( 'status' => 400 ) );
		}

		// Validate Rails array (max 10, sequential list of objects).
		$clean_rails = array();
		if ( isset( $data['rails'] ) && is_array( $data['rails'] ) ) {
			if ( ! empty( $data['rails'] ) && array_keys( $data['rails'] ) !== range( 0, count( $data['rails'] ) - 1 ) ) {
				return new WP_Error( 'tgb_invalid_payload', __( 'Rails must be a list of rail objects.', 'part-selector' ), array( 'status' => 400 ) );
			}
			if ( count( $data['rails'] ) > 10 ) {
				return new WP_Error( 'tgb_too_many_rails', __( 'Build exceeds the maximum allowable rails limit (10).', 'part-selector' ), array( 'status' => 400 ) );
			}

			foreach ( $data['rails'] as $r ) {
				if ( ! is_array( $r ) ) {
					return new WP_Error( 'tgb_invalid_payload', __( 'Each rail entry must be an object.', 'part-selector' ), array( 'status' => 400 ) );
				}

				$pid = ( isset( $r['productId'] ) && is_numeric( $r['productId'] ) ) ? absint( $r['productId'] ) : 0;
				if ( $pid <= 0 ) {
					return new WP_Error( 'tgb_unavailable_product', __( 'One or more selected rail products are not available.', 'part-selector' ), array( 'status' => 400 ) );
				}

				if ( null === self::get_public_product( $pid ) ) {
					if ( ! empty( $preserved_rail_pool[ $pid ] ) && $preserved_rail_pool[ $pid ] > 0 ) {
						$preserved_rail_pool[ $pid ]--;
					} else {
						return new WP_Error(
							'tgb_unavailable_product',
							__( 'One or more selected rail products are not available.', 'part-selector' ),
							array( 'status' => 400 )
						);
					}
				}

				$pos = ( isset( $r['position'] ) && is_scalar( $r['position'] ) ) ? sanitize_key( (string) $r['position'] ) : 'bottom';
				if ( ! in_array( $pos, array( 'top', 'bottom' ), true ) ) {
					$pos = 'bottom';
				}

				if ( array_key_exists( 'instanceId', $r ) && null !== $r['instanceId'] && '' !== $r['instanceId'] ) {
					if ( ! is_scalar( $r['instanceId'] ) || is_bool( $r['instanceId'] ) ) {
						return new WP_Error( 'tgb_invalid_instance_id', __( 'Rail instanceId must be a string.', 'part-selector' ), array( 'status' => 400 ) );
					}
					$raw_inst = trim( (string) $r['instanceId'] );
					if ( strlen( $raw_inst ) > self::MAX_IDENTIFIER_LENGTH ) {
						return new WP_Error( 'tgb_invalid_instance_id', __( 'Rail instanceId cannot exceed 64 characters.', 'part-selector' ), array( 'status' => 400 ) );
					}
					$inst_id = sanitize_text_field( $raw_inst );
					if ( '' === $inst_id ) {
						return new WP_Error( 'tgb_invalid_instance_id', __( 'Rail instanceId is invalid.', 'part-selector' ), array( 'status' => 400 ) );
					}
				} else {
					$inst_id = 'rail-' . wp_generate_password( 6, false );
				}

				$rx = 0;
				if ( array_key_exists( 'x', $r ) && null !== $r['x'] ) {
					if ( ! is_numeric( $r['x'] ) || ! is_finite( (float) $r['x'] ) || (float) $r['x'] < self::MIN_COORDINATE || (float) $r['x'] > self::MAX_COORDINATE ) {
						return new WP_Error( 'tgb_invalid_coordinates', __( 'Rail coordinates are outside supported limits.', 'part-selector' ), array( 'status' => 400 ) );
					}
					$rx = (int) round( (float) $r['x'] );
				}

				$ry = 0;
				if ( array_key_exists( 'y', $r ) && null !== $r['y'] ) {
					if ( ! is_numeric( $r['y'] ) || ! is_finite( (float) $r['y'] ) || (float) $r['y'] < self::MIN_COORDINATE || (float) $r['y'] > self::MAX_COORDINATE ) {
						return new WP_Error( 'tgb_invalid_coordinates', __( 'Rail coordinates are outside supported limits.', 'part-selector' ), array( 'status' => 400 ) );
					}
					$ry = (int) round( (float) $r['y'] );
				}

				$rz = 15;
				if ( array_key_exists( 'zIndex', $r ) && null !== $r['zIndex'] ) {
					if ( ! is_numeric( $r['zIndex'] ) || ! is_finite( (float) $r['zIndex'] ) ) {
						return new WP_Error( 'tgb_invalid_payload', __( 'Rail zIndex must be a valid number.', 'part-selector' ), array( 'status' => 400 ) );
					}
					$rz = max( 1, min( 1000, (int) $r['zIndex'] ) );
				}

				$clean_rails[] = array(
					'instanceId' => $inst_id,
					'productId'  => $pid,
					'position'   => $pos,
					'x'          => $rx,
					'y'          => $ry,
					'zIndex'     => $rz,
				);
			}
		}

		if ( isset( $data['parts'] ) && ! is_array( $data['parts'] ) ) {
			return new WP_Error( 'tgb_invalid_payload', __( 'Parts must be an array.', 'part-selector' ), array( 'status' => 400 ) );
		}

		// Validate Parts array (max 30, sequential list of objects).
		$clean_parts = array();
		if ( isset( $data['parts'] ) && is_array( $data['parts'] ) ) {
			if ( ! empty( $data['parts'] ) && array_keys( $data['parts'] ) !== range( 0, count( $data['parts'] ) - 1 ) ) {
				return new WP_Error( 'tgb_invalid_payload', __( 'Parts must be a list of part objects.', 'part-selector' ), array( 'status' => 400 ) );
			}
			if ( count( $data['parts'] ) > 30 ) {
				return new WP_Error( 'tgb_too_many_parts', __( 'Build exceeds the maximum allowable parts limit (30).', 'part-selector' ), array( 'status' => 400 ) );
			}

			foreach ( $data['parts'] as $p ) {
				if ( ! is_array( $p ) ) {
					return new WP_Error( 'tgb_invalid_payload', __( 'Each part entry must be an object.', 'part-selector' ), array( 'status' => 400 ) );
				}

				$pid = ( isset( $p['productId'] ) && is_numeric( $p['productId'] ) ) ? absint( $p['productId'] ) : 0;
				if ( $pid <= 0 ) {
					return new WP_Error( 'tgb_unavailable_product', __( 'One or more selected component products are not available.', 'part-selector' ), array( 'status' => 400 ) );
				}

				if ( null === self::get_public_product( $pid ) ) {
					if ( ! empty( $preserved_part_pool[ $pid ] ) && $preserved_part_pool[ $pid ] > 0 ) {
						$preserved_part_pool[ $pid ]--;
					} else {
						return new WP_Error(
							'tgb_unavailable_product',
							__( 'One or more selected component products are not available.', 'part-selector' ),
							array( 'status' => 400 )
						);
					}
				}

				if ( array_key_exists( 'instanceId', $p ) && null !== $p['instanceId'] && '' !== $p['instanceId'] ) {
					if ( ! is_scalar( $p['instanceId'] ) || is_bool( $p['instanceId'] ) ) {
						return new WP_Error( 'tgb_invalid_instance_id', __( 'Part instanceId must be a string.', 'part-selector' ), array( 'status' => 400 ) );
					}
					$raw_inst = trim( (string) $p['instanceId'] );
					if ( strlen( $raw_inst ) > self::MAX_IDENTIFIER_LENGTH ) {
						return new WP_Error( 'tgb_invalid_instance_id', __( 'Part instanceId cannot exceed 64 characters.', 'part-selector' ), array( 'status' => 400 ) );
					}
					$inst_id = sanitize_text_field( $raw_inst );
					if ( '' === $inst_id ) {
						return new WP_Error( 'tgb_invalid_instance_id', __( 'Part instanceId is invalid.', 'part-selector' ), array( 'status' => 400 ) );
					}
				} else {
					$inst_id = 'part-' . wp_generate_password( 6, false );
				}

				$px = 0;
				if ( array_key_exists( 'x', $p ) && null !== $p['x'] ) {
					if ( ! is_numeric( $p['x'] ) || ! is_finite( (float) $p['x'] ) || (float) $p['x'] < self::MIN_COORDINATE || (float) $p['x'] > self::MAX_COORDINATE ) {
						return new WP_Error( 'tgb_invalid_coordinates', __( 'Part coordinates are outside supported limits.', 'part-selector' ), array( 'status' => 400 ) );
					}
					$px = (int) round( (float) $p['x'] );
				}

				$py = 0;
				if ( array_key_exists( 'y', $p ) && null !== $p['y'] ) {
					if ( ! is_numeric( $p['y'] ) || ! is_finite( (float) $p['y'] ) || (float) $p['y'] < self::MIN_COORDINATE || (float) $p['y'] > self::MAX_COORDINATE ) {
						return new WP_Error( 'tgb_invalid_coordinates', __( 'Part coordinates are outside supported limits.', 'part-selector' ), array( 'status' => 400 ) );
					}
					$py = (int) round( (float) $p['y'] );
				}

				$pz = 20;
				if ( array_key_exists( 'zIndex', $p ) && null !== $p['zIndex'] ) {
					if ( ! is_numeric( $p['zIndex'] ) || ! is_finite( (float) $p['zIndex'] ) ) {
						return new WP_Error( 'tgb_invalid_payload', __( 'Part zIndex must be a valid number.', 'part-selector' ), array( 'status' => 400 ) );
					}
					$pz = max( 1, min( 1000, (int) $p['zIndex'] ) );
				}

				$clean_parts[] = array(
					'instanceId' => $inst_id,
					'productId'  => $pid,
					'x'          => $px,
					'y'          => $py,
					'zIndex'     => $pz,
				);
			}
		}

		$clean_data = array(
			'schemaVersion' => 2,
			'name'          => $name,
			'baseProductId' => $base_product_id ?: null,
			'rails'         => $clean_rails,
			'parts'         => $clean_parts,
		);

		if ( array_key_exists( 'sourceGuestId', $data ) && null !== $data['sourceGuestId'] && '' !== $data['sourceGuestId'] ) {
			if ( ! is_scalar( $data['sourceGuestId'] ) || is_bool( $data['sourceGuestId'] ) ) {
				return new WP_Error( 'tgb_invalid_guest_id', __( 'Invalid sourceGuestId.', 'part-selector' ), array( 'status' => 400 ) );
			}
			$raw_source_guest = trim( (string) $data['sourceGuestId'] );
			if ( strlen( $raw_source_guest ) > self::MAX_IDENTIFIER_LENGTH ) {
				return new WP_Error( 'tgb_invalid_guest_id', __( 'sourceGuestId cannot exceed 64 characters.', 'part-selector' ), array( 'status' => 400 ) );
			}
			$source_guest_id = sanitize_text_field( $raw_source_guest );
			if ( '' !== $source_guest_id ) {
				$clean_data['sourceGuestId'] = $source_guest_id;
			}
		}

		return $clean_data;
	}

	/**
	 * Tracks per-customer lock depth for nested lock requests within the same PHP process.
	 *
	 * @var array<int, int>
	 */
	private static $customer_lock_depth = array();

	/**
	 * Acquires an advisory per-customer lock in MySQL.
	 *
	 * Uses MySQL GET_LOCK() which is storage-engine agnostic (works with MyISAM and InnoDB),
	 * serializes concurrent writes for the same customer even when the customer has zero builds,
	 * and keeps different customers completely independent.
	 *
	 * @param int $user_id Customer ID.
	 * @param int $timeout Timeout in seconds (default 10).
	 * @return bool True if acquired, false on timeout or error.
	 */
	public static function acquire_customer_lock( $user_id, $timeout = 10 ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return false;
		}

		$depth = isset( self::$customer_lock_depth[ $user_id ] ) ? self::$customer_lock_depth[ $user_id ] : 0;
		if ( $depth > 0 ) {
			self::$customer_lock_depth[ $user_id ] = $depth + 1;
			return true;
		}

		$lock_name = 'tgb_customer_lock_' . $user_id;
		$acquired  = $wpdb->get_var(
			$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $timeout )
		);

		if ( (int) $acquired === 1 ) {
			self::$customer_lock_depth[ $user_id ] = 1;
			return true;
		}

		return false;
	}

	/**
	 * Releases an advisory per-customer lock in MySQL.
	 *
	 * @param int $user_id Customer ID.
	 * @return bool True if released or decrementing depth.
	 */
	public static function release_customer_lock( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return false;
		}

		$depth = isset( self::$customer_lock_depth[ $user_id ] ) ? self::$customer_lock_depth[ $user_id ] : 0;
		if ( $depth > 1 ) {
			self::$customer_lock_depth[ $user_id ] = $depth - 1;
			return true;
		}

		self::$customer_lock_depth[ $user_id ] = 0;
		$lock_name = 'tgb_customer_lock_' . $user_id;
		$released  = $wpdb->get_var(
			$wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name )
		);

		return (int) $released === 1;
	}

	/**
	 * Persists a validated build record into wp_posts and wp_postmeta.
	 *
	 * Uses an advisory MySQL named lock (GET_LOCK) scoped to the customer ID to serialize
	 * concurrent write operations and strictly guarantee that the 10-build limit cannot be
	 * exceeded, regardless of storage engine (MyISAM/InnoDB), indexes, or transaction isolation.
	 *
	 * A completed guest import receipt makes retries idempotent under the same lock.
	 *
	 * On a metadata write failure, removes the incomplete post and reports the error.
	 *
	 * @param int   $user_id Owner user ID.
	 * @param array $data Validated data structure.
	 * @param string $guest_import_fingerprint Server-generated receipt key for a guest draft.
	 * @return int|WP_Error Created post ID.
	 */
	public static function persist_build_record( $user_id, $data, $guest_import_fingerprint = '' ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return new WP_Error( 'tgb_invalid_user', __( 'Invalid user ID.', 'part-selector' ), array( 'status' => 400 ) );
		}

		$locked = self::acquire_customer_lock( $user_id, 10 );
		if ( ! $locked ) {
			return new WP_Error(
				'tgb_lock_timeout',
				__( 'Could not acquire lock to save build. Please try again.', 'part-selector' ),
				array( 'status' => 409 )
			);
		}

		$post_id = 0;

		try {
			// Imports require a verified receipt. Keep legacy deduplication for direct saves.
			$has_receipt = '' !== $guest_import_fingerprint;
			$dedup_key   = $has_receipt ? self::META_GUEST_IMPORT_FINGERPRINT : self::META_SOURCE_GUEST_ID;
			$dedup_value = $has_receipt ? $guest_import_fingerprint : ( $data['sourceGuestId'] ?? '' );
			if ( is_string( $dedup_value ) && '' !== $dedup_value ) {
				$already_id = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT p.ID FROM {$wpdb->posts} p
						 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
						 WHERE p.post_type = %s AND p.post_author = %d AND pm.meta_key = %s AND pm.meta_value = %s AND p.post_status = 'publish'
						 LIMIT 1",
						self::POST_TYPE,
						$user_id,
						$dedup_key,
						$dedup_value
					)
				);

				if ( $already_id ) {
					return new WP_Error(
						'tgb_already_imported',
						__( 'Draft already imported to this account.', 'part-selector' ),
						array(
							'status'            => 200,
							'existing_build_id' => (int) $already_id,
						)
					);
				}
			}

			// 2. Limit check under customer lock: strict 10-build account limit.
			$count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_author = %d AND post_status = 'publish'",
					self::POST_TYPE,
					$user_id
				)
			);

			if ( $count >= self::MAX_ACCOUNT_BUILDS ) {
				return new WP_Error(
					'tgb_build_limit_reached',
					__( 'You have reached the maximum of 10 saved builds. Delete an existing build to save another.', 'part-selector' ),
					array( 'status' => 403 )
				);
			}

			// 3. Insert post record.
			$post_id = wp_insert_post(
				array(
					'post_type'    => self::POST_TYPE,
					'post_status'  => 'publish',
					'post_author'  => $user_id,
					'post_title'   => wp_slash( $data['name'] ),
					'post_content' => '',
				),
				true
			);

			if ( is_wp_error( $post_id ) || ! $post_id ) {
				self::log_internal_exception(
					'persist_build_record_insert',
					$user_id,
					is_wp_error( $post_id ) ? $post_id->get_error_message() : 'wp_insert_post returned 0'
				);
				return new WP_Error(
					'tgb_save_failed',
					__( 'Unable to save the build at this time. Please try again.', 'part-selector' ),
					array( 'status' => 500 )
				);
			}

			// Verify each required value before acknowledging a completed import.
			$metadata = array(
				self::META_SCHEMA_VERSION  => 2,
				self::META_BASE_PRODUCT_ID => $data['baseProductId'] ?: 0,
				self::META_RAILS           => $data['rails'],
				self::META_PARTS           => $data['parts'],
				self::META_REVISION        => 1,
			);
			if ( isset( $data['sourceGuestId'] ) && is_string( $data['sourceGuestId'] ) && '' !== $data['sourceGuestId'] ) {
				$metadata[ self::META_SOURCE_GUEST_ID ] = $data['sourceGuestId'];
			}
			if ( '' !== $guest_import_fingerprint ) {
				$metadata[ self::META_GUEST_IMPORT_FINGERPRINT ] = $guest_import_fingerprint;
			}

			foreach ( $metadata as $key => $value ) {
				update_post_meta( $post_id, $key, wp_slash( $value ) );
				$expected = is_array( $value ) ? $value : (string) $value;
				if ( get_post_meta( $post_id, $key, true ) !== $expected ) {
					throw new RuntimeException( 'Could not persist build metadata: ' . $key );
				}
			}

			return $post_id;

		} catch ( Throwable $t ) {
			if ( is_int( $post_id ) && $post_id > 0 ) {
				wp_delete_post( $post_id, true );
			}
			self::log_internal_exception( 'persist_build_record', $user_id, $t );
			return new WP_Error(
				'tgb_save_failed',
				__( 'Unable to save the build at this time. Please try again.', 'part-selector' ),
				array( 'status' => 500 )
			);
		} finally {
			self::release_customer_lock( $user_id );
		}
	}

	/**
	 * Updates an existing validated build record.
	 *
	 * @param int   $build_id
	 * @param array $data
	 * @param int   $new_revision
	 * @return true|WP_Error
	 */
	public static function update_build_record( $build_id, $data, $new_revision = 1 ) {
		$post_id = wp_update_post(
			array(
				'ID'         => $build_id,
				'post_title' => wp_slash( $data['name'] ),
			),
			true
		);

		if ( is_wp_error( $post_id ) || ! $post_id ) {
			self::log_internal_exception(
				'update_build_record',
				get_current_user_id(),
				is_wp_error( $post_id ) ? $post_id->get_error_message() : 'wp_update_post returned 0'
			);
			return new WP_Error(
				'tgb_update_failed',
				__( 'Unable to update the build at this time. Please try again.', 'part-selector' ),
				array( 'status' => 500 )
			);
		}

		update_post_meta( $build_id, self::META_SCHEMA_VERSION, 2 );
		update_post_meta( $build_id, self::META_BASE_PRODUCT_ID, $data['baseProductId'] ?: 0 );
		update_post_meta( $build_id, self::META_RAILS, wp_slash( $data['rails'] ) );
		update_post_meta( $build_id, self::META_PARTS, wp_slash( $data['parts'] ) );
		update_post_meta( $build_id, self::META_REVISION, $new_revision );

		return true;
	}
}
