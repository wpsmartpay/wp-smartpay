const { SUBSCRIPTION } = require('../../utils/constant')
const { SUBDIVISIONS } = require('../../../form-builder/blocks/AddressField/data/locations')

jQuery(($) => {
    /**
     * Address country → state cascade. When the Country select changes, rebuild
     * the State field: a <select> of that country's subdivisions when we have
     * them, otherwise a free-text input. Submission name/id/required/class are
     * preserved so the checkout contract is unchanged. Values come from a trusted
     * static map (no user input), and options are set via .text() (no XSS).
     */
    const SP_ADDR = '.smartpay-address'
    const SP_COUNTRY = '[name="smartpay_form[address][country]"]'
    const SP_STATE = '[name="smartpay_form[address][state]"]'

    const smartpayBuildStateField = ($container, countryCode) => {
        const $state = $container.find(SP_STATE)
        if (!$state.length) return

        const subs = (SUBDIVISIONS && SUBDIVISIONS[countryCode]) || null
        const id = $state.attr('id') || 'state'
        const cls = $state.attr('class') || 'form-control'
        const required = $state.prop('required')
        const current = $state.val()

        let $field
        if (subs && subs.length) {
            $field = $('<select>')
            $('<option>').val('').text(smartpay_form_i18n('select_state')).appendTo($field)
            subs.forEach((s) => {
                $('<option>').val(s.code).text(s.name).appendTo($field)
            })
        } else {
            $field = $('<input>')
                .attr('type', 'text')
                .attr('placeholder', smartpay_form_i18n('state_placeholder'))
        }

        $field
            .attr('id', id)
            .attr('name', 'smartpay_form[address][state]')
            .attr('class', cls)
        if (required) $field.attr('required', 'required')
        if (current) $field.val(current)

        $state.replaceWith($field)
    }

    // Minimal i18n shim — falls back to English if the global isn't localized.
    function smartpay_form_i18n(key) {
        const dict = (window.smartpay && window.smartpay.i18n) || {}
        const fallback = {
            select_state: 'Select state',
            state_placeholder: 'State / Province / Region',
        }
        return dict[key] || fallback[key]
    }

    $(document.body).on('change', `${SP_ADDR} ${SP_COUNTRY}`, function () {
        smartpayBuildStateField($(this).closest(SP_ADDR), this.value)
    })

    // Initialise on load: match the State field to the current country (empty
    // country → free-text input, so it never shows the wrong country's states).
    $(SP_ADDR).each(function () {
        const $country = $(this).find(SP_COUNTRY)
        smartpayBuildStateField($(this), $country.length ? $country.val() : '')
    })

    /** Select form fixed amount **/
    $(document.body).on(
        'click',
        '.smartpay-form-shortcode .form-amounts .form-plan-card',
        (e) => {
            // e.preventDefault()
            $(e.currentTarget)
                .parents('.form-amounts')
                .find('.plan-amount')
                .removeClass('selected')

            $(e.currentTarget).addClass('selected')

            // Change the custom amount value on selecting form amount
            var selectedAmount = $(e.currentTarget).find(
                'input[name="_form_amount"]'
            )

            var selectedPriceType = $(e.currentTarget).find(
                'input[name="_form_billing_type"]'
            )

            if (SUBSCRIPTION === selectedPriceType.val()) {
                var selectedBillingPeriod = $(e.currentTarget).find(
                    'input[name="_form_billing_period"]'
                )
            }

            // The server checks the price of the card with this key. Not every
            // card has a key input; the radio's id always holds the key.
            const amountKey =
                $(e.currentTarget).find('input[name="_form_amount_key"]').val() ||
                (selectedAmount.attr('id') || '').replace('_form_amount_', '')
            $(e.currentTarget)
                .closest('form')
                .find('input[name="smartpay_selected_amount_key"]')
                .val(amountKey)

            // The hidden input (custom amount off) carries the card amount; the
            // visible custom box stays empty so it never shows a card's price.
            const $customAmount = $(e.currentTarget)
                .parents('.form-amounts')
                .find('.form--custom-amount')
            $customAmount.val(
                $customAmount.is('[type="hidden"]') ? selectedAmount.val() : ''
            )
            $customAmount.filter(':not([type="hidden"])').attr('placeholder', '0.00')

            $(e.currentTarget)
                .parents('.form-amounts')
                .find('input[name="smartpay_form_billing_type"]')
                .val(selectedPriceType.val())

            if (SUBSCRIPTION === selectedPriceType.val()) {
                $(e.currentTarget)
                    .parents('.form-amounts')
                    .find('input[name="smartpay_form_billing_period"]')
                    .val(selectedBillingPeriod.val())
            }
            // A card sets its own billing; the custom amount's period no longer applies.
            $(e.currentTarget)
                .parents('.form-amounts')
                .find('.smartpay-custom-billing-period')
                .prop('selectedIndex', 0)

            // set the is_custom_payment flag to false
            $(e.currentTarget).closest('form').find('[name="smartpay_is_custom_payment"]').val('false');
        }
    )

    /**
     * Default-select the first option on load.
     *
     * The Pricing block's option cards carry no server-rendered `checked` /
     * `.selected` (a child block can't know its index), so select the first one
     * here to seed the amount, billing type and hidden coordination inputs.
     */
    $('.smartpay-form-shortcode .form-amounts').each(function () {
        const $amounts = $(this)
        if ($amounts.find('.form-plan-card.selected').length) {
            return
        }
        const $first = $amounts.find('.form-plan-card').first()
        if (!$first.length) {
            return
        }
        $first.find('input[name="_form_amount"]').prop('checked', true)
        $first.trigger('click')
    })

    /** select gateway (legacy side-by-side icon markup) **/
    $(document.body).on('click', '.smartpay-form-shortcode .gateways .gateway', (e) => {
        $(e.currentTarget)
            .parents('.gateways')
            .find('.gateway')
            .removeClass('selected')
        $(e.currentTarget).addClass('selected')
    })

    /**
     * Select gateway (stacked accordion markup). Expand/collapse and the radio
     * highlight are pure CSS (:checked); this only keeps the `.selected` border
     * fallback in sync for browsers without :has() support.
     */
    $(document.body).on(
        'change',
        '.smartpay-form-shortcode .smartpay-gateways-accordion .smartpay-gateway-card__radio',
        (e) => {
            const $accordion = $(e.currentTarget).parents('.smartpay-gateways-accordion')
            $accordion.find('.smartpay-gateway-card').removeClass('selected')
            $(e.currentTarget).parents('.smartpay-gateway-card').addClass('selected')
        }
    )

    /**
     * Billing for a custom amount: the donor's period from the Pricing block's
     * dropdown, or One Time when there is no dropdown or "One time" is picked.
     * Without this a custom amount kept the last clicked card's billing type.
     */
    function applyCustomBilling($amounts) {
        const period = $amounts.find('.smartpay-custom-billing-period').val()
        $amounts
            .find('input[name="smartpay_form_billing_type"]')
            .val(period ? SUBSCRIPTION : 'One Time')
        if (period) {
            $amounts.find('input[name="smartpay_form_billing_period"]').val(period)
        }
    }

    /** Select form custom amount **/
    $(document.body).on(
        'focus change',
        '.smartpay-form-shortcode .form-amounts .form--custom-amount, .smartpay-form-shortcode .form-amounts .smartpay-custom-billing-period',
        (e) => {
            const $amounts = $(e.currentTarget).parents('.form-amounts')

            $amounts.find('.plan-amount').removeClass('selected')
            $amounts.find('.form--custom-amount').addClass('selected')

            // remove checked attribute from all radio button
            $amounts
                .find('.plan-amount input[type="radio"]:checked')
                .prop('checked', false)

            // set the is_custom_payment flag to true
            $(e.currentTarget).closest('form').find('[name="smartpay_is_custom_payment"]').val('true');

            applyCustomBilling($amounts)
        }
    )

    /** Round a typed custom amount to cents (20.5546 -> 20.55). **/
    $(document.body).on(
        'blur',
        '.smartpay-form-shortcode .form-amounts .form--custom-amount',
        (e) => {
            const value = parseFloat(e.currentTarget.value)
            if (!isNaN(value)) {
                e.currentTarget.value = String(Math.round(value * 100) / 100)
            }
        }
    )

    /**
     * Show the server's answer. Its box covers the whole form with the text in
     * the middle, so on a tall form an error is off-screen unless scrolled to.
     */
    function showPaymentResponse($wrapper, html) {
        const $response = $wrapper.find('#payment-response').html(html).show()
        const error = $response.find('.text-danger')[0]
        if (error) {
            error.scrollIntoView({ block: 'center' })
        }
    }

    /** Send ajax request to process form payment **/
    $(document.body).on(
        'click',
        '.smartpay-form-shortcode button.smartpay-form-pay-now',
        (e) => {
            e.preventDefault()

            $parentWrapper = $(e.currentTarget).parents('.smartpay-payment')

            let buttonText = $(e.currentTarget).text()

            let formData = getPaymentFormData($parentWrapper)

            if (validatePaymentForm($parentWrapper)) {
                $(e.currentTarget).text('Processing...').attr('disabled', true)
                jQuery.post(
                    smartpay.ajaxUrl,
                    {
                        action: 'smartpay_process_payment',
                        data: formData,
                    },
                    (response) => {
                        // JSON response: gateway signals a redirect (e.g. free gateway)
                        if (
                            response &&
                            typeof response === 'object' &&
                            response.success &&
                            response.data &&
                            response.data.redirect
                        ) {
                            window.location.href = response.data.redirect
                            return
                        }

                        // JSON error response
                        if (response && typeof response === 'object' && response.success === false) {
                            const msg = (response.data && response.data.message) || 'Something went wrong. Please try again.'
                            showPaymentResponse($parentWrapper, `<p class="text-danger">${msg}</p>`)
                            setTimeout(() => {
                                $(e.currentTarget).text(buttonText).attr('disabled', false)
                            }, 500)
                            return
                        }

                        // Legacy HTML response (other gateways echo HTML/scripts)
                        if (response) {
                            showPaymentResponse($parentWrapper, response)
                        } else {
                            showPaymentResponse(
                                $parentWrapper,
                                `<p class="text-danger">Something wrong! Please try again later.</p>`
                            )

                            console.error('Something wrong!')
                        }
                        setTimeout(() => {
                            $(e.currentTarget).text(buttonText).attr('disabled', false)
                        }, 500)
                    }
                )
            }


        }
    )

    /** Open form modal */
    $(document.body).on(
        'click',
        '.smartpay-form-shortcode button.open-form-modal',
        (e) => {
            e.preventDefault()

            let $formModal = $(e.currentTarget)
                .parents('.smartpay-form-shortcode')
                .find('.form-modal')

            setTimeout(() => {
                // Show form modal
                $formModal.modal('show')

                // Appending modal background inside the .smartpay div
                $('.modal-backdrop')
                    .last()
                    .appendTo($(e.currentTarget).closest('.smartpay'))
            }, 500)
        }
    )

    /** Coupon Form — the "Have a coupon?" link stays visible and toggles the
     *  input row below it. Uses jQuery show/hide (inline display) so it does not
     *  depend on any utility CSS class being loaded. */
    $(document.body).on('click', '.smartpay-coupon .smartpayshowcoupon', function (event) {
        event.preventDefault()
        $(this).closest('.smartpay-coupon').find('.smartpay-coupon-form').slideToggle(150)
    })

    let $couponData
    let $currency
    // The coupon wrapper is a <div> (NOT a <form>) because it is rendered inside
    // the main payment <form>, and nested forms are dropped by the HTML parser.
    // So apply is a button click, not a form submit.
    $(document.body).on('click', '.smartpay-coupon-apply', function (e) {
        e.preventDefault()
        let $couponBox = $(this).closest('.smartpay-coupon-form')
        let $couponCode = $couponBox.find('input[name=coupon_code]').val()
        let $form = $(this).parents('.smartpay_form_builder_wrapper').find('form')
        let $formID = $form.find('input[name=smartpay_form_id]').val()
        let $nonce = $couponBox.find('input[name=_wpnonce]').val()
        $.ajax({
            method: 'POST',
            url: smartpay.ajaxUrl,
            data: {
                action: 'smartpay_coupon',
                couponCode: $couponCode,
                formId: $formID,
                _wpnonce: $nonce,
            },
        }).done(function (response) {
            if (response.success) {
                $('.smartpay-message-info').append(
                    `<div class="alert alert-success">${response.data.message}</div>`
                )

                let discountAmount = response.data.discountAmount
                $couponData = response.data.couponData
                $currency = response.data.currency

                let payment_form = $form;
                let discountAmountContainer = $('.discount-amounts-container');

                payment_form.addClass('coupon-applied')
                // Posted at checkout so the server can verify the discount.
                payment_form.data('smartpayCouponCode', response.data.couponCode)

                // A visible custom box can still hold the first card's full price;
                // empty it so the selected card's discounted amount is used.
                if ('true' !== payment_form.find('[name="smartpay_is_custom_payment"]').val()) {
                    payment_form.find('.form--custom-amount:not([type="hidden"])').val('')
                }

                // Each card carries its discounted amount, which submit falls back
                // to while the visible custom box is empty.
                payment_form
                    .find('.form-plan-card')
                    .each(function () {
                        let $amount = $(this).find('input[name=_form_amount]')
                        let data = $couponData[$amount.attr('id')]
                        if (data) {
                            $amount.val(data.discountAmount)
                        }
                    })

                let $selectedAmountInputId = $form.find('.form-amounts')
                    .find('.plan-amount.selected input[name=_form_amount]')
                    .attr('id')

                $form.find('input[name=smartpay_form_amount][type=hidden]')
                    .val($couponData[$selectedAmountInputId].discountAmount)

                discountAmountContainer.removeClass('d-none')

                discountAmountContainer
                    .find('.subtotal-amount-value')
                    .html(
                        `${$currency}${$couponData[$selectedAmountInputId].mainAmount}`
                    )

                discountAmountContainer
                    .find('.coupon-amount-name')
                    .html(`Discount - ${response.data.couponCode}`)

                discountAmountContainer
                    .find('.coupon-amount-value')
                    .html(
                        `-${$currency}${$couponData[$selectedAmountInputId].couponAmount}`
                    )

                discountAmountContainer
                    .find('.total-amount-value')
                    .html(
                        `${$currency}${$couponData[$selectedAmountInputId].discountAmount}`
                    )
            }

            if (!response.success) {
                $('.smartpay-message-info').append(
                    `<div class="alert alert-danger">${response.data.message}</div>`
                )
            }
        })
    })

    $('.smartpay-form-shortcode .form-amounts .form--fixed-amount').on(
        'click',
        function () {
            if ($(this).closest('form').hasClass('coupon-applied')) {
                let $selectAmountInputId = $(this)
                    .find('input[name=_form_amount]')
                    .attr('id')

                let discountAmountContainer = $('.discount-amounts-container');

                discountAmountContainer
                    .find('.subtotal-amount-value')
                    .html(
                        `${$currency}${$couponData[$selectAmountInputId].mainAmount}`
                    )

                discountAmountContainer
                    .find('.coupon-amount-value')
                    .html(
                        `-${$currency}${$couponData[$selectAmountInputId].couponAmount}`
                    )

                discountAmountContainer
                    .find('.total-amount-value')
                    .html(
                        `${$currency}${$couponData[$selectAmountInputId].discountAmount}`
                    )
            }
        }
    )

    $(document.body).on('click', '.smartpay-coupon-form-close', function (event) {
        event.preventDefault()
        $(this).closest('.smartpay-coupon-form').slideUp(150)
    })

    /**
     * The custom box when the donor typed in it, else the selected card's
     * amount (the visible custom box is left empty while a card is selected).
     */
    function selectedFormAmount($wrapper, typed) {
        return (
            typed ||
            $wrapper
                .find('.form-amounts .form-plan-card.selected input[name="_form_amount"]')
                .val()
        )
    }

    /** Prepare payment data **/
    function getPaymentFormData($wrapper, index = '') {
        const data = $wrapper.find('form').serializeJSON()
        const couponCode = $wrapper.find('form').data('smartpayCouponCode')
        // Printed on invoice pages; the server charges what this invoice says.
        const invoiceToken = $wrapper
            .find('input[name="smartpay_invoice_token"]')
            .val()

        return {
            smartpay_action: 'smartpay_process_payment',
            smartpay_payment_type: 'form_payment',
            smartpay_process_payment: data.smartpay_process_payment,
            smartpay_gateway: data.smartpay_gateway,
            smartpay_first_name: data.smartpay_form.name.first_name,
            smartpay_last_name: data.smartpay_form.name.last_name,
            smartpay_email: data.smartpay_form.email,
            smartpay_payment_mobile: data.smartpay_payment_mobile,
            smartpay_form_id: data.smartpay_form_id,
            smartpay_amount: selectedFormAmount($wrapper, data.smartpay_form_amount),
            smartpay_amount_key: data.smartpay_selected_amount_key,
            smartpay_form_data: data.smartpay_form,
            smartpay_is_custom_amount: data.smartpay_is_custom_payment,
            smartpay_form_billing_type: data.smartpay_form_billing_type,
            ...(SUBSCRIPTION === data.smartpay_form_billing_type && {
                smartpay_form_billing_period: data.smartpay_form_billing_period,
            }),
            ...(couponCode && { smartpay_coupon_code: couponCode }),
            ...(invoiceToken && { smartpay_invoice_token: invoiceToken }),
        }
    }

    // The input each validation key belongs to, so a form step can check its own fields.
    const FIELD_OF = {
        smartpay_first_name: '[name="smartpay_form[name][first_name]"]',
        smartpay_last_name: '[name="smartpay_form[name][last_name]"]',
        smartpay_email: '[name="smartpay_form[email]"]',
        smartpay_payment_mobile: '[name="smartpay_payment_mobile"]',
    }

    /**
     * Run the checkout checks and show their errors. With $scope (one step of
     * a multi-step form) only the fields inside that step are checked.
     */
    function validatePaymentForm($parentWrapper, $scope = null) {
        const $in = $scope || $parentWrapper.find('form')
        const inScope = (selector) => !$scope || $scope.find(selector).length > 0
        const formData = getPaymentFormData($parentWrapper)
        const validation = checkPaymentFormValidation(formData)

        if ($scope) {
            Object.keys(validation.errors).forEach((key) => {
                if (!FIELD_OF[key] || !inScope(FIELD_OF[key])) delete validation.errors[key]
            })
            validation.valid = Object.keys(validation.errors).length === 0
        }

        // Hide all errors
        $parentWrapper.find('input, textarea').removeClass('is-invalid')
        $parentWrapper.find('#form-response').hide()
        $parentWrapper.find('.smartpay-field-error').remove()
        $parentWrapper.find('.smartpay-message-info').empty()

        // Validate required textareas inline (not covered by main validation).
        let hasRequiredFieldErrors = false
        $in.find('textarea[required]').each(function () {
            if (!($(this).val() || '').trim()) {
                hasRequiredFieldErrors = true
                $(this).addClass('is-invalid')
                $('<div>', {
                    class: 'smartpay-field-error',
                    style: 'color:#dc3545;font-size:0.875em;margin-top:0.25rem;',
                    text: 'This field is required.',
                }).insertAfter(this)
            }
        })

        // A custom amount must be positive (the server rejects it too).
        if (
            'true' === formData.smartpay_is_custom_amount &&
            !(parseFloat(formData.smartpay_amount) > 0) &&
            inScope('.form--custom-amount')
        ) {
            hasRequiredFieldErrors = true
            const $customAmount = $parentWrapper.find('.form--custom-amount')
            $customAmount.addClass('is-invalid')
            $('<div>', {
                class: 'smartpay-field-error',
                style: 'color:#dc3545;font-size:0.875em;margin-top:-0.75rem;margin-bottom:1rem;',
                text: 'Please enter an amount greater than 0.',
            }).insertAfter($customAmount.closest('.input-group'))
        }

        if (!validation.valid) {
            showErrors($parentWrapper.find('.smartpay-message-info'), validation)
        }
        if (!validation.valid || hasRequiredFieldErrors) {
            $in.find('.is-invalid').first().trigger('focus')
            return false
        }
        return true
    }

    // Step forms (donation.js) check each step before moving on.
    window.smartpayValidatePaymentForm = validatePaymentForm

    function checkPaymentFormValidation(data) {
        const rules = {
            smartpay_action: {
                required: true,
                value: 'smartpay_process_payment',
            },
            smartpay_process_payment: {
                required: true,
            },
            smartpay_gateway: {
                required: true,
            },
            smartpay_first_name: {
                required: true,
            },
            smartpay_last_name: {
                required: true,
            },
            smartpay_email: {
                required: true,
                email: true,
            },
            smartpay_payment_mobile: {
                requiredWhen: ['smartpay_gateway', 'toyyibpay'],
            },

            smartpay_payment_type: {
                required: true,
            },
        }

        const validator = new SmartPayFormValidator(data, rules)

        const errors = validator.validate()

        return {
            valid: Object.values(errors).every(
                (messages) => messages.length === 0
            ),
            errors: errors,
        }
    }

    function showErrors($wrapper, validation) {
        const $parentWrapper = $wrapper.parents('.smartpay-payment')
        const errorHTML = []

        Object.entries(validation.errors).forEach(([property, messages]) => {
            $parentWrapper
                .find(FIELD_OF[property] || 'input[name="' + property + '"]')
                .addClass('is-invalid')

            let fieldName = JSUcfirst(property.split('_').slice(1).join(' '))

            // messages.forEach((message) => {
            errorHTML.push(`
                <div class="alert alert-danger">
                    <p class="m-0 form-error-text">${fieldName} ${messages[0]}</p>
                </div>`)
            // })
        })

        if (!errorHTML.length) {
            return
        }

        $wrapper.html(errorHTML)

        $wrapper.show()
    }
})
