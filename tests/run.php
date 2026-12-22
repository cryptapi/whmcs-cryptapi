<?php
/**
 * Dependency-free behavioural checks for the CryptAPI library.
 *
 * Runnable without WHMCS or Composer:   php tests/run.php   (or: composer test)
 *
 * Covers the WHMCS-independent logic: RSA-SHA256 signature verification over
 * the reconstructed request URL (exactly how CryptAPI signs its GET
 * callbacks), origin extraction, callback parsing, the per-coin address
 * field mapping, and the payment-history math (both bcmath and float paths
 * where observable).
 */

require __DIR__ . '/../modules/gateways/cryptapi/autoload.php';

use CryptApiGateway\Config\Config;
use CryptApiGateway\Models\AddressCallback;
use CryptApiGateway\Services\CoinRegistry;
use CryptApiGateway\Services\PaymentCalculator;
use CryptApiGateway\Support\Coins;
use CryptApiGateway\Support\Money;
use CryptApiGateway\Support\Url;
use CryptApiGateway\Validators\SignatureValidator;

$pass = 0;
$fail = 0;
function check($label, $cond)
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  PASS  $label\n";
    } else {
        $fail++;
        echo "  FAIL  $label\n";
    }
}

echo "== Signature verification (RSA-SHA256 over the full callback URL) ==\n";
$keys = openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($keys, $privatePem);
$pub = openssl_pkey_get_details($keys)['key'];

$signedUrl = 'https://shop.example.com/whmcs/modules/gateways/callback/cryptapi.php'
    . '?invoice_id=42&nonce=abc123&address_in=1addr&txid_in=0xdead&coin=btc'
    . '&value_coin=0.00123456&pending=0&uuid=UUID-1'
    . '&value_coin_convert=%7B%22USD%22%3A%2225.00%22%7D';
openssl_sign($signedUrl, $rawSig, $privatePem, OPENSSL_ALGO_SHA256);
$sigHeader = base64_encode($rawSig);

$validator = new SignatureValidator($pub);
check('valid signature accepted', $validator->verify($signedUrl, $sigHeader) === true);
check('tampered URL rejected', $validator->verify($signedUrl . '&x=1', $sigHeader) === false);
check('empty signature rejected', $validator->verify($signedUrl, '') === false);
check('garbage signature rejected', $validator->verify($signedUrl, base64_encode('nope')) === false);
check(
    'header extraction is case-insensitive',
    SignatureValidator::extractSignature(['X-Ca-Signature' => $sigHeader]) === $sigHeader
);

echo "\n== URL reconstruction from the configured origin (spoof-resistant) ==\n";
$requestUri = substr($signedUrl, strlen('https://shop.example.com'));
$server = ['REQUEST_URI' => $requestUri];
$rebuilt = Url::signedRequestUrl('https://shop.example.com/whmcs/', $server);
check('rebuilt URL equals the signed URL', $rebuilt === $signedUrl);
check('origin ignores subpath', Url::originFromBaseUrl('https://shop.example.com/whmcs/') === 'https://shop.example.com');
check('origin keeps port', Url::originFromBaseUrl('http://localhost:8080/whmcs') === 'http://localhost:8080');
check('signature verifies against reconstructed URL', $validator->verify($rebuilt, $sigHeader) === true);

echo "\n== Candidate URLs (request reconstruction first, fallbacks for drift) ==\n";
$serverWithHost = $server + ['HTTP_HOST' => 'shop.example.com', 'HTTPS' => 'on'];
$cands = Url::candidateSignedUrls('https://shop.example.com/whmcs/', $serverWithHost);
check('scheme+host+uri reconstruction is first candidate', $cands[0] === $signedUrl);
check('duplicates removed (configured == host candidate)', count($cands) === 2);
check('requestScheme honours X-Forwarded-Proto', Url::requestScheme(['HTTP_X_FORWARDED_PROTO' => 'https, http']) === 'https');
check('requestScheme defaults to http', Url::requestScheme([]) === 'http');

