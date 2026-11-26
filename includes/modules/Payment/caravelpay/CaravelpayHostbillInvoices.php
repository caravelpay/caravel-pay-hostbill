<?php
/**
 * HostBill invoices for the connector: a verified paid checkout becomes a HostBill transaction
 * (addTransaction, transaction id = checkout id, checked with _transactionExists() first); every
 * other status is written to the gateway log (logActivity) and never applied.
 */
use CaravelPay\Connector\Checkout;
use CaravelPay\Connector\Decision;
use CaravelPay\Connector\InvoiceAdapter;
use CaravelPay\Connector\Messages;
use CaravelPay\Connector\Money;

class CaravelpayHostbillInvoices extends InvoiceAdapter
{
    /** @var object The Caravelpay payment module (addTransaction, logActivity). */
    private $module;
    /** @var Messages */
    private $messages;

    public function __construct($module, Messages $messages)
    {
        parent::__construct('hb');
        $this->module = $module;
        $this->messages = $messages;
    }

    protected function invoiceExists(array $reference)
    {
        // HostBill refuses transactions for unknown invoices itself; the reference format is checked here.
        return (bool) preg_match('/^hb[0-9]+$/D', $reference['base']);
    }

    private function invoiceId(array $reference)
    {
        return (int) substr($reference['base'], 2);
    }

    protected function paid(array $reference, Checkout $checkout, Decision $decision)
    {
        if ($this->module->caravelTransactionExists($checkout->id())) {
            $this->module->caravelLog($checkout, 'already recorded', true);
            return true;
        }
        $this->module->caravelAddTransaction(array(
            'invoice_id' => $this->invoiceId($reference),
            'description' => InvoiceAdapter::describe($this->messages, $checkout),
            // The invoice's own amount, in the invoice currency the checkout was created with (a checkout in another
            // currency was charged in US dollars; HostBill's books stay in the invoice currency).
            'in' => $checkout->amount(),
            'transaction_id' => $checkout->id(),
            'fee' => self::fee($checkout),
        ));
        $this->module->caravelLog($checkout, $decision->note, true);
        return true;
    }

    /**
     * The 2% Caravel fee in the invoice's currency (rounded half-up to cents), or '0.00' when the buyer paid it.
     *
     * @param Checkout $checkout Verified checkout.
     * @return string
     */
    public static function fee(Checkout $checkout)
    {
        if (\CaravelPay\FeeMode::BUYER === $checkout->feeMode()) {
            return '0.00';
        }
        $cents = Money::cents($checkout->amount());
        if ($cents === null) {
            return '0.00';
        }
        $fee = intdiv((int) $cents * 2 + 50, 100);
        return (string) Money::fromCents((string) $fee);
    }

    protected function held(array $reference, Checkout $checkout, Decision $decision)
    {
        $this->module->caravelLog($checkout, $decision->note, false);
        return true;
    }

    protected function expired(array $reference, Checkout $checkout, Decision $decision)
    {
        $this->module->caravelLog($checkout, $decision->note, false);
        return true;
    }

    protected function noted(array $reference, Checkout $checkout, Decision $decision)
    {
        $this->module->caravelLog($checkout, $decision->note, false);
        return true;
    }
}
