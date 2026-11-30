<?php
/**
 * Caravel Pay for HostBill: clients pay invoices by card, Apple Pay or Google Pay on the hosted
 * Caravel Pay checkout; you get USDC on Polygon, minus the 2% Caravel fee.
 *
 * Get the Merchant ID and Secret once with the bundled helper (it calls POST /v1/connect):
 *   php includes/modules/Payment/caravelpay/lib/caravel-connector/connect-cli.php \
 *       --wallet=0xYourPolygonWallet --site=https://billing.example --platform=hostbill
 *
 * The invoice page shows a "Pay" link to callback?caravel_start=… (signed with your secret, so the
 * amount and currency can't be changed); webhooks arrive at the same callback URL.
 *
 * Invoices go to Caravel Pay in their own currency. Anything but US dollars is converted once, when the
 * checkout is created: the client is charged in US dollars, and the transaction is recorded in the invoice
 * currency, from the checkout's status. The currency is read from HostBill (getCurrency()); when HostBill
 * doesn't say, the invoice can't be paid here, rather than guessing.
 */
require_once __DIR__ . '/lib/caravel-connector/autoload.php';
require_once __DIR__ . '/CaravelpayHostbillInvoices.php';

use CaravelPay\Connector\ArrayKeyValue;
use CaravelPay\Connector\Checkout;
use CaravelPay\Connector\Connection;
use CaravelPay\Connector\Credentials;
use CaravelPay\Connector\CurrencyNotice;
use CaravelPay\Connector\InvoiceCheckoutStarter;
use CaravelPay\Connector\Messages;
use CaravelPay\Connector\Money;
use CaravelPay\Connector\NullEventLog;
use CaravelPay\Connector\SdkApi;
use CaravelPay\Connector\TempFileKeyValue;
use CaravelPay\Connector\Urls;
use CaravelPay\Connector\WebhookProcessor;

class Caravelpay extends PaymentModule
{
    const CARAVEL_VERSION = '1.2.3';

    protected $modname = 'Caravel Pay';
    protected $description = 'Card, Apple Pay and Google Pay. Payouts in USDC on Polygon, minus the 2% Caravel fee. No account or dashboard: get the Merchant ID and Secret with the bundled connect helper (see the module README).';
    // Every currency Caravel Pay takes: US dollars as they are, the others converted to US dollars at checkout.
    protected $supportedCurrencies = array('USD', 'EUR', 'GBP', 'CAD', 'AUD', 'NZD', 'SEK', 'NOK', 'DKK', 'CHF', 'PLN', 'CZK', 'HUF', 'RON',
        'HKD', 'SGD', 'MXN', 'BRL', 'ZAR', 'ILS', 'INR', 'THB', 'MYR', 'PHP', 'TRY', 'JPY', 'KRW');
    protected $filename = 'class.caravelpay.php';
    protected $configuration = array(
        'Merchant ID' => array('value' => '', 'type' => 'input'),
        'Secret' => array('value' => '', 'type' => 'password'),
        'Previous credentials' => array('value' => '', 'type' => 'textarea'),
        'Button text' => array('value' => 'Pay with card, Apple Pay or Google Pay', 'type' => 'input'),
        // Who pays the fees. Seller pays everything: the card provider's fee and the 2% Caravel fee come off what you
        // receive. Split: the card provider's fee is added to the buyer's total. Buyer pays everything: the 2% Caravel
        // fee is added too. Card surcharges are restricted in some countries: check your local rules first.
        'Who pays the fees' => array('value' => 'Seller pays everything (default)', 'type' => 'select',
            'default' => array('Seller pays everything (default)', 'Split: buyer pays the card fee', 'Buyer pays everything')),
        // 1.2.3: test checkouts in the sandbox (no real payment). While it is on, the payment button is shown only to the IP
        // addresses listed below (your own), so a client never reaches a test checkout; a test checkout never records a payment.
        'Test mode' => array('value' => 'Off', 'type' => 'select', 'default' => array('Off', 'On: test checkouts, no real payment')),
        'Test mode IP addresses' => array('value' => '', 'type' => 'input'),
    );

    /** @var CaravelPay\Connector\Api|null tests inject a fake */
    public static $caravelApi;
    /** @var callable|null tests inject a clock */
    public static $caravelClock;
    /** @var string|null tests inject the request body */
    public static $caravelRawBody;
    /** @var int HTTP status of the last webhook answer */
    public static $caravelLastStatus = 0;

