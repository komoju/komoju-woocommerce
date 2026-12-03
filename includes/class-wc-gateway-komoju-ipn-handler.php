<?php

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

include_once 'class-wc-gateway-komoju-response.php';
include_once 'class-wc-gateway-komoju-webhook-event.php';

/**
 * Handles responses from Komoju IPN
 */
class WC_Gateway_Komoju_IPN_Handler extends WC_Gateway_Komoju_Response
{
    protected $gateway;
    protected $webhookSecretToken;
    protected $secret_key;
    protected $invoice_prefix;
    protected $useOnHold;

    /**
     * Constructor
     */
    public function __construct($gateway, $webhookSecretToken = '', $secret_key = '', $invoice_prefix = '', $useOnHold = false)
    {
        add_filter('komoju_japanese_payments_invoke_ipn_handler', [$this, 'check_response'], 10, 1);
        add_action('komoju_japanese_payments_valid_ipn_request', [$this, 'valid_response']);

        $this->gateway            = $gateway;
        $this->webhookSecretToken = $webhookSecretToken;
        $this->secret_key         = $secret_key;
        $this->invoice_prefix     = $invoice_prefix;
        $this->useOnHold          = $useOnHold;
    }

    /**
     * Check for Komoju IPN or Session Response
     */
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- External redirect from KOMOJU; nonce not applicable.
    public function check_response($_handled)
    {
        // callback from session page (external redirect from KOMOJU, nonce not applicable)
        if (isset($_GET['session_id'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $session_id = sanitize_text_field(wp_unslash($_GET['session_id']));
            $session    = $this->get_session($session_id);

            if (is_null($session)) {
                $checkout_url = wc_get_checkout_url();
                wp_safe_redirect($checkout_url);
                wc_add_notice(
                    __('Encountered an issue communicating with KOMOJU. Please wait a moment and try again.', 'komoju-japanese-payments'),
                    'error'
                );
                exit;
            }

            $order = $this->get_order_from_komoju_session($session, $this->invoice_prefix);

            // null payment on a session indicates incomplete payment flow
            if ($session->status === 'completed' && !is_null($order)) {
                $success_url = $this->gateway->get_return_url($order);
                wp_safe_redirect($success_url);
                exit;
            } elseif (is_null($order)) {
                $checkout_url = wc_get_checkout_url();
                wp_safe_redirect($checkout_url);
                exit;
            }
            $payment_url = $order->get_checkout_payment_url(false);
            wp_safe_redirect($payment_url);
            exit;

            return true;
        }

        // Quick setup POST from KOMOJU (validated via stored nonce in quick_setup method)
        if (isset($_POST['secret_key'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $this->quick_setup($_POST); // phpcs:ignore WordPress.Security.NonceVerification.Missing

            return true;
        }

        // Webhook (IPN)
        $entityBody = file_get_contents('php://input');
        if (!empty($entityBody) && $this->validate_hmac($entityBody)) {
            $webhookEvent = new WC_Gateway_Komoju_Webhook_Event($entityBody);

            // NOTE: direct function call doesn't work
            do_action('komoju_japanese_payments_valid_ipn_request', $webhookEvent);

            return true;
        }

        wp_die('Failed to verify KOMOJU authenticity', 'Komoju IPN', ['response' => 401]);
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    public function quick_setup($post)
    {
        $saved_nonce       = get_option('komoju_woocommerce_nonce');
        $nonce_from_komoju = $post['nonce'] ?? null;

        if ($saved_nonce === false || $saved_nonce !== $nonce_from_komoju) {
            wp_die('Invalid nonce. Please try again.', 'KOMOJU quick setup', ['response' => 422]);

            return;
        }

        $credentials = [];
        foreach (['secret_key', 'publishable_key', 'webhook_secret'] as $field) {
            $value = isset($post[$field]) && is_string($post[$field]) ? wp_unslash($post[$field]) : null;
            if (!is_string($value) || trim($value) === '') {
                wp_die('Incomplete KOMOJU credentials. Please reconnect.', 'KOMOJU quick setup', ['response' => 422]);

                return;
            }
            $credentials[$field] = $value;
        }
        if (!preg_match('/^sk_(live|test)_[A-Za-z0-9]+$/D', $credentials['secret_key'])
            || !preg_match('/^pk_(live|test)_[A-Za-z0-9]+$/D', $credentials['publishable_key'])) {
            wp_die('Invalid KOMOJU credentials. Please reconnect.', 'KOMOJU quick setup', ['response' => 422]);

            return;
        }

        $new_merchant = isset($post['merchant_name']) ? $post['merchant_name'] : '';
        $old_merchant = get_option('komoju_woocommerce_connected_merchant_name');

        update_option('komoju_woocommerce_secret_key', $credentials['secret_key']);
        update_option('komoju_woocommerce_publishable_key', $credentials['publishable_key']);
        update_option('komoju_woocommerce_webhook_secret', $credentials['webhook_secret']);
        delete_option('komoju_woocommerce_nonce');

        // Reconnecting to a different merchant invalidates any cached payment-method
        // selections and per-gateway settings from the previous credentials. Without
        // this, checkout continues to render the previous merchant's payment methods
        // even though the KOMOJU settings page correctly shows the new merchant's list.
        if ($old_merchant !== $new_merchant) {
            $previous_types = get_option('komoju_woocommerce_payment_types');
            if (is_array($previous_types)) {
                foreach ($previous_types as $slug) {
                    delete_option('woocommerce_komoju_' . $slug . '_settings');
                }
            }
            delete_option('komoju_woocommerce_payment_types');
            delete_option('komoju_woocommerce_payment_methods');
        }

        update_option('komoju_woocommerce_connected_merchant_name', $new_merchant);
        update_option('komoju_woocommerce_just_connected_merchant_name', $new_merchant);

        wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=komoju_settings'));
        exit;
    }

    /**
     * There was a valid response
     *
     * @param WC_Gateway_Komoju_Webhook_Event $webhookEvent Webhook event data
     */
    public function valid_response($webhookEvent)
    {
        WC_Gateway_Komoju::log('External order num: ' . $webhookEvent->external_order_num());
        WC_Gateway_Komoju::log('Uuid: ' . $webhookEvent->uuid());
        WC_Gateway_Komoju::log('Payment status: ' . $webhookEvent->status());

        $order = $this->get_komoju_order($webhookEvent, $this->invoice_prefix);
        if (!$order) {
            return;
        }

        $process = function ($order) use ($webhookEvent) {
            if (!self::is_komoju_order($order)) {
                WC_Gateway_Komoju::log('Ignoring notification for a non-KOMOJU order.');

                return;
            }

            // Replay protection: skip duplicate webhook events
            $event_id = $webhookEvent->event_type() . '_' . $webhookEvent->uuid();
            if ($this->is_event_already_processed($order, $event_id)) {
                WC_Gateway_Komoju::log('Skipping duplicate webhook event: ' . $event_id);

                return;
            }

            // Preserve the existing record-before-dispatch replay behavior.
            $this->mark_event_processed($order, $event_id);

            $this->save_komoju_meta_data($order, $webhookEvent);
            switch ($webhookEvent->status()) {
                case 'captured':
                    $this->payment_status_captured($order, $webhookEvent);
                    break;
                case 'authorized':
                    $this->payment_status_authorized($order, $webhookEvent);
                    break;
                case 'expired':
                    $this->payment_status_expired($order, $webhookEvent);
                    break;
                case 'cancelled':
                    $this->payment_status_cancelled($order, $webhookEvent);
                    break;
                case 'refunded':
                    $this->payment_status_refunded($order, $webhookEvent);
                    break;
                default:
                    WC_Gateway_Komoju::log('Unknown webhook sent. Webhook type: ' . $webhookEvent->event_type());
            }
        };

        if (!self::supports_order_lock()) {
            $process($order);

            return;
        }

        if (!self::with_order_lock($order->get_id(), $process)) {
            self::log_order_lock('Order #' . $order->get_id() . ' is locked; returning HTTP 503 so webhook ' . $webhookEvent->event_type() . ' can be redelivered.');
            wp_die('KOMOJU order is being processed. Please retry.', 'Komoju IPN', ['response' => 503]);
        }
    }

    /**
     * Check Komoju IPN validity (hmac control)
     *
     * @param string $requestBody the body of the request. Needed to correctly
     *                            calculate the HMAC for comparison.
     *
     * @return bool true/false to indicate whether the hmac is valid
     */
    public function validate_hmac($requestBody)
    {
        WC_Gateway_Komoju::log('Checking if IPN response is valid');

        if (!is_string($this->webhookSecretToken) || trim($this->webhookSecretToken) === '') {
            WC_Gateway_Komoju::log('Webhook Secret Token is not configured.');

            return false;
        }

        $hmacHeader = isset($_SERVER['HTTP_X_KOMOJU_SIGNATURE'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_KOMOJU_SIGNATURE']))
            : '';

        $calcHmac = hash_hmac('sha256', $requestBody, $this->webhookSecretToken);

        if (!hash_equals($calcHmac, $hmacHeader)) {
            WC_Gateway_Komoju::log('hmac codes (sent by Komoju / recalculated) don\'t match. Exiting the process...');

            return false;
        }

        return true;
    }

    /**
     * Check payment amount from IPN matches the order
     *
     * @param WC_Order $order
     * @param int $amount the order amount
     */
    protected function validate_amount($order, $amount)
    {
        $order_amount = WC_Gateway_Komoju::to_cents($order->get_total(), $order->get_currency());
        if ($order_amount != $amount) {
            WC_Gateway_Komoju::log('Payment error: Amounts do not match (total: ' . $amount . ') for order #' . $order->get_id() . '(' . $order->get_total() . ')');

            // Put this order on-hold for manual checking
            /* translators: %s: payment total amount */
            $order->update_status('on-hold', sprintf(__('Validation error: KOMOJU amounts do not match (total %s).', 'komoju-japanese-payments'), $amount));
            exit;
        }
    }

    /**
     * Handle a captured payment
     *
     * @param WC_Order $order
     * @param WC_Gateway_Komoju_Webhook_Event $webhookEvent Webhook event data
     */
    protected function payment_status_captured($order, $webhookEvent)
    {
        if ($order->is_paid()) {
            WC_Gateway_Komoju::log('Aborting, Order #' . $order->get_id() . ' is already complete.');

            return;
        }

        if ($webhookEvent->currency() != $order->get_currency()) {
            $session = $this->get_session($webhookEvent->session_id());
            $this->validate_amount($order, $session->amount);
        } else {
            $this->validate_amount($order, $webhookEvent->grand_total() - $webhookEvent->payment_method_fee());
        }

        if ('captured' === $webhookEvent->status()) {
            $this->payment_complete($order, !empty($webhookEvent->uuid()) ? wc_clean($webhookEvent->uuid()) : '', __('IPN payment captured', 'komoju-japanese-payments'));

            if (!empty($webhookEvent->payment_method_fee())) {
                // log komoju transaction fee
                $order->update_meta_data('Payment Gateway Transaction Fee', wc_clean($webhookEvent->payment_method_fee()));
                $order->save();
            }
        } else {
            /* translators: %s: additional payment information */
            $this->payment_on_hold($order, sprintf(__('Payment pending: %s', 'komoju-japanese-payments'), $webhookEvent->additional_information()));
        }
    }

    /**
     * Handle a cancelled payment
     *
     * @param WC_Order $order
     * @param WC_Gateway_Komoju_Webhook_Event $webhookEvent Webhook event data
     */
    protected function payment_status_cancelled($order, $webhookEvent)
    {
        if (!$this->is_order_cancellable($order, $webhookEvent)) {
            WC_Gateway_Komoju::log('Aborting cancelled/expired webhook for Order #' . $order->get_id() . ': order is not cancellable or the webhook is from a stale session.');

            return;
        }

        /* translators: %s: payment status */
        $order->update_status('cancelled', sprintf(__('Payment %s via IPN.', 'komoju-japanese-payments'), wc_clean($webhookEvent->status())));
    }

    /**
     * Determine whether an order may be cancelled by a cancelled/expired webhook.
     *
     * @param WC_Order $order
     * @param WC_Gateway_Komoju_Webhook_Event $webhookEvent Webhook event data
     *
     * @return bool true if the order is cancellable
     */
    protected function is_order_cancellable($order, $webhookEvent)
    {
        if ($order->is_paid() || $order->has_status('refunded')) {
            return false;
        }

        // Ignore stale cancellations from earlier payment attempts.
        $komoju_session_id = $order->get_meta('komoju_session_id');
        if (!empty($komoju_session_id)) {
            return $komoju_session_id === $webhookEvent->session_id();
        }

        // Legacy: orders created before session tracking used transaction_id.
        $transaction_id = $order->get_transaction_id();
        if (empty($transaction_id)) {
            return false;
        }

        return $transaction_id == $webhookEvent->uuid()
            || $transaction_id == $webhookEvent->external_order_num();
    }

    /**
     * Handle an expired payment
     *
     * @param WC_Order $order
     * @param WC_Gateway_Komoju_Webhook_Event $webhookEvent Webhook event data
     */
    protected function payment_status_expired($order, $webhookEvent)
    {
        $this->payment_status_cancelled($order, $webhookEvent);
    }

    /**
     * Handle an authorized payment
     *
     * @param WC_Order $order
     * @param WC_Gateway_Komoju_Webhook_Event $webhookEvent Webhook event data
     */
    protected function payment_status_authorized($order, $webhookEvent)
    {
        if ($order->is_paid() || $order->has_status('refunded')) {
            WC_Gateway_Komoju::log('Aborting, Order #' . $order->get_id() . ' is already beyond authorized.');

            return;
        }

        if ($this->useOnHold === 'yes') {
            $order->update_status('on-hold');
        } else {
            $order->update_status('pending-payment');
        }
        /* translators: %s: payment status */
        $order->add_order_note(sprintf(__('Payment %s via IPN.', 'komoju-japanese-payments'), wc_clean($webhookEvent->status())));
    }

    /**
     * Handle a refunded order
     *
     * @param WC_Order $order
     * @param WC_Gateway_Komoju_Webhook_Event $webhookEvent Webhook event data
     */
    protected function payment_status_refunded($order, $webhookEvent)
    {
        $amount_in_cents = WC_Gateway_Komoju::to_cents($order->get_total(), $order->get_currency());
        // Only handle full refunds, not partial
        WC_Gateway_Komoju::log('Only handling full refund. Controlling that order total equals amount refunded. Does ' . $amount_in_cents . ' equals ' . $webhookEvent->grand_total() . ' ?');
        if ($amount_in_cents == $webhookEvent->amount_refunded()) {
            WC_Gateway_Komoju::log('Refunding order: ' . $order->get_id());
            /* translators: %s: payment status */
            $order->update_status('refunded', sprintf(__('Payment %s via IPN.', 'komoju-japanese-payments'), strtolower($webhookEvent->status())));
        }
    }

    /**
     * Retrieve session from KOMOJU
     *
     * @param string $session_id
     */
    private function get_session($session_id)
    {
        $client = new KomojuApi($this->secret_key);

        try {
            $session = $client->session($session_id);

            return $session;
        } catch (KomojuExceptionBadServer $e) {
            return null;
        } catch (KomojuExceptionBadJson $e) {
            return null;
        }
    }

    /**
     * Save important data from the IPN to the order
     *
     * @param WC_Order $order
     * @param WC_Gateway_Komoju_Webhook_Event $webhookEvent Webhook event data
     */
    protected function save_komoju_meta_data($order, $webhookEvent)
    {
        if (!empty($webhookEvent->tax())) {
            $order->update_meta_data('Tax', wc_clean($webhookEvent->tax()));
        }
        if (!empty($webhookEvent->amount())) {
            $order->update_meta_data('Amount', wc_clean($webhookEvent->amount()));
        }
        if (!empty($webhookEvent->additional_information())) {
            $order->update_meta_data('Additional info', wc_clean(wp_json_encode($webhookEvent->additional_information())));
        }
        if (!empty($webhookEvent->uuid())) {
            $komoju_session_id = $order->get_meta('komoju_session_id');
            if (empty($komoju_session_id) || $komoju_session_id === $webhookEvent->session_id()) {
                $order->update_meta_data('komoju_payment_id', $webhookEvent->uuid(), true);
            }
        }
        $order->save();
    }

    /**
     * Check if a webhook event has already been processed for this order.
     *
     * @param WC_Order $order
     * @param string $event_id
     *
     * @return bool
     */
    private function is_event_already_processed($order, $event_id)
    {
        $raw = $order->get_meta('_komoju_processed_events');
        if (empty($raw)) {
            return false;
        }

        $processed = json_decode($raw, true);
        if (!is_array($processed)) {
            return false;
        }

        return in_array($event_id, $processed, true);
    }

    /**
     * Record a webhook event as processed for this order.
     * Saves immediately so that concurrent/retry requests see the update.
     *
     * @param WC_Order $order
     * @param string $event_id
     */
    private function mark_event_processed($order, $event_id)
    {
        $raw       = $order->get_meta('_komoju_processed_events');
        $processed = [];
        if (!empty($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $processed = $decoded;
            }
        }

        $processed[] = $event_id;
        $order->update_meta_data('_komoju_processed_events', wp_json_encode($processed));
        $order->save();
    }
}
