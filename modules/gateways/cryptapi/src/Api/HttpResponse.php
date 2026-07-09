<?php

namespace CryptApiGateway\Api;

use CryptApiGateway\Exception\ApiException;

/**
 * Immutable value object describing an HTTP response returned by HttpClient.
 */
class HttpResponse
{
    /** @var int */
    private $statusCode;

    /** @var string */
    private $body;

    /**
     * @param int    $statusCode
     * @param string $body
     */
    public function __construct($statusCode, $body)
    {
        $this->statusCode = (int) $statusCode;
        $this->body = (string) $body;
    }

    /**
     * @return int
     */
    public function statusCode()
    {
        return $this->statusCode;
    }

    /**
     * @return string
     */
    public function body()
    {
        return $this->body;
    }

    /**
     * @return bool
     */
    public function isSuccessful()
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }

    /**
     * Decode the body as JSON into an associative array.
     *
     * @return array<string,mixed>
     * @throws ApiException when the body is not valid JSON.
     */
    public function json()
    {
        $decoded = json_decode($this->body, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new ApiException(
                'CryptAPI returned a malformed JSON response.',
                [
                    'status_code' => $this->statusCode,
                    'json_error' => json_last_error_msg(),
                    'body' => $this->truncatedBody(),
                ]
            );
        }

        return $decoded;
    }

    /**
     * A short, log-safe excerpt of the body.
     *
     * @return string
     */
    private function truncatedBody()
    {
        return mb_substr($this->body, 0, 500);
    }
}