    // ---------------------------------------------------------------- HostBill entry points

    /** The invoice page: a link to start (or resume) the hosted checkout for this invoice and amount. */
    public function drawForm($autosubmit = false)
    {
        $credentials = $this->caravelCredentials();
        // The amount due in the invoice's own currency, two decimals (it names the amount in the order_id).
        $due = Money::usd($this->amount);
        if ($credentials === null || $due === null) {
            return '<p>' . htmlspecialchars((new Messages())->render('start.unavailable'), ENT_QUOTES, 'UTF-8') . '</p>';
        }
        $currency = $this->caravelInvoiceCurrency();
        if (!\CaravelPay\Currency::isSupported($currency)) {
            if ($currency === '') {
                $this->caravelLog(null, 'HostBill did not say which currency this invoice is in, so it can\'t be paid with Caravel Pay. Write to hello@caravelpay.app with your HostBill version.', false);
            }
            return '<p>' . htmlspecialchars((new Messages())->render('start.usd_only'), ENT_QUOTES, 'UTF-8') . '</p>';
        }
        if ($this->caravelTestMode() && !$this->caravelTestVisible()) {
            return '<p>' . htmlspecialchars('This payment method is not available yet.', ENT_QUOTES, 'UTF-8') . '</p>';
        }
        $invoice = (int) $this->invoice_id;
        $cents = Money::cents($due);
        // A US dollar invoice keeps the link it always had; another currency travels in the link and in its signature.
        $query = array('caravel_start' => 1, 'invoice' => $invoice, 'amount' => $cents) + ($currency === 'USD' ? array() : array('currency' => $currency))
            + array('token' => $this->caravelToken($credentials, $invoice, $cents, $currency));
        $url = $this->caravelCallbackUrl() . (strpos($this->caravelCallbackUrl(), '?') === false ? '?' : '&') . http_build_query($query);
        $label = (string) $this->configuration['Button text']['value'];
        $html = ($this->caravelTestMode() ? '<p><strong>TEST MODE: no real payment.</strong></p>' : '') . '<a class="btn btn-primary" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($label !== '' ? $label : 'Pay', ENT_QUOTES, 'UTF-8') . '</a>';
        // An invoice that isn't in US dollars: say what the client is charged, before they leave.
        $charged = $this->caravelCurrencyNotice($credentials, $currency, $due);
        if ($charged !== '') {
            $html .= '<p class="caravelpay-currency">' . htmlspecialchars($charged, ENT_QUOTES, 'UTF-8') . '</p>';
        }
        // When fees are passed to the buyer, say so under the button (the hosted page repeats it).
        $notice = (new Messages())->feeNotice($this->caravelFeeMode());
        if ($notice !== '') {
            $html .= '<p class="caravelpay-fees">' . htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') . '</p>';
        }
        if ($autosubmit) {
            $html .= '<script>window.location.href = ' . json_encode($url) . ';</script>';
        }
        return $html;
    }

    /**
     * The currency of the invoice being shown, as HostBill gives it: an ISO code such as "EUR". '' when HostBill
     * doesn't say; the invoice then can't be paid here (an amount is never sent in a guessed currency).
     *
     * @return string
     */
    public function caravelInvoiceCurrency()
    {
        $value = null;
        if (is_callable(array($this, 'getCurrency'))) {
            $value = $this->getCurrency();
        } elseif (isset($this->currency)) {
            $value = $this->currency;
        }
        if (is_array($value)) {
            $value = isset($value['iso']) ? $value['iso'] : (isset($value['code']) ? $value['code'] : null);
        }
        return \CaravelPay\Currency::code($value);
    }

    /**
     * "You'll be charged in US dollars: about $48.60. …" for an invoice in another currency; '' for US dollars.
     * The rate is kept for ten minutes in a small file in the temporary directory, so the invoice page doesn't ask
     * Caravel Pay on every view; without a rate the line has no figure. Never throws.
     *
     * @param Credentials $credentials Current credentials.
     * @param string      $currency    Invoice currency.
     * @param string      $due         Amount due.
     * @return string
     */
    public function caravelCurrencyNotice(Credentials $credentials, $currency, $due)
    {
        if ($currency === 'USD') {
            return '';
        }
        try {
            return CurrencyNotice::text($this->caravelConnection(4), new TempFileKeyValue('hostbill|' . $credentials->merchantId()), $currency, $due);
        } catch (\Throwable $error) {
            return \CaravelPay\Currency::buyerNotice($currency);
        }
    }

