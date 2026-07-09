<?php

namespace CryptApiGateway\Exception;

/**
 * Raised when the invoice's crypto value falls below the coin's minimum
 * transaction amount, so a payment address cannot be created. Carries the
 * minimum in its context so the UI can tell the customer.
 */
class BelowMinimumException extends CryptApiException
{
}
