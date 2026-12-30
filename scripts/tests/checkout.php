<?php
/**
 * Runs one checkout request for CheckoutPriceTest and prints the result.
 *
 * Uses the real checkout code (Payment, NativeForm, FreePurchase, FormPricing,
 * ProductPricing, InvoicePricing, Coupon) with small WordPress stand-ins, so it needs no site.
 * It is its own process because checkout ends with die().
 *
 * Usage: php checkout.php '<posted data as JSON>'
 *
 * @package SmartPay
 */

// phpcs:ignoreFile -- CLI test script with stand-ins for WordPress and the models.

namespace SmartPay\Foundation {
	abstract class PaymentGateway {}
}

namespace SmartPay\Models {
	/** A query result with only first(). */
	class Query {
		public function __construct( private $row ) {}
		public function first() {
			return $this->row;
		}
	}

	class Form {
		const DRAFT = 'draft';
		public static $rows = array();
		public static function where( $column, $value ) {
			return new Query( self::$rows[ $value ] ?? null );
		}
		public static function find( $id ) {
			return self::$rows[ $id ] ?? null;
		}
	}

	class Coupon {
		const DRAFT = 'draft';
		public static $rows = array();
		public static function where( $column, $value ) {
			return new Query( self::$rows[ $value ] ?? null );
		}
	}

	class Product {
		public static $rows = array();
		public function __construct( public $id, public $sale_price, public $extra, public $variations, public $status, public $parent_id, public $price = 0 ) {
			$this->price = $sale_price;
		}
		public function isPurchasable() {
			return 'publish' === $this->status;
		}
		public static function where( $column, $value ) {
			return new Query( self::$rows[ $value ] ?? null );
		}
	}

	class Customer {
		public static function where( $column, $value ) {
			return new Query( (object) array( 'id' => 1 ) );
		}
	}

	class Payment {
		const PRODUCT_PURCHASE          = 'product_purchase';
		const FORM_PAYMENT              = 'form_payment';
		const BILLING_TYPE_ONE_TIME     = 'One Time';
		const BILLING_TYPE_SUBSCRIPTION = 'Subscription';
		const BILLING_PERIOD_MONTHLY    = 'Monthly';
	}
}

namespace {
	if ( 'cli' !== PHP_SAPI || ! isset( $argv[1] ) ) {
		exit;
	}

	define( 'ABSPATH', __DIR__ );

	class WP_Error {
		public function __construct( private $code, private $message ) {}
		public function get_error_message() {
			return $this->message;
		}
	}

	$posts = array();
	$meta  = array();

	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	function __( $text ) {
		return $text;
	}
	function esc_html( $text ) {
		return $text;
	}
	function absint( $value ) {
		return abs( (int) $value );
	}
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
	function sanitize_text_field( $text ) {
		return trim( (string) $text );
	}
	function sanitize_email( $email ) {
		return $email;
	}
	function sanitize_post( $post ) {
		return $post;
	}
	function wp_unslash( $value ) {
		return $value;
	}
	function is_email( $email ) {
		return false !== strpos( (string) $email, '@' );
	}
	function wp_verify_nonce( $nonce ) {
		return 'ok' === $nonce;
	}
	function wp_create_nonce() {
		return 'ok';
	}
	function wp_rand() {
		return 1;
	}
	function current_user_can() {
		return ! empty( $_POST['data']['test_is_admin'] );
	}
	function add_action() {}
	function add_filter() {}
	function get_post( $id ) {
		return $GLOBALS['posts'][ $id ] ?? null;
	}
	function get_post_meta( $id, $key ) {
		return $GLOBALS['meta'][ $id ][ $key ] ?? '';
	}
	function parse_blocks( $content ) {
		return json_decode( $content, true ); // The posts below hold parsed blocks as JSON.
	}
	function smartpay_get_option( $key ) {
		return 'coupon_settings_for_product' === $key && empty( $_POST['data']['test_coupons_off'] );
	}
	function smartpay_get_additional_payment_data( $data ) {
		return $data;
	}
	function smartpay_is_pro_active() {
		return true;
	}
	function smartpay_get_currency() {
		return 'USD';
	}
	function smartpay_is_gateway_active( $gateway ) {
		return 'paypal' === $gateway;
	}
	function smartpay_calculate_goal_progress() {
		return array();
	}
	function smartpay_get_form_goal() {
		return array();
	}
	function smartpay_debug_log() {}
	function smartpay_insert_payment( $data ) {
		echo 'COMPLETED ' . $data['amount'];
		exit;
	}
	function apply_filters( $hook, $value, ...$args ) {
		if ( 'smartpay_checkout_invoice' === $hook ) {
			// Stands in for the add-on that owns invoices.
			$invoices = array(
				'INV250'  => array( 'amount' => '250.00' ),
				'INVPLAN' => array(
					'amount'       => 30,
					'billing_type' => 'Subscription',
				),
				'INVZERO' => array( 'amount' => 0 ),
				'INVPAID' => new WP_Error( 'paid', 'This invoice is already paid.' ),
			);
			return $invoices[ $args[0] ] ?? $value;
		}
		if ( 'smartpay_prepare_payment_data' === $hook ) {
			// An add-on must not see a token that checkout did not check.
			if ( isset( $_POST['smartpay_invoice_token'] ) ) {
				echo 'UNCHECKED TOKEN ';
			}
			$native = new \SmartPay\Modules\NativeForm\NativeForm( null );
			$value  = $native->fix_cpt_form_payment_data( $value, $args[0] );
			$value  = $native->guard_custom_billing( $value, $args[0] );
		}
		return $value;
	}
	function do_action( $hook, $data = null ) {
		if ( 'smartpay_free_ajax_process_payment' === $hook ) {
			( new \SmartPay\Modules\Gateway\Gateways\ManualPurchase\FreePurchase() )->ajax_process_payment( $data );
		} elseif ( 'smartpay_paypal_ajax_process_payment' === $hook ) {
			echo 'CHARGED ' . $data['amount'] . ' ' . $data['payment_data']['billing_type'];
		}
	}

