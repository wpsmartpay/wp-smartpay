<?php
/**
 * Self-check for form and product prices. Dev only (scripts/ is in .distignore).
 *
 * Runs the real checkout code (Payment, NativeForm, FreePurchase, FormPricing,
 * ProductPricing, Coupon) against small WordPress stand-ins, so it needs no site.
 *
 * Run: npm test  (or: php scripts/form-pricing-check.php)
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
	if ( 'cli' !== PHP_SAPI ) {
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
		if ( 'smartpay_prepare_payment_data' === $hook ) {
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

	$app = dirname( __DIR__ ) . '/app/Modules';
	require $app . '/Coupon/Coupon.php';
	require $app . '/Payment/FormPricing.php';
	require $app . '/Payment/ProductPricing.php';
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

	$product = fn( $price, $type = 'One Time', $variations = array() ) => (object) array(
		'id'         => 1,
		'price'      => $price,
		'sale_price' => $price,
		'extra'      => array(
			'billing_type'   => $type,
			'billing_period' => 'Monthly',
		),
		'variations' => $variations,
	);

	\SmartPay\Models\Product::$rows = array(
		1 => $product( '100' ),
		2 => $product( '0' ),
		3 => $product( '20', 'Subscription' ),
		4 => $product( '0', 'One Time', array( $product( '100' ) ) ),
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

	// ── One checkout request, in its own process because checkout calls die() ──

	if ( isset( $argv[1] ) ) {
		$_POST['data'] = json_decode( $argv[1], true );
		$checkout      = new \SmartPay\Modules\Payment\Payment(
			new class() {
				public function addAction() {}
			}
		);
		$checkout->ajax_process_payment();
		exit;
	}

	$pay = function ( $form, $key, $amount, $extra = array() ) {
		$data = array_merge(
			array(
				'smartpay_action'            => 'smartpay_process_payment',
				'smartpay_process_payment'   => 'ok',
				'smartpay_payment_type'      => 'form_payment',
				'smartpay_gateway'           => 'paypal',
				'smartpay_email'             => 'buyer@example.com',
				'smartpay_form_id'           => (string) $form,
				'smartpay_amount'            => (string) $amount,
				'smartpay_amount_key'        => $key,
				'smartpay_is_custom_amount'  => 'false',
				'smartpay_form_billing_type' => 'One Time',
			),
			$extra
		);

		return (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( json_encode( $data ) ) );
	};

	$failed = 0;
	$count  = 0;
	$expect = function ( $name, $expected, $output ) use ( &$failed, &$count ) {
		++$count;
		// 'REJECTED' = an error message, with nothing charged or completed.
		$ok = 'REJECTED' === $expected
			? '' !== $output && ! preg_match( '/COMPLETED|CHARGED|Warning|Fatal/', $output )
			: $expected === $output;
		if ( ! $ok ) {
			++$failed;
			echo "FAIL: {$name}\n  expected: {$expected}\n  got: {$output}\n";
		}
	};

	$custom = array( 'smartpay_is_custom_amount' => 'true' );
	$code   = fn( $value ) => array( 'smartpay_coupon_code' => $value );

	// ── Every kind of form: legacy, native block, native without a block ────

	foreach ( array( 1, 10, 12 ) as $form ) {
		$expect( "form {$form}: amount 0", 'REJECTED', $pay( $form, 'basic', '0' ) );
		$expect( "form {$form}: amount 0.01", 'REJECTED', $pay( $form, 'basic', '0.01' ) );
		$expect( "form {$form}: negative amount", 'REJECTED', $pay( $form, 'basic', '-5' ) );
		$expect( "form {$form}: another tier's price", 'REJECTED', $pay( $form, 'basic', '50' ) );
		$expect( "form {$form}: forged custom flag", 'REJECTED', $pay( $form, 'basic', '0.01', $custom ) );
		$expect( "form {$form}: forged custom flag, amount 0", 'REJECTED', $pay( $form, 'basic', '0', $custom ) );
		$expect( "form {$form}: unknown key", 'REJECTED', $pay( $form, 'nope', '100' ) );
		$expect( "form {$form}: missing key", 'REJECTED', $pay( $form, '', '100' ) );
		$expect( "form {$form}: saved price", 'CHARGED 100 One Time', $pay( $form, 'basic', '100' ) );
		$expect( "form {$form}: second one-time tier", 'CHARGED 50 One Time', $pay( $form, 'second', '50.00' ) );
		$expect( "form {$form}: free tier", 'COMPLETED 0', $pay( $form, 'free', '0' ) );
		$expect( "form {$form}: forged one-time billing", 'CHARGED 20 Subscription', $pay( $form, 'plan', '20' ) );
		$expect( "form {$form}: forged subscription billing", 'CHARGED 100 One Time', $pay( $form, 'basic', '100', array( 'smartpay_form_billing_type' => 'Subscription' ) ) );
	}

	// ── Custom amounts ──────────────────────────────────────────────────────

	foreach ( array( 2, 11, 16 ) as $form ) {
		$expect( "form {$form}: real custom amount", 'CHARGED 12.35 One Time', $pay( $form, 'basic', '12.345', $custom ) );
		$expect( "form {$form}: custom amount 0", 'REJECTED', $pay( $form, 'basic', '0', $custom ) );
		$expect( "form {$form}: endless custom amount", 'REJECTED', $pay( $form, 'basic', '1e999', $custom ) );
		$expect( "form {$form}: amount 0 without the flag", 'REJECTED', $pay( $form, 'basic', '0' ) );
	}

	// ── Saved data edge cases ───────────────────────────────────────────────

	$expect( 'stale meta price is ignored', 'REJECTED', $pay( 10, 'basic', '1' ) );
	$expect( 'native form with nothing saved is free', 'COMPLETED 0', $pay( 13, 'default', '0' ) );
	$expect( 'damaged saved prices are not free', 'REJECTED', $pay( 15, 'default', '0' ) );
	$expect( 'shared key, first price', 'CHARGED 10 One Time', $pay( 14, 'dup', '10' ) );
	$expect( 'shared key, second price', 'CHARGED 30 One Time', $pay( 14, 'dup', '30' ) );
	$expect( 'shared key and price, by billing type', 'CHARGED 30 Subscription', $pay( 14, 'dup', '30', array( 'smartpay_form_billing_type' => 'Subscription' ) ) );
	$expect( 'missing form', 'REJECTED', $pay( 999, 'basic', '0' ) );
	$expect( 'unknown payment type', 'REJECTED', $pay( 10, 'free', '0', array( 'smartpay_payment_type' => 'other' ) ) );
	$expect( 'missing product', 'REJECTED', $pay( 10, 'free', '0', array( 'smartpay_payment_type' => 'product_purchase' ) ) );

	// ── Pricing inside a synced pattern ─────────────────────────────────────

	foreach ( array( 21, 25 ) as $form ) {
		$expect( "form {$form}: pattern prices, free default", 'REJECTED', $pay( $form, 'default', '0' ) );
		$expect( "form {$form}: pattern prices, amount 0", 'REJECTED', $pay( $form, 'basic', '0' ) );
		$expect( "form {$form}: pattern prices, saved price", 'CHARGED 100 One Time', $pay( $form, 'basic', '100' ) );
	}
	$expect( 'pattern without prices is free', 'COMPLETED 0', $pay( 22, 'default', '0' ) );
	$expect( 'trashed pattern does not make the form free', 'REJECTED', $pay( 23, 'default', '0' ) );
	$expect( 'pattern that contains itself', 'COMPLETED 0', $pay( 24, 'default', '0' ) );

	// ── Products ────────────────────────────────────────────────────────────

	$buy = fn( $id, $price, $extra = array() ) => $pay(
		0,
		'',
		'0',
		array_merge(
			array(
				'smartpay_payment_type'         => 'product_purchase',
				'smartpay_product_id'           => (string) $id,
				'smartpay_product_price'        => (string) $price,
				'smartpay_product_billing_type' => 'One Time',
			),
			$extra
		)
	);

	$expect( 'product: saved price', 'CHARGED 100 One Time', $buy( 1, '100' ) );
	$expect( 'product: amount 0.01', 'REJECTED', $buy( 1, '0.01' ) );
	$expect( 'product: amount 0', 'REJECTED', $buy( 1, '0' ) );
	$expect( 'product: negative amount', 'REJECTED', $buy( 1, '-5' ) );
	$expect( 'product: free', 'COMPLETED 0', $buy( 2, '0' ) );
	$expect( 'product: forged one-time billing', 'CHARGED 20 Subscription', $buy( 3, '20' ) );
	$expect( 'product: parent instead of a variation', 'REJECTED', $buy( 4, '0' ) );
	$expect( 'product: missing', 'REJECTED', $buy( 999, '0' ) );
	$expect( 'product: coupon', 'CHARGED 90 One Time', $buy( 1, '90', $code( 'TEN' ) ) );
	$expect( 'product: coupon with a lower amount', 'REJECTED', $buy( 1, '1', $code( 'TEN' ) ) );
	$expect( 'product: expired coupon', 'REJECTED', $buy( 1, '90', $code( 'OLD' ) ) );
	$expect( 'product: coupons off', 'REJECTED', $buy( 1, '90', $code( 'TEN' ) + array( 'test_coupons_off' => '1' ) ) );

	// ── Unpublished forms ───────────────────────────────────────────────────

	$admin = array( 'test_is_admin' => '1' );
	foreach ( array( 3, 18, 19 ) as $form ) {
		$expect( "form {$form}: unpublished, visitor pays", 'REJECTED', $pay( $form, 'basic', '100' ) );
		$expect( "form {$form}: unpublished, visitor takes free tier", 'REJECTED', $pay( $form, 'free', '0' ) );
	}
	$expect( 'empty auto-draft is not free', 'REJECTED', $pay( 20, 'default', '0' ) );
	$expect( 'legacy draft, admin test', 'CHARGED 100 One Time', $pay( 3, 'basic', '100', $admin ) );
	$expect( 'native draft, admin test', 'CHARGED 100 One Time', $pay( 18, 'basic', '100', $admin ) );

	// ── Coupons ─────────────────────────────────────────────────────────────

	$expect( 'percent coupon', 'CHARGED 90 One Time', $pay( 10, 'basic', '90', $code( 'TEN' ) ) );
	$expect( 'fixed coupon', 'CHARGED 95 One Time', $pay( 10, 'basic', '95', $code( 'FIVE' ) ) );
	$expect( 'coupon posted, full price paid', 'CHARGED 100 One Time', $pay( 10, 'basic', '100', $code( 'TEN' ) ) );
	$expect( '100% coupon', 'COMPLETED 0', $pay( 10, 'basic', '0', $code( 'ALL' ) ) );
	$expect( 'coupon with a lower amount', 'REJECTED', $pay( 10, 'basic', '1', $code( 'TEN' ) ) );
	$expect( 'discount without a coupon', 'REJECTED', $pay( 10, 'basic', '90' ) );
	$expect( 'unknown coupon', 'REJECTED', $pay( 10, 'basic', '90', $code( 'NOPE' ) ) );
	$expect( 'expired coupon', 'REJECTED', $pay( 10, 'basic', '90', $code( 'OLD' ) ) );
	$expect( 'draft coupon', 'REJECTED', $pay( 10, 'basic', '90', $code( 'DRAFT' ) ) );
	$expect( 'coupons off for the form', 'REJECTED', $pay( 17, 'basic', '0', $code( 'ALL' ) ) );

	echo $failed ? "{$failed} of {$count} checks failed\n" : "OK ({$count} checks)\n";
	exit( $failed ? 1 : 0 );
}