    /** Both the start link and webhooks from Caravel Pay. */
    public function callback()
    {
        if (isset($_GET['caravel_start'])) {
            $this->caravelStart();
            return;
        }
        $processor = (new WebhookProcessor($this->caravelConnection(), new CaravelpayHostbillInvoices($this, new Messages()), new NullEventLog(), new Messages(), array($this->caravelCallbackUrl())))
            ->withTestMode($this->caravelTestMode());
        $body = self::$caravelRawBody !== null ? self::$caravelRawBody : (string) file_get_contents('php://input');
        $response = $processor->handle($body, $_SERVER, isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET');
        self::$caravelLastStatus = $response->status;
        if (!headers_sent()) {
            http_response_code($response->status);
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
        }
        echo $response->json();
    }

    // ---------------------------------------------------------------- start link

    private function caravelStart()
    {
        $messages = new Messages();
        $credentials = $this->caravelCredentials();
        $invoice = isset($_GET['invoice']) ? (int) $_GET['invoice'] : 0;
        $cents = isset($_GET['amount']) && preg_match('/^[0-9]{1,12}$/D', (string) $_GET['amount']) ? (string) $_GET['amount'] : '';
        $token = isset($_GET['token']) ? (string) $_GET['token'] : '';
        // The currency the link was made for: US dollars when it names none (every link made before 1.2.0).
        $currency = isset($_GET['currency']) ? (is_string($_GET['currency']) && preg_match('/^[A-Z]{3}$/D', $_GET['currency']) ? $_GET['currency'] : '') : 'USD';
        if ($credentials === null || $invoice <= 0 || $cents === '' || $currency === '' || !hash_equals($this->caravelToken($credentials, $invoice, $cents, $currency), $token)) {
            $this->caravelPage($messages->render('start.cannot_pay'), $invoice);
            return;
        }
        if ($this->caravelTestMode() && !$this->caravelTestVisible()) {
            $this->caravelPage($messages->render('start.unavailable'), $invoice);
            return;
        }
        $return = $this->caravelInvoiceUrl($invoice);
        $result = (new InvoiceCheckoutStarter($this->caravelConnection()))->withFeeMode($this->caravelFeeMode())->withTestMode($this->caravelTestMode())
            ->start('hb' . $invoice, Money::fromCents($cents), $currency, $return, $return, $this->caravelCallbackUrl());
        if ($result->ok()) {
            $this->caravelRedirect($result->redirect);
            return;
        }
        $this->caravelPage($messages->render($result->error), $invoice);
    }

    /**
     * The saved "Who pays the fees" choice as a fee mode. The setting stores the option's label (or the mode
     * itself); anything else, or nothing saved yet, is the default.
     *
     * @return string seller, split or buyer
     */
    public function caravelFeeMode()
    {
        $value = isset($this->configuration['Who pays the fees']['value']) ? (string) $this->configuration['Who pays the fees']['value'] : '';
        $mode = array_search($value, \CaravelPay\FeeMode::labels(), true);
        return \CaravelPay\FeeMode::normalize($mode !== false ? $mode : $value);
    }

    /** Test mode (1.2.3): new checkouts are test checkouts (no real payment). */
    public function caravelTestMode()
    {
        return isset($this->configuration['Test mode']['value']) && 0 === strpos((string) $this->configuration['Test mode']['value'], 'On');
    }

    /** Test mode: this visitor's address is one of the "Test mode IP addresses" (comma-separated). None listed: nobody. */
    public function caravelTestVisible()
    {
        $list = isset($this->configuration['Test mode IP addresses']['value']) ? (string) $this->configuration['Test mode IP addresses']['value'] : '';
        $allowed = array_filter(array_map('trim', explode(',', $list)), 'strlen');
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        return $ip !== '' && in_array($ip, $allowed, true);
    }

    /** Overridden in tests. */
    protected function caravelRedirect($url)
    {
        header('Location: ' . $url, true, 303);
        exit;
    }

    private function caravelPage($message, $invoice)
    {
        echo '<!doctype html><meta charset="utf-8"><title>Caravel Pay</title><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
        if ($invoice > 0) {
            echo '<p><a href="' . htmlspecialchars($this->caravelInvoiceUrl($invoice), ENT_QUOTES, 'UTF-8') . '">Back to the invoice</a></p>';
        }
    }

    // ---------------------------------------------------------------- helpers (public for the adapter and tests)

    public function caravelCallbackUrl()
    {
        return (string) $this->callback_url;
    }

    public function caravelInvoiceUrl($invoice)
    {
        $base = class_exists('Engine') ? (string) Engine::singleton()->getConfig('InstallURL') : '';
        if ($base === '') {
            $parts = parse_url($this->caravelCallbackUrl());
            $base = (isset($parts['scheme']) ? $parts['scheme'] : 'https') . '://' . (isset($parts['host']) ? $parts['host'] : '') . (isset($parts['path']) ? preg_replace('#[^/]*$#', '', $parts['path']) : '/');
        }
        return rtrim($base, '/') . '/?cmd=clientarea&action=invoice&id=' . (int) $invoice;
    }

    /**
     * HMAC over the invoice, amount and currency with the current secret: the start link can't be altered.
     * A US dollar link is signed as it always was, so links made before 1.2.0 keep working.
     */
    public function caravelToken(Credentials $credentials, $invoice, $cents, $currency = 'USD')
    {
        return substr(hash_hmac('sha256', 'start|' . (int) $invoice . '|' . $cents . ($currency === 'USD' ? '' : '|' . $currency), $credentials->secret()), 0, 32);
    }

    /** @return Credentials|null */
    public function caravelCredentials()
    {
        return Credentials::tryCreate(trim((string) $this->configuration['Merchant ID']['value']), trim((string) $this->configuration['Secret']['value']));
    }

    /**
     * The connection from the settings: current credentials plus the previous ones you listed.
     *
     * @param int $timeout Seconds an API call may take (shorter for the line on the invoice page).
     */
    public function caravelConnection($timeout = 8)
    {
        $now = self::$caravelClock ? (int) call_user_func(self::$caravelClock) : time();
        $retired = array();
        foreach (preg_split('/[\s,]+/', (string) $this->configuration['Previous credentials']['value']) as $pair) {
            $parts = explode(':', $pair, 2);
            if (count($parts) === 2 && Credentials::tryCreate(trim($parts[0]), trim($parts[1])) !== null) {
                $retired[trim($parts[0])] = array('secret' => trim($parts[1]), 'until' => $now + Connection::RETIRED_TTL);
            }
        }
        $current = $this->caravelCredentials();
        $kv = new ArrayKeyValue(array(
            'merchant_id' => $current ? $current->merchantId() : '',
            'secret' => $current ? $current->secret() : '',
            'retired_credentials' => (string) json_encode($retired),
        ));
        $api = self::$caravelApi ?: new SdkApi(array('api_base' => Urls::configuredApiBase(), 'user_agent' => 'CaravelPay-HostBill/' . self::CARAVEL_VERSION, 'timeout' => max(2, (int) $timeout)));
        return new Connection($kv, $api, new CaravelpayHostbillLog($this), self::$caravelClock);
    }

    public function caravelTransactionExists($transactionId)
    {
        return method_exists($this, '_transactionExists') ? (bool) $this->_transactionExists($transactionId) : false;
    }

    public function caravelAddTransaction(array $transaction)
    {
        $this->addTransaction($transaction);
    }

    public function caravelLog($checkout, $text, $success)
    {
        $output = $checkout instanceof Checkout ? array('checkout' => $checkout->id(), 'status' => $checkout->status(), 'amount' => $checkout->amount(), 'note' => (string) $text) : array('note' => (string) $text);
        $pending = defined('PaymentModule::PAYMENT_PENDING') ? constant('PaymentModule::PAYMENT_PENDING') : PaymentModule::PAYMENT_FAILURE;
        $this->logActivity(array('output' => $output, 'result' => $success ? PaymentModule::PAYMENT_SUCCESS : $pending));
    }
}

/** Connector log lines in HostBill's gateway log. */
class CaravelpayHostbillLog implements CaravelPay\Connector\Logger
{
    private $module;

    public function __construct($module)
    {
        $this->module = $module;
    }

    public function info($message)
    {
    }

    public function warning($message)
    {
        $this->module->caravelLog(null, $message, false);
    }

    public function error($message)
    {
        $this->module->caravelLog(null, $message, false);
    }
}