	$app = dirname( __DIR__, 2 ) . '/app/Modules';
	require $app . '/Coupon/Coupon.php';
	require $app . '/Payment/FormPricing.php';
	require $app . '/Payment/ProductPricing.php';
	require $app . '/Payment/InvoicePricing.php';
	require $app . '/Payment/Payment.php';
	require $app . '/NativeForm/NativeForm.php';
	require $app . '/Gateway/Gateways/ManualPurchase/FreePurchase.php';

	// ── Saved forms ─────────────────────────────────────────────────────────

	$tier  = fn( $key, $amount, $type = 'One Time' ) => array(
		'key'                 => $key,
		'label'               => $key,
		'amount'              => $amount,
		'billing_type'        => $type,
		'billing_period'      => 'Monthly',
		'additional_charge'   => 0,
		'total_billing_cycle' => 0,
	);
	$tiers = array( $tier( 'basic', '100' ), $tier( 'second', '50' ), $tier( 'plan', '20', 'Subscription' ), $tier( 'free', '0' ) );

	$legacy = fn( $id, $custom, $status = 'publish' ) => (object) array(
		'id'       => $id,
		'status'   => $status,
		'amounts'  => $tiers,
		'settings' => array( 'allowCustomAmount' => $custom ),
		'fields'   => array(),
	);
	$block  = fn( $options, $custom = false, $status = 'publish' ) => (object) array(
		'post_type'    => 'smartpay_form',
		'post_status'  => $status,
		'post_content' => json_encode(
			array(
				array(
					'blockName'   => 'core/group',
					'innerBlocks' => array(
						array(
							'blockName'   => 'smartpay-form/pricing',
							'attrs'       => $custom ? array( 'allowCustomAmount' => true ) : array(),
							'innerBlocks' => array_map(
								fn( $option ) => array(
									'blockName' => 'smartpay-form/pricing-option',
									'attrs'     => $option,
								),
								$options
							),
						),
					),
				),
			)
		),
	);
	$empty  = fn( $status ) => (object) array(
		'post_type'    => 'smartpay_form',
		'post_status'  => $status,
		'post_content' => '[]',
	);
	$plain  = $empty( 'publish' );

	// Synced patterns: a post that holds only a reference, and a pattern post.
	$refers  = fn( $ref, $type = 'smartpay_form' ) => (object) array(
		'post_type'    => $type,
		'post_status'  => 'publish',
		'post_content' => json_encode(
			array(
				array(
					'blockName'   => 'core/block',
					'attrs'       => array( 'ref' => $ref ),
					'innerBlocks' => array(),
				),
			)
		),
	);
	$pattern = function ( $post ) {
		$post            = clone $post;
		$post->post_type = 'wp_block';
		return $post;
	};

