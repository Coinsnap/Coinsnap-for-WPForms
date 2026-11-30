<?php
// Run: php tests/rates-independent-test.php
// With Coinsnap as the provider the amount check must not depend on the coingecko rates service: Coinsnap converts
// the amount itself. Before, a rates service that timed out made every payment fail with "API connection is not
// established", and a rate-limited one (429) with "ratesLoadingError". BTCPay still needs the rates.
if (PHP_SAPI !== 'cli') { exit; }
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
define('COINSNAP_CURRENCIES', ['EUR', 'USD', 'SATS', 'BTC', 'CAD', 'JPY', 'GBP', 'CHF', 'RUB']);
function esc_html($s) { return (string) $s; }
require __DIR__ . '/../library/loader.php';

// The rates service: 'timeout' (no answer), 'limited' (HTTP 429) or 'up'. Every request is counted.
class RatesHttp implements \Coinsnap\Http\ClientInterface {
    public $mode = 'timeout';
    public $requests = 0;
    public function request(string $method, string $url, array $headers = [], string $body = ''): \Coinsnap\Http\ResponseInterface {
        $this->requests++;
        if ($this->requests > 10) {
            throw new \RuntimeException('the rates call does not stop retrying');
        }
        if ($this->mode === 'timeout') {
            throw new \Coinsnap\Exception\ConnectException('cURL error 28: Operation timed out', 0);
        }
        if ($this->mode === 'limited') {
            return new \Coinsnap\Http\Response(429, '{"status":{"error_code":429}}', []);
        }
        return new \Coinsnap\Http\Response(200, json_encode(['rates' => ['btc' => ['value' => 1], 'eur' => ['value' => 80000]]]), []);
    }
}
// No waiting between the retries of a rate-limited rates call.
if (!function_exists('Coinsnap\Client\sleep')) { eval('namespace Coinsnap\Client; function sleep($s) { return 0; }'); }

$failures = 0;
$check = function ($ok, $label) use (&$failures) { echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n"; if (!$ok) { $failures++; } };
$run = function (RatesHttp $http, ...$args) {
    try {
        return (new \Coinsnap\Client\Invoice('https://app.coinsnap.io', 'key', $http))->checkPaymentData(...$args);
    } catch (\Throwable $e) {
        return get_class($e);
    }
};

// Child process for the last check.
if (($argv[1] ?? '') === 'up') {
    $http = new RatesHttp();
    $http->mode = 'up';
    $r = $run($http, 10.0, 'EUR', 'lightning');
    echo (is_array($r) && $r['result'] === true && $r['rate'] > 0 && $http->requests === 1) ? 'OK' : 'NO';
    exit;
}

foreach (['timeout', 'limited'] as $mode) {
    $http = new RatesHttp();
    $http->mode = $mode;
    $r = $run($http, 10.0, 'EUR');
    $check(is_array($r) && $r['result'] === true, "rates service $mode: a Coinsnap payment of 10 EUR is accepted");
    $r = $run($http, 0, 'EUR', 'coinsnap', 'calculation');
    $check(is_array($r) && $r['result'] === true && $r['min_value'] === 0.01, "rates service $mode: the connection check still reports the minimum amount");
    $r = $run($http, 0.001, 'EUR');
    $check(is_array($r) && $r['result'] === false && $r['error'] === 'amountError', "rates service $mode: an amount below the minimum is still refused");
    $r = $run($http, 10.0, 'XYZ');
    $check(is_array($r) && $r['result'] === false && $r['error'] === 'currencyError', "rates service $mode: an unsupported currency is still refused");
    $check($http->requests === 0, "rates service $mode: the Coinsnap check makes no request to it");
}

// BTCPay needs the rates. A rate-limited rates service is asked at most 3 times, then the check fails.
$http = new RatesHttp();
$http->mode = 'limited';
$r = $run($http, 10.0, 'EUR', 'bitcoin');
$check(is_array($r) && $r['result'] === false && $r['error'] === 'ratesLoadingError' && $http->requests === 3, 'BTCPay, rates service limited: 3 tries, then "ratesLoadingError" (no endless retry)');

// With working rates BTCPay is unchanged. Its own process: the rates are kept in a constant once loaded.
$check(trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=0 ' . escapeshellarg(__FILE__) . ' up')) === 'OK', 'BTCPay (lightning): rates are loaded and the rate is returned');

echo $failures === 0 ? "\nALL PASS\n" : "\n$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
