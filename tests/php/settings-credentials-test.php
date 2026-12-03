<?php

/**
 * Exercise credential settings without WordPress or a database.
 * Run: php tests/php/settings-credentials-test.php
 */
define('ABSPATH', dirname(__DIR__, 2) . '/');

$options         = [];
$legacy_settings = [];
$filters         = [];
$current_section = 'api_settings';

function __($text, $domain = null)
{
    return $text;
}
function esc_html($text)
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}
function esc_attr($text)
{
    return esc_html($text);
}
function esc_html__($text, $domain = null)
{
    return esc_html($text);
}
function esc_url($url)
{
    return esc_attr($url);
}
function admin_url($path)
{
    return 'https://store.example/wp-admin/' . $path;
}
function get_option($name, $default = false)
{
    return array_key_exists($name, $GLOBALS['options']) ? $GLOBALS['options'][$name] : $default;
}
function update_option($name, $value, $autoload = null)
{
    $GLOBALS['options'][$name] = $value;
}
function delete_option($name)
{
    unset($GLOBALS['options'][$name]);
}
function add_action()
{
}
function add_filter($hook, $callback, $priority = 10, $accepted_args = 1)
{
    $GLOBALS['filters'][$hook][$priority][] = [$callback, $accepted_args];
}
function apply_filters($hook, $value, ...$args)
{
    $callbacks = $GLOBALS['filters'][$hook] ?? [];
    ksort($callbacks);
    foreach ($callbacks as $registered) {
        foreach ($registered as [$callback, $accepted_args]) {
            $value = call_user_func_array($callback, array_slice(array_merge([$value], $args), 0, $accepted_args));
        }
    }

    return $value;
}
function WC()
{
    static $woocommerce;
    if (!$woocommerce) {
        $woocommerce = new class {
            public function api_request_url($name)
            {
                return 'https://store.example/wc-api/' . $name;
            }
        };
    }

    return $woocommerce;
}

class WC_Settings_Page
{
    public $id;
    public $label;

    public function __construct()
    {
    }

    public function save()
    {
        foreach ($_POST as $name => $raw_value) {
            $value = apply_filters('woocommerce_admin_settings_sanitize_option_' . $name, $raw_value, ['id' => $name], $raw_value);
            update_option($name, $value);
        }
    }

    public function output()
    {
    }
}
class WC_Admin_Settings
{
    public static $errors = [];

    public static function add_error($message)
    {
        self::$errors[] = $message;
    }
}
class WC_Gateway_Komoju
{
    public static function get_legacy_setting($name, $default = '')
    {
        return array_key_exists($name, $GLOBALS['legacy_settings']) ? $GLOBALS['legacy_settings'][$name] : $default;
    }

    public static function komoju_is_test_mode()
    {
        return false;
    }
}

require_once ABSPATH . 'class-wc-settings-page-komoju.php';

