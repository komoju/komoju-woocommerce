<?php

/**
 * Fields tokens must only pay a final session with matching API amount/currency.
 * Runs the real gateway, API client and AJAX callback with WP/WC/HTTP boundary stubs.
 * Run: php tests/php/fields-session-total-test.php
 */
define('ABSPATH', dirname(__DIR__, 2) . '/');

function __($text, $domain = null)
{
    return $text;
}
function esc_html__($text, $domain = null)
{
    return $text;
}
function esc_html($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES);
}
function esc_attr($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES);
}
function esc_url($text)
{
    return $text;
}
function wp_json_encode($value)
{
    return json_encode($value);
}
function wp_unslash($value)
{
    return is_array($value) ? array_map('wp_unslash', $value) : stripslashes((string) $value);
}
function sanitize_text_field($value)
{
    return is_scalar($value) ? trim(strip_tags((string) $value)) : '';
}
function sanitize_email($value)
{
    return $value;
}
function absint($value)
{
    return abs((int) $value);
}
function get_locale()
{
    return 'en_US';
}
function get_woocommerce_currency()
{
    return $GLOBALS['currency'];
}
function get_option($name, $default = false)
{
    return $name === 'komoju_woocommerce_secret_key' ? 'sk_test_fixture' : $default;
}
function wc_format_decimal($value, $decimals)
{
    return number_format($value, $decimals, '.', '');
}
function wc_get_price_decimals()
{
    return 2;
}
function wc_get_order($id)
{
    return $GLOBALS['order'];
}
function wc_add_notice($message, $type)
{
    $GLOBALS['notices'][] = [$message, $type];
}
function WC()
{
    return $GLOBALS['wc'];
}
function is_admin()
{
    return false;
}
function add_action($hook, $callback)
{
    $GLOBALS['actions'][$hook][] = $callback;
}
function add_filter()
{
}
function apply_filters($hook, $value)
{
    return $value;
}
function plugin_basename($file)
{
    return basename($file);
}
function wp_create_nonce($action)
{
    return 'nonce-' . $action;
}
function check_ajax_referer($action, $query_arg)
{
    if (($_REQUEST[$query_arg] ?? null) !== wp_create_nonce($action)) {
        finish_ajax_response('-1', 403);
    }

    return 1;
}

// WordPress terminates these responses; throwing would be caught by the real
// endpoint's catch (Throwable) and turn intentional 400 responses into 502s.
function finish_ajax_response($payload, $status)
{
    echo json_encode([
        'payload'      => $payload,
        'status'       => $status,
        'creates'      => $GLOBALS['http']->creates,
        'lookups'      => $GLOBALS['http']->lookups,
        'pays'         => $GLOBALS['http']->pays,
        'calculations' => WC()->cart ? WC()->cart->calculations : 0,
    ]);
    exit(0);
}
function wp_send_json_success($data, $status = 200)
{
    finish_ajax_response(['success' => true, 'data' => $data], $status);
}
function wp_send_json_error($data, $status = 200)
{
    finish_ajax_response(['success' => false, 'data' => $data], $status);
}

class WP_Error
{
    private $message;

    public function __construct($code, $message)
    {
        $this->message = $message;
    }

    public function get_error_message()
    {
        return $this->message;
    }
}
function is_wp_error($response)
{
    return $response instanceof WP_Error;
}
function wp_remote_retrieve_response_code($response)
{
    return $response['response']['code'];
}
function wp_remote_retrieve_body($response)
{
    return $response['body'];
}
function wp_remote_get($url, $args)
{
    return $GLOBALS['http']->get($url);
}
function wp_remote_post($url, $args)
{
    return $GLOBALS['http']->post($url, json_decode($args['body'], true));
}

class WC_Payment_Gateway
{
    public $id         = 'komoju_credit_card';
    public $has_fields = true;
    public $enabled    = 'yes';
    public $available  = true;

    public function get_order_total()
    {
        return WC()->cart->get_total('edit');
    }