// Misconfigured System URL (www variant): the Host-header candidate still
// matches the URL CryptAPI actually signed.
$candsDrift = Url::candidateSignedUrls('https://www.example.com/', $serverWithHost);
check('drifted config still yields a matching candidate', in_array($signedUrl, $candsDrift, true));

echo "\n== POST body verification (post=1 callbacks) ==\n";
parse_str(parse_url($signedUrl, PHP_URL_QUERY), $params);
$postBody = http_build_query($params);
openssl_sign($postBody, $rawPostSig, $privatePem, OPENSSL_ALGO_SHA256);
$postSigHeader = base64_encode($rawPostSig);
check('signature over raw POST body verifies', $validator->verify($postBody, $postSigHeader) === true);
check('tampered POST body rejected', $validator->verify($postBody . '&x=1', $postSigHeader) === false);
check('GET signature does not verify a POST body', $validator->verify($postBody, $sigHeader) === false);

echo "\n== AddressCallback parsing ==\n";
$cb = AddressCallback::fromArray($params);
check('parses invoice_id passthrough', $cb->invoiceId() === 42);
check('parses nonce passthrough', $cb->nonce() === 'abc123');
check('parses uuid', $cb->uuid() === 'UUID-1');
check('parses coin lowercase', AddressCallback::fromArray(['coin' => 'BTC'])->coin() === 'btc');
check('parses value_coin', $cb->valueCoin() === '0.00123456');
check('parses address_in', $cb->addressIn() === '1addr');
check('pending=0 => confirmed', $cb->isConfirmed() === true);
check('pending=1 => not confirmed', AddressCallback::fromArray(['pending' => '1'])->isConfirmed() === false);
check('FIAT value read from value_coin_convert', $cb->valueFiat('usd') === '25.00');
check('FIAT value handles escaped JSON', AddressCallback::fromArray([
    'value_coin_convert' => '{\"EUR\": \"10.50\"}',
])->valueFiat('eur') === '10.50');
check('FIAT value handles JSON with HTML entities (WHMCS input escaping)', AddressCallback::fromArray([
    'value_coin_convert' => htmlspecialchars('{"AED":"36.74","USD":"10.01"}', ENT_QUOTES),
])->valueFiat('usd') === '10.01');
check('FIAT value missing currency -> 0', $cb->valueFiat('eur') === '0');
check('transactionId prefers txid, falls back to uuid', $cb->transactionId() === '0xdead'
    && AddressCallback::fromArray(['uuid' => 'U2'])->transactionId() === 'U2');

echo "\n== CoinRegistry::matchEnabled (per-coin address fields) ==\n";
$supported = [
    'btc' => ['name' => 'Bitcoin', 'logo' => 'l1'],
    'ltc' => ['name' => 'Litecoin', 'logo' => 'l2'],
    'trc20_usdt' => ['name' => 'USDT (TRC20)', 'logo' => 'l3'],
    'doge' => ['name' => 'Dogecoin', 'logo' => 'l4'],
];
$enabled = CoinRegistry::matchEnabled($supported, new Config([
    'btc_address' => 'bc1qexample',
    'trc20_usdt_address' => '  TN2Zfexample  ',
    'ltc_address' => '',
    // doge_address absent entirely
    'xmr_address' => '4AexampleNotSupported',
]));
check('coin with address enabled', $enabled['btc']['address'] === 'bc1qexample');
check('coin metadata carried over', $enabled['btc']['name'] === 'Bitcoin' && $enabled['btc']['logo'] === 'l1');
check('address whitespace trimmed', $enabled['trc20_usdt']['address'] === 'TN2Zfexample');
check('empty address disables the coin', !isset($enabled['ltc']));
check('absent field disables the coin', !isset($enabled['doge']));
check('configured-but-unsupported coin ignored', count($enabled) === 2);

