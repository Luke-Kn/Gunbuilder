<?php
/**
 * WooCommerce single product integration class for Taktik Gun Builder.
 *
 * @package TaktikGunBuilder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TGB_Product_Integration {

	/**
	 * Initialize product integration hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_after_add_to_cart_button', array( __CLASS__, 'render_customize_button' ) );
		add_filter( 'woocommerce_available_variation', array( __CLASS__, 'add_variation_builder_visibility' ), 10, 3 );
	}

	/**
	 * Adds the Builder's stricter visibility flag to WooCommerce's selection payload.
	 */
	public static function add_variation_builder_visibility( $data, WC_Product $parent, WC_Product $variation ) {
		$parent_id = $parent->get_id();
		if ( TGB_Product_Config::ROLE_BASE_GUN === TGB_Product_Config::get_role( $parent_id ) && TGB_Product_Config::is_enabled( $parent_id ) ) {
			// The variable parent is checked when the Customize button is rendered.
			$data['tgb_variation_is_public'] = 'publish' === $variation->get_status()
				&& '' === (string) get_post_field( 'post_password', $variation->get_id() );
		}
		return $data;
	}

	/**
	 * Links an eligible base platform to the public Gun Builder.
	 */
	public static function render_customize_button() {
		global $product;

		if ( ! $product instanceof WC_Product || ! TGB_Shortcode::get_builder_base_product( $product->get_id() ) ) {
			return;
		}

		$builder_url = TGB_Shortcode::get_builder_page_url();
		if ( '' === $builder_url ) {
			return;
		}

		$product_id  = $product->get_id();
		$target_url  = add_query_arg( 'product_id', $product_id, $builder_url );
		$is_variable = $product->is_type( 'variable' );
		if ( $is_variable ) {
			self::add_variation_navigation();
		}
		?>
		<a <?php if ( $is_variable ) : ?>
			   data-tgb-variation-launch="<?php echo esc_url( $target_url ); ?>" aria-disabled="true" role="link"
		   <?php else : ?>
			   href="<?php echo esc_url( $target_url ); ?>"
		   <?php endif; ?>
		   class="button alt taktik-builder-launch-button"
		   style="margin-left: 10px;"
		   data-product-id="<?php echo esc_attr( $product_id ); ?>">
			<?php esc_html_e( 'Customize in Gun Builder', 'part-selector' ); ?>
		</a>
		<?php
	}

	/**
	 * Uses the variation already selected by WooCommerce's product form.
	 */
	private static function add_variation_navigation() {
		static $added = false;
		if ( $added ) {
			return;
		}

		$script = <<<'JS'
jQuery(function ($) {
	function disableLaunch(link) {
		if (!link) return;
		link.removeAttribute('href');
		link.setAttribute('aria-disabled', 'true');
	}

	$(document).on(
		'found_variation.tgbBuilderLaunch reset_data.tgbBuilderLaunch hide_variation.tgbBuilderLaunch',
		'.variations_form',
		function (event, variation) {
			const link = this.querySelector('[data-tgb-variation-launch]');
			if (!link) return;

			const id = variation?.variation_id;
			if (event.type !== 'found_variation' || !/^[1-9]\d*$/.test(id) ||
				!variation.tgb_variation_is_public || !variation.variation_is_visible ||
				!variation.is_purchasable || !variation.is_in_stock || variation.variation_is_active === false) {
				disableLaunch(link);
				return;
			}

			// An AJAX response can arrive after the customer resets the form.
			const selections = Array.from(this.querySelectorAll('.variations select'));
			const matchesSelection = selections.length > 0 && selections.every(select => {
				const attribute = select.dataset.attribute_name || select.name;
				const expected = variation.attributes?.[attribute];
				return select.value !== '' && (expected === '' || expected === select.value);
			});
			if (!matchesSelection) {
				disableLaunch(link);
				return;
			}

			const url = new URL(link.dataset.tgbVariationLaunch, window.location.href);
			url.searchParams.set('product_id', id);
			link.href = url.href;
			link.removeAttribute('aria-disabled');
		}
	);

	// WooCommerce clears the hidden ID before resolving a new choice, including AJAX choices.
	// A hidden input change can clear a link, but only found_variation can enable it.
	$(document).on('change.tgbBuilderLaunch', '.variations_form input[name="variation_id"]', function () {
		disableLaunch(this.closest('.variations_form').querySelector('[data-tgb-variation-launch]'));
	});
});
JS;

		$added = wp_add_inline_script( 'wc-add-to-cart-variation', $script );
	}
}
