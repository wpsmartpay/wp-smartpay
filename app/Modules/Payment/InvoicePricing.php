<?php
/**
 * Server-side price check for invoice payments.
 *
 * @package SmartPay
 */

namespace SmartPay\Modules\Payment;

defined( 'ABSPATH' ) || exit;

use SmartPay\Models\Payment as PaymentModel;

/**
 * An invoice is paid through a form, but costs what the invoice says.
 *
 * Invoices live in an add-on, which supplies them with the
 * `smartpay_checkout_invoice` filter.
 */
final class InvoicePricing {

	/**
	 * Replace the posted price fields with the invoice's saved values.
	 *
	 * @param array $posted Posted payment data.
	 * @return array|\WP_Error|null Clean data, an error, or null when this is not an invoice payment.
	 */
	public static function apply( array $posted ) {
		$token = $posted['smartpay_invoice_token'] ?? '';
		$token = is_string( $token ) ? sanitize_text_field( wp_unslash( $token ) ) : '';

		/**
		 * Filters the invoice a checkout request pays.
		 *
		 * @param array|\WP_Error|null $invoice { amount: float, billing_type?: string, billing_period?: string },
		 *                                      an error when it can't be paid, or null when there is no invoice.
		 * @param string               $token   Posted invoice token, or an empty string.
		 * @param array                $posted  Posted payment data. Not verified yet.
		 */
		$invoice = apply_filters( 'smartpay_checkout_invoice', null, $token, $posted );
		if ( is_wp_error( $invoice ) ) {
			return $invoice;
		}
		if ( null === $invoice && '' === $token ) {
			return null;
		}

		// A token nobody recognises is rejected, never charged at a form price.
		$price = is_array( $invoice ) ? FormPricing::money( $invoice['amount'] ?? null ) : null;
		if ( null === $price || $price <= 0 ) {
			return new \WP_Error( 'smartpay_invoice_not_found', __( 'This invoice is not available.', 'smartpay' ) );
		}

		$form_id = $posted['smartpay_form_id'] ?? 0;
		$form_id = is_scalar( $form_id ) ? absint( $form_id ) : 0;
		if ( PaymentModel::FORM_PAYMENT !== ( $posted['smartpay_payment_type'] ?? '' ) || null === FormPricing::load( $form_id ) ) {
			return new \WP_Error( 'smartpay_form_not_found', __( 'This form is not available.', 'smartpay' ) );
		}

		$amount = FormPricing::money( $posted['smartpay_amount'] ?? null );
		if ( null === $amount || ! FormPricing::same( $amount, $price ) ) {
			return new \WP_Error( 'smartpay_price_mismatch', __( 'The price does not match this invoice. Please refresh the page and try again.', 'smartpay' ) );
		}

		$billing_type = $invoice['billing_type'] ?? PaymentModel::BILLING_TYPE_ONE_TIME;

		$posted['smartpay_invoice_token']     = $token;
		$posted['smartpay_form_id']           = $form_id;
		$posted['smartpay_amount']            = $price;
		$posted['smartpay_amount_key']        = '';
		$posted['smartpay_is_custom_amount']  = 'false';
		$posted['smartpay_coupon_code']       = '';
		$posted['smartpay_form_billing_type'] = $billing_type;

		unset( $posted['smartpay_form_billing_period'] );
		if ( PaymentModel::BILLING_TYPE_SUBSCRIPTION === $billing_type ) {
			$posted['smartpay_form_billing_period'] = $invoice['billing_period'] ?? PaymentModel::BILLING_PERIOD_MONTHLY;
		}

		return $posted;
	}
}
