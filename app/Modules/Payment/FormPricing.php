<?php
/**
 * Server-side price check for form payments.
 *
 * @package SmartPay
 */

namespace SmartPay\Modules\Payment;

defined( 'ABSPATH' ) || exit;

use SmartPay\Models\Form;
use SmartPay\Models\Payment as PaymentModel;
use SmartPay\Modules\Coupon\Coupon;

/**
 * Resolves what a form payment costs from the form's saved settings.
 *
 * The browser posts an amount, a tier key and a custom-amount flag. None of
 * them is trusted: they only have to agree with what the form has saved.
 */
final class FormPricing {

	/**
	 * Replace the posted price fields with the form's saved values.
	 *
	 * @param array $posted Posted payment data.
	 * @return array|\WP_Error Clean data, or an error when it does not match the form.
	 */
	public static function apply( array $posted ) {
		$form_id = absint( is_scalar( $posted['smartpay_form_id'] ?? 0 ) ? $posted['smartpay_form_id'] ?? 0 : 0 );
		$pricing = self::load( $form_id );
		if ( null === $pricing ) {
			return new \WP_Error( 'smartpay_form_not_found', __( 'This form is not available.', 'smartpay' ) );
		}

		$amount                     = self::money( $posted['smartpay_amount'] ?? 0 );
		$posted['smartpay_form_id'] = $form_id;

		// Posted as the string "true"/"false"; "false" is truthy in PHP.
		if ( filter_var( $posted['smartpay_is_custom_amount'] ?? false, FILTER_VALIDATE_BOOLEAN ) ) {
			if ( ! $pricing['custom'] ) {
				return new \WP_Error( 'smartpay_custom_amount_not_allowed', __( 'This form does not accept custom amounts.', 'smartpay' ) );
			}
			if ( null === $amount || $amount <= 0 ) {
				return self::amount_required();
			}

			// The billing type and period are checked by NativeForm::guard_custom_billing().
			$posted['smartpay_amount']           = $amount;
			$posted['smartpay_amount_key']       = '';
			$posted['smartpay_is_custom_amount'] = 'true';
			$posted['smartpay_coupon_code']      = '';

			return $posted;
		}

		if ( ! $pricing['tiers'] && $pricing['custom'] ) {
			return self::amount_required();
		}

		$match = null === $amount ? null : self::match_tier( $pricing, $posted, $amount );
		if ( null === $match ) {
			return new \WP_Error( 'smartpay_price_mismatch', __( 'The price does not match this form. Please refresh the page and try again.', 'smartpay' ) );
		}

		$tier         = $match['tier'];
		$billing_type = $tier['billing_type'] ?? PaymentModel::BILLING_TYPE_ONE_TIME;

		$posted['smartpay_amount']            = $match['price'];
		$posted['smartpay_amount_key']        = (string) ( $tier['key'] ?? '' );
		$posted['smartpay_is_custom_amount']  = 'false';
		$posted['smartpay_coupon_code']       = $match['coupon'];
		$posted['smartpay_form_billing_type'] = $billing_type;

		unset( $posted['smartpay_form_billing_period'] );
		if ( PaymentModel::BILLING_TYPE_SUBSCRIPTION === $billing_type ) {
			$posted['smartpay_form_billing_period'] = $tier['billing_period'] ?? PaymentModel::BILLING_PERIOD_MONTHLY;
		}

		return $posted;
	}

	/**
	 * Whether a prepared form payment is really free: its saved tier costs 0, or
	 * a verified coupon brings it to 0.
	 *
	 * @param array $payment_data The payment's `payment_data`.
	 * @return bool
	 */
	public static function is_free( array $payment_data ): bool {
		if ( filter_var( $payment_data['is_custom_amount'] ?? false, FILTER_VALIDATE_BOOLEAN ) ) {
			return false;
		}

		// An amount of 0 is only accepted when the saved price is 0.
		return ! is_wp_error(
			self::apply(
				array(
					'smartpay_form_id'           => $payment_data['form_id'] ?? 0,
					'smartpay_amount'            => 0,
					'smartpay_amount_key'        => $payment_data['amount_key'] ?? '',
					'smartpay_coupon_code'       => $payment_data['coupon_code'] ?? '',
					'smartpay_form_billing_type' => $payment_data['billing_type'] ?? '',
				)
			)
		);
	}

