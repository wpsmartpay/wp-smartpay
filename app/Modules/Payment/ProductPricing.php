<?php
/**
 * Server-side price check for product purchases.
 *
 * @package SmartPay
 */

namespace SmartPay\Modules\Payment;

defined( 'ABSPATH' ) || exit;

use SmartPay\Models\Payment as PaymentModel;
use SmartPay\Models\Product;
use SmartPay\Modules\Coupon\Coupon;

/**
 * Resolves what a product purchase costs from the saved product or variation.
 */
final class ProductPricing {

	/**
	 * Replace the posted price and billing fields with the product's saved values.
	 *
	 * @param array $posted Posted payment data.
	 * @return array|\WP_Error Clean data, or an error when it does not match the product.
	 */
	public static function apply( array $posted ) {
		$product_id = $posted['smartpay_product_id'] ?? 0;
		$product_id = is_scalar( $product_id ) ? absint( $product_id ) : 0;
		$product    = self::find( $product_id );
		if ( ! $product ) {
			return new \WP_Error( 'smartpay_product_not_found', __( 'This product is not available.', 'smartpay' ) );
		}

		// The variations are what is for sale; the parent's own price can be 0.
		if ( count( $product->variations ) ) {
			return new \WP_Error( 'smartpay_variation_required', __( 'Please choose a product option.', 'smartpay' ) );
		}

		$amount = FormPricing::money( $posted['smartpay_product_price'] ?? 0 );
		$price  = FormPricing::money( $product->sale_price ?? 0 );
		$code   = '';

		if ( null !== $amount && null !== $price && ! FormPricing::same( $amount, $price ) ) {
			$code   = $posted['smartpay_coupon_code'] ?? '';
			$code   = is_string( $code ) ? sanitize_text_field( wp_unslash( $code ) ) : '';
			$coupon = '' !== $code && smartpay_get_option( 'coupon_settings_for_product' ) ? Coupon::findUsable( $code ) : null;
			$price  = $coupon && ! is_wp_error( $coupon ) ? Coupon::discount( $coupon, $price )['price'] : null;
		}

		if ( null === $amount || null === $price || $price < 0 || ! FormPricing::same( $amount, $price ) ) {
			return new \WP_Error( 'smartpay_price_mismatch', __( 'The price does not match this product. Please refresh the page and try again.', 'smartpay' ) );
		}

		$billing_type = $product->extra['billing_type'] ?? PaymentModel::BILLING_TYPE_ONE_TIME;

		$posted['smartpay_product_id']           = $product_id;
		$posted['smartpay_product_price']        = $price;
		$posted['smartpay_coupon_code']          = $code;
		$posted['smartpay_product_billing_type'] = $billing_type;

		unset( $posted['smartpay_product_billing_period'] );
		if ( PaymentModel::BILLING_TYPE_SUBSCRIPTION === $billing_type ) {
			$posted['smartpay_product_billing_period'] = $product->extra['billing_period'] ?? PaymentModel::BILLING_PERIOD_MONTHLY;
		}

		return $posted;
	}

	/**
	 * Find a product or variation the current user may buy.
	 *
	 * A draft, or a variation of a draft, can only be bought by an admin testing it.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return Product|null
	 */
	public static function find( int $product_id ) {
		$product = $product_id > 0 ? Product::where( 'id', $product_id )->first() : null;
		if ( ! $product || current_user_can( 'manage_options' ) ) {
			return $product ? $product : null;
		}

		$parent_id = (int) $product->parent_id;
		$parent    = $parent_id ? Product::where( 'id', $parent_id )->first() : null;

		return $product->isPurchasable() && ( ! $parent || $parent->isPurchasable() ) ? $product : null;
	}

	/**
	 * Whether a prepared product payment is really free: the saved price is 0,
	 * or a verified coupon brings it to 0.
	 *
	 * @param array $payment_data The payment's `payment_data`.
	 * @return bool
	 */
	public static function is_free( array $payment_data ): bool {
		return ! is_wp_error(
			self::apply(
				array(
					'smartpay_product_id'    => $payment_data['product_id'] ?? 0,
					'smartpay_product_price' => 0,
					'smartpay_coupon_code'   => $payment_data['coupon_code'] ?? '',
				)
			)
		);
	}
}
