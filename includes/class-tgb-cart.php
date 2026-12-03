<?php
/**
 * Secure WooCommerce Cart Integration Service for Taktik Gun Builder.
 *
 * Coordinates atomic build validation, stock aggregation, compatibility checks,
 * grouping metadata, all-or-nothing cart insertion, and rollback safety.
 *
 * @package TaktikGunBuilder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class TGB_Cart
 *
 * Handles customer-facing Add Build to Cart workflows while treating WooCommerce
 * as the sole authority for price, stock, taxes, shipping, and checkout.
 */
class TGB_Cart {

	/**
	 * Nonce action for cart mutation security.
	 */
	const NONCE_ACTION = 'tgb_cart_nonce';

	/**
	 * Maximum allowable component parts in a single build submission.
	 * Server abuse protection bound (Requirement 69).
	 */
	const MAX_PARTS_PER_BUILD = 30;

	/**
	 * Initialize cart integration hooks.
	 */
	public static function init() {
		// AJAX Mutation Endpoints (Guest + Logged-in customers).
		add_action( 'wp_ajax_tgb_add_build_to_cart', array( __CLASS__, 'handle_add_build_ajax' ) );
		add_action( 'wp_ajax_nopriv_tgb_add_build_to_cart', array( __CLASS__, 'handle_add_build_ajax' ) );

		// WooCommerce Cart Item Display Hooks.
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'display_cart_item_data' ), 10, 2 );

		// WooCommerce Order Line Item Metadata Hooks.
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'add_order_line_item_data' ), 10, 4 );
	}

	/**
	 * Ensures WooCommerce session and cart instances are active.
	 *
	 * Safe for guests, customers, shop managers, and administrators.
	 *
	 * @return bool True if WC and Cart are available, false otherwise.
	 */
	public static function ensure_cart_session() {
		if ( ! function_exists( 'WC' ) || null === WC() ) {
			return false;
		}

		if ( null === WC()->session ) {
			$session_class = apply_filters( 'woocommerce_session_handler', 'WC_Session_Handler' );
			if ( class_exists( $session_class ) ) {
				WC()->session = new $session_class();
				WC()->session->init();
			}
		}

		if ( null === WC()->customer && class_exists( 'WC_Customer' ) ) {
			WC()->customer = new WC_Customer( get_current_user_id(), true );
		}

		if ( null === WC()->cart && class_exists( 'WC_Cart' ) ) {
			WC()->cart = new WC_Cart();
		}

		return ( WC()->cart instanceof WC_Cart );
	}

	/**
	 * Counts sold-individually demand by catalog product, across its variations.
	 *
	 * @param WC_Product $product Product or variation object.
	 * @return int|float Quantity currently in cart.
	 */
	private static function count_product_in_cart( WC_Product $product ) {
		$product_id = TGB_Rail_Compatibility::get_config_product_id( $product );
		$count      = 0;
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			if ( absint( $cart_item['product_id'] ?? 0 ) === $product_id ) {
				$count += $cart_item['quantity'] ?? 0;
			}
		}

		return $count;
	}

	/**
	 * Runs the same extension validation as WooCommerce's product form before inserting a line.
	 *
	 * @param WC_Product $product        Product or variation object.
	 * @param array      $cart_item_data Custom build line item metadata.
	 * @return string|false Cart item key on success, false on failure.
	 */
	private static function add_product_to_wc_cart( WC_Product $product, array $cart_item_data ) {
		$product_id   = TGB_Rail_Compatibility::get_config_product_id( $product );
		$variation_id = $product->is_type( 'variation' ) ? $product->get_id() : 0;
		$attributes   = $variation_id ? $product->get_variation_attributes() : array();

		$allowed = $variation_id
			? apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1, $variation_id, $attributes )
			: apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 );

		if ( ! $allowed ) {
			throw new Exception( __( 'A product in this build did not pass WooCommerce cart validation.', 'part-selector' ), 409 );
		}

		return WC()->cart->add_to_cart( $product_id, 1, $variation_id, $attributes, $cart_item_data );
	}

	/**
	 * AJAX endpoint handler for Add Build to Cart.
	 */
	public static function handle_add_build_ajax() {
		// Strict POST-only enforcement.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Invalid request method. Only POST is accepted.', 'part-selector' ) ),
				405
			);
		}

		// Parse input payload (JSON body or $_POST).
		$raw_input = file_get_contents( 'php://input' );
		$payload   = json_decode( $raw_input, true );

		if ( ! is_array( $payload ) || empty( $payload ) ) {
			$payload = $_POST;
		}

		// CSRF / Nonce Protection (Guest & Logged-in compatible).
		$nonce = $payload['nonce'] ?? ( $_SERVER['HTTP_X_WP_NONCE'] ?? ( $_REQUEST['nonce'] ?? '' ) );
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Security validation failed. Please refresh the page and try again.', 'part-selector' ) ),
				403
			);
		}

		$result = self::process_add_build( $payload );

		if ( is_wp_error( $result ) ) {
			$status_code = (int) $result->get_error_data();
			if ( $status_code < 400 || $status_code > 599 ) {
				$status_code = 400;
			}
			wp_send_json_error( array( 'message' => $result->get_error_message() ), $status_code );
		}

		wp_send_json_success( $result );
	}



	/**
	 * Core Build Validation and Atomic Cart Insertion.
	 *
	 * Fully revalidates the entire build server-side before mutating cart.
	 * Never trusts client price, stock, subtotal, compatibility, or role.
	 *
	 * @param array $payload Sanitized input payload.
	 * @return array|WP_Error Response payload array on success, WP_Error on failure.
	 */
	/**
	 * Validates the cart payload structure, base gun, rails, and parts.
	 *
	 * @param array $payload Proposed build payload.
	 * @return true|WP_Error True if valid, WP_Error otherwise.
	 */
	public static function validate_request( array $payload ) {
		if ( ! isset( $payload['base_product_id'] ) || ! is_numeric( $payload['base_product_id'] ) || (int) $payload['base_product_id'] <= 0 ) {
			return new WP_Error(
				'tgb_invalid_base_id',
				__( 'A valid base platform is required.', 'part-selector' ),
				400
			);
		}

		$base_id        = (int) $payload['base_product_id'];
		$base_prod      = TGB_Rail_Compatibility::get_public_product( $base_id );
		$base_config_id = $base_prod ? TGB_Rail_Compatibility::get_config_product_id( $base_prod ) : 0;
		if ( ! $base_prod || $base_prod->is_type( 'variable' ) || TGB_Product_Config::get_role( $base_config_id ) !== TGB_Product_Config::ROLE_BASE_GUN ) {
			return new WP_Error(
				'tgb_invalid_base_role',
				__( 'Base product must have the Base Gun role.', 'part-selector' ),
				400
			);
		}

		$raw_rails = isset( $payload['rails'] )
			? $payload['rails']
			: ( isset( $payload['installed_rails'] ) ? $payload['installed_rails'] : array() );

		if ( ! is_array( $raw_rails ) ) {
			return new WP_Error( 'tgb_malformed_rails', __( 'Invalid rails format.', 'part-selector' ), 400 );
		}

		if ( count( $raw_rails ) > 10 ) {
			return new WP_Error( 'tgb_too_many_rails', __( 'Maximum 10 rails allowed.', 'part-selector' ), 400 );
		}

		foreach ( $raw_rails as $r ) {
			if ( ! is_array( $r ) || empty( $r['product_id'] ) ) {
				return new WP_Error( 'tgb_malformed_rail_entry', __( 'Malformed rail entry.', 'part-selector' ), 400 );
			}
			$r_pid = absint( $r['product_id'] );
			$r_pos = isset( $r['position'] ) ? sanitize_key( $r['position'] ) : '';

			$r_prod      = TGB_Rail_Compatibility::get_public_product( $r_pid );
			$r_config_id = $r_prod ? TGB_Rail_Compatibility::get_config_product_id( $r_prod ) : 0;
			if ( ! $r_prod || $r_prod->is_type( 'variable' ) || ! $r_prod->is_purchasable() || TGB_Product_Config::get_role( $r_config_id ) !== TGB_Product_Config::ROLE_RAIL ) {
				return new WP_Error( 'tgb_invalid_rail_role', __( 'Product is not a valid purchasable rail.', 'part-selector' ), 400 );
			}

			$val_pos = TGB_Rail_Compatibility::validate_rail_installation( $base_id, $r_pid, $r_pos );
			if ( ! $val_pos['valid'] ) {
				return new WP_Error( 'tgb_invalid_rail_position', sprintf( 'Rail installation invalid: %s', $val_pos['reason'] ), 400 );
			}
		}

		$raw_parts = isset( $payload['parts'] ) ? $payload['parts'] : array();
		if ( ! is_array( $raw_parts ) ) {
			return new WP_Error( 'tgb_malformed_parts', __( 'Invalid parts format.', 'part-selector' ), 400 );
		}

		if ( count( $raw_parts ) > self::MAX_PARTS_PER_BUILD ) {
			return new WP_Error( 'tgb_too_many_parts', __( 'Maximum parts limit exceeded.', 'part-selector' ), 400 );
		}

		return true;
	}

	/**
	 * Validates aggregate stock demand across Base Gun, Rails, and Parts against inventory and cart.
	 *
	 * @param int   $base_product_id Base Gun product ID.
	 * @param array $rails           Sanitized or raw rails array.
	 * @param array $parts           Sanitized or raw parts array.
	 * @return true|WP_Error
	 */
	public static function validate_aggregate_stock( $base_product_id, array $rails = array(), array $parts = array() ) {
		$base_product = wc_get_product( $base_product_id );
		if ( ! $base_product ) {
			return new WP_Error( 'tgb_invalid_base_id', __( 'Base product not found.', 'part-selector' ) );
		}

		$products = array( $base_product );
		foreach ( array_merge( $rails, $parts ) as $item ) {
			$product_id = is_array( $item ) ? ( $item['product_id'] ?? 0 ) : (int) $item;
			$product    = $product_id > 0 ? wc_get_product( $product_id ) : false;
			if ( $product ) {
				$products[] = $product;
			}
		}

		if ( null === WC()->cart ) {
			WC()->cart = new WC_Cart();
		}

		return self::validate_resolved_stock( $products, 'tgb_insufficient_stock' );
	}

	/**
	 * Checks each requested line against the cart and the product that owns its stock.
	 *
	 * @param WC_Product[] $products          One entry for each requested unit.
	 * @param string       $out_of_stock_code Error code for an explicitly out-of-stock product.
	 * @return true|WP_Error
	 */
	private static function validate_resolved_stock( array $products, $out_of_stock_code ) {
		$requested_by_product = array();
		$requested_by_stock   = array();
		$unique_products      = array();

		foreach ( $products as $product ) {
			$product_id = TGB_Rail_Compatibility::get_config_product_id( $product );
			$stock_id   = $product->get_stock_managed_by_id();

			$requested_by_product[ $product_id ] = ( $requested_by_product[ $product_id ] ?? 0 ) + 1;
			$requested_by_stock[ $stock_id ]     = ( $requested_by_stock[ $stock_id ] ?? 0 ) + 1;
			$unique_products[ $product->get_id() ] = $product;
		}

		$in_cart_by_stock = WC()->cart->get_cart_item_quantities();
		foreach ( $unique_products as $product ) {
			$product_id = TGB_Rail_Compatibility::get_config_product_id( $product );
			if ( $product->is_sold_individually() && $requested_by_product[ $product_id ] + self::count_product_in_cart( $product ) > 1 ) {
				return new WP_Error(
					'tgb_sold_individually',
					sprintf( __( '"%s" can only be purchased once.', 'part-selector' ), $product->get_name() ),
					409
				);
			}

			if ( ! $product->is_in_stock() ) {
				return new WP_Error(
					$out_of_stock_code,
					sprintf( __( '"%s" is currently out of stock.', 'part-selector' ), $product->get_name() ),
					409
				);
			}

			$stock_id     = $product->get_stock_managed_by_id();
			$total_needed = $requested_by_stock[ $stock_id ] + ( $in_cart_by_stock[ $stock_id ] ?? 0 );
			if ( ! $product->has_enough_stock( $total_needed ) ) {
				return new WP_Error(
					'tgb_insufficient_stock',
					sprintf( __( 'Insufficient stock for "%s". Not enough inventory available.', 'part-selector' ), $product->get_name() ),
					409
				);
			}
		}

		return true;
	}

	public static function process_add_build( array $payload ) {
		// Ensure WooCommerce Cart and Session are available.
		if ( ! self::ensure_cart_session() ) {
			return new WP_Error(
				'tgb_cart_unavailable',
				__( 'WooCommerce cart service is currently unavailable.', 'part-selector' ),
				500
			);
		}

		// 1. Idempotency / Duplicate Submission Protection (Requirement 33 & 77).
		$request_id = ! empty( $payload['request_id'] ) ? sanitize_key( substr( (string) $payload['request_id'], 0, 64 ) ) : '';
		if ( ! empty( $request_id ) && null !== WC()->session ) {
			$processed = WC()->session->get( 'tgb_processed_requests', array() );
			if ( is_array( $processed ) && isset( $processed[ $request_id ] ) ) {
				$entry = $processed[ $request_id ];
				// If processed within the last 60 seconds, return cached response.
				if ( is_array( $entry ) && ( time() - (int) ( $entry['timestamp'] ?? 0 ) ) < 60 ) {
					return $entry['response'];
				}
			}
		}

		// 2. Structural Payload Validation (Requirement 7 & 70).
		if ( ! isset( $payload['base_product_id'] ) || ! is_numeric( $payload['base_product_id'] ) ) {
			return new WP_Error(
				'tgb_invalid_base_id',
				__( 'A valid base platform is required to add a build to the cart.', 'part-selector' ),
				400
			);
		}

		$base_product_id = (int) $payload['base_product_id'];
		if ( $base_product_id <= 0 ) {
			return new WP_Error(
				'tgb_invalid_base_id',
				__( 'Invalid base platform product ID.', 'part-selector' ),
				400
			);
		}

		$raw_parts = isset( $payload['parts'] ) ? $payload['parts'] : array();
		if ( ! is_array( $raw_parts ) ) {
			return new WP_Error(
				'tgb_malformed_parts',
				__( 'Invalid components list format.', 'part-selector' ),
				400
			);
		}

		$raw_rails = isset( $payload['rails'] )
			? $payload['rails']
			: ( isset( $payload['installed_rails'] ) ? $payload['installed_rails'] : array() );

		if ( ! is_array( $raw_rails ) ) {
			return new WP_Error(
				'tgb_malformed_rails',
				__( 'Invalid rails list format.', 'part-selector' ),
				400
			);
		}

		// Bounded Part and Rail Counts (Abuse protection, Requirement 69 & Part 3B 9.5).
		if ( count( $raw_parts ) > self::MAX_PARTS_PER_BUILD ) {
			return new WP_Error(
				'tgb_too_many_parts',
				sprintf(
					/* translators: %d: maximum parts count */
					__( 'Build exceeds the maximum allowable components limit (%d).', 'part-selector' ),
					self::MAX_PARTS_PER_BUILD
				),
				400
			);
		}

		if ( count( $raw_rails ) > 10 ) {
			return new WP_Error(
				'tgb_too_many_rails',
				__( 'Build exceeds the maximum allowable rails limit (10).', 'part-selector' ),
				400
			);
		}

		// Sanitize rails list.
		$sanitized_rails   = array();
		$seen_rail_instances = array();
		foreach ( $raw_rails as $raw_rail ) {
			if ( ! is_array( $raw_rail ) || empty( $raw_rail['product_id'] ) || ! is_numeric( $raw_rail['product_id'] ) ) {
				return new WP_Error(
					'tgb_malformed_rail_item',
					__( 'One of the rails in the build payload is malformed.', 'part-selector' ),
					400
				);
			}

			$rail_pid = (int) $raw_rail['product_id'];
			if ( $rail_pid <= 0 ) {
				return new WP_Error(
					'tgb_invalid_rail_id',
					__( 'Invalid rail product ID.', 'part-selector' ),
					400
				);
			}

			$instance_id = ! empty( $raw_rail['instance_id'] )
				? sanitize_key( substr( (string) $raw_rail['instance_id'], 0, 64 ) )
				: '';

			if ( '' === $instance_id ) {
				return new WP_Error(
					'tgb_missing_rail_instance_id',
					__( 'Rail instance ID is missing.', 'part-selector' ),
					400
				);
			}

			if ( in_array( $instance_id, $seen_rail_instances, true ) ) {
				return new WP_Error(
					'tgb_duplicate_rail_instance_id',
					__( 'Duplicate rail instance ID detected.', 'part-selector' ),
					400
				);
			}
			$seen_rail_instances[] = $instance_id;

			$position = ! empty( $raw_rail['position'] ) ? sanitize_key( (string) $raw_rail['position'] ) : '';
			if ( ! in_array( $position, array( 'top', 'bottom' ), true ) ) {
				return new WP_Error(
					'tgb_invalid_rail_position',
					__( 'Rail position must be "top" or "bottom".', 'part-selector' ),
					400
				);
			}

			$sanitized_rails[] = array(
				'product_id'  => $rail_pid,
				'instance_id' => $instance_id,
				'position'    => $position,
			);
		}

		// Sanitize parts list.
		$sanitized_parts = array();
		foreach ( $raw_parts as $raw_part ) {
			if ( ! is_array( $raw_part ) || empty( $raw_part['product_id'] ) || ! is_numeric( $raw_part['product_id'] ) ) {
				return new WP_Error(
					'tgb_malformed_part_item',
					__( 'One of the components in the build payload is malformed.', 'part-selector' ),
					400
				);
			}

			$part_pid = (int) $raw_part['product_id'];
			if ( $part_pid <= 0 ) {
				return new WP_Error(
					'tgb_invalid_part_id',
					__( 'Invalid component product ID.', 'part-selector' ),
					400
				);
			}

			$instance_id = ! empty( $raw_part['instance_id'] )
				? sanitize_key( substr( (string) $raw_part['instance_id'], 0, 64 ) )
				: '';

			$sanitized_parts[] = array(
				'product_id'  => $part_pid,
				'instance_id' => $instance_id,
			);
		}

		// 3. Server-Side Base Gun Revalidation (Requirement 9 & 39).
		// Use unified public visibility check (blocks missing, unpublished, password-protected, and variations of non-public parents).
		$base_product = TGB_Rail_Compatibility::get_public_product( $base_product_id );
		if ( ! $base_product ) {
			return new WP_Error(
				'tgb_base_not_found',
				__( 'The selected base platform could not be found.', 'part-selector' ),
				409
			);
		}

		// Variable parent products require a concrete variation ID for checkout.
		if ( $base_product->is_type( 'variable' ) ) {
			return new WP_Error(
				'tgb_variation_required',
				__( 'Please select a specific product option for the base platform.', 'part-selector' ),
				400
			);
		}

		$base_config_id = TGB_Rail_Compatibility::get_config_product_id( $base_product );

		// Enforce catalog eligibility (published, enabled, ready, valid config, gallery image).
		if ( ! TGB_Product_Data::is_catalog_eligible( $base_config_id ) ) {
			return new WP_Error(
				'tgb_base_ineligible',
				__( 'The selected base platform is not eligible for the Gun Builder.', 'part-selector' ),
				409
			);
		}

		// Enforce strict Base Gun role.
		if ( TGB_Product_Config::get_role( $base_config_id ) !== TGB_Product_Config::ROLE_BASE_GUN ) {
			return new WP_Error(
				'tgb_wrong_base_role',
				__( 'The specified base product is not configured as a base platform.', 'part-selector' ),
				409
			);
		}

		// Enforce WooCommerce purchasability (unpriced products return false, Requirement 55).
		if ( ! $base_product->is_purchasable() ) {
			return new WP_Error(
				'tgb_base_not_purchasable',
				__( 'The selected base platform cannot be purchased at this time.', 'part-selector' ),
				409
			);
		}

		// 4. Server-Side Rails Revalidation and Capability Pool Generation (Fail-Closed + Positive Rail Verification).
		$resolved_rails = array();
		$pool_result    = TGB_Rail_Compatibility::build_active_capability_pool( $base_product_id, $sanitized_rails );

		// Fail closed if compatibility service rejects the base platform.
		if ( empty( $pool_result['valid_base'] ) ) {
			return new WP_Error(
				'tgb_base_ineligible',
				__( 'The selected base platform is not eligible for the Gun Builder.', 'part-selector' ),
				409
			);
		}

		if ( ! empty( $sanitized_rails ) ) {
			if ( ! empty( $pool_result['invalid_rails'] ) ) {
				$first_err = $pool_result['invalid_rails'][0];
				return new WP_Error(
					'tgb_rail_installation_invalid',
					sprintf(
						/* translators: 1: rail ID, 2: failure reason */
						__( 'Rail installation failed for product #%1$d (Reason: %2$s).', 'part-selector' ),
						(int) ( $first_err['product_id'] ?? 0 ),
						(string) ( $first_err['reason'] ?? 'incompatible' )
					),
					409
				);
			}

			// Positive validation: every submitted rail must appear in valid_rails with matching instance_id, product_id, and position.
			$validated_rail_map = array();
			if ( ! empty( $pool_result['valid_rails'] ) && is_array( $pool_result['valid_rails'] ) ) {
				foreach ( $pool_result['valid_rails'] as $vr ) {
					if ( is_array( $vr ) && ! empty( $vr['instance_id'] ) ) {
						$validated_rail_map[ (string) $vr['instance_id'] ] = $vr;
					}
				}
			}

			if ( count( $validated_rail_map ) !== count( $sanitized_rails ) ) {
				return new WP_Error(
					'tgb_rail_installation_invalid',
					__( 'Rail validation could not confirm all submitted rails.', 'part-selector' ),
					409
				);
			}

			foreach ( $sanitized_rails as $rail_entry ) {
				$rail_inst_id = (string) $rail_entry['instance_id'];
				$rail_pid     = (int) $rail_entry['product_id'];
				$rail_pos     = (string) $rail_entry['position'];

				if (
					! isset( $validated_rail_map[ $rail_inst_id ] )
					|| (int) ( $validated_rail_map[ $rail_inst_id ]['product_id'] ?? 0 ) !== $rail_pid
					|| (string) ( $validated_rail_map[ $rail_inst_id ]['position'] ?? '' ) !== $rail_pos
				) {
					return new WP_Error(
						'tgb_rail_installation_invalid',
						__( 'Rail validation could not confirm all submitted rails.', 'part-selector' ),
						409
					);
				}

				$rail_product = TGB_Rail_Compatibility::get_public_product( $rail_pid );
				if ( ! $rail_product ) {
					return new WP_Error(
						'tgb_rail_not_found',
						__( 'One of the selected rails could not be found.', 'part-selector' ),
						409
					);
				}

				if ( $rail_product->is_type( 'variable' ) ) {
					return new WP_Error(
						'tgb_variation_required',
						__( 'Please select a specific product option for each rail.', 'part-selector' ),
						400
					);
				}

				$rail_config_id = TGB_Rail_Compatibility::get_config_product_id( $rail_product );
				if (
					! TGB_Product_Data::is_catalog_eligible( $rail_config_id )
					|| TGB_Product_Config::get_role( $rail_config_id ) !== TGB_Product_Config::ROLE_RAIL
				) {
					return new WP_Error(
						'tgb_rail_ineligible',
						__( 'One of the selected rails is not eligible for the Gun Builder.', 'part-selector' ),
						409
					);
				}

				if ( ! $rail_product->is_purchasable() ) {
					return new WP_Error(
						'tgb_rail_not_purchasable',
						__( 'One of the selected rails cannot be purchased at this time.', 'part-selector' ),
						409
					);
				}

				$resolved_rails[] = array(
					'product'     => $rail_product,
					'product_id'  => $rail_pid,
					'instance_id' => $rail_inst_id,
					'position'    => $rail_pos,
				);
			}
		}

		// 5. Server-Side Parts Revalidation & Position-Aware Compatibility with Pool.
		$resolved_parts = array();
		foreach ( $sanitized_parts as $part_entry ) {
			$part_pid     = $part_entry['product_id'];
			$part_product = TGB_Rail_Compatibility::get_public_product( $part_pid );

			if ( ! $part_product ) {
				return new WP_Error(
					'tgb_part_not_found',
					__( 'One of the selected components could not be found.', 'part-selector' ),
					409
				);
			}

			if ( $part_product->is_type( 'variable' ) ) {
				return new WP_Error(
					'tgb_variation_required',
					__( 'Please select a specific product option for each component.', 'part-selector' ),
					400
				);
			}

			$part_config_id = TGB_Rail_Compatibility::get_config_product_id( $part_product );

			// Catalog eligibility.
			if ( ! TGB_Product_Data::is_catalog_eligible( $part_config_id ) ) {
				return new WP_Error(
					'tgb_part_ineligible',
					__( 'One of the selected components is no longer eligible for the Gun Builder.', 'part-selector' ),
					409
				);
			}

			// Role must be 'part'.
			if ( TGB_Product_Config::get_role( $part_config_id ) !== TGB_Product_Config::ROLE_PART ) {
				return new WP_Error(
					'tgb_wrong_part_role',
					__( 'One of the selected items is not configured as a component part.', 'part-selector' ),
					409
				);
			}

			// Purchasability.
			if ( ! $part_product->is_purchasable() ) {
				return new WP_Error(
					'tgb_part_not_purchasable',
					__( 'One of the selected components cannot be purchased at this time.', 'part-selector' ),
					409
				);
			}

			// Category policy enforcement (Part 2 Feature A).
			if ( ! TGB_Product_Config::is_part_category_allowed_for_gun( $base_config_id, $part_config_id ) ) {
				return new WP_Error(
					'tgb_part_category_disallowed',
					__( 'This build contains a component whose category is not permitted for the selected weapon platform.', 'part-selector' ),
					409
				);
			}

			// Position-Aware Mount Compatibility against Active Capability Pool (Part 3B).
			$compat_result = TGB_Rail_Compatibility::check_part_compatibility_with_pool( $part_config_id, $pool_result );
			if ( TGB_Rail_Compatibility::STATUS_COMPATIBLE !== $compat_result['status'] ) {
				return new WP_Error(
					'tgb_part_incompatible',
					__( 'This build contains a component that is not compatible with the selected platform and installed rails.', 'part-selector' ),
					409
				);
			}

			$resolved_parts[] = array(
				'product'     => $part_product,
				'product_id'  => $part_pid,
				'config_id'   => $part_config_id,
				'instance_id' => $part_entry['instance_id'],
			);
		}

		// 6. Stock Revalidation & Aggregate Duplicate Stock.
		$stock_result = self::validate_resolved_stock(
			array_merge( array( $base_product ), array_column( $resolved_rails, 'product' ), array_column( $resolved_parts, 'product' ) ),
			'tgb_product_out_of_stock'
		);
		if ( is_wp_error( $stock_result ) ) {
			return $stock_result;
		}

		// 7. Build ID & Human-Friendly Reference Generation (Requirements 20 & 21).
		$build_id        = wp_generate_uuid4();
		$build_reference = 'GB-' . strtoupper( substr( md5( $build_id ), 0, 6 ) );

		// 8. Atomic Cart Insertion with Rollback Protection (Requirements 13, 14, 22, 23, 50, Part 3B 13.5).
		$added_cart_keys = array();

		try {
			// Testing hook to force simulated failure if required by testing suite.
			if ( ! apply_filters( 'tgb_test_force_cart_insert_allowed', true, 'base_gun', $base_product_id ) ) {
				throw new Exception( __( 'Simulated insertion failure for Base Gun.', 'part-selector' ) );
			}

			// Add Base Gun.
			$base_cart_item_data = array(
				'_tgb_build_id'        => $build_id,
				'_tgb_build_reference' => $build_reference,
				'_tgb_build_ref'       => $build_reference,
				'_tgb_build_role'      => 'base_gun',
				'_tgb_role'            => 'base_gun',
				'_tgb_line_id'         => wp_generate_uuid4(), // Guarantees distinct cart line.
			);

			$base_cart_key = self::add_product_to_wc_cart( $base_product, $base_cart_item_data );
			if ( ! $base_cart_key ) {
				throw new Exception( __( 'Failed to add base platform to WooCommerce cart.', 'part-selector' ) );
			}
			$added_cart_keys[] = $base_cart_key;

			// Add each Rail instance.
			foreach ( $resolved_rails as $rail_data ) {
				$rail_pid = $rail_data['product_id'];

				if ( ! apply_filters( 'tgb_test_force_cart_insert_allowed', true, 'rail', $rail_pid ) ) {
					throw new Exception( __( 'Simulated insertion failure for Rail component.', 'part-selector' ) );
				}

				$rail_cart_item_data = array(
					'_tgb_build_id'           => $build_id,
					'_tgb_build_reference'    => $build_reference,
					'_tgb_build_ref'          => $build_reference,
					'_tgb_build_role'         => 'rail',
					'_tgb_role'               => 'rail',
					'_tgb_rail_position'      => $rail_data['position'],
					'_tgb_client_instance_id' => $rail_data['instance_id'],
					'_tgb_line_id'            => wp_generate_uuid4(), // Guarantees distinct cart line for multiple rail instances.
				);

				$rail_cart_key = self::add_product_to_wc_cart( $rail_data['product'], $rail_cart_item_data );
				if ( ! $rail_cart_key ) {
					throw new Exception( __( 'Failed to add rail to WooCommerce cart.', 'part-selector' ) );
				}
				$added_cart_keys[] = $rail_cart_key;
			}

			// Add each Part instance individually.
			foreach ( $resolved_parts as $part_data ) {
				$part_pid       = $part_data['product_id'];
				$part_config_id = $part_data['config_id'] ?? $part_pid;

				// Testing hook to force mid-insert failure if requested by test fixture.
				if ( ! apply_filters( 'tgb_test_force_cart_insert_allowed', true, 'part', $part_pid ) ) {
					throw new Exception( __( 'Simulated insertion failure for Part component.', 'part-selector' ) );
				}

				$part_type_term = TGB_Part_Types::get_product_part_type( $part_config_id );

				$part_cart_item_data = array(
					'_tgb_build_id'        => $build_id,
					'_tgb_build_reference' => $build_reference,
					'_tgb_build_ref'       => $build_reference,
					'_tgb_build_role'      => 'part',
					'_tgb_role'            => 'part',
					'_tgb_line_id'         => wp_generate_uuid4(), // Guarantees distinct cart line for identical products.
				);

				if ( $part_type_term ) {
					$part_cart_item_data['_tgb_part_type_id'] = (int) $part_type_term->term_id;
				}

				if ( ! empty( $part_data['instance_id'] ) ) {
					$part_cart_item_data['_tgb_client_instance_id'] = $part_data['instance_id'];
				}

				$part_cart_key = self::add_product_to_wc_cart( $part_data['product'], $part_cart_item_data );
				if ( ! $part_cart_key ) {
					throw new Exception( __( 'Failed to add component to WooCommerce cart.', 'part-selector' ) );
				}
				$added_cart_keys[] = $part_cart_key;
			}

		} catch ( Throwable $error ) {
			// A WooCommerce hook can fail after insertion but before returning its key.
			foreach ( WC()->cart->get_cart() as $key => $item ) {
				if ( ( $item['_tgb_build_id'] ?? '' ) === $build_id ) {
					$added_cart_keys[] = $key;
				}
			}
			foreach ( array_unique( $added_cart_keys ) as $key ) {
				WC()->cart->remove_cart_item( $key );
			}

			if ( 409 === $error->getCode() ) {
				return new WP_Error(
					'tgb_cart_validation_failed',
					__( 'A product in this build did not pass WooCommerce cart validation.', 'part-selector' ),
					409
				);
			}

			return new WP_Error(
				'tgb_cart_insert_failed',
				__( "We couldn't add this build to your cart. Please review the build and try again.", 'part-selector' ),
				500
			);
		}

		// 9. Construct Safe Success Response (Requirement 34).
		$response_data = array(
			'build_reference' => $build_reference,
			'build_id'        => $build_id,
			'item_count'      => 1 + count( $resolved_rails ) + count( $resolved_parts ),
			'cart_count'      => WC()->cart->get_cart_contents_count(),
			'cart_url'        => wc_get_cart_url(),
			'message'         => __( 'Build added to cart.', 'part-selector' ),
		);

		// Cache successful request for idempotency with bounded retention.
		if ( ! empty( $request_id ) && null !== WC()->session ) {
			$processed = WC()->session->get( 'tgb_processed_requests', array() );
			if ( ! is_array( $processed ) ) {
				$processed = array();
			}

			// Prune entries older than 120 seconds.
			$now = time();
			foreach ( $processed as $key => $entry ) {
				if ( ( $now - (int) ( $entry['timestamp'] ?? 0 ) ) > 120 ) {
					unset( $processed[ $key ] );
				}
			}

			// Bound to maximum 10 recent entries to prevent indefinite session growth.
			if ( count( $processed ) >= 10 ) {
				$processed = array_slice( $processed, -9, null, true );
			}

			$processed[ $request_id ] = array(
				'timestamp' => $now,
				'response'  => $response_data,
			);
			WC()->session->set( 'tgb_processed_requests', $processed );
		}

		return $response_data;
	}

	// =========================================================================
	// WooCommerce Display & Order Hooks (Requirements 26 & 27)
	// =========================================================================

	/**
	 * Formats readable Gun Builder metadata in WooCommerce Cart and Checkout.
	 *
	 * Displays clean, customer-friendly labels without exposing raw internal UUIDs.
	 *
	 * @param array $item_data Existing item data.
	 * @param array $cart_item Cart item data array.
	 * @return array Modified item data.
	 */
	public static function display_cart_item_data( $item_data, $cart_item ) {
		$ref = $cart_item['_tgb_build_reference'] ?? $cart_item['_tgb_build_ref'] ?? '';
		if ( empty( $ref ) ) {
			return $item_data;
		}

		$item_data[] = array(
			'key'   => __( 'Gun Builder', 'part-selector' ),
			'value' => esc_html( $ref ),
		);

		$build_role = $cart_item['_tgb_build_role'] ?? $cart_item['_tgb_role'] ?? '';
		if ( 'base_gun' === $build_role ) {
			$role_label = __( 'Base Platform', 'part-selector' );
		} elseif ( 'rail' === $build_role ) {
			$role_label = __( 'Rail / Adapter', 'part-selector' );
		} else {
			$role_label = __( 'Component', 'part-selector' );
		}

		$item_data[] = array(
			'key'   => 'Role',
			'value' => esc_html( $role_label ),
		);

		if ( ! empty( $cart_item['_tgb_rail_position'] ) ) {
			$item_data[] = array(
				'key'   => 'Position',
				'value' => esc_html( ucfirst( (string) $cart_item['_tgb_rail_position'] ) ),
			);
		}

		return $item_data;
	}

	/**
	 * Transfers Gun Builder grouping metadata to WooCommerce Order line items.
	 *
	 * Preserves internal identifiers for staff order inspection while showing
	 * customer-facing reference numbers.
	 *
	 * @param WC_Order_Item_Product $item          Order item object.
	 * @param string                $cart_item_key Cart item key.
	 * @param array                 $values        Cart item values.
	 * @param WC_Order              $order         Order object.
	 */
	public static function add_order_line_item_data( $item, $cart_item_key, $values, $order ) {
		if ( empty( $values['_tgb_build_id'] ) && empty( $values['_tgb_build_ref'] ) && empty( $values['_tgb_build_reference'] ) ) {
			return;
		}

		$ref = $values['_tgb_build_reference'] ?? $values['_tgb_build_ref'] ?? '';
		if ( $ref ) {
			$item->add_meta_data( __( 'Gun Builder', 'part-selector' ), $ref, false );
			$item->add_meta_data( '_tgb_build_reference', $ref, true );
			$item->add_meta_data( '_tgb_build_ref', $ref, true );
		}

		$build_role = $values['_tgb_build_role'] ?? $values['_tgb_role'] ?? '';
		if ( 'base_gun' === $build_role ) {
			$role_label = __( 'Base Platform', 'part-selector' );
		} elseif ( 'rail' === $build_role ) {
			$role_label = __( 'Rail / Adapter', 'part-selector' );
		} else {
			$role_label = __( 'Component', 'part-selector' );
		}

		$item->add_meta_data( __( 'Role', 'part-selector' ), $role_label, false );
		$item->add_meta_data( '_tgb_role', $build_role, true );
		$item->add_meta_data( '_tgb_build_role', $build_role, true );

		if ( ! empty( $values['_tgb_rail_position'] ) ) {
			$item->add_meta_data( __( 'Position', 'part-selector' ), ucfirst( (string) $values['_tgb_rail_position'] ), false );
			$item->add_meta_data( '_tgb_rail_position', sanitize_key( $values['_tgb_rail_position'] ), true );
		}

		// Hidden internal metadata for store administration and audit.
		if ( ! empty( $values['_tgb_build_id'] ) ) {
			$item->add_meta_data( '_tgb_build_id', $values['_tgb_build_id'], true );
		}
		if ( ! empty( $values['_tgb_line_id'] ) ) {
			$item->add_meta_data( '_tgb_line_id', $values['_tgb_line_id'], true );
		}

		if ( ! empty( $values['_tgb_part_type_id'] ) ) {
			$item->add_meta_data( '_tgb_part_type_id', (int) $values['_tgb_part_type_id'], true );
		}

		if ( ! empty( $values['_tgb_client_instance_id'] ) ) {
			$item->add_meta_data( '_tgb_client_instance_id', sanitize_key( $values['_tgb_client_instance_id'] ), true );
		}
	}
}
