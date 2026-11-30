<?php
// Standalone test: a store without webhooks. The real Coinsnap API answers GET /stores/{id}/webhooks with
// 400 {"message":"No webhooks found."}; that is an empty list, so the form's webhook must be registered.
// Every other failure of that call stays an error. Minimal WordPress stubs and a fake HTTP API.
// Run: php tests/empty-webhook-list-test.php
if (PHP_SAPI !== 'cli') { exit; }
define('ABSPATH', '/');
define('COINSNAP_SERVER_URL', 'https://app.coinsnap.io');
define('DAY_IN_SECONDS', 86400);
$GLOBALS['t_options'] = [];
$GLOBALS['t_webhooks'] = [];
$GLOBALS['t_list'] = null;
$GLOBALS['t_posts'] = 0;
function esc_html($s) { return $s; }
function esc_url($s) { return $s; }
function esc_url_raw($s) { return $s; }
function home_url($p = '') { return 'https://shop.test/' . ltrim($p, '/'); }
function add_query_arg($a, $u) { return $u . '?' . http_build_query($a); }
function get_option($k, $d = false) { return $GLOBALS['t_options'][$k] ?? $d; }
function update_option($k, $v, $a = null) { $GLOBALS['t_options'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['t_options'][$k]); return true; }
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
function is_wp_error($v) { return false; }
function wp_strip_all_tags($s) { return trim(strip_tags((string) $s)); }
function __($s, $d = null) { return $s; }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
class T_Headers { public function getAll() { return []; } }
function wp_remote_retrieve_headers($r) { return new T_Headers(); }
// The webhook calls as the real backend answers them; $GLOBALS['t_list'] overrides the answer to the list call.
function wp_remote_request($url, $args) {
    $json = function ($v, $code = 200) { return ['response' => ['code' => $code], 'body' => json_encode($v)]; };
    if ($args['method'] === 'GET' && substr($url, -9) === '/webhooks') {
        if ($GLOBALS['t_list'] !== null) { return $json($GLOBALS['t_list'][1], $GLOBALS['t_list'][0]); }
        return $GLOBALS['t_webhooks'] ? $json(array_values($GLOBALS['t_webhooks'])) : $json(['message' => 'No webhooks found.'], 400);
    }
    if ($args['method'] === 'GET' && preg_match('#/webhooks/(\w+)$#', $url, $m)) {
        return isset($GLOBALS['t_webhooks'][$m[1]]) ? $json($GLOBALS['t_webhooks'][$m[1]]) : $json(['message' => "Webhook doesn't exist"], 400);
    }
    if ($args['method'] === 'POST' && substr($url, -9) === '/webhooks') {
        $GLOBALS['t_posts']++;
        $body = json_decode($args['body'], true);
        $GLOBALS['t_webhooks']['7'] = ['id' => '7', 'enabled' => 1, 'url' => $body['url'], 'events' => ['New']];
        return $json(['id' => '7', 'secret' => $body['secret'], 'url' => $body['url'], 'events' => ['New']]);
    }
    return ['response' => ['code' => 404], 'body' => '{}'];
}
require dirname(__DIR__) . '/library/loader.php';
require dirname(__DIR__) . '/src/Security.php';

use WPFormsCoinsnap\Security;

$fail = 0;
$check = function ($ok, $label) use (&$fail) { echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n"; if (!$ok) { $fail++; } };
$list = function () {
    try {
        return (new \Coinsnap\Client\Webhook('https://app.coinsnap.io', 'key'))->getWebhooks('store1');
    } catch (\Throwable $e) {
        return get_class($e) . ' ' . $e->getCode();
    }
};
$cfg = Security::config(5, ['coinsnap_provider' => 'coinsnap', 'store_id' => 'store1', 'api_key' => 'key']);

// --- a store without webhooks
$check($list() === [], 'store without webhooks (400 "No webhooks found."): empty list');
$check(Security::webhook_status($cfg) === 'missing', 'store without webhooks: the form\'s webhook is missing');
$check(Security::register_webhook($cfg) === true && $GLOBALS['t_posts'] === 1, 'store without webhooks: the form\'s webhook is created');
$check(Security::get_webhook_id($cfg) === '7' && strlen(Security::get_secret($cfg)) === 64, 'the webhook ID and secret are stored');
$check(Security::webhook_status($cfg) === 'ok', 'the next check finds the webhook');

// --- the stored webhook was deleted on the server and the store has none again
$GLOBALS['t_webhooks'] = [];
$check(Security::webhook_status($cfg) === 'missing' && Security::register_webhook($cfg) === true && $GLOBALS['t_posts'] === 2, 'stored webhook deleted on the server: created again');

// --- real failures of the list call are still errors and change nothing
$GLOBALS['t_webhooks'] = [];
$secret = Security::get_secret($cfg);
foreach ([[401, ['message' => 'Unauthorized']], [429, ['message' => 'Too many requests']], [500, ['error' => 'x']], [400, ['message' => 'Store ID is required.']], [404, []]] as $case) {
    $GLOBALS['t_list'] = $case;
    $result = $list();
    $check(is_string($result) && substr($result, -3) === (string) $case[0], 'list answers ' . $case[0] . ' ' . json_encode($case[1]) . ': still an exception');
    $check(Security::register_webhook($cfg) === false && $GLOBALS['t_posts'] === 2 && Security::get_secret($cfg) === $secret, 'list answers ' . $case[0] . ': nothing is created, the secret is kept');
}

exit($fail ? 1 : 0);
