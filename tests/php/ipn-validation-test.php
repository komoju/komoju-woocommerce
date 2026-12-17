<?php

/**
 * Run: php tests/php/ipn-validation-test.php
 */
define('ABSPATH', dirname(__DIR__, 2) . '/');

$options = [];
$orders  = [];
$queued  = [];
$fails   = 0;

function add_action()
{
}
function add_filter()
{
}
function __($text, $domain = null)
{
    return $text;
}
function get_option($key, $default = false)
{
    return array_key_exists($key, $GLOBALS['options']) ? $GLOBALS['options'][$key] : $default;
}
function update_option($key, $value)
{
    $GLOBALS['options'][$key] = $value;
}
function delete_option($key)
{
    unset($GLOBALS['options'][$key]);
}
function wp_unslash($value)
{
    return stripslashes($value);
}
function sanitize_text_field($value)
{
    return trim(strip_tags($value));
}
function wc_clean($value)
{
    return $value;
}
function wp_json_encode($value)
{
    return json_encode($value);
}
function wc_get_order($id)
{
    return $GLOBALS['orders'][$id] ?? false;
}
function wc_get_orders($args)
{
    $key   = $args['meta_key']   ?? '';
    $value = $args['meta_value'] ?? null;
    $found = [];
    foreach ($GLOBALS['orders'] as $order) {
        if ($order->get_meta($key) === $value) {
            $found[] = $order;
        }
    }

    $limit = $args['limit'] ?? -1;
    if ($limit > 0) {
        $found = array_slice($found, 0, $limit);
    }

    return $found;
}
function wc_get_price_decimals()
{
    return 2;
}
function wc_format_decimal($value, $decimals)
{
    return number_format($value, $decimals, '.', '');
}
function absint($value)
{
    return abs((int) $value);
}
function as_enqueue_async_action($hook, $args, $group)
{
    $GLOBALS['queued'][] = [$hook, $args, $group];
}
function wp_die($message, $title, $args)
{
    throw new RuntimeException($message, $args['response']);
}
function admin_url($path)
{
    return '/wp-admin/' . $path;
}
class Setup_Redirect extends RuntimeException
{
}
function wp_safe_redirect($url)
{
    throw new Setup_Redirect($url);
}
class WC_Payment_Gateway
{
}
class Validation_Order
{
    public $method;
    public $status;
    public $meta           = ['komoju_session_id' => 'session_current'];
    public $notes          = [];
    public $transaction_id = '';
    public $date_paid;
    public $saves = 0;

    public function __construct($method, $status = 'pending')
    {
        $this->method = $method;
        $this->status = $status;
    }

    public function get_id()
    {
        return 42;
    }

    public function get_payment_method()
    {
        return $this->method;
    }

    public function get_total()
    {
        return 12.34;
    }

    public function get_currency()
    {
        return 'USD';
    }

    public function get_meta($key)
    {
        return $this->meta[$key] ?? '';
    }

    public function update_meta_data($key, $value, $unique = false)
    {
        $this->meta[$key] = $value;
    }

    public function save()
    {
        ++$this->saves;
    }

    public function is_paid()
    {
        return in_array($this->status, ['processing', 'completed'], true);
    }

    public function has_status($status)
    {
        return $this->status === $status;
    }

    public function get_transaction_id()
    {
        return $this->transaction_id;
    }

    public function update_status($status, $note = '')
    {
        $this->status = $status;
        if ($note !== '') {
            $this->notes[] = $note;
        }
    }

    public function add_order_note($note)
    {
        $this->notes[] = $note;
    }

    public function payment_complete($transaction_id)
    {
        $this->transaction_id = $transaction_id;
        $this->date_paid      = '2020-01-01';
        $this->status         = 'processing';
    }
}

require_once ABSPATH . 'class-wc-gateway-komoju.php';
require_once ABSPATH . 'includes/class-wc-gateway-komoju-ipn-handler.php';

function check($label, $actual, $expected)
{
    $pass = $actual === $expected;
    printf("%s %s\n", $pass ? '[PASS]' : '[FAIL]', $label);
    if (!$pass) {
        printf("expected %s, got %s\n", var_export($expected, true), var_export($actual, true));
        ++$GLOBALS['fails'];
    }
}

function event_body($status)
{
    return wp_json_encode([
        'type' => 'payment.' . $status,
        'data' => [
            'id'                 => 'payment_current',
            'status'             => $status,
            'external_order_num' => 'WC-42-ABCDEF',
            'session'            => 'session_current',
            'amount'             => 1234,
            'total'              => 1234,
            'currency'           => 'USD',
            'tax'                => 0,
            'payment_method_fee' => 0,
            'payment_details'    => ['type' => 'credit_card'],
            'amount_refunded'    => 1234,
        ],
    ]);
}

