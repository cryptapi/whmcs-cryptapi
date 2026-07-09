<?php

namespace CryptApiGateway\Services;

use CryptApiGateway\Api\CryptApiClient;

/**
 * Supplies CryptAPI's callback-signing public key, cached in the WHMCS
 * database to avoid fetching it on every incoming callback.
 *
 * The cache lives in tblpaymentgateways (via GatewaySettingCache) rather than
 * a temp file: system temp directories are world-writable on shared hosts, and
 * cached signature-verification material must not be replaceable by other
 * local users.
 *
 * The key rarely changes; a stale cache would only cause a verification
 * failure, after which the caller can force a refresh. With no cache available
 * the provider simply fetches the key live.
 */
class PublicKeyProvider
{
    const SETTING = 'pubkeyCache';

    /** @var CryptApiClient */
    private $client;

    /** @var GatewaySettingCache|null */
    private $cache;

    /** @var int Cache lifetime in seconds. */
    private $ttl;

    /**
     * @param CryptApiClient           $client
     * @param GatewaySettingCache|null $cache Null disables caching.
     * @param int                      $ttl
     */
    public function __construct(CryptApiClient $client, ?GatewaySettingCache $cache = null, $ttl = 86400)
    {
        $this->client = $client;
        $this->cache = $cache;
        $this->ttl = (int) $ttl;
    }

    /**
     * Get the PEM public key, using the cache when fresh.
     *
     * @param bool $forceRefresh Bypass the cache and fetch a fresh key.
     * @return string
     */
    public function get($forceRefresh = false)
    {
        if (!$forceRefresh) {
            $cached = $this->readCache();
            if ($cached !== null) {
                return $cached;
            }
        }

        $pem = $this->client->getPublicKey();
        $this->writeCache($pem);

        return $pem;
    }

    /**
     * @return string|null Cached PEM if present and fresh, otherwise null.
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
        if (!is_array($data) || empty($data['pem']) || empty($data['ts'])) {
            return null;
        }
        if ((time() - (int) $data['ts']) > $this->ttl) {
            return null;
        }

        return (string) $data['pem'];
    }

    /**
     * @param string $pem
     * @return void
     */
    private function writeCache($pem)
    {
        if ($this->cache === null) {
            return;
        }
        $this->cache->set(self::SETTING, json_encode(['pem' => $pem, 'ts' => time()]));
    }
}
