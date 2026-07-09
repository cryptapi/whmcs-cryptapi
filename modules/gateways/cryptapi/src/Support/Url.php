<?php

namespace CryptApiGateway\Support;

/**
 * URL construction helpers for building notify/redirect endpoints and
 * appending signed tracking parameters.
 */
class Url
{
    /**
     * Append query parameters to a URL, preserving any it already carries.
     *
     * @param string              $url
     * @param array<string,mixed> $params
     * @return string
     */
    public static function withQuery($url, array $params)
    {
        if (empty($params)) {
            return $url;
        }
        $separator = strpos($url, '?') === false ? '?' : '&';
        return $url . $separator . http_build_query($params);
    }

    /**
     * Extract the origin (scheme://host[:port]) from a base URL such as the
     * WHMCS system URL.
     *
     * @param string $baseUrl
     * @return string
     */
    public static function originFromBaseUrl($baseUrl)
    {
        $parts = parse_url((string) $baseUrl);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        $origin = $parts['scheme'] . '://' . $parts['host'];
        if (isset($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }
        return $origin;
    }

    /**
     * Reconstruct the exact URL CryptAPI signed for a GET callback.
     *
     * The origin is taken from the trusted, configured system URL and combined
     * with the raw REQUEST_URI as received. This mirrors the reference
     * implementation, where the signed string is
     * home_url() . $_SERVER['REQUEST_URI'].
     *
     * @param string              $configuredBaseUrl The WHMCS system URL.
     * @param array<string,mixed> $server            A $_SERVER-like array.
     * @return string
     */
    public static function signedRequestUrl($configuredBaseUrl, array $server)
    {
        $origin = self::originFromBaseUrl($configuredBaseUrl);
        $uri = isset($server['REQUEST_URI']) ? (string) $server['REQUEST_URI'] : '';
        return $origin . $uri;
    }

    /**
     * The scheme of the current request, honouring X-Forwarded-Proto when the
     * install sits behind a proxy/CDN (equivalent to Express' req.protocol
     * with trust proxy enabled).
     *
     * @param array<string,mixed> $server A $_SERVER-like array.
     * @return string "https" or "http".
     */
    public static function requestScheme(array $server)
    {
        if (!empty($server['HTTP_X_FORWARDED_PROTO'])) {
            $forwarded = explode(',', (string) $server['HTTP_X_FORWARDED_PROTO']);
            $proto = strtolower(trim($forwarded[0]));
            if ($proto === 'https' || $proto === 'http') {
                return $proto;
            }
        }

        $https = isset($server['HTTPS'])
            && $server['HTTPS'] !== ''
            && strtolower((string) $server['HTTPS']) !== 'off';

        return $https ? 'https' : 'http';
    }

    /**
     * Reconstructions of the URL CryptAPI signed, in preference order.
     *
     * CryptAPI signs the full callback URL as it requested it. The reference
     * implementation (the official WooCommerce plugin) verifies against
     * site URL + REQUEST_URI; the first candidate here is the equivalent
     * request's-own-scheme + Host header + URI reconstruction. The configured
     * system URL origin and the alternate scheme are kept as fallbacks to
     * absorb proxy quirks (TLS-terminating CDNs, www/non-www drift). The
     * fallbacks do not weaken security: a signature cannot be forged for ANY
     * URL without CryptAPI's private key, and a callback captured from another
     * site is rejected later by the nonce binding, which only matches payment
     * sessions this installation created.
     *
     * @param string              $configuredBaseUrl The WHMCS system URL.
     * @param array<string,mixed> $server            A $_SERVER-like array.
     * @return string[] Unique candidate URLs.
     */
    public static function candidateSignedUrls($configuredBaseUrl, array $server)
    {
        $uri = isset($server['REQUEST_URI']) ? (string) $server['REQUEST_URI'] : '';
        $host = isset($server['HTTP_HOST']) ? trim((string) $server['HTTP_HOST']) : '';
        $scheme = self::requestScheme($server);

        $candidates = [];

        // 1. The documented reconstruction: request scheme + Host + URI.
        if ($host !== '') {
            $candidates[] = $scheme . '://' . $host . $uri;
        }

        // 2. Fallback: configured system URL origin + URI.
        $origin = self::originFromBaseUrl($configuredBaseUrl);
        if ($origin !== '') {
            $candidates[] = $origin . $uri;
        }

        // 3. Fallback: alternate scheme (proxy terminating TLS upstream).
        if ($host !== '') {
            $candidates[] = ($scheme === 'https' ? 'http' : 'https') . '://' . $host . $uri;
        }

        return array_values(array_unique($candidates));
    }
}
