<?php
/**
 * Plugin Name:          Tagalong Gifts for WooCommerce
 * Plugin URI:           https://github.com/Mahmooodsaeed/Tagalong-Gifts-for-WooCommerce
 * Description:          Give customers a free product when they apply a coupon. Choose the gift on the coupon screen.
 * Version:              2.3.0
 * Author:               Mahmood Saeed
 * Author URI:           https://www.linkedin.com/in/mahmood-i-saeed
 * License:              MIT
 * License URI:          https://opensource.org/licenses/MIT
 * Text Domain:          tagalong-gifts-for-woocommerce
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.5
 * WC tested up to:      11.4
 *
 * @package TagalongGifts
 */

defined( 'ABSPATH' ) || exit;

define( 'TAGALONG_GIFTS_VERSION', '2.3.0' );
define( 'TAGALONG_GIFTS_FILE', __FILE__ );

/**
 * Coupon-driven free gifts.
 *
 * How it fits together:
 * - The gift product is stored on the coupon (meta `_tagalong_gift_product_id`), or supplied
 *   in code through the `tagalong_gift_coupon_map` filter.
 * - The gift is a separate cart line, marked with `tagalong_gift_for` => coupon code. That keeps it
 *   apart from any paid units of the same product, and it survives page loads with the session.
 * - The line is always priced at 0 and locked to quantity 1, so it really is free.
 * - Coupon and gift are kept in sync in both directions: remove one and the other goes too.
 * - The gift never counts towards its own coupon's rules, and by default it needs another product
 *   in the cart.
 */
final class Tagalong_Gifts {

	/** Coupon meta key holding the gift product or variation ID. */
	const META_KEY = '_tagalong_gift_product_id';

	/** Coupon meta key: "yes" if the gift can be claimed with nothing else in the cart. */
	const META_NO_PURCHASE = '_tagalong_gift_without_purchase';

	/** Cart item key that marks a line as a gift. Value: the coupon code. */
	const CART_KEY = 'tagalong_gift_for';

	/** Cart item key that marks a gift copied from an old order by "Order again". Such lines are dropped. */
	const OLD_GIFT_KEY = 'tagalong_old_gift';

	/** Link parameter that applies a gift coupon, for example `?apply_coupon=freemug`. */
	const LINK_ARG = 'apply_coupon';

	/** Session key for a coupon from a link that's waiting for the cart to qualify. */
	const SAVED_KEY = 'tagalong_saved_coupon';

	/** Error code for "the gift comes with a purchase". WooCommerce's own coupon errors use 100 to 201. */
	const ERROR_NEEDS_PURCHASE = 4381;

	/** Order line item meta key that marks a line as a gift. Value: the coupon code. */
	const ITEM_META = '_tagalong_gift_coupon';

	/** Order meta flag so the order note is only written once. */
	const NOTE_FLAG = '_tagalong_gift_note_added';

	/**
	 * Set while this plugin removes gift lines itself, so it doesn't react to its own removals.
	 *
	 * @var bool
	 */
	private $removing = false;

	/**
	 * Per-request cache of coupon code => gift product ID, before the runtime filter.
	 *
	 * @var int[]
	 */
	private $gift_ids = array();