echo "\n== CoinRegistry::supportedCoins (1-hour cache, 5-minute wait after a failure) ==\n";
// A stand-in client that returns a coin list or fails, and counts its calls.
$coinClient = new class extends \CryptApiGateway\Api\CryptApiClient {
    public $up = true;
    public $calls = 0;
    public function __construct() {}
    public function getSupportedCoins()
    {
        $this->calls++;
        if (!$this->up) {
            throw new \CryptApiGateway\Exception\ApiException('down');
        }
        return ['btc' => ['name' => 'Bitcoin', 'logo' => 'l1'], 'xmr' => ['name' => 'Monero', 'logo' => 'l2']];
    }
};
$memCache = new class extends \CryptApiGateway\Services\GatewaySettingCache {
    public $store = [];
    public function __construct() {}
    public function get($setting) { return isset($this->store[$setting]) ? $this->store[$setting] : null; }
    public function set($setting, $value) { $this->store[$setting] = $value; }
};
$registry = new CoinRegistry($coinClient, $memCache);
// Moves the cached entry back in time, as if $seconds had passed.
$age = function ($seconds) use ($memCache) {
    $data = json_decode($memCache->store[CoinRegistry::SETTING], true);
    $data['ts'] -= $seconds;
    $memCache->store[CoinRegistry::SETTING] = json_encode($data);
};
$tickers = function () use ($registry) { return array_keys($registry->supportedCoins()); };

$coinClient->up = false;
check('failure with no cache returns no coins', $tickers() === [] && $coinClient->calls === 1);
check('no new try within 5 minutes of a failure', $tickers() === [] && $coinClient->calls === 1);
$age(CoinRegistry::RETRY_DELAY + 1);
check('a new try after 5 minutes', $tickers() === [] && $coinClient->calls === 2);

$coinClient->up = true;
$age(CoinRegistry::RETRY_DELAY + 1);
check('list served once the API is back, without Monero', $tickers() === ['btc'] && $coinClient->calls === 3);
$age(CoinRegistry::TTL - 60);
check('list kept for an hour', $tickers() === ['btc'] && $coinClient->calls === 3);

$coinClient->up = false;
$age(120);
check('failure after an hour serves the old list', $tickers() === ['btc'] && $coinClient->calls === 4);
check('no new try within 5 minutes, old list still served', $tickers() === ['btc'] && $coinClient->calls === 4);
$age(CoinRegistry::RETRY_DELAY + 1);
check('a new try after 5 minutes, old list still served', $tickers() === ['btc'] && $coinClient->calls === 5);

echo "\n== Coins (display symbol) ==\n";
check('base coin uppercased', Coins::displaySymbol('btc') === 'BTC');
check('token keeps only the symbol', Coins::displaySymbol('trc20_usdt') === 'USDT');
check('native coin on token chain (sol_sol)', Coins::displaySymbol('sol_sol') === 'SOL');
check('hyphenated chain', Coins::displaySymbol('avax-c_usdt') === 'USDT');
check('already-uppercase input normalised', Coins::displaySymbol(' SOL_SOL ') === 'SOL');

echo "\n== PaymentCalculator (history math) ==\n";
$calc = new PaymentCalculator();

$history = [
    'uuid-1' => ['timestamp' => 1, 'value_paid' => '0.30000000', 'value_paid_fiat' => '30.00', 'pending' => 0],
    'uuid-2' => ['timestamp' => 2, 'value_paid' => '0.20000000', 'value_paid_fiat' => '20.00', 'pending' => 1],
];
$result = $calc->calc($history, '1.00000000', '100.00');
check('already_paid sums all txs', Money::compare($result['already_paid'], '0.5') === 0);
check('already_paid_fiat sums all txs', Money::compare($result['already_paid_fiat'], '50') === 0);
check('remaining deducts confirmed only', Money::compare($result['remaining'], '0.7') === 0);
check('remaining_pending deducts pending too', Money::compare($result['remaining_pending'], '0.5') === 0);
check('remaining_fiat deducts fiat', Money::compare($result['remaining_fiat'], '50') === 0);
check('empty history keeps totals', Money::compare($calc->calc([], '1', '100')['remaining'], '1') === 0);
check('hasPendingTx true', $calc->hasPendingTx($history) === true);
check('hasPendingTx false when all confirmed', $calc->hasPendingTx([
    'u' => ['pending' => 0, 'value_paid' => '1', 'value_paid_fiat' => '1'],
]) === false);