	\SmartPay\Models\Form::$rows = array(
		1 => $legacy( 1, false ),
		2 => $legacy( 2, true ),
		3 => $legacy( 3, false, 'draft' ),
	);

	$posts = array(
		10 => $block( $tiers ),
		11 => $block( $tiers, true ),
		12 => $plain,
		13 => $plain,
		14 => $block( array( $tier( 'dup', '10' ), $tier( 'dup', '30' ), $tier( 'dup', '30', 'Subscription' ) ) ),
		15 => $plain,
		16 => $plain,
		17 => $block( $tiers ),
		18 => $block( $tiers, false, 'draft' ),
		19 => $block( $tiers, false, 'trash' ),
		20 => $empty( 'auto-draft' ),
		21 => $refers( 30 ),
		22 => $refers( 31 ),
		23 => $refers( 32 ),
		24 => $refers( 33 ),
		25 => $refers( 34 ),
		30 => $pattern( $block( $tiers ) ),
		31 => $pattern( $plain ),
		32 => $pattern( $block( $tiers, false, 'trash' ) ),
		33 => $refers( 33, 'wp_block' ), // Contains itself.
		34 => $refers( 30, 'wp_block' ), // A pattern inside a pattern.
	);

	$product = fn( $id, $price, $type = 'One Time', $status = 'publish', $parent_id = 0, $variations = array() ) => new \SmartPay\Models\Product(
		$id,
		$price,
		array(
			'billing_type'   => $type,
			'billing_period' => 'Monthly',
		),
		$variations,
		$status,
		$parent_id
	);

	$variation       = $product( 5, '100', 'One Time', 'publish', 4 );
	$draft_variation = $product( 8, '100', 'One Time', 'publish', 7 );

	\SmartPay\Models\Product::$rows = array(
		1 => $product( 1, '100' ),
		2 => $product( 2, '0' ),
		3 => $product( 3, '20', 'Subscription' ),
		4 => $product( 4, '0', 'One Time', 'publish', 0, array( $variation ) ),
		5 => $variation,
		6 => $product( 6, '100', 'One Time', 'draft' ),
		7 => $product( 7, '0', 'One Time', 'draft', 0, array( $draft_variation ) ),
		8 => $draft_variation, // Published, but its parent is a draft.
		9 => $product( 9, '0', 'One Time', 'draft' ),
	);

	$coupons_on = json_encode( array( 'enable_coupon' => true ) );
	$meta       = array(
		// Stale copy: the block says 100.
		10 => array(
			'_smartpay_amounts'  => json_encode( array( $tier( 'basic', '1' ) ) ),
			'_smartpay_settings' => $coupons_on,
		),
		12 => array( '_smartpay_amounts' => json_encode( $tiers ) ),
		15 => array( '_smartpay_amounts' => '[{"key":"basic' ), // Damaged.
		16 => array( '_smartpay_settings' => json_encode( array( 'allow_custom_amount' => true ) ) ),
	);

	$coupon = fn( $type, $amount, $expiry = null, $status = 'publish' ) => (object) array(
		'discount_type'   => $type,
		'discount_amount' => $amount,
		'expiry_date'     => $expiry,
		'status'          => $status,
	);

	\SmartPay\Models\Coupon::$rows = array(
		'TEN'   => $coupon( 'percent', '10' ),
		'FIVE'  => $coupon( 'fixed', '5.00' ),
		'ALL'   => $coupon( 'percent', '100' ),
		'OLD'   => $coupon( 'percent', '10', '2020-01-01 00:00:00' ),
		'DRAFT' => $coupon( 'percent', '10', null, 'draft' ),
	);

	// ── The request ─────────────────────────────────────────────────────────

	$_POST['data'] = json_decode( $argv[1], true );

	// A token posted outside `data`.
	if ( isset( $_POST['data']['test_outer_token'] ) ) {
		$_POST['smartpay_invoice_token'] = $_POST['data']['test_outer_token'];
	}

	// Call the free gateway directly, as if the checkout check was skipped.
	if ( isset( $_POST['data']['test_free_gateway'] ) ) {
		do_action( 'smartpay_free_ajax_process_payment', $_POST['data']['test_free_gateway'] );
		exit;
	}

	$checkout = new \SmartPay\Modules\Payment\Payment(
		new class() {
			public function addAction() {}
		}
	);
	$checkout->ajax_process_payment();
}
