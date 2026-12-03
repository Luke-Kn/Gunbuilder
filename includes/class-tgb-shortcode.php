<?php
/**
 * Shortcode management class for Taktik Gun Builder.
 *
 * @package TaktikGunBuilder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class TGB_Shortcode
 *
 * Handles the [part_selector] shortcode registration and template rendering.
 */
class TGB_Shortcode {

	/**
	 * Initialize shortcode hooks.
	 */
	public static function init() {
		// Preserves the existing primary shortcode name [part_selector].
		add_shortcode( 'part_selector', array( __CLASS__, 'render' ) );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_legacy_builder_link' ), 5 );
	}

	/**
	 * Render the Gun Builder shortcode template.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string Rendered HTML markup.
	 */
	public static function render( $atts = array() ) {
		// Enqueue modern scoped assets on demand.
		TGB_Assets::enqueue();

		$atts = shortcode_atts( array( 'product_id' => null ), $atts, 'part_selector' );

		// A product-page launch takes precedence over a page's shortcode default.
		$product_id = array_key_exists( 'product_id', $_GET )
			? wp_unslash( $_GET['product_id'] )
			: $atts['product_id'];

		$raw_product_id      = self::parse_positive_id( $product_id );
		$initial_render_data = self::resolve_initial_render_data( $product_id );

		// Locate clean template.
		$template_path = TGB_PLUGIN_DIR . 'templates/gun-builder.php';

		if ( ! file_exists( $template_path ) ) {
			return '<!-- Taktik Gun Builder: Template not found -->';
		}

		ob_start();
		include $template_path;
		return ob_get_clean();
	}

