<?php

namespace CryptApiGateway\Services;

use CryptApiGateway\Support\Money;

/**
 * Pure math over a payment session's uuid-keyed history — the WHMCS port of
 * the official WooCommerce plugin's calc_order().
 *
 * History entries look like:
 *
 *     uuid => [
 *         'timestamp'       => int,
 *         'value_paid'      => '0.00123456',  // crypto, 8 decimals
 *         'value_paid_fiat' => '12.34',
 *         'pending'         => 0|1,           // 1 = seen, unconfirmed
 *     ]
 *
 * "remaining" deducts confirmed transactions only (what still must confirm
 * before the invoice can be credited); "remaining_pending" deducts pending
 * ones too (what the customer still needs to SEND).
 */
class PaymentCalculator
{
    /**
     * @param array<string,array<string,mixed>> $history
     * @param string|float                      $cryptoTotal Target crypto amount
     *                                          (already tolerance-adjusted when
     *                                          used for settlement decisions).
     * @param string|float                      $fiatTotal
     * @return array{already_paid:string,already_paid_fiat:string,remaining:string,remaining_pending:string,remaining_fiat:string}
     */
    public function calc(array $history, $cryptoTotal, $fiatTotal)
    {
        $alreadyPaid = '0';
        $alreadyPaidFiat = '0';
        $remaining = Money::crypto($cryptoTotal);
        $remainingPending = Money::crypto($cryptoTotal);
        $remainingFiat = Money::crypto($fiatTotal);

        foreach ($history as $item) {
            $paid = isset($item['value_paid']) ? $item['value_paid'] : '0';
            $paidFiat = isset($item['value_paid_fiat']) ? $item['value_paid_fiat'] : '0';

            if ((int) (isset($item['pending']) ? $item['pending'] : 1) === 0) {
                $remaining = Money::cryptoSub($remaining, $paid);
            }

            $remainingPending = Money::cryptoSub($remainingPending, $paid);
            $remainingFiat = Money::cryptoSub($remainingFiat, $paidFiat);

            $alreadyPaid = Money::cryptoAdd($alreadyPaid, $paid);
            $alreadyPaidFiat = Money::cryptoAdd($alreadyPaidFiat, $paidFiat);
        }

        return [
            'already_paid' => $alreadyPaid,
            'already_paid_fiat' => $alreadyPaidFiat,
            'remaining' => $remaining,
            'remaining_pending' => $remainingPending,
            'remaining_fiat' => $remainingFiat,
        ];
    }

    /**
     * The crypto target after applying the underpayment tolerance.
     *
     * @param string|float $cryptoTotal
     * @param int          $tolerancePercent 0-10.
     * @return string
     */
    public function toleranceAdjustedTotal($cryptoTotal, $tolerancePercent)
    {
        $tolerance = min(10, max(0, (int) $tolerancePercent));
        if ($tolerance === 0) {
            return Money::crypto($cryptoTotal);
        }

        $factor = (100 - $tolerance) / 100;
        if (function_exists('bcmul')) {
            // Rounded up: rounding down could turn a tiny total into 0, which
            // any payment, even one still pending, would cover.
            $exact = bcmul(Money::crypto($cryptoTotal), number_format($factor, 2, '.', ''), 10);
            $due = bcadd($exact, '0', Money::CRYPTO_DECIMALS);
            if (bccomp($due, $exact, 10) < 0) {
                $due = bcadd($due, '0.00000001', Money::CRYPTO_DECIMALS);
            }
            return $due;
        }
        return Money::crypto((float) $cryptoTotal * $factor);
    }

    /**
     * Whether the time to finish paying has run out. It counts from the first
     * payment: an invoice nobody started paying has no limit.
     *
     * @param array<string,array<string,mixed>> $history
     * @param int                               $limit Seconds, 0 for no limit.
     * @return bool
     */
    public function timeLimitPassed(array $history, $limit)
    {
        $deadline = $this->deadline($history, $limit);

        return $deadline !== null && time() > $deadline;
    }

    /**
     * The payments that count towards the invoice: those first seen within the
     * time limit, even if they confirm later. Without this, a customer could pay
     * a part, wait for a better rate and pay less than the invoice's value.
     *
     * @param array<string,array<string,mixed>> $history
     * @param int                               $limit Seconds, 0 for no limit.
     * @return array<string,array<string,mixed>>
     */
    public function paymentsInTime(array $history, $limit)
    {
        $deadline = $this->deadline($history, $limit);

        if ($deadline === null) {
            return $history;
        }

        return array_filter($history, function ($item) use ($deadline) {
            return isset($item['timestamp']) && (int) $item['timestamp'] <= $deadline;
        });
    }

    /**
     * @param array<string,array<string,mixed>> $history
     * @param int                               $limit
     * @return int|null
     */
    private function deadline(array $history, $limit)
    {
        $times = array_filter(array_map('intval', array_column($history, 'timestamp')));

        return (int) $limit > 0 && !empty($times) ? min($times) + (int) $limit : null;
    }

    /**
     * Whether any transaction in the history is still unconfirmed. While one
     * is in flight the quote must not be re-priced (the customer is part-way
     * through paying it).
     *
     * @param array<string,array<string,mixed>> $history
     * @return bool
     */
    public function hasPendingTx(array $history)
    {
        foreach ($history as $item) {
            if ((int) (isset($item['pending']) ? $item['pending'] : 0) === 1) {
                return true;
            }
        }
        return false;
    }
}
