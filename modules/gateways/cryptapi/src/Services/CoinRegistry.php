<?php

namespace CryptApiGateway\Services;

use CryptApiGateway\Api\CryptApiClient;
use CryptApiGateway\Config\Config;

/**
 * Supplies the CryptAPI supported-coin list and resolves which coins this
 * installation has enabled.
 *
 * The supported list is cached for an hour in tblpaymentgateways (via
 * GatewaySettingCache). On API failure the old list, or none, is served
 * rather than failing the page, and kept for 5 minutes before the next try.
 * Monero is filtered out, mirroring the official plugin.
 */
class CoinRegistry
{
    const SETTING = 'coinsCache';
    const TTL = 3600;
    const RETRY_DELAY = 300;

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
            $this->writeCache($coins, time());
            return $this->withoutMonero($coins);
        } catch (\Throwable $e) {
            // Serve the old list, or none, rather than break the page. Keep it
            // for 5 minutes: while the API is down each try can hold a page for
            // 20 seconds or more, so don't try again on every page load.
            $coins = $cached !== null ? $cached['coins'] : [];
            $this->writeCache($coins, time() - self::TTL + self::RETRY_DELAY);
            return $this->withoutMonero($coins);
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

        // An empty list is a valid entry too: it means the last lookup failed.
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['coins']) || !is_array($data['coins']) || empty($data['ts'])) {
            return null;
        }

        return [
            'coins' => $data['coins'],
            'fresh' => (time() - (int) $data['ts']) <= self::TTL,
        ];
    }

    /**
     * @param array<string,array{name:string,logo:string}> $coins
     * @param int                                          $ts    When the entry counts as written.
     * @return void
     */
    private function writeCache(array $coins, $ts)
    {
        if ($this->cache === null) {
            return;
        }
        $this->cache->set(self::SETTING, json_encode(['coins' => $coins, 'ts' => $ts]));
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