// Time to finish paying, counted from the first payment.
$now = time();
$timed = [
    'first' => ['timestamp' => $now - 4000, 'value_paid' => '0.50000000', 'value_paid_fiat' => '50.00', 'pending' => 0],
    'in-time' => ['timestamp' => $now - 1000, 'value_paid' => '0.10000000', 'value_paid_fiat' => '10.00', 'pending' => 1],
    'late' => ['timestamp' => $now, 'value_paid' => '0.40000000', 'value_paid_fiat' => '40.00', 'pending' => 0],
];
check('time limit passed an hour after the first payment', $calc->timeLimitPassed($timed, 3600) === true);
check('time limit not passed yet', $calc->timeLimitPassed($timed, 21600) === false);
check('no limit never passes', $calc->timeLimitPassed($timed, 0) === false);
check('an unpaid invoice has no limit', $calc->timeLimitPassed([], 3600) === false);
check('late payment does not count, one confirmed late does', array_keys($calc->paymentsInTime($timed, 3600)) === ['first', 'in-time']);
check('no limit counts every payment', count($calc->paymentsInTime($timed, 0)) === 3);
check('time limit defaults to an hour', (new \CryptApiGateway\Config\Config([]))->paymentTimeLimit() === 3600);
check('an empty time limit means the default', (new \CryptApiGateway\Config\Config(['paymentTimeLimit' => '']))->paymentTimeLimit() === 3600);
check('0 means no time limit', (new \CryptApiGateway\Config\Config(['paymentTimeLimit' => '0']))->paymentTimeLimit() === 0);

// Settlement: confirmed total covers the tolerance-adjusted target.
$paidInFull = [
    'uuid-1' => ['timestamp' => 1, 'value_paid' => '0.99000000', 'value_paid_fiat' => '99.00', 'pending' => 0],
];
$strict = $calc->calc($paidInFull, $calc->toleranceAdjustedTotal('1.00000000', 0), '100.00');
$tolerant = $calc->calc($paidInFull, $calc->toleranceAdjustedTotal('1.00000000', 1), '100.00');
check('0% tolerance: 0.99 of 1.0 not settled', Money::compare($strict['remaining'], '0') > 0);
check('1% tolerance: 0.99 of 1.0 settled', Money::compare($tolerant['remaining'], '0') <= 0);
check('tolerance clamped to 10%', $calc->toleranceAdjustedTotal('1.00000000', 50) === '0.90000000');
check('tolerance never rounds a tiny total to 0', $calc->toleranceAdjustedTotal('0.00000001', 5) === '0.00000001');
check('tolerance rounds up', $calc->toleranceAdjustedTotal('0.00000019', 10) === '0.00000018');

echo "\n== Money (crypto arithmetic) ==\n";
check('format 2dp', Money::format('25', 2) === '25.00');
check('covers equal', Money::covers('25.00', '25.00') === true);
check('covers under false', Money::covers('24.99', '25.00', 0.0) === false);
check('crypto pads to 8 decimals', Money::crypto('0.5') === '0.50000000');
check('cryptoAdd exact', Money::cryptoAdd('0.10000001', '0.20000002') === '0.30000003');
check('cryptoSub exact', Money::cryptoSub('1.00000000', '0.00000001') === '0.99999999');
check('crypto handles scientific notation', Money::compare(Money::crypto('1.0E-7'), '0.0000001') === 0);
check('crypto rejects garbage as zero', Money::crypto('abc') === '0.00000000');