    public function is_available()
    {
        return $this->enabled === 'yes' && $this->available;
    }

    public function payment_fields()
    {
    }
}

class TestCart
{
    public $total = 11000;
    public $next_total;
    public $empty        = false;
    public $calculations = 0;

    public function get_total($context = 'view')
    {
        return $this->total;
    }

    public function is_empty()
    {
        return $this->empty;
    }

    public function calculate_totals()
    {
        ++$this->calculations;
        if ($this->next_total !== null) {
            $this->total = $this->next_total;
        }
    }
}

class TestWC
{
    public $cart;
    public $gateways = [];

    public function payment_gateways()
    {
        return $this;
    }

    public function get_available_payment_gateways()
    {
        // WooCommerce filters unavailable/disabled gateways before returning them.
        return array_filter($this->gateways, function ($gateway) {
            return $gateway->is_available();
        });
    }

    public function api_request_url($gateway)
    {
        return 'https://shop.example/return';
    }
}

class TestOrder
{
    public $total    = 11000;
    public $currency = 'JPY';
    public $meta     = [];
    public $saves    = 0;

    public function get_total()
    {
        return $this->total;
    }

    public function get_currency()
    {
        return $this->currency;
    }

    public function get_meta($key)
    {
        return $this->meta[$key] ?? '';
    }

    public function update_meta_data($key, $value)
    {
        $this->meta[$key] = $value;
    }

    public function save()
    {
        ++$this->saves;
    }

    public function get_items()
    {
        return [];
    }

    public function has_billing_address()
    {
        return false;
    }

    public function has_shipping_address()
    {
        return false;
    }

    public function get_billing_email()
    {
        return 'buyer@example.test';
    }

    public function get_order_number()
    {
        return 42;
    }
}

class TestHttp
{
    public $creates  = [];
    public $lookups  = [];
    public $pays     = [];
    public $sessions = [];
    public $create_response;
    public $lookup_response;
    public $pay_response;
    public $create_overrides = [];

    public static function response($data, $status = 200)
    {
        return ['response' => ['code' => $status], 'body' => json_encode($data)];
    }

    public function get($url)
    {
        $id              = substr($url, strlen(KomojuApi::endpoint() . '/api/v1/sessions/'));
        $this->lookups[] = $id;

        return $this->lookup_response ?? self::response($this->sessions[$id] ?? ['error' => 'not found'], isset($this->sessions[$id]) ? 200 : 404);
    }

    public function post($url, $params)
    {
        if ($url === KomojuApi::endpoint() . '/api/v1/sessions') {
            $this->creates[] = $params;
            if ($this->create_response !== null) {
                return $this->create_response;
            }
            // Real KOMOJU session IDs are alphanumeric (not the old session_1 fixture).
            $id                  = 'session' . count($this->creates);
            $this->sessions[$id] = array_merge([
                'id'          => $id,
                'amount'      => $params['amount'],
                'currency'    => $params['currency'],
                'session_url' => 'https://komoju.example/sessions/' . $id,
            ], $this->create_overrides);

            return self::response($this->sessions[$id]);
        }
        if (preg_match('~/api/v1/sessions/([a-zA-Z0-9]+)/pay$~', $url, $matches)) {
            $this->pays[] = [$matches[1], $params];

            return $this->pay_response ?? self::response(['redirect_url' => 'https://shop.example/complete']);
        }
        throw new RuntimeException('Unexpected HTTP request: ' . $url);
    }
}

require_once ABSPATH . 'class-wc-gateway-komoju.php';
require_once ABSPATH . 'includes/class-wc-gateway-komoju-single-slug.php';
require_once ABSPATH . 'index.php';
woocommerce_komoju_init();

$fails = 0;
function check($label, $actual, $expected)
{
    global $fails;
    $pass = $actual === $expected;
    printf("%s %s\n", $pass ? '[PASS]' : '[FAIL]', $label);
    if (!$pass) {
        printf("       expected %s, got %s\n", var_export($expected, true), var_export($actual, true));
        ++$fails;
    }
}

