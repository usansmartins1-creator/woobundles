<?php

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce integration for fixed product bundles.
 */
class WC_Bundles {
	/**
	 * Prevent recursive cart-item removal while removing a bundle group.
	 *
	 * @var bool
	 */
	private static $removing_bundle = false;

	/**
	 * Cart quantities before each bundle is inserted, used to undo partial adds.
	 *
	 * @var array<int, array<int, array<string, int|float>>>
	 */
	private static $cart_snapshots = array();

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Product' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'woocommerce_missing_notice' ) );
			return;
		}

		require_once WOOBUNDLES_PLUGIN_DIR . 'includes/class-wc-product-bundle.php';

		add_filter( 'product_type_selector', array( __CLASS__, 'add_product_type' ) );
		add_filter( 'woocommerce_product_class', array( __CLASS__, 'use_bundle_product_class' ), 10, 3 );
		add_action( 'woocommerce_bundle_add_to_cart', 'woocommerce_simple_add_to_cart' );

		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'render_bundle_fields' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_bundle_fields' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_scripts' ) );

		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'render_bundle_contents' ), 25 );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_bundle_add_to_cart' ), 10, 6 );
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'mark_bundle_cart_item' ), 10, 4 );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'add_bundle_components' ), 20, 6 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( __CLASS__, 'sync_bundle_component_quantities' ), 10, 4 );
		add_action( 'woocommerce_cart_item_removed', array( __CLASS__, 'keep_cart_bundle_together' ), 10, 2 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'render_cart_bundle_details' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'save_order_bundle_details' ), 10, 4 );
	}

	public static function woocommerce_missing_notice() {
		if ( current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'WooBundles requires WooCommerce to be installed and active.', 'woobundles' );
			echo '</p></div>';
		}
	}

	public static function add_product_type( $types ) {
		$types['bundle'] = __( 'Product bundle', 'woobundles' );
		return $types;
	}

	public static function use_bundle_product_class( $classname, $product_type, $product_id ) {
		if ( 'bundle' === $product_type ) {
			return 'WC_Product_Bundle';
		}

		return $classname;
	}

	public static function render_bundle_fields() {
		global $post;

		$product     = $post ? wc_get_product( $post->ID ) : false;
		$product_ids = $product instanceof WC_Product_Bundle ? $product->get_component_ids() : array();

		wp_nonce_field( 'woobundles_save', 'woobundles_nonce' );
		?>
		<div class="options_group show_if_bundle">
			<p class="form-field">
				<label for="_bundle_product_ids"><?php esc_html_e( 'Included products', 'woobundles' ); ?></label>
				<select
					id="_bundle_product_ids"
					name="_bundle_product_ids[]"
					class="wc-product-search"
					multiple="multiple"
					style="width: 50%;"
					data-placeholder="<?php esc_attr_e( 'Search for products to include…', 'woobundles' ); ?>"
					data-action="woocommerce_json_search_products_and_variations"
					data-exclude="<?php echo esc_attr( $post ? $post->ID : 0 ); ?>"
				>
					<?php foreach ( $product_ids as $product_id ) : ?>
						<?php $component = wc_get_product( $product_id ); ?>
						<?php if ( $component ) : ?>
							<option value="<?php echo esc_attr( $product_id ); ?>" selected="selected">
								<?php echo esc_html( $component->get_formatted_name() ); ?>
							</option>
						<?php endif; ?>
					<?php endforeach; ?>
				</select>
				<span class="description"><?php esc_html_e( 'Each selected product is included once per bundle. Bundle pricing and stock are based on the current component products.', 'woobundles' ); ?></span>
			</p>
		</div>
		<?php
	}

	public static function save_bundle_fields( $post_id ) {
		$post_id       = absint( $post_id );
		$nonce         = isset( $_POST['woobundles_nonce'] ) && is_string( $_POST['woobundles_nonce'] )
			? sanitize_text_field( wp_unslash( $_POST['woobundles_nonce'] ) )
			: '';
		$product_type  = isset( $_POST['product-type'] ) && is_string( $_POST['product-type'] )
			? sanitize_key( wp_unslash( $_POST['product-type'] ) )
			: '';

		if (
			! $post_id ||
			! wp_verify_nonce( $nonce, 'woobundles_save' ) ||
			! current_user_can( 'edit_post', $post_id ) ||
			'product' !== get_post_type( $post_id ) ||
			'bundle' !== $product_type
		) {
			return;
		}

		$submitted_ids = isset( $_POST['_bundle_product_ids'] ) && is_array( $_POST['_bundle_product_ids'] )
			? wp_unslash( $_POST['_bundle_product_ids'] )
			: array();
		$valid_ids     = array();

		foreach ( $submitted_ids as $submitted_id ) {
			if ( ! is_string( $submitted_id ) && ! is_int( $submitted_id ) ) {
				continue;
			}

			$component_id = filter_var(
				(string) $submitted_id,
				FILTER_VALIDATE_INT,
				array( 'options' => array( 'min_range' => 1 ) )
			);

			if ( false === $component_id || $component_id === $post_id || in_array( $component_id, $valid_ids, true ) ) {
				continue;
			}

			$component = wc_get_product( $component_id );

			if ( ! self::is_eligible_component( $component ) ) {
				continue;
			}

			$valid_ids[] = $component_id;
		}

		update_post_meta( $post_id, '_bundle_product_ids', array_values( $valid_ids ) );
	}

	public static function is_eligible_component( $component, $require_purchasable = false ) {
		if (
			! $component instanceof WC_Product ||
			! in_array( $component->get_type(), array( 'simple', 'variation' ), true ) ||
			'publish' !== $component->get_status()
		) {
			return false;
		}

		if ( $component->is_type( 'variation' ) ) {
			$parent = wc_get_product( $component->get_parent_id() );
			if ( ! $parent || 'variable' !== $parent->get_type() || 'publish' !== $parent->get_status() ) {
				return false;
			}
		}

		return ! $require_purchasable || $component->is_purchasable();
	}

	public static function enqueue_admin_scripts( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || 'product' !== get_post_type() ) {
			return;
		}

		wp_enqueue_script( 'wc-enhanced-select' );
	}

	public static function render_bundle_contents() {
		global $product;

		if ( ! $product instanceof WC_Product_Bundle ) {
			return;
		}

		$components = $product->get_component_products();

		if ( empty( $components ) ) {
			return;
		}
		?>
		<div class="woocommerce-bundle-contents">
			<p><strong><?php esc_html_e( 'Included in this bundle', 'woobundles' ); ?></strong></p>
			<ul>
				<?php foreach ( $components as $component ) : ?>
					<li>
						<?php echo esc_html( $component->get_name() ); ?>
						<?php if ( '' !== $component->get_price() ) : ?>
							&mdash; <?php echo wp_kses_post( wc_price( (float) $component->get_price() ) ); ?>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	public static function validate_bundle_add_to_cart( $passed, $product_id, $quantity, $variation_id = 0, $variations = array(), $cart_item_data = array() ) {
		if ( ! $passed ) {
			return false;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product || ! $product->is_type( 'bundle' ) ) {
			return $passed;
		}

		$components = $product->get_component_products();
		if ( empty( $components ) || count( $components ) !== count( $product->get_component_ids() ) ) {
			wc_add_notice( __( 'This bundle is not available because it has no valid included products.', 'woobundles' ), 'error' );
			return false;
		}

		foreach ( $components as $component ) {
			if ( ! self::is_eligible_component( $component, true ) ) {
				wc_add_notice( __( 'This bundle is not available because an included product cannot currently be purchased.', 'woobundles' ), 'error' );
				return false;
			}
		}

		return $passed;
	}

	public static function mark_bundle_cart_item( $cart_item_data, $product_id, $variation_id, $quantity ) {
		$product = wc_get_product( $product_id );

		if ( $product && $product->is_type( 'bundle' ) ) {
			$cart_item_data['_wc_product_bundle_parent'] = true;
			$cart                         = WC()->cart;
			$snapshot                     = array();

			if ( $cart ) {
				foreach ( $cart->get_cart() as $key => $item ) {
					$snapshot[ $key ] = $item['quantity'];
				}
			}

			self::$cart_snapshots[ $product_id ][] = $snapshot;
		}

		return $cart_item_data;
	}

	public static function add_bundle_components( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) {
		if ( empty( $cart_item_data['_wc_product_bundle_parent'] ) ) {
			return;
		}

		$product = wc_get_product( $product_id );
		$cart    = WC()->cart;

		if ( ! $product instanceof WC_Product_Bundle || ! $cart ) {
			return;
		}

		$snapshot = ! empty( self::$cart_snapshots[ $product_id ] )
			? array_pop( self::$cart_snapshots[ $product_id ] )
			: array();
		unset( self::$cart_snapshots[ $product_id ] );

		$bundle_group_id = wp_generate_uuid4();

		foreach ( $product->get_component_ids() as $component_id ) {
			$component       = wc_get_product( $component_id );
			$component_parent = $component_id;
			$component_variation = 0;
			$component_attributes = array();

			if ( ! $component ) {
				self::restore_cart_snapshot( $cart, $snapshot );
				wc_add_notice( __( 'A product included in this bundle is no longer available.', 'woobundles' ), 'error' );
				return;
			}

			if ( ! self::is_eligible_component( $component, true ) ) {
				self::restore_cart_snapshot( $cart, $snapshot );
				wc_add_notice( __( 'A product included in this bundle is no longer available.', 'woobundles' ), 'error' );
				return;
			}

			if ( $component->is_type( 'variation' ) ) {
				$component_parent       = $component->get_parent_id();
				$component_variation    = $component->get_id();
				$component_attributes  = $component->get_variation_attributes();
			}

			$component_key = $cart->add_to_cart(
				$component_parent,
				$quantity,
				$component_variation,
				$component_attributes,
				array(
					'_wc_product_bundle_group'     => $bundle_group_id,
					'_wc_product_bundle_product'   => $product_id,
					'_wc_product_bundle_component' => $component_id,
				)
			);

			if ( ! $component_key ) {
				self::restore_cart_snapshot( $cart, $snapshot );
				wc_add_notice( __( 'The bundle could not be added because an included product is out of stock or unavailable.', 'woobundles' ), 'error' );
				return;
			}
		}

		$cart->remove_cart_item( $cart_item_key );
	}

	private static function restore_cart_snapshot( $cart, $snapshot ) {
		self::$removing_bundle = true;

		foreach ( $cart->get_cart() as $key => $item ) {
			if ( ! array_key_exists( $key, $snapshot ) ) {
				$cart->remove_cart_item( $key );
				continue;
			}

			$cart->cart_contents[ $key ]['quantity'] = $snapshot[ $key ];
		}

		self::$removing_bundle = false;
	}

	public static function sync_bundle_component_quantities( $cart_item_key, $quantity, $old_quantity, $cart ) {
		if ( self::$removing_bundle || empty( $cart->cart_contents[ $cart_item_key ]['_wc_product_bundle_group'] ) ) {
			return;
		}

		$group_id = $cart->cart_contents[ $cart_item_key ]['_wc_product_bundle_group'];
		if ( ! self::is_valid_bundle_group_id( $group_id ) ) {
			return;
		}

		foreach ( $cart->cart_contents as $key => $item ) {
			if ( $key !== $cart_item_key && isset( $item['_wc_product_bundle_group'] ) && $group_id === $item['_wc_product_bundle_group'] ) {
				$cart->cart_contents[ $key ]['quantity'] = $quantity;
			}
		}
	}

	public static function keep_cart_bundle_together( $cart_item_key, $cart ) {
		if ( self::$removing_bundle ) {
			return;
		}

		$removed_item = isset( $cart->removed_cart_contents[ $cart_item_key ] )
			? $cart->removed_cart_contents[ $cart_item_key ]
			: array();

		if ( empty( $removed_item['_wc_product_bundle_group'] ) || ! self::is_valid_bundle_group_id( $removed_item['_wc_product_bundle_group'] ) ) {
			return;
		}

		$group_id           = $removed_item['_wc_product_bundle_group'];
		self::$removing_bundle = true;

		foreach ( $cart->get_cart() as $key => $item ) {
			if ( isset( $item['_wc_product_bundle_group'] ) && $group_id === $item['_wc_product_bundle_group'] ) {
				$cart->remove_cart_item( $key );
			}
		}

		self::$removing_bundle = false;
	}

	public static function render_cart_bundle_details( $item_data, $cart_item ) {
		$group_id = isset( $cart_item['_wc_product_bundle_group'] ) && is_string( $cart_item['_wc_product_bundle_group'] )
			? $cart_item['_wc_product_bundle_group']
			: '';
		$bundle_id = isset( $cart_item['_wc_product_bundle_product'] ) && ( is_string( $cart_item['_wc_product_bundle_product'] ) || is_int( $cart_item['_wc_product_bundle_product'] ) )
			? absint( $cart_item['_wc_product_bundle_product'] )
			: 0;

		if ( self::is_valid_bundle_group_id( $group_id ) && $bundle_id ) {
			$bundle = wc_get_product( $bundle_id );

			if ( $bundle && $bundle->is_type( 'bundle' ) ) {
				$item_data[] = array(
					'key'   => __( 'Part of bundle', 'woobundles' ),
					'value' => esc_html( $bundle->get_name() ),
				);
			}
		}

		return $item_data;
	}

	public static function save_order_bundle_details( $item, $cart_item_key, $values, $order ) {
		$group_id = isset( $values['_wc_product_bundle_group'] ) && is_string( $values['_wc_product_bundle_group'] )
			? $values['_wc_product_bundle_group']
			: '';
		$bundle_id = isset( $values['_wc_product_bundle_product'] ) && ( is_string( $values['_wc_product_bundle_product'] ) || is_int( $values['_wc_product_bundle_product'] ) )
			? absint( $values['_wc_product_bundle_product'] )
			: 0;
		$component_id = isset( $values['_wc_product_bundle_component'] ) && ( is_string( $values['_wc_product_bundle_component'] ) || is_int( $values['_wc_product_bundle_component'] ) )
			? absint( $values['_wc_product_bundle_component'] )
			: 0;

		if ( self::is_valid_bundle_group_id( $group_id ) && $bundle_id && $component_id ) {
			$bundle    = wc_get_product( $bundle_id );

			if ( $bundle && $bundle->is_type( 'bundle' ) ) {
				$item->add_meta_data( __( 'Part of bundle', 'woobundles' ), $bundle->get_name(), true );
			}

			$item->add_meta_data( '_wc_product_bundle_group', $group_id, true );
			$item->add_meta_data( '_wc_product_bundle_product', $bundle_id, true );
			$item->add_meta_data( '_wc_product_bundle_component', $component_id, true );
		}
	}

	private static function is_valid_bundle_group_id( $group_id ) {
		return is_string( $group_id ) && 1 === preg_match( '/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $group_id );
	}
}
