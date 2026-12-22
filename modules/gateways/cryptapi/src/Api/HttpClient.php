<?php

namespace CryptApiGateway\Api;

use CryptApiGateway\Exception\ApiException;

/**
 * Thin cURL wrapper with sane timeouts and automatic retry/backoff for
 * transient failures (connection errors and 5xx responses).
 *
 * The client is deliberately transport-only: it knows nothing about CryptAPI
 * semantics. Authentication and endpoint knowledge live in CryptApiClient.
 */
class HttpClient
{
    /** Module version, sent in the User-Agent. Keep equal to the VERSION file (tests check it). */
    const VERSION = '2.0.0';

    /** @var int Total request timeout in seconds. */
    private $timeout;

    /** @var int Connection timeout in seconds. */
    private $connectTimeout;

    /** @var int Number of retry attempts after the first try. */
    private $maxRetries;

    /** @var int Base delay between retries, in milliseconds (grows exponentially). */
    private $retryBaseDelayMs;

    /** @var string User-Agent sent with every request. */
    private $userAgent;

    /**
     * @param array<string,mixed> $options
     */
    public function __construct(array $options = [])
    {
        $this->timeout = isset($options['timeout']) ? (int) $options['timeout'] : 40;
        $this->connectTimeout = isset($options['connect_timeout']) ? (int) $options['connect_timeout'] : 15;
        $this->maxRetries = isset($options['max_retries']) ? (int) $options['max_retries'] : 2;
        $this->retryBaseDelayMs = isset($options['retry_base_delay_ms']) ? (int) $options['retry_base_delay_ms'] : 300;
        $this->userAgent = isset($options['user_agent']) ? (string) $options['user_agent'] : 'whmcs-cryptapi/' . self::VERSION;
    }

    /**
     * Perform a GET request.
     *
     * @param string                $url     Fully-qualified URL (without query string).
     * @param array<string,mixed>   $query   Query parameters to append.
     * @param array<string,string>  $headers Additional request headers.
     * @return HttpResponse
     * @throws ApiException on unrecoverable transport failure.
     */
    public function get($url, array $query = [], array $headers = [])
    {
        if (!empty($query)) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);
        }

        return $this->request('GET', $url, null, $headers, true);
    }

    /**
     * Perform a POST request with a form-encoded body.
     *
     * POST is only retried on connection-level errors, never on 5xx, to avoid
     * duplicating a request the server may already have processed.
     *
     * @param string                $url
     * @param array<string,mixed>   $body
     * @param array<string,string>  $headers
     * @return HttpResponse
     * @throws ApiException
     */
    public function post($url, array $body = [], array $headers = [])
    {
        return $this->request('POST', $url, http_build_query($body), $headers, false);
    }

    /**
     * @param string               $method
     * @param string               $url
     * @param string|null          $body
     * @param array<string,string> $headers
     * @param bool                 $retryOnServerError
     * @return HttpResponse
     * @throws ApiException
     */
    private function request($method, $url, $body, array $headers, $retryOnServerError)
    {
        $attempt = 0;
        $lastError = null;

        while ($attempt <= $this->maxRetries) {
            if ($attempt > 0) {
                $this->sleepBeforeRetry($attempt);
            }
            $attempt++;

            list($response, $error) = $this->executeOnce($method, $url, $body, $headers);

            if ($error !== null) {
                // Transport-level failure (DNS, connection reset, timeout) — retry.
                $lastError = $error;
                continue;
            }

            if ($retryOnServerError && $response->statusCode() >= 500) {
                $lastError = 'HTTP ' . $response->statusCode();
                continue;
            }

            return $response;
        }

        throw new ApiException(
            'CryptAPI request failed after ' . $attempt . ' attempt(s).',
            [
                'method' => $method,
                'url' => $this->redactUrl($url),
                'last_error' => $lastError,
            ]
        );
    }

    /**
     * Execute a single HTTP attempt.
     *
     * @param string               $method
     * @param string               $url
     * @param string|null          $body
     * @param array<string,string> $headers
     * @return array{0: HttpResponse|null, 1: string|null} [response, error]
     */
    private function executeOnce($method, $url, $body, array $headers)
    {
        $ch = curl_init();

        $curlHeaders = [];
        foreach ($headers as $name => $value) {
            $curlHeaders[] = $name . ': ' . $value;
        }

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_HTTPHEADER => $curlHeaders,
        ]);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body === null ? '' : $body);
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }

        $rawBody = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $rawBody === false) {
            return [null, 'cURL error ' . $errno . ': ' . $error];
        }

        return [new HttpResponse($statusCode, $rawBody), null];
    }

    /**
     * Exponential backoff sleep before a retry attempt.
     *
     * @param int $attempt 1-based retry index.
     * @return void
     */
    private function sleepBeforeRetry($attempt)
    {
        $delayMs = $this->retryBaseDelayMs * (int) pow(2, $attempt - 1);
        usleep($delayMs * 1000);
    }

    /**
     * Strip the apikey from a URL before it is placed in an exception/log.
     *
     * @param string $url
     * @return string
     */
    private function redactUrl($url)
    {
        return preg_replace('/(apikey=)[^&]+/i', '$1***', $url);
    }
}
