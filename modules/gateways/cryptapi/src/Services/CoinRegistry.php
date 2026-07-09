<?php

namespace CryptApiGateway\Services;

use CryptApiGateway\Api\CryptApiClient;
use CryptApiGateway\Config\Config;

/**
 * Supplies the CryptAPI supported-coin list and resolves which coins this
 * installation has enabled.
 *
 * The supported list is cached for an hour in tblpaymentgateways (via
 * GatewaySettingCache); on API failure a stale cache is served rather than
 * failing the page (same policy as the official WooCommerce plugin). Monero
 * is filtered out, mirroring the official plugin.
 */
class CoinRegistry
{
    const SETTING = 'coinsCache';
    const TTL = 3600;

    /** @var CryptApiClient */
    private $client;

    /** @var GatewaySettingCache|null */
    private $cache;

    /**
     * @param CryptApiClient           $client
     * @param GatewaySettingCache|null $cache Null disables caching.
     */
    public function __construct(CryptApiClient $client, ?GatewaySettingCache $cache = null)
    {
        $this->client = $client;
        $this->cache = $cache;
    }

    /**
     * All coins CryptAPI currently supports.
     *
     * @param bool $forceRefresh
     * @return array<string,array{name:string,logo:string}> Empty on total failure.
     */
    public function supportedCoins($forceRefresh = false)
    {
        $cached = $this->readCache();

        if (!$forceRefresh && $cached !== null && $cached['fresh']) {
            return $this->withoutMonero($cached['coins']);
        }

        try {
            $coins = $this->client->getSupportedCoins();
            $this->writeCache($coins);
            return $this->withoutMonero($coins);
        } catch (\Throwable $e) {
            // Serve a stale list rather than breaking the payment page.
            if ($cached !== null) {
                return $this->withoutMonero($cached['coins']);
            }
            return [];
        }
    }

    /**
     * The coins this installation accepts: supported coins whose per-coin
     * "{ticker}_address" gateway field is filled in. An empty field disables
     * the coin — there is no other way to receive funds (CryptAPI has no
     * dashboard-managed addresses; that is the BlockBee module's territory).
     *
     * @param Config $config
     * @return array<string,array{name:string,logo:string,address:string}>
     */
    public function enabledCoins(Config $config)
    {
        $supported = $this->supportedCoins();
        if (empty($supported)) {
            return [];
        }

        return self::matchEnabled($supported, $config);
    }

    /**
     * Pure mapping used by enabledCoins(), kept separate so it is testable
     * without an API client: pick the supported coins that have an address
     * configured.
     *
     * @param array<string,array{name:string,logo:string}> $supported
     * @param Config                                       $config
     * @return array<string,array{name:string,logo:string,address:string}>
     */
    public static function matchEnabled(array $supported, Config $config)
    {
        $enabled = [];
        foreach ($supported as $ticker => $coin) {
            $address = trim((string) $config->get($ticker . '_address', ''));
            if ($address === '') {
                continue;
            }
            $enabled[$ticker] = $coin + ['address' => $address];
        }

        return $enabled;
    }

    /**
     * @return array{coins:array<string,array{name:string,logo:string}>,fresh:bool}|null
     */
    private function readCache()
    {
        if ($this->cache === null) {
            return null;
        }

        $raw = $this->cache->get(self::SETTING);
        if ($raw === null) {
            return null;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['coins']) || !is_array($data['coins']) || empty($data['ts'])) {
            return null;
        }

        return [
            'coins' => $data['coins'],
            'fresh' => (time() - (int) $data['ts']) <= self::TTL,
        ];
    }

    /**
     * @param array<string,array{name:string,logo:string}> $coins
     * @return void
     */
    private function writeCache(array $coins)
    {
        if ($this->cache === null) {
            return;
        }
        $this->cache->set(self::SETTING, json_encode(['coins' => $coins, 'ts' => time()]));
    }

    /**
     * @param array<string,array{name:string,logo:string}> $coins
     * @return array<string,array{name:string,logo:string}>
     */
    private function withoutMonero(array $coins)
    {
        unset($coins['xmr']);
        return $coins;
    }
}
