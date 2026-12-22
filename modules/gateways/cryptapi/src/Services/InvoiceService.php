<?php

namespace CryptApiGateway\Services;

use CryptApiGateway\Exception\CallbackException;

/**
 * Reads invoice data from the WHMCS database.
 *
 * Uses the WHMCS Capsule query builder so no admin API credentials are needed.
 * Only the fields required by the payment flow (currency, amount due, display
 * prefix/suffix) are exposed. When Capsule is unavailable (e.g. running
 * outside WHMCS) the methods throw so the caller can decide how to degrade.
 */
class InvoiceService
{
    /** @var string Fully-qualified Capsule class name. */
    private $capsule;

    /**
     * @param string|null $capsuleClass Overridable for testing.
     */
    public function __construct($capsuleClass = null)
    {
        $this->capsule = $capsuleClass !== null ? $capsuleClass : '\\WHMCS\\Database\\Capsule';
    }

    /**
     * @return bool
     */
    public function isAvailable()
    {
        return class_exists($this->capsule);
    }

    /**
     * Fetch the details needed to create a payment session and validate/record
     * a payment.
     *
     * @param int $invoiceId
     * @return array{exists:bool,status:string,total:string,amount_due:string,currency:string,currency_prefix:string,currency_suffix:string,userid:int}
     * @throws CallbackException when Capsule is unavailable or the invoice is missing.
     */
    public function getContext($invoiceId)
    {
        if (!$this->isAvailable()) {
            throw new CallbackException('WHMCS database layer is unavailable.');
        }

        $capsule = $this->capsule;

        $invoice = $capsule::table('tblinvoices')->where('id', (int) $invoiceId)->first();
        if ($invoice === null) {
            throw new CallbackException('Invoice not found.', ['invoice_id' => $invoiceId]);
        }

        $paid = (float) $capsule::table('tblaccounts')
            ->where('invoiceid', (int) $invoiceId)
            ->sum('amountin');

        $amountDue = (float) $invoice->total - $paid;

        $currencyId = (int) $capsule::table('tblclients')
            ->where('id', (int) $invoice->userid)
            ->value('currency');

        $currency = $capsule::table('tblcurrencies')
            ->where('id', $currencyId)
            ->first();

        // Plain text, for callers to escape. The symbols may be stored as HTML
        // entities, like "&euro;".
        $code = $currency !== null ? (string) $currency->code : '';
        $prefix = $currency !== null ? html_entity_decode((string) $currency->prefix, ENT_QUOTES, 'UTF-8') : '';
        $suffix = $currency !== null ? html_entity_decode((string) $currency->suffix, ENT_QUOTES, 'UTF-8') : '';
        if (trim($prefix . $suffix) === '' && $code !== '') {
            $suffix = ' ' . strtoupper($code);
        }

        return [
            'exists' => true,
            'status' => (string) $invoice->status,
            'total' => number_format((float) $invoice->total, 2, '.', ''),
            'amount_due' => number_format(max(0, $amountDue), 2, '.', ''),
            'currency' => strtolower($code),
            'currency_prefix' => $prefix,
            'currency_suffix' => $suffix,
            'userid' => (int) $invoice->userid,
        ];
    }
}
