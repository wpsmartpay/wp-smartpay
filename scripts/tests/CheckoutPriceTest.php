<?php
/**
 * Checkout must charge the saved price, whatever the browser posts.
 *
 * Run: npm test
 *
 * Forms used here are saved in checkout.php:
 * 1, 2, 3 = legacy; 10+ = CPT (`smartpay_form` posts).
 *
 * @package SmartPay
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutPriceTest extends TestCase {

	/** An error message, with nothing charged or completed. */
	private const REJECTED = 'REJECTED';

	private const CUSTOM = array( 'smartpay_is_custom_amount' => 'true' );

	/** Legacy, CPT with a Pricing block, CPT without a block. All fixed price. */
	private const FIXED_FORMS = array( 1, 10, 12 );

	/** The same three kinds, with custom amounts allowed. */
	private const CUSTOM_FORMS = array( 2, 11, 16 );

	#[DataProvider( 'tampered_fixed_prices' )]
	#[DataProvider( 'real_fixed_prices' )]
	public function test_fixed_price_form( string $expected, array $request ): void {
		$this->assert_checkout( $expected, $request );
	}

	public static function tampered_fixed_prices(): iterable {
		foreach ( self::FIXED_FORMS as $form ) {
			yield "form {$form}: amount 0" => array( self::REJECTED, self::pay( $form, 'basic', '0' ) );
			yield "form {$form}: amount 0.01" => array( self::REJECTED, self::pay( $form, 'basic', '0.01' ) );
			yield "form {$form}: negative amount" => array( self::REJECTED, self::pay( $form, 'basic', '-5' ) );
			yield "form {$form}: another tier's price" => array( self::REJECTED, self::pay( $form, 'basic', '50' ) );
			yield "form {$form}: forged custom flag" => array( self::REJECTED, self::pay( $form, 'basic', '0.01', self::CUSTOM ) );
			yield "form {$form}: forged custom flag, amount 0" => array( self::REJECTED, self::pay( $form, 'basic', '0', self::CUSTOM ) );
			yield "form {$form}: unknown key" => array( self::REJECTED, self::pay( $form, 'nope', '100' ) );
			yield "form {$form}: missing key" => array( self::REJECTED, self::pay( $form, '', '100' ) );
		}
	}

	public static function real_fixed_prices(): iterable {
		foreach ( self::FIXED_FORMS as $form ) {
			yield "form {$form}: saved price" => array( 'CHARGED 100 One Time', self::pay( $form, 'basic', '100' ) );
			yield "form {$form}: second one-time tier" => array( 'CHARGED 50 One Time', self::pay( $form, 'second', '50.00' ) );
			yield "form {$form}: forged one-time billing" => array( 'CHARGED 20 Subscription', self::pay( $form, 'plan', '20' ) );
			yield "form {$form}: forged subscription billing" => array( 'CHARGED 100 One Time', self::pay( $form, 'basic', '100', array( 'smartpay_form_billing_type' => 'Subscription' ) ) );
		}
	}

	#[DataProvider( 'custom_amounts' )]
	public function test_custom_amount_form( string $expected, array $request ): void {
		$this->assert_checkout( $expected, $request );
	}

	public static function custom_amounts(): iterable {
		foreach ( self::CUSTOM_FORMS as $form ) {
			yield "form {$form}: real custom amount" => array( 'CHARGED 12.35 One Time', self::pay( $form, 'basic', '12.345', self::CUSTOM ) );
			yield "form {$form}: custom amount 0" => array( self::REJECTED, self::pay( $form, 'basic', '0', self::CUSTOM ) );
			yield "form {$form}: endless custom amount" => array( self::REJECTED, self::pay( $form, 'basic', '1e999', self::CUSTOM ) );
			yield "form {$form}: amount 0 without the flag" => array( self::REJECTED, self::pay( $form, 'basic', '0' ) );
		}
	}

	#[DataProvider( 'free_forms' )]
	public function test_free_form( string $expected, array $request ): void {
		$this->assert_checkout( $expected, $request );
	}

	public static function free_forms(): iterable {
		foreach ( self::FIXED_FORMS as $form ) {
			yield "form {$form}: free tier" => array( 'COMPLETED 0', self::pay( $form, 'free', '0' ) );
			yield "form {$form}: paid tier sent to the free gateway" => array( self::REJECTED, self::pay( $form, 'basic', '100', array( 'smartpay_gateway' => 'free' ) ) );
		}
		yield 'CPT form with nothing saved' => array( 'COMPLETED 0', self::pay( 13, 'default', '0' ) );
		yield 'pattern without prices' => array( 'COMPLETED 0', self::pay( 22, 'default', '0' ) );
		yield 'pattern that contains itself' => array( 'COMPLETED 0', self::pay( 24, 'default', '0' ) );
	}

	/** The free gateway checks the saved price itself, even if checkout did not. */
	#[DataProvider( 'free_gateway_payments' )]
	public function test_free_gateway( string $expected, string $type, array $payment_data ): void {
		$this->assert_checkout(
			$expected,
			array(
				'test_free_gateway' => array(
					'payment_type' => $type,
					'amount'       => 0,
					'payment_data' => $payment_data,
				),
			)
		);
	}

	public static function free_gateway_payments(): iterable {
		foreach ( self::FIXED_FORMS as $form ) {
			$paid = array(
				'form_id'    => $form,
				'amount_key' => 'basic',
			);
			$free = array(
				'form_id'    => $form,
				'amount_key' => 'free',
			);
			yield "form {$form}: paid tier" => array( self::REJECTED, 'form_payment', $paid );
			yield "form {$form}: free tier" => array( 'COMPLETED 0', 'form_payment', $free );
			yield "form {$form}: custom amount" => array( self::REJECTED, 'form_payment', $free + array( 'is_custom_amount' => 'true' ) );
		}
		yield 'missing form' => array( self::REJECTED, 'form_payment', array() );
		yield 'unknown payment type' => array( self::REJECTED, 'other', array() );
	}

	#[DataProvider( 'saved_data_edge_cases' )]
	public function test_saved_data_edge_case( string $expected, array $request ): void {
		$this->assert_checkout( $expected, $request );
	}

	public static function saved_data_edge_cases(): iterable {
		yield 'stale meta price is ignored' => array( self::REJECTED, self::pay( 10, 'basic', '1' ) );
		yield 'damaged saved prices are not free' => array( self::REJECTED, self::pay( 15, 'default', '0' ) );
		yield 'shared key, first price' => array( 'CHARGED 10 One Time', self::pay( 14, 'dup', '10' ) );
		yield 'shared key, second price' => array( 'CHARGED 30 One Time', self::pay( 14, 'dup', '30' ) );
		yield 'shared key and price, by billing type' => array( 'CHARGED 30 Subscription', self::pay( 14, 'dup', '30', array( 'smartpay_form_billing_type' => 'Subscription' ) ) );
		yield 'missing form' => array( self::REJECTED, self::pay( 999, 'basic', '0' ) );
		yield 'unknown payment type' => array( self::REJECTED, self::pay( 10, 'free', '0', array( 'smartpay_payment_type' => 'other' ) ) );
		yield 'missing product' => array( self::REJECTED, self::pay( 10, 'free', '0', array( 'smartpay_payment_type' => 'product_purchase' ) ) );

		// Pricing inside a synced pattern, and a pattern inside a pattern.
		foreach ( array( 21, 25 ) as $form ) {
			yield "form {$form}: pattern prices, free default" => array( self::REJECTED, self::pay( $form, 'default', '0' ) );
			yield "form {$form}: pattern prices, amount 0" => array( self::REJECTED, self::pay( $form, 'basic', '0' ) );
			yield "form {$form}: pattern prices, saved price" => array( 'CHARGED 100 One Time', self::pay( $form, 'basic', '100' ) );
		}
		yield 'trashed pattern does not make the form free' => array( self::REJECTED, self::pay( 23, 'default', '0' ) );
	}

	#[DataProvider( 'unpublished_forms' )]
	public function test_unpublished_form( string $expected, array $request ): void {
		$this->assert_checkout( $expected, $request );
	}

	public static function unpublished_forms(): iterable {
		$admin = array( 'test_is_admin' => '1' );

		foreach ( array( 3, 18, 19 ) as $form ) {
			yield "form {$form}: visitor pays" => array( self::REJECTED, self::pay( $form, 'basic', '100' ) );
			yield "form {$form}: visitor takes free tier" => array( self::REJECTED, self::pay( $form, 'free', '0' ) );
		}
		yield 'empty auto-draft is not free' => array( self::REJECTED, self::pay( 20, 'default', '0' ) );
		yield 'legacy draft, admin test' => array( 'CHARGED 100 One Time', self::pay( 3, 'basic', '100', $admin ) );
		yield 'CPT draft, admin test' => array( 'CHARGED 100 One Time', self::pay( 18, 'basic', '100', $admin ) );
	}

	#[DataProvider( 'coupons' )]
	public function test_coupon( string $expected, array $request ): void {
		$this->assert_checkout( $expected, $request );
	}

	public static function coupons(): iterable {
		yield 'percent' => array( 'CHARGED 90 One Time', self::pay( 10, 'basic', '90', self::coupon( 'TEN' ) ) );
		yield 'fixed' => array( 'CHARGED 95 One Time', self::pay( 10, 'basic', '95', self::coupon( 'FIVE' ) ) );
		yield 'full price paid anyway' => array( 'CHARGED 100 One Time', self::pay( 10, 'basic', '100', self::coupon( 'TEN' ) ) );
		yield '100%' => array( 'COMPLETED 0', self::pay( 10, 'basic', '0', self::coupon( 'ALL' ) ) );
		yield 'lower amount than the discount' => array( self::REJECTED, self::pay( 10, 'basic', '1', self::coupon( 'TEN' ) ) );
		yield 'discount without a coupon' => array( self::REJECTED, self::pay( 10, 'basic', '90' ) );
		yield 'unknown' => array( self::REJECTED, self::pay( 10, 'basic', '90', self::coupon( 'NOPE' ) ) );
		yield 'expired' => array( self::REJECTED, self::pay( 10, 'basic', '90', self::coupon( 'OLD' ) ) );
		yield 'draft' => array( self::REJECTED, self::pay( 10, 'basic', '90', self::coupon( 'DRAFT' ) ) );
		yield 'coupons off for the form' => array( self::REJECTED, self::pay( 17, 'basic', '0', self::coupon( 'ALL' ) ) );
	}

	#[DataProvider( 'products' )]
	public function test_product( string $expected, array $request ): void {
		$this->assert_checkout( $expected, $request );
	}

	public static function products(): iterable {
		yield 'saved price' => array( 'CHARGED 100 One Time', self::buy( 1, '100' ) );
		yield 'amount 0.01' => array( self::REJECTED, self::buy( 1, '0.01' ) );
		yield 'amount 0' => array( self::REJECTED, self::buy( 1, '0' ) );
		yield 'negative amount' => array( self::REJECTED, self::buy( 1, '-5' ) );
		yield 'free' => array( 'COMPLETED 0', self::buy( 2, '0' ) );
		yield 'forged one-time billing' => array( 'CHARGED 20 Subscription', self::buy( 3, '20' ) );
		yield 'parent instead of a variation' => array( self::REJECTED, self::buy( 4, '0' ) );
		yield 'missing' => array( self::REJECTED, self::buy( 999, '0' ) );
		yield 'coupon' => array( 'CHARGED 90 One Time', self::buy( 1, '90', self::coupon( 'TEN' ) ) );
		yield 'coupon with a lower amount' => array( self::REJECTED, self::buy( 1, '1', self::coupon( 'TEN' ) ) );
		yield 'expired coupon' => array( self::REJECTED, self::buy( 1, '90', self::coupon( 'OLD' ) ) );
		yield 'coupons off' => array( self::REJECTED, self::buy( 1, '90', self::coupon( 'TEN' ) + array( 'test_coupons_off' => '1' ) ) );
		yield '100% coupon' => array( 'COMPLETED 0', self::buy( 1, '0', self::coupon( 'ALL' ) ) );
		yield '100% coupon, coupons off' => array( self::REJECTED, self::buy( 1, '0', self::coupon( 'ALL' ) + array( 'test_coupons_off' => '1' ) ) );
		yield 'amount 0 with a 10% coupon' => array( self::REJECTED, self::buy( 1, '0', self::coupon( 'TEN' ) ) );
		yield 'variation' => array( 'CHARGED 100 One Time', self::buy( 5, '100' ) );
		yield 'draft' => array( self::REJECTED, self::buy( 6, '100' ) );
		yield 'variation of a draft' => array( self::REJECTED, self::buy( 8, '100' ) );
		yield 'free draft' => array( self::REJECTED, self::buy( 9, '0' ) );
		yield 'draft, admin test' => array( 'CHARGED 100 One Time', self::buy( 6, '100', array( 'test_is_admin' => '1' ) ) );
	}

	#[DataProvider( 'invoices' )]
	public function test_invoice( string $expected, array $request ): void {
		$this->assert_checkout( $expected, $request );
	}

	public static function invoices(): iterable {
		foreach ( array_merge( self::FIXED_FORMS, self::CUSTOM_FORMS ) as $form ) {
			yield "form {$form}: invoice amount" => array( 'CHARGED 250 One Time', self::pay( $form, 'basic', '250', self::invoice( 'INV250' ) ) );
			yield "form {$form}: cheaper tier" => array( self::REJECTED, self::pay( $form, 'second', '50', self::invoice( 'INV250' ) ) );
			yield "form {$form}: free tier" => array( self::REJECTED, self::pay( $form, 'free', '0', self::invoice( 'INV250' ) ) );
			yield "form {$form}: custom amount" => array( self::REJECTED, self::pay( $form, '', '1', self::invoice( 'INV250' ) + self::CUSTOM ) );
			yield "form {$form}: free gateway" => array( self::REJECTED, self::pay( $form, 'free', '250', self::invoice( 'INV250' ) + array( 'smartpay_gateway' => 'free' ) ) );
		}
		foreach ( array( '0', '0.01', '249.99' ) as $amount ) {
			yield "amount {$amount}" => array( self::REJECTED, self::pay( 10, 'basic', $amount, self::invoice( 'INV250' ) ) );
		}
		// The payment goes through as a normal one; the token is dropped.
		$outer = array( 'test_outer_token' => 'INV250' );
		yield 'token outside data, free tier' => array( 'COMPLETED 0', self::pay( 10, 'free', '0', $outer ) );
		yield 'token outside data, paid tier' => array( 'CHARGED 50 One Time', self::pay( 10, 'second', '50', $outer ) );
		yield 'token outside data, free product' => array( 'COMPLETED 0', self::buy( 2, '0', $outer ) );
		yield 'invoice amount without a token' => array( self::REJECTED, self::pay( 10, 'basic', '250' ) );
		yield 'unknown token' => array( self::REJECTED, self::pay( 10, 'basic', '100', self::invoice( 'NOPE' ) ) );
		yield 'already paid' => array( self::REJECTED, self::pay( 10, 'basic', '250', self::invoice( 'INVPAID' ) ) );
		yield 'zero invoice' => array( self::REJECTED, self::pay( 10, 'free', '0', self::invoice( 'INVZERO' ) ) );
		yield '100% coupon' => array( self::REJECTED, self::pay( 10, 'basic', '0', self::invoice( 'INV250' ) + self::coupon( 'ALL' ) ) );
		yield 'recurring' => array( 'CHARGED 30 Subscription', self::pay( 10, 'basic', '30', self::invoice( 'INVPLAN' ) ) );
		yield 'token on a free product' => array( self::REJECTED, self::buy( 2, '0', self::invoice( 'INV250' ) ) );
		yield 'missing form' => array( self::REJECTED, self::pay( 999, 'basic', '250', self::invoice( 'INV250' ) ) );
	}

	/** Posted data for a form payment. */
	private static function pay( int $form, string $key, string $amount, array $extra = array() ): array {
		return array_merge(
			array(
				'smartpay_action'            => 'smartpay_process_payment',
				'smartpay_process_payment'   => 'ok',
				'smartpay_payment_type'      => 'form_payment',
				'smartpay_gateway'           => 'paypal',
				'smartpay_email'             => 'buyer@example.com',
				'smartpay_form_id'           => (string) $form,
				'smartpay_amount'            => $amount,
				'smartpay_amount_key'        => $key,
				'smartpay_is_custom_amount'  => 'false',
				'smartpay_form_billing_type' => 'One Time',
			),
			$extra
		);
	}

	/** Posted data for a product purchase. */
	private static function buy( int $product, string $price, array $extra = array() ): array {
		return self::pay(
			0,
			'',
			'0',
			array_merge(
				array(
					'smartpay_payment_type'         => 'product_purchase',
					'smartpay_product_id'           => (string) $product,
					'smartpay_product_price'        => $price,
					'smartpay_product_billing_type' => 'One Time',
				),
				$extra
			)
		);
	}

	private static function coupon( string $code ): array {
		return array( 'smartpay_coupon_code' => $code );
	}

	private static function invoice( string $token ): array {
		return array( 'smartpay_invoice_token' => $token );
	}

	/** Send one request through the real checkout code and check the outcome. */
	private function assert_checkout( string $expected, array $request ): void {
		$command = array( PHP_BINARY, __DIR__ . '/checkout.php', json_encode( $request ) );
		$output  = (string) shell_exec( implode( ' ', array_map( 'escapeshellarg', $command ) ) );

		if ( self::REJECTED === $expected ) {
			$this->assertNotSame( '', $output );
			$this->assertDoesNotMatchRegularExpression( '/COMPLETED|CHARGED|Warning|Fatal/', $output );
			return;
		}

		$this->assertSame( $expected, $output );
	}
}