echo "\n== Money::isPositive (no quote of 0 is ever trusted) ==\n";
check('real quote is positive', Money::isPositive('0.00123456') === true);
check('scientific notation above 1 satoshi is positive', Money::isPositive('1.0E-7') === true);
check('"0" is not positive', Money::isPositive('0') === false);
check('0.00000000 is not positive', Money::isPositive('0.00000000') === false);
check('empty string is not positive', Money::isPositive('') === false);
check('null is not positive', Money::isPositive(null) === false);
check('garbage is not positive', Money::isPositive('abc') === false);
check('negative is not positive', Money::isPositive('-0.5') === false);
check('below crypto precision is not positive', Money::isPositive('1.2e-9') === false);

echo "\n== PaymentSessionService (refuses a quote that is not positive) ==\n";
// A stand-in client: /convert/ answers "success" with whatever value_coin the
// test sets, as a misbehaving API could.
$fakeClient = new class extends \CryptApiGateway\Api\CryptApiClient {
    public $valueCoin = '0';
    public $addresses = 0;
    public function __construct() {}
    public function getCoinInfo($coin) { return ['minimum_transaction_coin' => '0']; }
    public function convert($fromFiat, $toCoin, $value) { return ['value_coin' => $this->valueCoin, 'exchange_rate' => '']; }
    public function createAddress($coin, $callbackUrl, $ownAddress) { $this->addresses++; return 'bc1qaddr'; }
    public function getQrCode($coin, $address, $value = '', $size = 300) { return ['qr_code' => 'QR', 'payment_uri' => 'bitcoin:x']; }
};
$fakeRepo = new class extends \CryptApiGateway\Services\PaymentRepository {
    public $created = [];
    public $quotes = [];
    public function create($invoiceId, array $data) { $this->created[] = $data; return 1; }
    public function updateQuote($id, $cryptoTotal, $qrCodeValue) { $this->quotes[] = (string) $cryptoTotal; }
};
$service = new \CryptApiGateway\Services\PaymentSessionService(
    $fakeClient,
    new Config([]),
    $fakeRepo,
    new \CryptApiGateway\Logger\Logger('cryptapi')
);
$session = (object) ['id' => 7, 'invoiceid' => 42, 'history' => '[]', 'currency' => 'usd', 'coin' => 'btc',
    'fiat_total' => '100.00', 'crypto_total' => '0.00123456', 'address_in' => 'bc1qaddr', 'min_tx' => '0.00008000'];

foreach (['0', '', 'abc'] as $bad) {
    $fakeClient->valueCoin = $bad;
    $threw = false;
    try {
        $service->createForInvoice(42, 'btc', 'bc1qmerchant', '100.00', 'usd', 'https://shop.example.com/cb.php');
    } catch (\CryptApiGateway\Exception\ApiException $e) {
        $threw = true;
    }
    check('checkout refuses value_coin ' . var_export($bad, true) . ' and makes no address or session',
        $threw && $fakeClient->addresses === 0 && $fakeRepo->created === []);

    $threw = false;
    try {
        $service->refreshQuote($session, new PaymentCalculator());
    } catch (\CryptApiGateway\Exception\ApiException $e) {
        $threw = true;
    }
    check('refresh refuses value_coin ' . var_export($bad, true) . ' and keeps the old quote',
        $threw && $fakeRepo->quotes === []);
}

$fakeClient->valueCoin = '0.00123456';
$service->createForInvoice(42, 'btc', 'bc1qmerchant', '100.00', 'usd', 'https://shop.example.com/cb.php');
check('checkout stores a real quote', count($fakeRepo->created) === 1 && $fakeRepo->created[0]['crypto_total'] === '0.00123456');
$fakeClient->valueCoin = '0.00130000';
$service->refreshQuote($session, new PaymentCalculator());
check('refresh stores a real quote', $fakeRepo->quotes === ['0.00130000']);

echo "\n== Version ==\n";
check('HttpClient::VERSION matches the VERSION file',
    \CryptApiGateway\Api\HttpClient::VERSION === trim((string) file_get_contents(__DIR__ . '/../VERSION')));

echo "\n---------------------------------------\n";
echo "PASS: $pass   FAIL: $fail\n";
exit($fail === 0 ? 0 : 1);