	/**
	 * Parses a positive decimal ID without coercing invalid input to a different ID.
	 *
	 * @param mixed $value Raw ID.
	 * @return int Parsed ID, or zero for invalid input.
	 */
	private static function parse_positive_id( $value ) {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}
		if ( ! is_string( $value ) || ! ctype_digit( $value ) ) {
			return 0;
		}
		$digits = ltrim( $value, '0' );
		$id     = (int) $digits;
		return $id > 0 && (string) $id === $digits ? $id : 0;
	}

	/**
	 * Resolves a public, builder-ready base platform, retaining the variation ID.
	 *
	 * @param int|string $product_id Product or variation ID.
	 * @return WC_Product|null
	 */
	public static function get_builder_base_product( $product_id ) {
		$product = TGB_Rail_Compatibility::get_public_product( self::parse_positive_id( $product_id ) );
		if ( ! $product ) {
			return null;
		}

		$config_id = TGB_Rail_Compatibility::get_config_product_id( $product );
		if ( TGB_Product_Config::ROLE_BASE_GUN !== TGB_Product_Config::get_role( $config_id ) || ! TGB_Product_Data::is_catalog_eligible( $config_id ) ) {
			return null;
		}

		return $product;
	}

	/**
	 * Resolves initial Base Gun render data safely.
	 *
	 * Evaluates catalog eligibility and Base Gun role. Never fatals on invalid IDs.
	 * Returns sanitized structure for frontend consumption.
	 *
	 * @param mixed $product_id Raw product ID.
	 * @return array Initial render data { status, message, product }.
	 */
	public static function resolve_initial_render_data( $product_id ) {
		$currency_settings = array(
			'code'               => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'CAD',
			'symbol'             => function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '$',
			'decimals'           => function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2,
			'decimal_separator'  => function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : '.',
			'thousand_separator' => function_exists( 'wc_get_price_thousand_separator' ) ? wc_get_price_thousand_separator() : ',',
			'price_format'       => function_exists( 'get_woocommerce_price_format' ) ? get_woocommerce_price_format() : '%1$s%2$s',
		);

		$store_weight_unit = (string) get_option( 'woocommerce_weight_unit', 'kg' );

		$product = self::get_builder_base_product( $product_id );
		if ( null === $product_id || 0 === $product_id || ( $product && $product->is_type( 'variable' ) ) ) {
			return array(
				'status'      => 'empty',
				'message'     => __( 'Select a base gun to start your build.', 'part-selector' ),
				'product'     => null,
				'currency'    => $currency_settings,
				'weight_unit' => $store_weight_unit,
			);
		}

		if ( $product && $product->is_type( 'variation' ) && (
			! $product->variation_is_visible() || ! $product->variation_is_active() || ! $product->is_purchasable() || ! $product->is_in_stock()
		) ) {
			$product = null;
		}

		$config_id    = $product ? TGB_Rail_Compatibility::get_config_product_id( $product ) : 0;
		$product_data = $product ? TGB_Product_Data::get_product_data( $config_id ) : null;

		if ( ! $product_data || empty( $product_data['builder_image'] ) ) {
			return array(
				'status'      => 'invalid',
				'message'     => __( 'This product is not currently available in the Gun Builder.', 'part-selector' ),
				'product'     => null,
				'currency'    => $currency_settings,
				'weight_unit' => $store_weight_unit,
			);
		}

		if ( $product->is_type( 'variation' ) ) {
			$variation_data                = TGB_Product_Data::get_product_data( $product );
			$product_data['id']            = $product->get_id();
			$product_data['name']          = $product->get_name();
			$product_data['price']         = $variation_data['price'] ?? null;
			$product_data['weight']        = $variation_data['weight'] ?? null;
			$product_data['builder_image'] = $variation_data['builder_image'] ?? $product_data['builder_image'];
		}

		// Prepare strictly scoped rendering payload (Section 11).
		$serialized_data = TGB_Catalog_API::serialize_product( $product_data );
		$render_product = array(
			'id'            => (int) $product_data['id'],
			'name'          => (string) $product_data['name'],
			'role'          => (string) $product_data['role'],
			'reference_mm'  => (float) $product_data['reference_mm'],
			'builder_image' => array(
				'url'          => (string) $product_data['builder_image']['url'],
				'width'        => (int) $product_data['builder_image']['width'],
				'height'       => (int) $product_data['builder_image']['height'],
				'aspect_ratio' => (float) $product_data['builder_image']['aspect_ratio'],
				'alt'          => (string) $product_data['builder_image']['alt'],
			),
			'price'         => $serialized_data['price'] ?? null,
			'weight'        => $serialized_data['weight'] ?? null,
			'mounting'      => $serialized_data['mounting'] ?? null,
		);

		return array(
			'status'      => 'ready',
			'message'     => '',
			'product'     => $render_product,
			'currency'    => $currency_settings,
			'weight_unit' => $store_weight_unit,
		);
	}

	/**
	 * Checks whether a page contains a builder shortcode outside of escaped examples.
	 *
	 * @param mixed $page Page candidate.
	 * @return bool
	 */
	private static function has_builder_shortcode( $page ) {
		if ( ! $page instanceof WP_Post || 'page' !== $page->post_type || ! has_shortcode( $page->post_content, 'part_selector' ) ) {
			return false;
		}
		preg_match_all( '/' . get_shortcode_regex( array( 'part_selector' ) ) . '/s', $page->post_content, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			if ( '[' !== $match[1] || ']' !== $match[6] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Gets the canonical published builder URL. An empty string means setup is incomplete.
	 *
	 * Sites can choose a preferred page with the tgb_builder_page_id filter.
	 *
	 * @return string
	 */
	public static function get_builder_page_url() {
		static $cached_url = null;
		if ( null !== $cached_url ) {
			return $cached_url;
		}

		$preferred_id = self::parse_positive_id( apply_filters( 'tgb_builder_page_id', 0 ) );
		if ( $preferred_id ) {
			$preferred_url = self::get_public_builder_permalink( $preferred_id );
			if ( '' !== $preferred_url ) {
				$cached_url = $preferred_url;
				return $cached_url;
			}
		}

		$page_ids = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				's'              => '[part_selector',
				'sentence'       => true,
				'fields'         => 'ids',
			)
		);
		foreach ( $page_ids as $page_id ) {
			$url = self::get_public_builder_permalink( $page_id );
			if ( '' !== $url ) {
				$cached_url = $url;
				return $cached_url;
			}
		}

		$cached_url = '';
		return $cached_url;
	}

	/**
	 * Returns an eligible page's permalink.
	 *
	 * @param int $page_id Page ID.
	 * @return string
	 */
	private static function get_public_builder_permalink( $page_id ) {
		$page = get_post( $page_id );
		if ( ! self::has_builder_shortcode( $page ) || 'publish' !== $page->post_status || '' !== $page->post_password ) {
			return '';
		}

		$url = get_permalink( $page );
		return is_string( $url ) ? esc_url_raw( $url, array( 'http', 'https' ) ) : '';
	}

	/**
	 * Keeps old builder deep links working after moving to a public page.
	 * WordPress continues to govern direct access to private test pages.
	 */
	public static function redirect_legacy_builder_link() {
		$method = $_SERVER['REQUEST_METHOD'] ?? '';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return;
		}

		$args  = array();
		$token = isset( $_GET['tgb_share'] ) && is_string( $_GET['tgb_share'] ) ? wp_unslash( $_GET['tgb_share'] ) : '';
		if ( preg_match( '/^[a-fA-F0-9]{64}$/D', $token ) ) {
			$args['tgb_share'] = $token;
		}
		foreach ( array( 'saved_build_id', 'product_id' ) as $key ) {
			$id = self::parse_positive_id( isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : null );
			if ( $id ) {
				$args[ $key ] = $id;
			}
		}
		if ( ! $args ) {
			return;
		}

		global $wp;
		$path    = trim( $wp->request ?? '', '/' );
		$page    = get_queried_object();
		$builder = is_page() && self::has_builder_shortcode( $page );

		// Leave usable public URLs and authorized private test pages in place.
		if ( $builder && (
			( 'publish' === $page->post_status && '' === $page->post_password )
			|| ( 'private' === $page->post_status && current_user_can( 'read_post', $page->ID ) )
		) ) {
			return;
		}

		if ( ! $builder ) {
			// Never take over an unrelated route that WordPress could resolve.
			if ( ! is_404() ) {
				return;
			}

			$legacy_paths = array( 'gun-builder-test', 'test' );
			$old_id       = self::parse_positive_id( isset( $_GET['page_id'] ) ? wp_unslash( $_GET['page_id'] ) : null );
			$old_page     = $old_id ? get_post( $old_id ) : ( $path ? get_page_by_path( $path, OBJECT, 'page' ) : null );

			$legacy_path = in_array( $path, $legacy_paths, true );
			if ( $old_page instanceof WP_Post && 'page' === $old_page->post_type && 'publish' === $old_page->post_status ) {
				if ( ! self::has_builder_shortcode( $old_page ) ) {
					return;
				}
			} elseif ( ! $legacy_path ) {
				// Preserve archived share and saved-build links without probing for a generic product link.
				if ( ( ! isset( $args['tgb_share'] ) && ! isset( $args['saved_build_id'] ) ) || ! self::has_builder_shortcode( $old_page ) ) {
					return;
				}
			}
		}

		$builder_url = self::get_builder_page_url();
		if ( '' === $builder_url ) {
			return;
		}

		$target      = wp_validate_redirect( add_query_arg( $args, $builder_url ), '' );
		$request_uri = wp_unslash( $_SERVER['REQUEST_URI'] ?? '' );
		if ( '' !== $target && wp_make_link_relative( $target ) !== $request_uri ) {
			nocache_headers();
			if ( wp_safe_redirect( $target, 302, 'Taktik Gun Builder' ) ) {
				exit;
			}
		}
	}
}