	/** Register hooks. */
	public function __construct() {
		// Settings on the coupon screen.
		add_action( 'woocommerce_coupon_options', array( $this, 'render_coupon_field' ), 10, 2 );
		add_action( 'woocommerce_coupon_options_save', array( $this, 'save_coupon_field' ), 10, 2 );
		add_filter( 'manage_edit-shop_coupon_columns', array( $this, 'add_gift_column' ), 20 );
		add_action( 'manage_shop_coupon_posts_custom_column', array( $this, 'render_gift_column' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( TAGALONG_GIFTS_FILE ), array( $this, 'action_links' ) );

		// Coupon <-> gift.
		add_filter( 'woocommerce_coupon_is_valid', array( $this, 'validate_coupon' ), 10, 3 );
		add_filter( 'woocommerce_coupon_get_items_to_validate', array( $this, 'ignore_gifts_in_coupon_rules' ) );
		add_action( 'woocommerce_applied_coupon', array( $this, 'on_coupon_applied' ) );
		add_action( 'woocommerce_removed_coupon', array( $this, 'on_coupon_removed' ) );
		add_action( 'woocommerce_cart_item_removed', array( $this, 'on_gift_removed' ), 10, 2 );
		add_action( 'woocommerce_cart_item_restored', array( $this, 'on_gift_restored' ), 10, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'sync_cart' ), 20 );
		add_filter( 'woocommerce_order_again_cart_item_data', array( $this, 'mark_old_gift' ), 10, 2 );

		// Coupon links. Before WooCommerce's own "add-to-cart" links (priority 20), so one link can do both.
		add_action( 'wp_loaded', array( $this, 'open_coupon_link' ), 15 );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'apply_saved_coupon' ), 20 );

		// Cart display (classic cart and mini cart; the block cart reads the same item data).
		add_action( 'wp_enqueue_scripts', array( $this, 'add_label_style' ) );
		add_filter( 'woocommerce_get_item_data', array( $this, 'cart_item_data' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_price', array( $this, 'free_price_html' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_subtotal', array( $this, 'free_price_html' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_quantity', array( $this, 'fixed_quantity_html' ), 10, 3 );
		add_filter( 'woocommerce_cart_totals_coupon_html', array( $this, 'coupon_totals_html' ), 10, 3 );

		// Block cart: gift quantity can't be changed.
		add_filter( 'woocommerce_store_api_product_quantity_editable', array( $this, 'store_api_editable' ), 10, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', array( $this, 'store_api_maximum' ), 10, 3 );

		// Orders.
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'tag_order_item' ), 10, 3 );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( $this, 'order_item_meta' ), 10, 2 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hide_order_item_meta' ) );
		add_action( 'woocommerce_checkout_order_created', array( $this, 'add_order_note' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'add_order_note' ) );
	}

	/*
	|--------------------------------------------------------------------------
	| Configuration
	|--------------------------------------------------------------------------
	*/

	/**
	 * The gift product (or variation) ID for a coupon code, or 0 if the coupon has no gift.
	 *
	 * @param string $code Coupon code, any case.
	 * @return int
	 */
	public function gift_id_for( $code ) {
		$code = wc_format_coupon_code( $code );
		if ( '' === $code ) {
			return 0;
		}
		if ( ! isset( $this->gift_ids[ $code ] ) ) {
			$this->gift_ids[ $code ] = $this->configured_gift_id( $code, wc_get_coupon_id_by_code( $code ) );
		}

		/**
		 * Final say on which product a coupon gives away. Return 0 for no gift.
		 * Runs on every lookup, so it can depend on what's in the cart.
		 *
		 * @param int    $product_id Product or variation ID.
		 * @param string $code       Coupon code (lowercase).
		 */
		return absint( apply_filters( 'tagalong_gift_product_id', $this->gift_ids[ $code ], $code ) );
	}

	/**
	 * The gift set up for a coupon, in code or on the coupon screen.
	 *
	 * @param string $code      Coupon code, already formatted.
	 * @param int    $coupon_id Coupon ID, or 0.
	 * @return int
	 */
	private function configured_gift_id( $code, $coupon_id ) {
		/**
		 * Map coupon codes to gift products in code instead of on the coupon screen.
		 * Codes are matched case-insensitively. A code here wins over the coupon setting.
		 *
		 * @param array $map Coupon code => product or variation ID.
		 */
		$map = (array) apply_filters( 'tagalong_gift_coupon_map', array() );
		foreach ( $map as $map_code => $map_id ) {
			if ( absint( $map_id ) && wc_format_coupon_code( (string) $map_code ) === $code ) {
				return absint( $map_id );
			}
		}
		return $coupon_id ? absint( get_post_meta( $coupon_id, self::META_KEY, true ) ) : 0;
	}

	/**
	 * Whether a coupon's gift needs another product in the cart. Yes, unless the coupon says otherwise.
	 *
	 * @param string $code Coupon code, already formatted.
	 * @return bool
	 */
	private function needs_purchase( $code ) {
		$coupon_id = wc_get_coupon_id_by_code( $code );
		$needed    = ! $coupon_id || 'yes' !== get_post_meta( $coupon_id, self::META_NO_PURCHASE, true );

		/**
		 * Whether the gift can only be claimed together with another product.
		 *
		 * @param bool   $needed Another product is needed.
		 * @param string $code   Coupon code (lowercase).
		 */
		return (bool) apply_filters( 'tagalong_gift_needs_purchase', $needed, $code );
	}

	/**
	 * Whether a product can be given as a gift right now.
	 * Returns an empty string if it can, or a customer-facing reason if it can't.
	 *
	 * @param WC_Product|false|null $product Product.
	 * @return string
	 */
	public function unavailable_reason( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return __( 'Sorry, the free gift for this coupon no longer exists.', 'tagalong-gifts-for-woocommerce' );
		}
		if ( ! self::is_giftable_type( $product ) ) {
			return __( 'Sorry, the free gift for this coupon is set up incorrectly. Please contact us.', 'tagalong-gifts-for-woocommerce' );
		}
		if ( ! $product->is_purchasable() ) {
			return __( 'Sorry, the free gift for this coupon is not available right now.', 'tagalong-gifts-for-woocommerce' );
		}
		if ( ! $product->is_in_stock() ) {
			return __( 'Sorry, the free gift for this coupon is out of stock right now.', 'tagalong-gifts-for-woocommerce' );
		}
		return '';
	}

	/**
	 * What stops a gift from being given, as a short label for the store's staff, or an empty string.
	 *
	 * Separate from unavailable_reason() because WooCommerce lets staff buy unpublished products, so
	 * is_purchasable() would hide that problem from the people who can fix it.
	 *
	 * @param WC_Product|false|null $product Product.
	 * @return string
	 */
	private function gift_problem( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return __( 'Deleted', 'tagalong-gifts-for-woocommerce' );
		}
		if ( ! self::is_giftable_type( $product ) ) {
			return __( 'Needs options chosen', 'tagalong-gifts-for-woocommerce' );
		}
		$parent = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
		if ( 'publish' !== $product->get_status() || ! $parent || 'publish' !== $parent->get_status() ) {
			return __( 'Not published', 'tagalong-gifts-for-woocommerce' );
		}
		if ( '' === $product->get_price() ) {
			return __( 'No price', 'tagalong-gifts-for-woocommerce' );
		}
		if ( ! $product->is_in_stock() ) {
			return __( 'Out of stock', 'tagalong-gifts-for-woocommerce' );
		}
		return $product->is_purchasable() ? '' : __( 'Not for sale', 'tagalong-gifts-for-woocommerce' );
	}

	/**
	 * Only products that go into the cart as one exact item can be gifts: simple products and
	 * fully specified variations. A variable product, or a variation with an "Any" attribute,
	 * would need the customer to choose options.
	 *
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	public static function is_giftable_type( WC_Product $product ) {
		if ( $product->is_type( array( 'variable', 'grouped', 'external' ) ) ) {
			return false;
		}
		if ( $product->is_type( 'variation' ) ) {
			foreach ( $product->get_variation_attributes() as $value ) {
				if ( '' === $value ) {
					return false;
				}
			}
		}
		return true;
	}

	/*
	|--------------------------------------------------------------------------
	| Coupon screen
	|--------------------------------------------------------------------------
	*/

	/**
	 * "Free gift product", "Gift without a purchase" and "Coupon link" in the coupon's General tab.
	 *
	 * @param int       $coupon_id Coupon ID.
	 * @param WC_Coupon $coupon    Coupon.
	 */
	public function render_coupon_field( $coupon_id, $coupon = null ) {
		$product_id = absint( get_post_meta( $coupon_id, self::META_KEY, true ) );
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		$problem    = $product_id ? $this->gift_problem( $product ) : '';
		?>
		<p class="form-field">
			<label for="tagalong_gift_product_id"><?php esc_html_e( 'Free gift product', 'tagalong-gifts-for-woocommerce' ); ?></label>
			<select
				class="wc-product-search"
				style="width: 50%;"
				id="tagalong_gift_product_id"
				name="tagalong_gift_product_id"
				data-placeholder="<?php esc_attr_e( 'Search for a product&hellip;', 'tagalong-gifts-for-woocommerce' ); ?>"
				data-action="woocommerce_json_search_products_and_variations"
				data-exclude_type="variable,grouped,external"
				data-allow_clear="true"
			>
				<?php if ( $product ) : ?>
					<option value="<?php echo esc_attr( (string) $product_id ); ?>" selected="selected"><?php echo esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ); ?></option>
				<?php endif; ?>
			</select>
			<?php echo wc_help_tip( __( 'When a customer applies this coupon, one of this product is added to their cart for free. Removing the gift also removes the coupon. Choose a simple product or a specific variation.', 'tagalong-gifts-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() escapes. ?>
			<?php if ( $problem ) : ?>
				<span class="description tagalong-gift-problem" style="display: block; clear: both; margin: 0; color: #b32d2e;">
					<?php
					/* translators: %s: problem, for example "Out of stock" */
					echo esc_html( sprintf( __( 'Customers can\'t use this coupon right now. Free gift: %s.', 'tagalong-gifts-for-woocommerce' ), $problem ) );
					?>
				</span>
			<?php endif; ?>
		</p>
		<?php
		woocommerce_wp_checkbox(
			array(
				'id'          => 'tagalong_gift_without_purchase',
				'label'       => __( 'Gift without a purchase', 'tagalong-gifts-for-woocommerce' ),
				'description' => __( 'Check this box to let customers claim the free gift with nothing else in their cart.', 'tagalong-gifts-for-woocommerce' ),
				'value'       => get_post_meta( $coupon_id, self::META_NO_PURCHASE, true ),
			)
		);
		if ( $coupon instanceof WC_Coupon && 'publish' === get_post_status( $coupon_id ) && $this->configured_gift_id( $coupon->get_code(), $coupon_id ) ) {
			woocommerce_wp_text_input(
				array(
					'id'                => 'tagalong_coupon_link',
					'label'             => __( 'Coupon link', 'tagalong-gifts-for-woocommerce' ),
					'description'       => __( 'Share this link in emails or on social media. It applies the coupon for the customer. If their cart is empty, the gift is added as soon as they add a product.', 'tagalong-gifts-for-woocommerce' ),
					'desc_tip'          => true,
					'style'             => 'width: calc(100% - 3em);',
					'value'             => add_query_arg( self::LINK_ARG, rawurlencode( $coupon->get_code() ), wc_get_page_permalink( 'shop' ) ),
					'custom_attributes' => array(
						'readonly' => 'readonly',
						'onfocus'  => 'this.select()',
					),
				)
			);
		}
	}

	/**
	 * Save the fields.
	 *
	 * @param int       $post_id Coupon ID.
	 * @param WC_Coupon $coupon  Coupon.
	 */
	public function save_coupon_field( $post_id, $coupon = null ) {
		// WooCommerce checks these too before this hook runs; checked again here so this function is safe on its own.
		$nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( isset( $_POST['tagalong_gift_without_purchase'] ) ) {
			update_post_meta( $post_id, self::META_NO_PURCHASE, 'yes' );
		} else {
			delete_post_meta( $post_id, self::META_NO_PURCHASE );
		}

		$product_id = isset( $_POST['tagalong_gift_product_id'] ) ? absint( wp_unslash( $_POST['tagalong_gift_product_id'] ) ) : 0;

		if ( ! $product_id ) {
			delete_post_meta( $post_id, self::META_KEY );
			return;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product || ! self::is_giftable_type( $product ) ) {
			WC_Admin_Meta_Boxes::add_error( __( 'The free gift was not saved. Choose a simple product or a variation with every option set (not a variable product, and no "Any" options).', 'tagalong-gifts-for-woocommerce' ) );
			return;
		}

		update_post_meta( $post_id, self::META_KEY, $product_id );
	}

	/**
	 * "Free gift" column in the coupon list, after the amount.
	 *
	 * @param string[] $columns Columns.
	 * @return string[]
	 */
	public function add_gift_column( $columns ) {
		$position = array_search( 'amount', array_keys( $columns ), true );
		$position = false === $position ? count( $columns ) : $position + 1;
		return array_slice( $columns, 0, $position, true )
			+ array( 'tagalong_gift' => __( 'Free gift', 'tagalong-gifts-for-woocommerce' ) )
			+ array_slice( $columns, $position, null, true );
	}

	/**
	 * The gift's name, and what's wrong with it if customers can't get it.
	 *
	 * @param string $column    Column.
	 * @param int    $coupon_id Coupon ID.
	 */
	public function render_gift_column( $column, $coupon_id ) {
		if ( 'tagalong_gift' !== $column ) {
			return;
		}
		$product_id = $this->configured_gift_id( wc_format_coupon_code( get_post_field( 'post_title', $coupon_id, 'raw' ) ), $coupon_id );
		if ( ! $product_id ) {
			echo '&ndash;';
			return;
		}
		$product = wc_get_product( $product_id );
		$problem = $this->gift_problem( $product );
		echo esc_html( $product ? $product->get_name() : '#' . $product_id );
		if ( $problem ) {
			echo '<br><span style="color: #b32d2e;">' . esc_html( $problem ) . '</span>';
		}
	}

	/**
	 * "Coupons" link on the Plugins screen, since that's where the settings live.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'edit.php?post_type=shop_coupon' ) ), esc_html__( 'Coupons', 'tagalong-gifts-for-woocommerce' ) )
		);
		return $links;
	}

	/*
	|--------------------------------------------------------------------------
	| Coupon <-> gift
	|--------------------------------------------------------------------------
	*/

	/**
	 * Refuse a gift coupon when its gift can't be given, with a clear message.
	 *
	 * @param bool              $valid     Whether the coupon is valid so far.
	 * @param WC_Coupon         $coupon    Coupon.
	 * @param WC_Discounts|null $discounts What the coupon is being checked against: a cart, or an order in the admin.
	 * @return bool
	 * @throws Exception When the gift is unavailable. WooCommerce shows the message to the customer.
	 */
	public function validate_coupon( $valid, $coupon, $discounts = null ) {
		if ( ! $valid || ! $coupon instanceof WC_Coupon ) {
			return $valid;
		}
		$gift_id = $this->gift_id_for( $coupon->get_code() );
		if ( ! $gift_id ) {
			return $valid;
		}
		$product = wc_get_product( $gift_id );
		$reason  = $this->unavailable_reason( $product );
		$object  = $discounts instanceof WC_Discounts ? $discounts->get_object() : null;
		$code    = wc_format_coupon_code( $coupon->get_code() );

		// Checks against the cart, only while the coupon is being applied. After that, sync_cart() takes over.
		if ( '' === $reason && $object instanceof WC_Cart && ! $object->has_discount( $code ) ) {
			if ( ! $this->has_other_items( $object ) && $this->needs_purchase( $code ) ) {
				throw new Exception( esc_html__( 'Please add a product to your cart first. The free gift for this coupon comes with a purchase.', 'tagalong-gifts-for-woocommerce' ), (int) self::ERROR_NEEDS_PURCHASE );
			}
			if ( ! $this->has_stock_left( $object, $code, $product ) ) {
				$reason = __( 'Sorry, the free gift for this coupon is out of stock. The last one is already in your cart.', 'tagalong-gifts-for-woocommerce' );
			}
		}
		if ( '' !== $reason ) {
			throw new Exception( esc_html( $reason ) );
		}
		return $valid;
	}

	/**
	 * Whether there's a unit of the gift left on top of what the cart already holds.
	 *
	 * @param WC_Cart    $cart    Cart.
	 * @param string     $code    Coupon code.
	 * @param WC_Product $product Gift.
	 * @return bool
	 */
	private function has_stock_left( WC_Cart $cart, $code, WC_Product $product ) {
		if ( $this->find_gift_keys( $cart, $code ) ) {
			return true; // "Undo" just put the gift itself back.
		}
		$in_cart = $cart->get_cart_item_quantities();
		$held    = isset( $in_cart[ $product->get_stock_managed_by_id() ] ) ? $in_cart[ $product->get_stock_managed_by_id() ] : 0;
		return $product->has_enough_stock( $held + 1 );
	}

	/**
	 * Leave gifts out when WooCommerce checks a coupon's rules against the cart. Otherwise a gift could
	 * keep its own coupon valid (the coupon requires a mug, and the free mug counts), or make it invalid
	 * (the gift is on sale and the coupon excludes sale items). A gift costs nothing, so there's no
	 * discount to lose.
	 *
	 * @param stdClass[] $items Items being checked. For a cart, `object` is the cart item array.
	 * @return stdClass[]
	 */
	public function ignore_gifts_in_coupon_rules( $items ) {
		return array_filter(
			$items,
			static function ( $item ) {
				return ! isset( $item->object ) || ! is_array( $item->object ) || empty( $item->object[ self::CART_KEY ] );
			}
		);
	}

	/**
	 * Coupon applied: add its gift.
	 *
	 * @param string $code Coupon code.
	 */
	public function on_coupon_applied( $code ) {
		$cart = WC()->cart;
		$code = wc_format_coupon_code( $code );
		if ( ! $cart || ! $this->gift_id_for( $code ) || $this->find_gift_keys( $cart, $code ) ) {
			return;
		}

		$notices = wc_get_notices();
		$key     = $this->add_gift( $cart, $code );
		if ( $key ) {
			$this->notice(
				sprintf(
					/* translators: %s: gift product name */
					__( 'Your free gift has been added to your cart: %s.', 'tagalong-gifts-for-woocommerce' ),
					'<strong>' . esc_html( $cart->cart_contents[ $key ]['data']->get_name() ) . '</strong>'
				),
				'success'
			);
			return;
		}

		// The gift couldn't be added (add_to_cart() has already said why), so the coupon goes too.
		$cart->remove_coupon( $code );
		if ( $this->is_store_api_request() ) {
			wc_set_notices( $notices ); // Same reason as in notice().
		}
	}

	/**
	 * Coupon removed (by the customer, or by WooCommerce because it's no longer valid): remove its gift.
	 *
	 * @param string $code Coupon code.
	 */
	public function on_coupon_removed( $code ) {
		$cart = WC()->cart;
		if ( $cart ) {
			$this->remove_gifts( $cart, wc_format_coupon_code( $code ) );
		}
	}

	/**
	 * Customer removed the gift: remove the coupon that came with it.
	 *
	 * @param string  $key  Removed cart item key.
	 * @param WC_Cart $cart Cart.
	 */
	public function on_gift_removed( $key, $cart ) {
		if ( $this->removing || empty( $cart->removed_cart_contents[ $key ][ self::CART_KEY ] ) ) {
			return;
		}
		$code = $cart->removed_cart_contents[ $key ][ self::CART_KEY ];
		if ( ! $this->removes_coupon_with_gift( $code ) ) {
			return;
		}
		if ( $cart->has_discount( $code ) && ! $this->find_gift_keys( $cart, $code ) ) {
			$cart->remove_coupon( $code );
			$this->notice(
				sprintf(
					/* translators: %s: coupon code */
					__( 'You removed the free gift, so coupon "%s" was removed too.', 'tagalong-gifts-for-woocommerce' ),
					esc_html( $code )
				),
				'notice'
			);
		}
	}

	/**
	 * Whether a coupon goes when its gift is removed.
	 *
	 * @param string $code Coupon code.
	 * @return bool
	 */
	private function removes_coupon_with_gift( $code ) {
		/**
		 * Whether removing a gift also removes its coupon. Default true.
		 *
		 * @param bool   $remove Remove the coupon.
		 * @param string $code   Coupon code.
		 */
		return (bool) apply_filters( 'tagalong_remove_coupon_with_gift', true, $code );
	}

	/**
	 * Customer clicked "Undo" after removing the gift: put the coupon back, or drop the gift if the
	 * coupon can't be applied any more.
	 *
	 * @param string  $key  Restored cart item key.
	 * @param WC_Cart $cart Cart.
	 */
	public function on_gift_restored( $key, $cart ) {
		if ( empty( $cart->cart_contents[ $key ][ self::CART_KEY ] ) ) {
			return;
		}
		$code = $cart->cart_contents[ $key ][ self::CART_KEY ];
		if ( $cart->has_discount( $code ) || $cart->apply_coupon( $code ) ) {
			return;
		}
		$this->remove_line( $cart, $key );
	}

	/**
	 * "Order again" copies every line of an old order into the cart at today's price, gifts included.
	 * Mark those, so sync_cart() drops them instead of charging for them. Skipping them here would make
	 * WooCommerce tell the customer that an item is unavailable.
	 *
	 * @param array         $data Cart item data.
	 * @param WC_Order_Item $item Item of the old order.
	 * @return array
	 */
	public function mark_old_gift( $data, $item ) {
		if ( $item->get_meta( self::ITEM_META ) ) {
			$data[ self::OLD_GIFT_KEY ] = true;
		}
		return $data;
	}

	/**
	 * Runs before every total calculation. Keeps each gift free and at quantity 1, drops the gift when
	 * it's the only thing left in the cart, and fixes any mismatch that got past the other hooks (for
	 * example, all coupons cleared at once).
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public function sync_cart( $cart ) {
		if ( ! $cart instanceof WC_Cart || $this->removing ) {
			return;
		}

		$applied = array_map( 'wc_format_coupon_code', $cart->get_applied_coupons() );
		$given   = array();

		foreach ( $cart->get_cart() as $key => $item ) {
			if ( ! empty( $item[ self::OLD_GIFT_KEY ] ) ) {
				$this->remove_line( $cart, $key );
				continue;
			}
			if ( empty( $item[ self::CART_KEY ] ) ) {
				continue;
			}
			$code = $item[ self::CART_KEY ];
			if ( ! in_array( $code, $applied, true ) || isset( $given[ $code ] ) ) {
				// Coupon is gone, so the gift goes. Or it's a second gift for one coupon, from two carts merged at login.
				$this->remove_line( $cart, $key );
				continue;
			}
			$given[ $code ] = true;
			if ( 1 !== (int) $item['quantity'] ) {
				$cart->cart_contents[ $key ]['quantity'] = 1;
			}
			$cart->cart_contents[ $key ]['data']->set_price( 0 );
		}

		$only_gifts = ! $this->has_other_items( $cart );
		foreach ( $applied as $code ) {
			if ( isset( $given[ $code ] ) ) {
				if ( $only_gifts && $this->needs_purchase( $code ) ) {
					$cart->remove_coupon( $code );
					$this->notice(
						sprintf(
							/* translators: %s: coupon code */
							__( 'The free gift and coupon "%s" were removed, because the gift comes with a purchase. Add a product to your cart, then apply the coupon again.', 'tagalong-gifts-for-woocommerce' ),
							esc_html( $code )
						),
						'notice'
					);
				}
			} elseif ( $this->gift_id_for( $code ) && $this->removes_coupon_with_gift( $code ) ) {
				// A gift coupon without its gift (the gift was removed some other way) is removed as well.
				$cart->remove_coupon( $code );
			}
		}
	}

	/**
	 * Whether the cart holds anything besides gifts.
	 *
	 * @param WC_Cart $cart Cart.
	 * @return bool
	 */
	private function has_other_items( WC_Cart $cart ) {
		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item[ self::CART_KEY ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Show a notice on classic pages. Skipped for the block cart (Store API), which has no place to
	 * show it, so it doesn't pop up later on an unrelated page.
	 *
	 * @param string $message Message HTML.
	 * @param string $type    success or notice.
	 */
	private function notice( $message, $type ) {
		if ( ! $this->is_store_api_request() ) {
			wc_add_notice( $message, $type );
		}
	}

	/**
	 * Whether this is a request from the block cart or block checkout.
	 *
	 * @return bool
	 */
	private function is_store_api_request() {
		return method_exists( WC(), 'is_store_api_request' ) && WC()->is_store_api_request();
	}

	/**
	 * Add the gift line for a coupon.
	 *
	 * @param WC_Cart $cart Cart.
	 * @param string  $code Coupon code.
	 * @return string|false Cart item key, or false.
	 */
	private function add_gift( WC_Cart $cart, $code ) {
		$product = wc_get_product( $this->gift_id_for( $code ) );
		if ( '' !== $this->unavailable_reason( $product ) ) {
			return false;
		}

		$data = array( self::CART_KEY => $code );

		try {
			if ( $product->is_type( 'variation' ) ) {
				return $cart->add_to_cart( $product->get_parent_id(), 1, $product->get_id(), $product->get_variation_attributes(), $data );
			}
			return $cart->add_to_cart( $product->get_id(), 1, 0, array(), $data );
		} catch ( Exception $e ) {
			return false;
		}
	}

	/**
	 * Remove every gift line that belongs to a coupon.
	 *
	 * @param WC_Cart $cart Cart.
	 * @param string  $code Coupon code.
	 */
	private function remove_gifts( WC_Cart $cart, $code ) {
		foreach ( $this->find_gift_keys( $cart, $code ) as $key ) {
			$this->remove_line( $cart, $key );
		}
	}

	/**
	 * Remove a gift line without offering "Undo" and without triggering our own coupon removal.
	 *
	 * @param WC_Cart $cart Cart.
	 * @param string  $key  Cart item key.
	 */
	private function remove_line( WC_Cart $cart, $key ) {
		$this->removing = true;
		$cart->remove_cart_item( $key );
		unset( $cart->removed_cart_contents[ $key ] );
		$this->removing = false;
	}

	/**
	 * Keys of the gift lines that belong to a coupon.
	 *
	 * @param WC_Cart $cart Cart.
	 * @param string  $code Coupon code.
	 * @return string[]
	 */
	private function find_gift_keys( WC_Cart $cart, $code ) {
		$keys = array();
		foreach ( $cart->get_cart_contents() as $key => $item ) {
			if ( isset( $item[ self::CART_KEY ] ) && $item[ self::CART_KEY ] === $code ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/*
	|--------------------------------------------------------------------------
	| Coupon links
	|--------------------------------------------------------------------------
	*/

	/**
	 * `?apply_coupon=CODE` on any page of the store: apply a gift coupon, or save it until the cart
	 * qualifies. Codes without a gift are left alone, in case another plugin uses the same parameter.
	 */
	public function open_coupon_link() {
		// No nonce: a link in an email can't have one, and all it can do is put a public coupon in the visitor's own cart.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$cart = WC()->cart;
		if ( is_admin() || ! $cart || ! WC()->session || ! wc_coupons_enabled() || empty( $_GET[ self::LINK_ARG ] ) || ! is_string( $_GET[ self::LINK_ARG ] ) ) {
			return;
		}
		$code = wc_format_coupon_code( wp_unslash( $_GET[ self::LINK_ARG ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wc_format_coupon_code() sanitizes.
		if ( ! $this->gift_id_for( $code ) ) {
			return;
		}

		WC()->session->set_customer_session_cookie( true ); // Visitors with an empty cart don't have a session yet.
		if ( isset( $_GET['add-to-cart'] ) ) {
			WC()->session->set( self::SAVED_KEY, $code ); // WooCommerce adds the product next, and that applies the coupon.
			return;
		}
		// phpcs:enable
		if ( ! $cart->has_discount( $code ) ) {
			$this->apply_or_save( $cart, $code );
		}
		nocache_headers();
		wp_safe_redirect( remove_query_arg( self::LINK_ARG ) );
		exit;
	}

	/**
	 * Apply a coupon from a link. If the only problem is that the cart doesn't qualify yet, save it.
	 *
	 * @param WC_Cart $cart Cart.
	 * @param string  $code Coupon code.
	 */
	private function apply_or_save( WC_Cart $cart, $code ) {
		$error       = 0;
		$catch_error = static function ( $message, $error_code ) use ( &$error ) {
			$error = (int) $error_code;
			return $message;
		};
		$notices     = wc_get_notices();
		add_filter( 'woocommerce_coupon_error', $catch_error, 10, 2 );
		$applied = $cart->apply_coupon( $code );
		remove_filter( 'woocommerce_coupon_error', $catch_error );

		if ( $applied ) {
			return;
		}
		if ( self::ERROR_NEEDS_PURCHASE === $error ) {
			wc_set_notices( $notices ); // The message below says it better than the error.
			/* translators: %s: coupon code */
			$message = __( 'Coupon "%s" is saved. Add a product to your cart and you\'ll get your free gift.', 'tagalong-gifts-for-woocommerce' );
		} elseif ( in_array(
			$error,
			array(
				WC_Coupon::E_WC_COUPON_MIN_SPEND_LIMIT_NOT_MET,
				WC_Coupon::E_WC_COUPON_MAX_SPEND_LIMIT_MET,
				WC_Coupon::E_WC_COUPON_NOT_APPLICABLE,
				WC_Coupon::E_WC_COUPON_NOT_VALID_SALE_ITEMS,
				WC_Coupon::E_WC_COUPON_EXCLUDED_PRODUCTS,
				WC_Coupon::E_WC_COUPON_EXCLUDED_CATEGORIES,
			),
			true
		) ) {
			/* translators: %s: coupon code */
			$message = __( 'Coupon "%s" is saved. You\'ll get your free gift as soon as your cart qualifies.', 'tagalong-gifts-for-woocommerce' );
		} else {
			return; // Expired, used up, or the gift is gone. WooCommerce has shown the reason.
		}
		WC()->session->set( self::SAVED_KEY, $code );
		wc_add_notice( sprintf( $message, esc_html( $code ) ), 'notice' );
	}

	/**
	 * Try a saved coupon again whenever the cart changes. Silent until it works.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public function apply_saved_coupon( $cart ) {
		if ( $this->removing || WC()->cart !== $cart || ! WC()->session ) {
			return;
		}
		$code = WC()->session->get( self::SAVED_KEY );
		if ( ! $code ) {
			return;
		}
		WC()->session->set( self::SAVED_KEY, null ); // Applying the coupon calculates the totals again.
		if ( $cart->has_discount( $code ) ) {
			return;
		}
		$notices = wc_get_notices();
		$cart->apply_coupon( $code );
		$applied = $cart->has_discount( $code );
		if ( ! $applied ) {
			WC()->session->set( self::SAVED_KEY, $code );
		}
		if ( ! $applied || $this->is_store_api_request() ) {
			wc_set_notices( $notices );
		}
	}

	/*
	|--------------------------------------------------------------------------
	| Cart display
	|--------------------------------------------------------------------------
	*/

	/**
	 * A few lines of CSS for the gift label, on the pages that show it. Colors and font come from the
	 * theme. Without this CSS (in a mini cart on another page, or in emails) the label is plain text.
	 */
	public function add_label_style() {
		if ( ! is_cart() && ! is_checkout() && ! is_account_page() ) {
			return;
		}
		$icon = "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23000' stroke-width='2' stroke-linejoin='round'%3E%3Cpath d='M3 8h18v4H3zM5 12h14v9H5zM12 8v13M12 8C9 8 7 7 7 5s4-3 5 3c1-6 5-5 5-3s-2 3-5 3z'/%3E%3C/svg%3E\")";
		wp_register_style( 'tagalong-gifts', false, array(), TAGALONG_GIFTS_VERSION );
		wp_enqueue_style( 'tagalong-gifts' );
		wp_add_inline_style(
			'tagalong-gifts',
			'.tagalong-gift-code{position:relative;display:inline-flex;align-items:center;gap:.4em;padding:.15em .6em;border:1px dashed;border-radius:4px;font-size:.875em;font-weight:600;line-height:1.5;overflow-wrap:break-word}'
			. '.tagalong-gift-code::before{content:"";flex:none;width:1em;height:1em;background:currentColor;-webkit-mask:' . $icon . ' center/contain no-repeat;mask:' . $icon . ' center/contain no-repeat}'
			. '.tagalong-gift-code span{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}'
			. '.tagalong-free{font-weight:600}'
		);
	}

	/**
	 * The coupon that a gift came with. add_label_style() turns it into a small tag that shows only the
	 * code. Everywhere else it reads "coupon X".
	 *
	 * @param string $code Coupon code.
	 * @return string HTML.
	 */
	private function coupon_html( $code ) {
		/* translators: %s: coupon code. Keep the span around the words that aren't the code. */
		return '<span class="tagalong-gift-code">' . sprintf( __( '<span>coupon</span> %s', 'tagalong-gifts-for-woocommerce' ), esc_html( $code ) ) . '</span>';
	}

	/**
	 * "Free gift: coupon X" under the product name (classic and block cart, checkout, mini cart).
	 *
	 * @param array $item_data Item data.
	 * @param array $cart_item Cart item.
	 * @return array
	 */
	public function cart_item_data( $item_data, $cart_item ) {
		if ( ! empty( $cart_item[ self::CART_KEY ] ) ) {
			$item_data[] = array(
				'key'     => __( 'Free gift', 'tagalong-gifts-for-woocommerce' ),
				'value'   => $cart_item[ self::CART_KEY ],
				'display' => $this->coupon_html( $cart_item[ self::CART_KEY ] ),
			);
		}
		return $item_data;
	}

	/**
	 * Show "Free" instead of 0.00 for the gift's price and subtotal in the classic cart.
	 *
	 * @param string $html      Price HTML.
	 * @param array  $cart_item Cart item.
	 * @return string
	 */
	public function free_price_html( $html, $cart_item ) {
		if ( empty( $cart_item[ self::CART_KEY ] ) ) {
			return $html;
		}
		/**
		 * HTML shown instead of the gift's price in the classic cart.
		 *
		 * @param string $label     Label HTML.
		 * @param array  $cart_item Cart item.
		 */
		return apply_filters( 'tagalong_free_price_html', '<span class="tagalong-free">' . esc_html__( 'Free', 'tagalong-gifts-for-woocommerce' ) . '</span>', $cart_item );
	}

	/**
	 * Cart totals: a gift-only coupon shows "Free gift" instead of "-$0.00".
	 *
	 * @param string    $html          Coupon row HTML (amount + remove link).
	 * @param WC_Coupon $coupon        Coupon.
	 * @param string    $discount_html Amount HTML.
	 * @return string
	 */
	public function coupon_totals_html( $html, $coupon, $discount_html = '' ) {
		if ( ! $coupon instanceof WC_Coupon || '' === $discount_html || ! WC()->cart || ! $this->gift_id_for( $coupon->get_code() ) ) {
			return $html;
		}
		if ( 0.0 !== (float) WC()->cart->get_coupon_discount_amount( $coupon->get_code(), ! WC()->cart->display_prices_including_tax() ) ) {
			return $html;
		}
		return str_replace( $discount_html, esc_html__( 'Free gift', 'tagalong-gifts-for-woocommerce' ), $html );
	}

	/**
	 * Classic cart: show a fixed "1" instead of a quantity box for the gift.
	 *
	 * @param string $html      Quantity input HTML.
	 * @param string $key       Cart item key.
	 * @param array  $cart_item Cart item.
	 * @return string
	 */
	public function fixed_quantity_html( $html, $key, $cart_item = array() ) {
		if ( empty( $cart_item[ self::CART_KEY ] ) ) {
			return $html;
		}
		return sprintf( '1 <input type="hidden" name="cart[%s][qty]" value="1" />', esc_attr( $key ) );
	}

	/**
	 * Block cart: the gift's quantity selector is read-only.
	 *
	 * @param bool       $editable  Editable.
	 * @param WC_Product $product   Product.
	 * @param array|null $cart_item Cart item.
	 * @return bool
	 */
	public function store_api_editable( $editable, $product, $cart_item = null ) {
		return empty( $cart_item[ self::CART_KEY ] ) ? $editable : false;
	}

	/**
	 * Block cart: the gift's maximum quantity is 1.
	 *
	 * @param int|float  $maximum   Maximum.
	 * @param WC_Product $product   Product.
	 * @param array|null $cart_item Cart item.
	 * @return int|float
	 */
	public function store_api_maximum( $maximum, $product, $cart_item = null ) {
		return empty( $cart_item[ self::CART_KEY ] ) ? $maximum : 1;
	}

	/*
	|--------------------------------------------------------------------------
	| Orders
	|--------------------------------------------------------------------------
	*/

	/**
	 * Carry the gift marker from the cart to the order line (classic and block checkout).
	 *
	 * @param WC_Order_Item_Product $item   Order item.
	 * @param string                $key    Cart item key.
	 * @param array                 $values Cart item.
	 */
	public function tag_order_item( $item, $key, $values ) {
		if ( ! empty( $values[ self::CART_KEY ] ) ) {
			$item->add_meta_data( self::ITEM_META, $values[ self::CART_KEY ], true );
		}
	}

	/**
	 * Show "Free gift: coupon X" on the order line in the admin, emails and My Account.
	 *
	 * @param array         $meta Formatted meta.
	 * @param WC_Order_Item $item Order item.
	 * @return array
	 */
	public function order_item_meta( $meta, $item ) {
		$code = $item->get_meta( self::ITEM_META );
		if ( $code ) {
			// Display-only entry. Its key differs from the stored (hidden) marker so the admin shows it.
			$meta['tagalong_gift'] = (object) array(
				'key'           => 'tagalong_free_gift',
				'value'         => $code,
				'display_key'   => __( 'Free gift', 'tagalong-gifts-for-woocommerce' ),
				'display_value' => $this->coupon_html( $code ),
			);
		}
		return $meta;
	}

	/**
	 * Hide the raw marker in the order admin; the readable "Free gift" line is shown instead.
	 *
	 * @param string[] $keys Hidden meta keys.
	 * @return string[]
	 */
	public function hide_order_item_meta( $keys ) {
		$keys[] = self::ITEM_META;
		return $keys;
	}

	/**
	 * Private order note listing each gift and its coupon. Runs after the order is saved.
	 *
	 * @param WC_Order $order Order.
	 */
	public function add_order_note( $order ) {
		if ( ! $order instanceof WC_Order || $order->get_meta( self::NOTE_FLAG ) ) {
			return;
		}
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$code = $item->get_meta( self::ITEM_META );
			if ( $code ) {
				$lines[] = sprintf(
					/* translators: 1: product name, 2: product ID, 3: coupon code */
					__( 'Free gift "%1$s" (#%2$d) added with coupon "%3$s".', 'tagalong-gifts-for-woocommerce' ),
					$item->get_name(),
					$item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id(),
					$code
				);
			}
		}
		if ( $lines ) {
			$order->add_order_note( implode( "\n", $lines ) );
			$order->update_meta_data( self::NOTE_FLAG, 1 );
			$order->save();
		}
	}
}

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TAGALONG_GIFTS_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', TAGALONG_GIFTS_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( class_exists( 'WooCommerce' ) ) {
			$GLOBALS['tagalong_gifts'] = new Tagalong_Gifts();
		}
	}
);