function fixture($slug = 'credit_card')
{
    $GLOBALS['currency']        = 'JPY';
    $GLOBALS['notices']         = [];
    $GLOBALS['order']           = new TestOrder();
    $GLOBALS['http']            = new TestHttp();
    $wc                         = new TestWC();
    $wc->cart                   = new TestCart();
    $GLOBALS['wc']              = $wc;
    $_POST                      = [];
    $_REQUEST                   = [];
    $_SERVER['REQUEST_METHOD']  = 'POST';
    $gateway                    = (new ReflectionClass('WC_Gateway_Komoju_Single_Slug'))->newInstanceWithoutConstructor();
    $gateway->id                = 'komoju_' . $slug;
    $gateway->payment_method    = ['type_slug' => $slug];
    $gateway->publishableKey    = 'pk_test_fixture';
    $gateway->komoju_api        = new KomojuApi('sk_test_fixture');
    $gateway->locale            = 'en';
    $wc->gateways[$gateway->id] = $gateway;

    return $gateway;
}

function submit_token($gateway, $id, $post = [])
{
    $_POST = array_merge(['komoju_payment_token' => 'token_from_fields'], $post);
    if ($id !== null) {
        $_POST['komoju_fields_session_id'] = $id;
    }

    return $gateway->process_payment(42);
}

function check_fallback($label, $gateway, $id, $post = [])
{
    $http           = $GLOBALS['http'];
    $before_creates = count($http->creates);
    $before_pays    = count($http->pays);
    $result         = submit_token($gateway, $id, $post);
    $final_id       = 'session' . ($before_creates + 1);
    check($label . ': success', $result['result'], 'success');
    check($label . ': single final session', count($http->creates), $before_creates + 1);
    check($label . ': no pay', count($http->pays), $before_pays);
    check($label . ': current final session redirect', $result['redirect'] ?? null, 'https://komoju.example/sessions/' . $final_id);
    check($label . ': final session metadata', $GLOBALS['order']->get_meta('komoju_session_id'), $final_id);
    check($label . ': metadata saved', $GLOBALS['order']->saves, 1);
    check($label . ': no error notice', $GLOBALS['notices'], []);
}

