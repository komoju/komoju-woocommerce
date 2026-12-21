<?php

if (!defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class WC_Gateway_Komoju_Blocks extends AbstractPaymentMethodType
{
    private $gateway;
    protected $name;
    protected $settings;

    public function __construct(WC_Gateway_Komoju_Single_Slug $gateway)
    {
        $this->gateway = $gateway;
        $this->name    = $gateway->id;
    }

    public function initialize()
    {
        $this->settings = $this->gateway->payment_method['settings'] ?? [];
    }

    public function is_active()
    {
        return $this->gateway->is_available();
    }

    public function get_payment_method_script_handles()
    {
        wp_register_script(
            'komoju-payment-blocks-integration',
            plugin_dir_url(__FILE__) . './js/komoju-checkout-blocks.js',
            [
                'wc-blocks-registry',
                'wc-settings',
                'wp-element',
                'wp-html-entities',
            ],
            defined('KOMOJU_WC_VERSION') ? KOMOJU_WC_VERSION : false,
            true
        );

        wp_localize_script('komoju-payment-blocks-integration', 'komojuFieldsSession', [
            'url'   => WC_AJAX::get_endpoint('komoju_fields_session'),
            'nonce' => wp_create_nonce('komoju_fields_session'),
        ]);

        return ['komoju-payment-blocks-integration'];
    }

    public function get_payment_method_data()
    {
        if (!is_admin() && (is_null(WC()->cart) || WC()->cart->is_empty())) {
            return;
        }

        // We lazily fetch one session to be shared by all payment methods with dynamic fields.
        static $checkout_session;
        static $checkout_session_failed = false;
        if ($checkout_session_failed) {
            return [
                'id'              => $this->name,
                // Getters, not raw props: they apply the gateway title/description
                // filters that multilingual plugins (e.g. WCML) translate through.
                'title'           => $this->gateway->get_title(),
                'description'     => $this->gateway->get_description(),
                'supports'        => array_filter($this->gateway->supports, [$this->gateway, 'supports']),
                'icon'            => $this->gateway->icon,
                'tokenName'       => 'komoju_payment_token',
                'komojuApi'       => KomojuApi::endpoint(),
                'publishableKey'  => $this->gateway->publishableKey,
                'session'         => null,
                'paymentType'     => $this->gateway->payment_method['type_slug'],
                'locale'          => $this->gateway->locale,
                'inlineFields'    => false,
                'testMode'        => WC_Gateway_Komoju::komoju_is_test_mode(),
                'testModeMessage' => WC_Gateway_Komoju::komoju_is_test_mode()
                    ? esc_html__('Test Mode', 'komoju-japanese-payments') . ' — ' . esc_html__('No real charges will be processed.', 'komoju-japanese-payments')
                    : '',
            ];
        }
        if (is_null($checkout_session)) {
            try {
                $checkout_session = $this->gateway->create_session_for_fields();
            } catch (KomojuExceptionBadServer $e) {
                $checkout_session_failed = true;
                $checkout_session        = null;
            } catch (KomojuExceptionBadJson $e) {
                $checkout_session_failed = true;
                $checkout_session        = null;
            }
        }

        return [
            'id'              => $this->name,
            'title'           => $this->gateway->get_title(),
            'description'     => $this->gateway->get_description(),
            'supports'        => array_filter($this->gateway->supports, [$this->gateway, 'supports']),
            'icon'            => $this->gateway->icon,
            'tokenName'       => 'komoju_payment_token',
            'komojuApi'       => KomojuApi::endpoint(),
            'publishableKey'  => $this->gateway->publishableKey,
            'session'         => wp_json_encode($checkout_session),
            'paymentType'     => $this->gateway->payment_method['type_slug'],
            'locale'          => $this->gateway->locale,
            'inlineFields'    => $checkout_session ? $this->gateway->has_fields : false,
            'testMode'        => WC_Gateway_Komoju::komoju_is_test_mode(),
            'testModeMessage' => WC_Gateway_Komoju::komoju_is_test_mode()
                ? esc_html__('Test Mode', 'komoju-japanese-payments') . ' — ' . esc_html__('No real charges will be processed.', 'komoju-japanese-payments')
                : '',
        ];
    }
}
