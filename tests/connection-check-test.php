<?php
// Standalone test of the admin connection check (the AJAX handler behind the status line in the form builder),
// with minimal WordPress / WPForms Pro stubs and a fake HTTP API. The handler ends with exit(), so every case
// runs in a child process. Run: php tests/connection-check-test.php
namespace {
if (PHP_SAPI !== 'cli') { exit; }
define('ABSPATH', '/');
define('COINSNAP_WPFORMS_VERSION', '9.9.9');
define('COINSNAP_WPFORMS_REFERRAL_CODE', 'REF');
define('COINSNAP_WPFORMS_URL', 'https://shop.test/wp-content/plugins/coinsnap-for-wpforms/');
define('COINSNAP_SERVER_URL', 'https://app.coinsnap.io');
define('COINSNAP_CURRENCIES', ['EUR', 'USD', 'SATS', 'BTC']);
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);

if (($argv[1] ?? '') !== 'child') {
    $fail = 0;
    $check = function ($ok, $label) use (&$fail) { echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n"; if (!$ok) { $fail++; } };
    // Runs one case in a child process; returns [the answer or null, raw output, state after the run].
    $run = function (array $case) {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=' . (E_ALL & ~E_DEPRECATED) . ' ' . escapeshellarg(__FILE__) . ' child ' . escapeshellarg(json_encode($case)) . ' 2>&1', $out);
        $answer = json_decode($out[0] ?? '', true);
        $state = json_decode($out[count($out) - 1] ?? '', true);
        return [is_array($answer) ? $answer : null, implode("\n", $out), is_array($state) ? $state : []];
    };

    // --- the form ID comes from the verified request, not from the saved form content
    [$json, $raw, $state] = $run(['form_has_id' => false]);
    $check(($json['result'] ?? null) === true && in_array('POST /webhooks', $state['http'] ?? [], true), 'form content without an ID: the webhook of the requested form is registered, status "connected"');
    $check(isset($state['secrets']) && count($state['secrets']) === 1 && strpos((string) key($state['secrets']), '5') !== false, 'form content without an ID: the secret is stored for the requested form (5)');
    [$json, $raw, $state] = $run(['form_has_id' => 99]);
    $check(count(preg_grep('#form-id=5#', $state['urls'] ?? [])) === 1 && count(preg_grep('#form-id=99#', $state['urls'] ?? [])) === 0, 'form content with another ID: the webhook URL is the one of the requested form');

    // --- the admin is told why the connection failed
    $reasons = [
        'wrong API key or Store ID (401)' => [[401, ['message' => 'Unauthorized']], 'the API key or the Store ID was refused', 'HTTP 401: Unauthorized'],
        'store not found (400)' => [[400, ['errors' => [['message' => "Store doesn't exist."]]]], 'the store was not found', 'HTTP 400: Store doesn&#039;t exist.'],
        'too many requests (429)' => [[429, ['message' => 'Too many requests']], 'too many requests', 'HTTP 429'],
        'server error (500)' => [[500, ['error' => 'An error occurred.']], 'answered with an error', 'HTTP 500'],
        'server not reachable' => ['timeout', 'could not be reached', ''],
        'answer that is not a store' => [[200, 'not a store'], 'an unexpected error occurred', ''],
    ];
    foreach ($reasons as $label => [$store, $expected, $detail]) {
        [$json, $raw, $state] = $run(['store' => $store]);
        $message = (string) ($json['message'] ?? '');
        $check(($json['result'] ?? null) === false && strpos($message, 'WP Forms: API connection is not established: ') === 0 && strpos($message, $expected) !== false && ($detail === '' || strpos($message, $detail) !== false), "status, $label: says \"$expected\"");
        $check(strpos($state['log'] ?? '', 'API connection check failed status=' . ((is_array($store) && $store[0] !== 200) ? $store[0] : 0)) !== false, "$label: logged with the HTTP status");
        $check(strpos($raw, 'SECRETKEY') === false && strpos($raw, 'store1') === false, "$label: no API key or store ID in the answer or the log");
    }

    // --- a refused webhook: the API's reason is shown to the admin (escaped) and logged
    $refusals = [
        'not HTTPS' => [[400, ['message' => 'Webhook URL must be a valid HTTPS URL.', 'field' => 'url']], '(Webhook: Webhook URL must be a valid HTTPS URL. (HTTP 400))'],
        'not reachable' => [[400, ['message' => 'The provided URL (https://shop.test/index.php?wpforms-listener=coinsnap) is not reachable. Please ensure that the URL is correct.']], 'is not reachable'],
        'webhook limit' => [[403, ['message' => 'This store has reached its webhook limit']], 'This store has reached its webhook limit (HTTP 403)'],
        'no reason given' => [[500, []], '(Webhook: HTTP 500)'],
        'not reachable (network)' => ['timeout', '(Webhook: the payment server could not be reached)'],
    ];
    foreach ($refusals as $label => [$create, $expected]) {
        [$json, $raw, $state] = $run(['create' => $create]);
        $message = (string) ($json['message'] ?? '');
        $check(($json['result'] ?? null) === false && strpos($message, 'Coinsnap server is disconnected (Webhook') !== false && strpos($message, $expected) !== false, "webhook refused, $label: the admin sees \"$expected\"");
        $check(strpos($state['log'] ?? '', 'API webhook registration failed status=' . (is_array($create) ? $create[0] : 0)) !== false, "webhook refused, $label: logged with the HTTP status");
    }
    [$json, $raw, $state] = $run(['create' => [400, ['message' => '<script>alert(1)</script>' . str_repeat('x & y ', 100)]]]);
    $message = (string) ($json['message'] ?? '');
    $check(strpos($message, '<') === false && strpos($message, '&amp;') !== false && strlen($message) < 420, 'webhook refused: the reason is escaped plain text of at most 200 characters');
    [$json, $raw, $state] = $run([]);
    $check(($json['result'] ?? null) === true && strpos($json['message'], 'Coinsnap server is connected (Min order amount is 0.01 EUR)') !== false, 'store without webhooks, webhook accepted: connected');

    exit($fail ? 1 : 0);
}

// ---------------------------------------------------------------- child: one case
$case = json_decode($argv[2], true) + ['store' => [200, ['storeId' => 'store1']], 'create' => null, 'form_has_id' => 5];
$GLOBALS['t_case'] = $case;
$GLOBALS['t_options'] = [];
$GLOBALS['t_http'] = [];
$GLOBALS['t_urls'] = [];
$_POST = ['_wpnonce' => 'good', 'form_id' => '5'];

function add_action(...$a) {}
function add_filter(...$a) {}
function is_admin() { return true; }
function is_ssl() { return true; }
function __($s, $d = null) { return $s; }
function esc_html__($s, $d = null) { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_url($s) { return $s; }
function esc_url_raw($s) { return $s; }
function sanitize_text_field($s) { return $s; }
function wp_unslash($s) { return $s; }
function wp_strip_all_tags($s) { return trim(strip_tags((string) $s)); }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
function absint($v) { return abs((int) $v); }
function apply_filters($h, $v) { return $v; }
function home_url($p = '') { return 'https://shop.test/' . ltrim($p, '/'); }
function add_query_arg($a, $u) { return $u . '?' . http_build_query($a); }
function admin_url($p) { return 'https://shop.test/wp-admin/' . $p; }
function get_option($k, $d = false) { return $GLOBALS['t_options'][$k] ?? $d; }
function update_option($k, $v, $a = null) { $GLOBALS['t_options'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['t_options'][$k]); return true; }
function get_transient($k) { return false; }
function set_transient($k, $v, $e = 0) { return true; }
function check_ajax_referer($a, $f = false, $die = true) { return ($_POST[$f] ?? '') === 'good'; }
function wp_send_json_error($v = null, $code = 0) { echo json_encode(['success' => false]); exit; }
function wpforms_current_user_can($c, $id = 0) { return true; }
function wpforms_get_currency() { return 'EUR'; }
function wpforms_log(...$a) {}
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
class T_WP_Error { public function get_error_message() { return 'cURL error 28: Operation timed out'; } public function get_error_code() { return 'http_request_failed'; } }
function is_wp_error($v) { return $v instanceof T_WP_Error; }
class T_Headers { public function getAll() { return []; } }
function wp_remote_retrieve_headers($r) { return new T_Headers(); }
// Fake API as the real backend answers; the case can override the store lookup and the webhook creation ('timeout' = no answer).
function wp_remote_request($url, $args) {
    $c = $GLOBALS['t_case'];
    $GLOBALS['t_http'][] = $args['method'] . ' ' . preg_replace('#^https://[^/]+/api/v1/stores/store1#', '', $url);
    $json = function ($v, $code = 200) { return ['response' => ['code' => $code], 'body' => json_encode($v)]; };
    $answer = function ($spec) use ($json) { return $spec === 'timeout' ? new T_WP_Error() : $json($spec[1], $spec[0]); };
    if ($args['method'] === 'GET' && substr($url, -7) === '/store1') { return $answer($c['store']); }
    if ($args['method'] === 'GET' && substr($url, -9) === '/webhooks') { return $json(['message' => 'No webhooks found.'], 400); }
    if ($args['method'] === 'POST' && substr($url, -9) === '/webhooks') {
        $body = json_decode($args['body'], true);
        $GLOBALS['t_urls'][] = $body['url'];
        return $answer($c['create'] ?? [200, ['id' => '7', 'secret' => $body['secret'], 'url' => $body['url']]]);
    }
    return ['response' => ['code' => 404], 'body' => '{}'];
}
class T_Form {
    public function get($id, $args = []) {
        $form = ['settings' => ['form_title' => 'Pay'], 'payments' => ['coinsnap' => ['enable' => '1', 'coinsnap_provider' => 'coinsnap', 'store_id' => 'store1', 'api_key' => 'SECRETKEY']]];
        if ($GLOBALS['t_case']['form_has_id'] !== false) { $form['id'] = $GLOBALS['t_case']['form_has_id']; }
        return $form;
    }
}
class T_WPForms { public function obj($n) { return new T_Form(); } public function get($n) { return new T_Form(); } }
function wpforms() { return new T_WPForms(); }
class WPForms_Payment { public $form_data = []; public $slug; public $version; public $name; public $priority; public $icon; }
}

namespace WPForms\Db\Payments { class ValueValidator {} }

namespace {
// The plugin's log lines go to a file and are handed back, with the requests made, as the last output line.
$GLOBALS['t_logfile'] = tempnam(sys_get_temp_dir(), 'wpflog');
ini_set('error_log', $GLOBALS['t_logfile']);
register_shutdown_function(function () {
    $log = (string) file_get_contents($GLOBALS['t_logfile']);
    unlink($GLOBALS['t_logfile']);
    $secrets = [];
    foreach ($GLOBALS['t_options'] as $name => $value) {
        if (is_array($value)) { foreach ($value as $key => $entry) { if (is_array($entry) && isset($entry['secret'])) { $secrets[$key] = 1; } } }
    }
    echo "\n" . json_encode(['log' => $log, 'http' => $GLOBALS['t_http'], 'urls' => $GLOBALS['t_urls'], 'secrets' => $secrets]);
});
require dirname(__DIR__) . '/library/loader.php';
require dirname(__DIR__) . '/src/Security.php';
require dirname(__DIR__) . '/src/Metadata.php';
require dirname(__DIR__) . '/src/Plugin.php';
$plugin = new \WPFormsCoinsnap\Plugin();
$plugin->slug = 'coinsnap';
$plugin->coinsnapConnectionHandler();
}