function expect($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function render_settings($page)
{
    ob_start();
    $page->output();

    return ob_get_clean();
}
function render_secret($page, $field)
{
    ob_start();
    $page->output_secret_field($field);

    return ob_get_clean();
}
function expect_configuration_error($configured, $context)
{
    if ($configured) {
        expect(WC_Admin_Settings::$errors === [], $context . ': configured credentials must save without errors');
    } else {
        expect(count(WC_Admin_Settings::$errors) === 1, $context . ': missing webhook secret must produce one error');
        expect(strpos(WC_Admin_Settings::$errors[0], 'Webhook Secret Token') !== false, $context . ': error must identify the missing setting');
        expect(strpos(WC_Admin_Settings::$errors[0], 'API settings') !== false, $context . ': error must explain how to configure it');
    }
}

$page           = new WC_Settings_Page_Komoju();
$webhook_option = 'komoju_woocommerce_webhook_secret';
$cases          = [
    'missing'                         => [[], [], false],
    'null'                            => [[$webhook_option => null], [], false],
    'empty'                           => [[$webhook_option => ''], [], false],
    'whitespace'                      => [[$webhook_option => " \t\r\n"], [], false],
    'legacy null'                     => [[], ['webhookSecretToken' => null], false],
    'legacy empty'                    => [[], ['webhookSecretToken' => ''], false],
    'legacy whitespace'               => [[], ['webhookSecretToken' => " \t\r\n"], false],
    'configured'                      => [[$webhook_option => 'current-webhook-token'], [], true],
    'legacy configured'               => [[], ['webhookSecretToken' => 'legacy-webhook-token'], true],
    'null with legacy'                => [[$webhook_option => null], ['webhookSecretToken' => 'legacy-webhook-token'], true],
    'empty with legacy'               => [[$webhook_option => ''], ['webhookSecretToken' => 'legacy-webhook-token'], true],
    'false with legacy'               => [[$webhook_option => false], ['webhookSecretToken' => 'legacy-webhook-token'], true],
    'zero with legacy'                => [[$webhook_option => '0'], ['webhookSecretToken' => 'legacy-webhook-token'], true],
    'whitespace overrides legacy'     => [[$webhook_option => " \t"], ['webhookSecretToken' => 'legacy-webhook-token'], false],
    'current overrides legacy'        => [[$webhook_option => 'current-webhook-token'], ['webhookSecretToken' => 'legacy-webhook-token'], true],
];

foreach ($cases as $name => [$stored_options, $stored_legacy, $configured]) {
    $options         = $stored_options;
    $legacy_settings = $stored_legacy;

    foreach (['', 'api_settings'] as $section) {
        $current_section = $section;
        for ($visit = 0; $visit < 2; ++$visit) {
            $output = render_settings($page);
            expect((strpos($output, 'komoju-webhook-secret-notice') !== false) === !$configured, $name . ': warning must follow the effective configuration on every visit');
            if (!$configured) {
                expect(strpos($output, 'notice notice-warning') !== false, $name . ': missing secret must render a warning');
                expect(strpos($output, 'is-dismissible') === false, $name . ': warning must remain visible until configured');
                expect(strpos($output, 'Connect your KOMOJU account') !== false, $name . ': warning must allow initial account setup');
                expect(strpos($output, 'API settings') !== false, $name . ': warning must explain manual configuration');
            }
        }

        $_POST                     = [];
        WC_Admin_Settings::$errors = [];
        $page->save();
        expect_configuration_error($configured, $name . ' unchanged save');
    }

    $current_section = 'api_settings';
    $fields          = array_column($page->get_settings(), null, 'id');
    $field_output    = render_secret($page, $fields[$webhook_option]);
    expect(strpos($field_output, 'value=""') !== false, $name . ': webhook input must remain write-only');
    expect(strpos($field_output, ' required') === false, $name . ': blank inputs must remain available for retention');
    expect((strpos($field_output, str_repeat('•', 16)) !== false) === $configured, $name . ': masked hint must follow the effective configuration');
    foreach (['current-webhook-token', 'legacy-webhook-token'] as $secret) {
        expect(strpos($field_output, $secret) === false, $name . ': stored secrets must not be rendered');
    }

    foreach (['', " \t\r\n"] as $blank) {
        $previous                  = get_option($webhook_option);
        $_POST                     = [$webhook_option => $blank];
        WC_Admin_Settings::$errors = [];
        $page->save();
        expect(get_option($webhook_option) === $previous, $name . ': blank input must retain the stored value');
        expect($legacy_settings === $stored_legacy, $name . ': blank input must leave legacy credentials intact');
        expect_configuration_error($configured, $name . ' blank save');
    }

    $_POST                     = [$webhook_option => '  replacement-webhook-token  '];
    WC_Admin_Settings::$errors = [];
    $page->save();
    expect(get_option($webhook_option) === 'replacement-webhook-token', $name . ': replacement secret must be saved without surrounding whitespace');
    expect($legacy_settings === $stored_legacy, $name . ': replacement must leave legacy settings untouched');
    expect_configuration_error(true, $name . ' replacement save');
    expect(strpos(render_settings($page), 'komoju-webhook-secret-notice') === false, $name . ': warning must disappear after configuration');
}

foreach (['secret_key' => 'sk', 'publishable_key' => 'pk'] as $setting_name => $prefix) {
    $option_name     = 'komoju_woocommerce_' . $setting_name;
    $existing        = $prefix . '_live_Existing123';
    $options         = [$webhook_option => 'configured-webhook-token', $option_name => $existing];
    $legacy_settings = [];

    foreach (['', " \t\n"] as $blank) {
        $_POST                     = [$option_name => $blank];
        WC_Admin_Settings::$errors = [];
        $page->save();
        expect(get_option($option_name) === $existing, $setting_name . ': blank input must preserve the key');
        expect(WC_Admin_Settings::$errors === [], $setting_name . ': blank retention must not produce errors');
    }

    foreach ([$prefix . '_live_', $prefix . '_test_', $prefix . '_other_Token123', 'wrong_live_Token123', $prefix . '_live_Token_123'] as $invalid) {
        $_POST                     = [$option_name => $invalid];
        WC_Admin_Settings::$errors = [];
        $page->save();
        expect(get_option($option_name) === $existing, $setting_name . ': invalid input must not replace an existing key');
        expect(count(WC_Admin_Settings::$errors) === 1, $setting_name . ': invalid key must produce an error');
    }

    foreach (['live', 'test'] as $mode) {
        $replacement               = $prefix . '_' . $mode . '_Replacement123';
        $_POST                     = [$option_name => '  ' . $replacement . '  '];
        WC_Admin_Settings::$errors = [];
        $page->save();
        expect(get_option($option_name) === $replacement, $setting_name . ': valid key must replace the existing key');
        expect(WC_Admin_Settings::$errors === [], $setting_name . ': valid key must not produce errors');
        $fields = array_column($page->get_settings(), null, 'id');
        $output = render_secret($page, $fields[$option_name]);
        expect(strpos($output, 'value=""') !== false, $setting_name . ': key input must remain write-only');
        expect(strpos($output, $replacement) === false, $setting_name . ': saved keys must not be rendered');
        expect(strpos($output, $prefix . '_' . $mode . '_' . str_repeat('•', 16)) !== false, $setting_name . ': saved keys must use a masked hint');
        expect(strpos($output, 'pattern="^' . $prefix . '_(live|test)_[A-Za-z0-9]+$"') !== false, $setting_name . ': browser validation must retain the nonempty key pattern');
        expect(strpos($output, ' required') === false, $setting_name . ': blank retention must not be blocked by browser validation');
    }
}

printf("OK\n");