	/**
	 * Load a form's saved pricing. Native forms win over a legacy form with the same ID.
	 *
	 * @param int $form_id Form ID.
	 * @return array|null { tiers: array[], custom: bool, coupons: bool }, or null when the visitor can't use this form.
	 */
	public static function load( int $form_id ): ?array {
		if ( $form_id <= 0 ) {
			return null;
		}

		// Coupon::smartpayCouponPaymentForm() shows the coupon box from this same meta, for both form types.
		$settings = self::decode( get_post_meta( $form_id, '_smartpay_settings', true ) ) ?? array();
		$coupons  = ! empty( $settings['enable_coupon'] );
		$post     = get_post( $form_id );

		if ( $post && 'smartpay_form' === $post->post_type ) {
			// Unpublished forms can only be paid by people who may preview them.
			if ( 'publish' !== $post->post_status && ! current_user_can( 'read_post', $form_id ) ) {
				return null;
			}

			// The block is what the visitor sees; the meta copy can be stale.
			$block = self::pricing_block( (string) $post->post_content );
			if ( null !== $block ) {
				return array(
					'tiers'   => self::block_tiers( $block ),
					'custom'  => ! empty( $block['attrs']['allowCustomAmount'] ),
					'coupons' => $coupons,
				);
			}

			$custom = ! empty( $settings['allow_custom_amount'] );
			$tiers  = self::decode( get_post_meta( $form_id, '_smartpay_amounts', true ) );
			if ( array() === $tiers && ! $custom ) {
				// The form template shows this free tier when nothing is saved.
				$tiers = array(
					array(
						'key'    => 'default',
						'amount' => 0,
					),
				);
			}

			return array(
				'tiers'   => array_filter( $tiers ?? array(), 'is_array' ),
				'custom'  => $custom,
				'coupons' => $coupons,
			);
		}

		$form = Form::where( 'id', $form_id )->first();
		if ( ! $form || ( Form::DRAFT === $form->status && ! current_user_can( 'manage_options' ) ) ) {
			return null;
		}

		return array(
			'tiers'   => array_filter( (array) $form->amounts, 'is_array' ),
			'custom'  => ! empty( ( (array) $form->settings )['allowCustomAmount'] ),
			'coupons' => $coupons,
		);
	}

	/**
	 * Find a form's Pricing block, also inside synced patterns.
	 *
	 * @param string $content Form post content.
	 * @return array|null Parsed `smartpay-form/pricing` block, or null when there is none.
	 */
	public static function pricing_block( string $content ): ?array {
		return self::find_pricing( parse_blocks( $content ), array() );
	}

	/**
	 * Depth-first search for the Pricing block, following `core/block` references.
	 *
	 * An unpublished pattern counts too: it shows no prices, but a paid form
	 * must not turn into a free one because its pattern was trashed.
	 *
	 * @param array $blocks Parsed blocks.
	 * @param int[] $seen   Patterns being expanded, so a pattern can't loop into itself.
	 * @return array|null
	 */
	private static function find_pricing( array $blocks, array $seen ): ?array {
		foreach ( $blocks as $block ) {
			$name = $block['blockName'] ?? '';
			if ( 'smartpay-form/pricing' === $name ) {
				return $block;
			}

			$inner = (array) ( $block['innerBlocks'] ?? array() );
			$path  = $seen;
			if ( 'core/block' === $name ) {
				$ref     = absint( $block['attrs']['ref'] ?? 0 );
				$pattern = $ref && ! in_array( $ref, $seen, true ) ? get_post( $ref ) : null;
				$inner   = $pattern && 'wp_block' === $pattern->post_type ? parse_blocks( (string) $pattern->post_content ) : array();
				$path[]  = $ref;
			}

			$found = self::find_pricing( $inner, $path );
			if ( null !== $found ) {
				return $found;
			}
		}

		return null;
	}