function refresh($options = [])
{
    $process = proc_open([
        PHP_BINARY, '-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr',
        __FILE__, '--refresh', base64_encode(json_encode($options)),
    ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start AJAX subprocess');
    }
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status   = proc_close($process);
    $response = json_decode($output, true);
    if ($status !== 0 || $errors !== '' || !is_array($response)) {
        throw new RuntimeException('AJAX subprocess failed: ' . $errors . $output);
    }

    return $response;
}

// Each AJAX request gets its own PHP process so WP's exit behavior is preserved.
if (($argv[1] ?? '') === '--refresh') {
    $options = json_decode(base64_decode($argv[2]), true);
    $gateway = fixture();
    $_POST   = array_merge([
        'nonce'          => wp_create_nonce('komoju_fields_session'),
        'payment_method' => 'komoju_credit_card',
    ], $options['post'] ?? []);
    $_REQUEST                  = $_POST;
    $_SERVER['REQUEST_METHOD'] = $options['method']     ?? 'POST';
    $GLOBALS['currency']       = $options['currency']   ?? 'JPY';
    WC()->cart->next_total     = $options['next_total'] ?? null;
    WC()->cart->empty          = $options['empty']      ?? false;
    if (!empty($options['no_cart'])) {
        WC()->cart = null;
    }
    $gateway->enabled    = $options['enabled']   ?? 'yes';
    $gateway->available  = $options['available'] ?? true;
    $gateway->has_fields = $options['inline']    ?? true;
    if (!empty($options['foreign_gateway'])) {
        WC()->gateways[$gateway->id] = new WC_Payment_Gateway();
    }
    if (!empty($options['api_error'])) {
        $GLOBALS['http']->create_response = new WP_Error('http_request_failed', 'private API credentials or upstream detail');
    }
    ($GLOBALS['actions']['wc_ajax_komoju_fields_session'][0])();
    throw new RuntimeException('Endpoint did not terminate with a response');
}

// Regression: shipping is added after card authentication at JPY 11,000.
$gateway                                     = fixture();
$fields                                      = $gateway->create_session_for_fields();
$GLOBALS['order']->total                     = 12100;
$GLOBALS['order']->meta['komoju_session_id'] = 'previoussession';
check_fallback('shipping 11000 -> 12100', $gateway, $fields->id, ['amount' => 11000, 'currency' => 'JPY']);
check('shipping checks the submitted Fields session', $GLOBALS['http']->lookups, [$fields->id]);
check('final API amount includes shipping', $GLOBALS['http']->creates[1]['amount'], 12100);

$gateway = fixture();
$fields  = $gateway->create_session_for_fields();
$result  = submit_token($gateway, $fields->id);
check('matching amount keeps token flow', $result, ['result' => 'success', 'redirect' => 'https://shop.example/complete']);
check('matching amount fetches Fields session', $GLOBALS['http']->lookups, [$fields->id]);
check('matching amount creates one final session', count($GLOBALS['http']->creates), 2);
check('matching amount pays once', count($GLOBALS['http']->pays), 1);
check('matching amount pays final session, not Fields session', $GLOBALS['http']->pays[0][0] ?? null, 'session2');
check('matching token unchanged', $GLOBALS['http']->pays[0][1]['payment_details'] ?? null, 'token_from_fields');
check('matching customer email retained', $GLOBALS['http']->pays[0][1]['customer_email'] ?? null, 'buyer@example.test');
check('test mode metadata retained', $GLOBALS['order']->get_meta('komoju_test_mode'), 'true');
check('matching final session metadata', $GLOBALS['order']->get_meta('komoju_session_id'), 'session2');
check('matching metadata saved', $GLOBALS['order']->saves, 1);
check('matching amount has no notice', $GLOBALS['notices'], []);

$gateway                 = fixture();
$fields                  = $gateway->create_session_for_fields();
$GLOBALS['order']->total = 9900;
check_fallback('coupon 11000 -> 9900', $gateway, $fields->id);
check('final API amount includes coupon', $GLOBALS['http']->creates[1]['amount'], 9900);

$gateway                    = fixture();
$fields                     = $gateway->create_session_for_fields();
$GLOBALS['order']->currency = 'USD';
$GLOBALS['order']->total    = 110; // Same minor-unit amount, different currency.
check_fallback('currency mismatch', $gateway, $fields->id);
check('currency mismatch has equal API amounts', $GLOBALS['http']->creates[1]['amount'], $fields->amount);
check('final API currency comes from order', $GLOBALS['http']->creates[1]['currency'], 'USD');

foreach ([null, '', ['session1'], 123, '../session1', 'session-1', 'session_1'] as $id) {
    $gateway = fixture();
    $gateway->create_session_for_fields();
    $label = 'missing/malformed id ' . json_encode($id);
    check_fallback($label, $gateway, $id);
    check($label . ': no lookup', $GLOBALS['http']->lookups, []);
}

foreach (['amount', 'currency'] as $attribute) {
    foreach (['missing', 'null'] as $state) {
        $gateway = fixture();
        $fields  = $gateway->create_session_for_fields();
        if ($state === 'missing') {
            unset($GLOBALS['http']->sessions[$fields->id][$attribute]);
        } else {
            $GLOBALS['http']->sessions[$fields->id][$attribute] = null;
        }
        check_fallback('Fields API ' . $state . ' ' . $attribute, $gateway, $fields->id);
        check('incomplete Fields session was fetched', $GLOBALS['http']->lookups, [$fields->id]);
    }
}

$gateway                           = fixture();
$fields                            = $gateway->create_session_for_fields();
$GLOBALS['http']->create_overrides = ['amount' => 999];
check_fallback('final API session differs from order', $gateway, $fields->id);

// Lookup failures must not be mistaken for a safe context-mismatch redirect.
foreach ([
    'unknown session'     => TestHttp::response(['error' => 'not found'], 404),
    'lookup timeout'      => new WP_Error('http_request_failed', 'timeout'),
    'lookup invalid JSON' => ['response' => ['code' => 200], 'body' => 'not JSON'],
] as $label => $response) {
    $gateway                          = fixture();
    $fields                           = $gateway->create_session_for_fields();
    $GLOBALS['http']->lookup_response = $response;
    check($label . ': failure without redirect', submit_token($gateway, $fields->id), ['result' => 'failure']);
    check($label . ': one lookup', $GLOBALS['http']->lookups, [$fields->id]);
    check($label . ': no pay', $GLOBALS['http']->pays, []);
    check($label . ': no extra final session', count($GLOBALS['http']->creates), 2);
    check($label . ': original error notice', $GLOBALS['notices'], [['A payment processing error has occurred. Please review your input and try again.', 'error']]);
}

foreach ([
    'pay timeout'           => new WP_Error('http_request_failed', 'timeout'),
    'pay 422'               => TestHttp::response(['error' => 'invalid token'], 422),
    'pay invalid JSON'      => ['response' => ['code' => 200], 'body' => 'not JSON'],
    'unknown payment state' => TestHttp::response(['status' => 'pending']),
    'payment error'         => TestHttp::response(['error' => 'card declined']),
] as $label => $response) {
    $gateway                       = fixture();
    $fields                        = $gateway->create_session_for_fields();
    $GLOBALS['http']->pay_response = $response;
    check($label . ': failure without fallback redirect', submit_token($gateway, $fields->id), ['result' => 'failure']);
    check($label . ': no second final session', count($GLOBALS['http']->creates), 2);
    check($label . ': single pay attempt', count($GLOBALS['http']->pays), 1);
    check($label . ': notice retained', count($GLOBALS['notices']), 1);
    check($label . ': error notice type', $GLOBALS['notices'][0][1] ?? null, 'error');
}

$gateway                          = fixture();
$fields                           = $gateway->create_session_for_fields();
$GLOBALS['http']->create_response = new WP_Error('http_request_failed', 'final session timeout');
check('final session creation failure remains an error', submit_token($gateway, $fields->id), ['result' => 'failure']);
check('final session creation failure does not retry', count($GLOBALS['http']->creates), 2);
check('final session creation failure does not look up', $GLOBALS['http']->lookups, []);
check('final session creation failure does not pay', $GLOBALS['http']->pays, []);

$gateway = fixture('konbini');
$fields  = $gateway->create_session_for_fields();
check('matching non-card token flow preserved', submit_token($gateway, $fields->id)['redirect'] ?? null, 'https://shop.example/complete');
$_POST  = [];
$before = count($GLOBALS['http']->creates);
$result = $gateway->process_payment(42);
check('non-token checkout creates one final session', count($GLOBALS['http']->creates), $before + 1);
check('non-token checkout retains selected payment type', $GLOBALS['http']->creates[$before]['payment_types'], ['konbini']);
check('non-token checkout redirects to hosted page', $result['redirect'] ?? null, 'https://komoju.example/sessions/session3');
check('non-token checkout does not look up again', count($GLOBALS['http']->lookups), 1);
check('non-token checkout does not pay again', count($GLOBALS['http']->pays), 1);

$gateway                    = fixture();
$GLOBALS['currency']        = 'USD';
$GLOBALS['order']->currency = 'USD';
$GLOBALS['order']->total    = 110.25;
WC()->cart->total           = 110.25;
$fields                     = $gateway->create_session_for_fields();
check('decimal currency converted to minor units', $fields->amount, 11025);
check('matching decimal currency pays', submit_token($gateway, $fields->id)['redirect'] ?? null, 'https://shop.example/complete');

$gateway          = fixture();
WC()->cart->total = 0;
check('zero-total cart does not create Fields session', $gateway->create_session_for_fields(), null);
check('zero-total cart makes no HTTP request', $GLOBALS['http']->creates, []);

// Render the real Classic markup, and compare the hidden ID to its Fields session.
$gateway = fixture();
ob_start();
$gateway->payment_fields();
$classic = ob_get_clean();
check('Classic carries the rendered session id', strpos($classic, 'type="hidden" name="komoju_fields_session_id" value="session1"') !== false, true);
preg_match('/session="([^"]+)"/', $classic, $matches);
$rendered_session = json_decode(html_entity_decode($matches[1] ?? '', ENT_QUOTES), true);
check('Classic Fields uses the same hidden session id', $rendered_session['id'] ?? null, 'session1');
check('Classic Fields uses current cart amount', $rendered_session['amount'] ?? null, 11000);
check('Classic token input contract retained', strpos($classic, 'token name="komoju_payment_token"') !== false, true);

// WC_AJAX dispatches wc_ajax_* for guest and logged-in checkout requests.
check('guest/logged-in WC AJAX endpoint registered', count($GLOBALS['actions']['wc_ajax_komoju_fields_session'] ?? []), 1);
$response = refresh(['next_total' => 12100, 'post' => ['amount' => 1, 'currency' => 'USD']]);
check('refresh JSON success wrapper', $response['payload']['success'], true);
check('refresh HTTP status', $response['status'], 200);
check('refresh recalculates totals', $response['calculations'], 1);
check('refresh ignores browser amount', $response['payload']['data']['amount'], 12100);
check('refresh ignores browser currency', $response['payload']['data']['currency'], 'JPY');
check('refresh sends recalculated amount to API', $response['creates'][0]['amount'], 12100);
check('refresh sends cart currency to API', $response['creates'][0]['currency'], 'JPY');
check('refresh creates one Fields session', count($response['creates']), 1);
check('refresh returns Fields session id', $response['payload']['data']['id'], 'session1');
check('refresh never pays a session', $response['pays'], []);

foreach ([
    'missing nonce' => null,
    'invalid nonce' => 'wrong',
    'array nonce'   => ['wrong'],
] as $label => $nonce) {
    $response = refresh(['post' => ['nonce' => $nonce]]);
    check($label . ': forbidden', $response['status'], 403);
    check($label . ': WP nonce error body', $response['payload'], '-1');
    check($label . ': no recalculation', $response['calculations'], 0);
    check($label . ': no HTTP requests', $response['creates'], []);
}

foreach ([
    'GET instead of POST' => ['method' => 'GET'],
    'empty cart'          => ['empty' => true],
    'missing cart'        => ['no_cart' => true],
    'zero cart total'     => ['next_total' => 0],
    'disabled gateway'    => ['enabled' => 'no'],
    'unavailable gateway' => ['available' => false],
    'non-inline gateway'  => ['inline' => false],
    'non-KOMOJU gateway'  => ['foreign_gateway' => true],
    'unknown gateway'     => ['post' => ['payment_method' => 'not_komoju']],
    'missing gateway'     => ['post' => ['payment_method' => null]],
    'array gateway'       => ['post' => ['payment_method' => ['komoju_credit_card']]],
] as $label => $options) {
    $response = refresh($options);
    check($label . ': error response', $response['payload'], ['success' => false, 'data' => null]);
    check($label . ': HTTP status', $response['status'], 400);
    check($label . ': no session create', $response['creates'], []);
    check($label . ': no pay', $response['pays'], []);
}

$response = refresh(['api_error' => true]);
check('refresh API failure returns generic error', $response['payload'], ['success' => false, 'data' => null]);
check('refresh API failure status', $response['status'], 502);
check('refresh API failure has one attempt', count($response['creates']), 1);
check('refresh API failure never pays', $response['pays'], []);
check('refresh does not leak API details', strpos(json_encode($response['payload']), 'private') === false, true);

printf("\n%s\n", $fails ? "FAILED ($fails)" : 'OK');
exit($fails ? 1 : 0);
