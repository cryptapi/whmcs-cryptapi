<?php

namespace CryptApiGateway\Exception;

/**
 * Raised when a CryptAPI request fails at the transport layer (network,
 * timeout) or the API returns a non-success payload.
 */
class ApiException extends CryptApiException
{
}