	/**
	 * Read the options of a parsed Pricing block. A missing key stays empty.
	 *
	 * @param array $pricing Parsed `smartpay-form/pricing` block.
	 * @return array[]
	 */
	public static function block_tiers( array $pricing ): array {
		$pro   = function_exists( 'smartpay_is_pro_active' ) && smartpay_is_pro_active();
		$tiers = array();

		foreach ( (array) ( $pricing['innerBlocks'] ?? array() ) as $child ) {
			if ( ! is_array( $child ) || 'smartpay-form/pricing-option' !== ( $child['blockName'] ?? '' ) ) {
				continue;
			}
			$item = isset( $child['attrs'] ) && is_array( $child['attrs'] ) ? $child['attrs'] : array();

			$billing_type = sanitize_text_field( $item['billing_type'] ?? 'One Time' );
			// Subscriptions are Pro-only — downgrade defensively without Pro.
			if ( 'Subscription' === $billing_type && ! $pro ) {
				$billing_type = 'One Time';
			}

			$tier = array(
				'key'          => sanitize_key( $item['key'] ?? '' ),
				'label'        => sanitize_text_field( $item['label'] ?? '' ),
				'description'  => sanitize_text_field( $item['description'] ?? '' ),
				'amount'       => max( 0, (float) ( $item['amount'] ?? 0 ) ),
				'billing_type' => $billing_type,
			);

			if ( 'Subscription' === $billing_type ) {
				$tier['billing_period'] = sanitize_text_field( $item['billing_period'] ?? 'month' );
				$tier['setup_fee']      = max( 0, (float) ( $item['setup_fee'] ?? 0 ) );
				$tier['billing_cycle']  = sanitize_text_field( (string) ( $item['billing_cycle'] ?? '' ) );
			}

			$tiers[] = $tier;
		}

		return $tiers;
	}

	/**
	 * Find the saved tier with the posted key whose price is the posted amount.
	 *
	 * Duplicated blocks can share a key, so key and price are matched together;
	 * the posted billing type only decides between tiers that match both.
	 *
	 * @param array $pricing Saved pricing from load().
	 * @param array $posted  Posted payment data.
	 * @param float $amount  Posted amount.
	 * @return array|null { tier: array, price: float, coupon: string }
	 */
	private static function match_tier( array $pricing, array $posted, float $amount ): ?array {
		$key    = self::key( $posted['smartpay_amount_key'] ?? '' );
		$code   = $posted['smartpay_coupon_code'] ?? '';
		$code   = is_string( $code ) ? sanitize_text_field( wp_unslash( $code ) ) : '';
		$coupon = $pricing['coupons'] && '' !== $code ? Coupon::findUsable( $code ) : null;
		$match  = null;

		foreach ( $pricing['tiers'] as $tier ) {
			$price = self::money( $tier['amount'] ?? 0 );
			if ( null === $price || $price < 0 || self::key( $tier['key'] ?? '' ) !== $key ) {
				continue;
			}

			$used = '';
			if ( ! self::same( $amount, $price ) ) {
				if ( ! $coupon || is_wp_error( $coupon ) ) {
					continue;
				}
				$price = Coupon::discount( $coupon, $price )['price'];
				if ( ! self::same( $amount, $price ) ) {
					continue;
				}
				$used = $code;
			}

			$found = array(
				'tier'   => $tier,
				'price'  => $price,
				'coupon' => $used,
			);
			if ( ( $tier['billing_type'] ?? PaymentModel::BILLING_TYPE_ONE_TIME ) === ( $posted['smartpay_form_billing_type'] ?? '' ) ) {
				return $found;
			}
			$match = $match ?? $found;
		}

		return $match;
	}

	/**
	 * Error for a custom amount that is missing, zero or negative.
	 *
	 * @return \WP_Error
	 */
	private static function amount_required(): \WP_Error {
		return new \WP_Error( 'smartpay_amount_required', __( 'Please enter an amount greater than 0.', 'smartpay' ) );
	}

	/**
	 * Read a value as money (2 decimals), or null when it is not a usable number.
	 *
	 * @param mixed $value Raw value.
	 * @return float|null
	 */
	public static function money( $value ): ?float {
		$amount = is_scalar( $value ) ? (float) $value : INF;

		return is_finite( $amount ) ? round( $amount, 2 ) : null;
	}

	/**
	 * Whether two money values are the same to the cent.
	 *
	 * @param float $a First amount.
	 * @param float $b Second amount.
	 * @return bool
	 */
	public static function same( float $a, float $b ): bool {
		return abs( $a - $b ) < 0.005;
	}

	/**
	 * Normalise a tier key for comparison.
	 *
	 * @param mixed $key Raw key.
	 * @return string
	 */
	private static function key( $key ): string {
		return is_scalar( $key ) ? sanitize_key( (string) $key ) : '';
	}

	/**
	 * Decode a JSON meta value.
	 *
	 * @param mixed $value Meta value.
	 * @return array|null Empty array when nothing is saved, null when it can't be read.
	 */
	private static function decode( $value ): ?array {
		if ( is_array( $value ) || ! $value ) {
			return $value ? $value : array();
		}
		$decoded = json_decode( (string) $value, true );

		return is_array( $decoded ) ? $decoded : null;
	}
}