$body             = event_body('captured');
$original_dev_env = getenv('WORDPRESS_DEV_ENV');
foreach ([false, '1', 'false'] as $dev_env) {
    putenv($dev_env === false ? 'WORDPRESS_DEV_ENV' : 'WORDPRESS_DEV_ENV=' . $dev_env);
    foreach ([null, false, '', ' ', "\t\n"] as $secret) {
        $handler                            = new WC_Gateway_Komoju_IPN_Handler(null, $secret);
        $_SERVER['HTTP_X_KOMOJU_SIGNATURE'] = hash_hmac('sha256', $body, is_string($secret) ? $secret : '');
        check('unconfigured secret rejects signature with dev setting ' . var_export($dev_env, true), $handler->validate_hmac($body), false);
    }
    $handler = new WC_Gateway_Komoju_IPN_Handler(null, 'test_webhook_secret');
    foreach ([null, '', 'invalid', hash_hmac('sha256', $body, '')] as $signature) {
        unset($_SERVER['HTTP_X_KOMOJU_SIGNATURE']);
        if ($signature !== null) {
            $_SERVER['HTTP_X_KOMOJU_SIGNATURE'] = $signature;
        }
        check('configured secret rejects absent or incorrect signature with dev setting ' . var_export($dev_env, true), $handler->validate_hmac($body), false);
    }
    $_SERVER['HTTP_X_KOMOJU_SIGNATURE'] = hash_hmac('sha256', $body, 'test_webhook_secret');
    check('correct signature is accepted with dev setting ' . var_export($dev_env, true), $handler->validate_hmac($body), true);
    check('changed raw body is rejected', $handler->validate_hmac($body . "\n"), false);
}
putenv($original_dev_env === false ? 'WORDPRESS_DEV_ENV' : 'WORDPRESS_DEV_ENV=' . $original_dev_env);

$handler                            = new WC_Gateway_Komoju_IPN_Handler(null, ' test_webhook_secret ');
$_SERVER['HTTP_X_KOMOJU_SIGNATURE'] = hash_hmac('sha256', $body, ' test_webhook_secret ');
check('configured key bytes are not trimmed during verification', $handler->validate_hmac($body), true);

$gateway = (new ReflectionClass('WC_Gateway_Komoju'))->newInstanceWithoutConstructor();
foreach ([[], ['komoju_woocommerce_webhook_secret' => '']] as $options) {
    $options['woocommerce_komoju_settings'] = ['webhookSecretToken' => 'legacy_webhook_secret'];
    $handler                                = new WC_Gateway_Komoju_IPN_Handler(null, $gateway->get_option_compat('webhook_secret', 'webhookSecretToken'));
    $_SERVER['HTTP_X_KOMOJU_SIGNATURE']     = hash_hmac('sha256', $body, 'legacy_webhook_secret');
    check('legacy effective secret verifies notifications', $handler->validate_hmac($body), true);
    $_SERVER['HTTP_X_KOMOJU_SIGNATURE'] = hash_hmac('sha256', $body, '');
    check('legacy configuration rejects empty-key signatures', $handler->validate_hmac($body), false);
}
$options                            = ['komoju_woocommerce_webhook_secret' => 'current_secret', 'woocommerce_komoju_settings' => ['webhookSecretToken' => 'legacy_secret']];
$handler                            = new WC_Gateway_Komoju_IPN_Handler(null, $gateway->get_option_compat('webhook_secret', 'webhookSecretToken'));
$_SERVER['HTTP_X_KOMOJU_SIGNATURE'] = hash_hmac('sha256', $body, 'current_secret');
check('current secret takes precedence over legacy configuration', $handler->validate_hmac($body), true);

$options = [];
$handler = new WC_Gateway_Komoju_IPN_Handler(null, 'test_webhook_secret', '', 'yes');
foreach (['bacs', 'cod', 'stripe', '', 'komoju_', 'not_komoju_credit_card'] as $method) {
    foreach (['pending', 'on-hold', 'processing', 'completed', 'refunded'] as $initial_status) {
        foreach (['captured', 'authorized', 'cancelled', 'expired', 'refunded', 'unknown'] as $status) {
            $orders[42]                 = new Validation_Order($method, $initial_status);
            $orders[42]->transaction_id = 'payment_current';
            $before                     = serialize($orders[42]);
            $handler->valid_response(new WC_Gateway_Komoju_Webhook_Event(event_body($status)));
            check($method . '/' . $initial_status . '/' . $status . ' leaves non-KOMOJU order unchanged', serialize($orders[42]), $before);
        }
    }
}
check('non-KOMOJU notifications enqueue no completion', $queued, []);

