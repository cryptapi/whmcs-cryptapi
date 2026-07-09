<?php

namespace CryptApiGateway\Support;

/**
 * Ticker display helpers.
 *
 * CryptAPI tickers encode the chain for tokens ("trc20_usdt") — and even
 * native coins on token chains ("sol_sol" for Solana) — which reads terribly
 * next to an amount ("0.077 SOL_SOL"). Amount lines therefore show just the
 * token symbol; the chain context comes from the coin's display name
 * ("USDT (TRC20)", "Solana (SOL)") shown alongside.
 */
class Coins
{
    /**
     * The symbol to print next to amounts: the token segment of the ticker,
     * uppercased ("btc" -> "BTC", "trc20_usdt" -> "USDT", "sol_sol" -> "SOL").
     *
     * @param string $ticker
     * @return string
     */
    public static function displaySymbol($ticker)
    {
        $ticker = strtolower(trim((string) $ticker));
        $pos = strrpos($ticker, '_');
        $symbol = $pos === false ? $ticker : substr($ticker, $pos + 1);
        return strtoupper($symbol);
    }
}