foreach (['komoju', 'komoju_credit_card', 'komoju_konbini'] as $method) {
    foreach (['captured' => 'processing', 'authorized' => 'on-hold', 'cancelled' => 'cancelled', 'expired' => 'cancelled', 'refunded' => 'refunded'] as $status => $expected) {
        $orders[42] = new Validation_Order($method, $status === 'refunded' ? 'processing' : 'pending');
        $handler->valid_response(new WC_Gateway_Komoju_Webhook_Event(event_body($status)));
        check($method . ' processes ' . $status, $orders[42]->status, $expected);
        if ($status === 'captured') {
            check($method . ' records captured payment', [$orders[42]->transaction_id, $orders[42]->date_paid !== null], ['payment_current', true]);
        }
        $before = serialize($orders[42]);
        $handler->valid_response(new WC_Gateway_Komoju_Webhook_Event(event_body($status)));
        check($method . ' ignores repeated ' . $status, serialize($orders[42]), $before);
    }
}

// A setup callback is allowed before webhook credentials exist.
$_GET        = [];
$valid_setup = [
    'nonce'           => 'setup_nonce',
    'secret_key'      => 'sk_test_example123',
    'publishable_key' => 'pk_test_example123',
    'webhook_secret'  => 'test_webhook_secret',
    'merchant_name'   => 'Example merchant',
];
$handler = new WC_Gateway_Komoju_IPN_Handler(null);
foreach (['secret_key', 'publishable_key', 'webhook_secret'] as $field) {
    foreach ([null, '', ' ', "\t\n", [], false, true, 0, 123] as $value) {
        $options      = ['komoju_woocommerce_nonce' => 'setup_nonce', 'komoju_woocommerce_secret_key' => 'sk_test_existing'];
        $before       = $options;
        $post         = $valid_setup;
        $post[$field] = $value;
        $code         = null;
        try {
            $handler->quick_setup($post);
        } catch (RuntimeException $e) {
            $code = $e->getCode();
        }
        check('incomplete ' . $field . ' returns 422', $code, 422);
        check('incomplete setup preserves credentials and nonce', $options, $before);
    }
}
foreach (['secret_key', 'publishable_key'] as $field) {
    foreach (['legacy-key', 'custom_key+/=', " pk_live_value\n", "quote'and\\slash"] as $value) {
        $options      = ['komoju_woocommerce_nonce' => 'setup_nonce'];
        $post         = $valid_setup;
        $post[$field] = addslashes($value);
        $redirected   = false;
        try {
            $handler->quick_setup($post);
        } catch (Setup_Redirect $e) {
            $redirected = $e->getMessage() === '/wp-admin/admin.php?page=wc-settings&tab=komoju_settings';
        }
        check('nonstandard ' . $field . ' connects successfully', $redirected, true);
        check('nonstandard ' . $field . ' is preserved unchanged', get_option('komoju_woocommerce_' . $field), $value);
        check('nonstandard key setup retains webhook secret', get_option('komoju_woocommerce_webhook_secret'), $valid_setup['webhook_secret']);
        check('nonstandard key setup consumes nonce', get_option('komoju_woocommerce_nonce'), false);
    }
}
$options    = ['komoju_woocommerce_nonce' => 'setup_nonce'];
$_POST      = $valid_setup;
$redirected = false;
try {
    $handler->check_response(false);
} catch (Setup_Redirect $e) {
    $redirected = $e->getMessage() === '/wp-admin/admin.php?page=wc-settings&tab=komoju_settings';
}
check('first connection redirects to settings without webhook authentication', $redirected, true);
check('first connection saves complete credentials', [get_option('komoju_woocommerce_secret_key'), get_option('komoju_woocommerce_publishable_key'), get_option('komoju_woocommerce_webhook_secret')], [$valid_setup['secret_key'], $valid_setup['publishable_key'], $valid_setup['webhook_secret']]);
check('successful connection consumes setup nonce', get_option('komoju_woocommerce_nonce'), false);
$before = $options;
$code   = null;
try {
    $handler->check_response(false);
} catch (RuntimeException $e) {
    $code = $e->getCode();
}
check('consumed setup nonce cannot overwrite credentials', [$code, $options], [422, $before]);

printf("\n%s\n", $fails ? "FAILED ($fails)" : 'OK');
exit($fails ? 1 : 0);
