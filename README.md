# Caravel Pay for HostBill

- Docs: <https://caravelpay.app/docs/integrations#hostbill>
- Download and checksums: <https://caravelpay.app/plugins/#hostbill>
- Status: beta. It passes our tests against a stand-in of the platform and has not yet run on a production install. Tell us if anything looks off.
- Questions: [hello@caravelpay.app](mailto:hello@caravelpay.app)

A payment module for HostBill: clients pay invoices by card, Apple Pay or Google Pay on the hosted
Caravel Pay checkout, and you get paid in USDC on Polygon (or in the token the buyer paid with),
minus the 2% Caravel fee. There is no Caravel Pay account or dashboard.

| | |
|---|---|
| HostBill | current releases (payment modules in `includes/modules/Payment/`) |
| PHP | 7.4 or later, with `curl` and `json` |
| Currency | USD, and EUR, GBP, CAD, AUD, NZD, SEK, NOK, DKK, CHF, PLN, CZK, HUF, RON, HKD, SGD, MXN, BRL, ZAR, ILS, INR, THB, MYR, PHP, TRY, JPY, KRW (converted to US dollars at checkout) |
| Payout | Your own Polygon wallet. USDC for card payments; USDC.e or POL when the buyer paid in those. Never swapped. |

HostBill's module development kit isn't public, so this module uses only the payment-module surface
that public HostBill modules use (`PaymentModule`, `$configuration`, `drawForm()`, `callback()`,
`addTransaction()`, `logActivity()`, `getCurrency()`). It was tested against stand-ins of those, not a live HostBill.

## Invoices that aren't in US dollars

Invoices go to Caravel Pay in their own currency. Anything but US dollars is converted once, when the
checkout is created, and that amount is fixed for the checkout: your client is charged in US dollars
and you are paid in USDC. The invoice page says so under the button ("You'll be charged in US dollars:
about $48.60"), and the checkout shows both prices before your client pays. The transaction is recorded
in the invoice currency, for the invoice amount, from the checkout's status; its description names
both figures. When no confirmed exchange rate is available, the checkout isn't created and your client
is asked to try again shortly.

The module reads the invoice currency from HostBill. If HostBill doesn't give one, the invoice can't be
paid with Caravel Pay (an amount is never sent in a guessed currency) and the gateway log says so:
write to hello@caravelpay.app with your HostBill version.

## Install

1. Unzip `caravel-pay-hostbill.zip` in the HostBill root. It creates
   `includes/modules/Payment/caravelpay/`.
2. Get your credentials once, on the server (it calls `POST /v1/connect`; the secret is shown only once):

   ```sh
   php includes/modules/Payment/caravelpay/lib/caravel-connector/connect-cli.php \
       --wallet=0xYourPolygonWallet --site=https://billing.example --platform=hostbill
   ```

   `--site` is your HostBill's HTTPS address: return and webhook URLs must be on it.
3. In HostBill go to **Settings › Modules › Payment Modules**, activate **Caravel Pay**, paste the
   **Merchant ID** and **Secret**, and save.
4. Pay a small test invoice from a client account.

## Settings

| Setting | What it does |
|---|---|
| Merchant ID, Secret | From the connect helper. |
| Previous credentials | When you replace the credentials (new wallet or rotated secret), put the old pair here as `mch_…:secret`, one per line, until the checkouts created with it have finished (a day is plenty): their webhooks stay signed with the old secret. |
| Button text | The link on the invoice page. |
| Who pays the fees | *Seller pays everything* (default): your client pays the invoice total and both fees come off what you receive. *Split: buyer pays the card fee*: the card provider adds its fee to your client's total and you pay the 2% Caravel fee. *Buyer pays everything*: the 2% Caravel fee is added to your client's total as well, so you receive the full invoice total. Clients see a line about it on the invoice and the full amount on the checkout before they pay. Card surcharges are restricted in some countries (for example on consumer cards in the EU and the UK): check your local rules first. |

To change the payout wallet, run the connect helper again with the new wallet, paste the new pair, and
move the old pair to **Previous credentials**. Staging only: set `CARAVELPAY_API_BASE` (an `https://`
origin, or `http://127.0.0.1:…`) as an environment variable or PHP constant.

## How invoices update

The invoice page shows a **Pay** link to the module's callback URL, signed with your secret so the
invoice, amount and currency can't be changed; it creates (or resumes) the hosted checkout and redirects the client.
Caravel Pay then sends signed webhooks to the same callback URL; the module verifies the signature,
re-reads the checkout with the signed API (`GET /v1/checkouts/{id}`) and only then acts:

| Checkout status | HostBill |
|---|---|
| `paid` | A transaction for the invoice amount, in the invoice currency (transaction id = checkout id; the description has the payout amount and its Polygonscan link), recorded once |
| `underpaid`, `review`, `confirming` | Gateway log entry only (not applied) |
| `expired` | Gateway log entry; the client can pay again |

Each checkout's `order_id` is `hb<invoice>-<amount in cents>-<attempt>`, for example `hb1042-1999-1`.
Refunds aren't available through the module: send them from your wallet.

## Test mode

From version 1.2.3: turn on **Test mode** to create test checkouts with no real payment. The payment page shows a test panel instead of payment options (pay in full, pay part, pay after expiry, let it expire), and the same signed webhooks arrive, marked as test. A test checkout never marks an order or invoice paid: it is noted "TEST — not paid". While test mode is on, the payment button is shown only to the addresses in "Test mode IP addresses". Turn it off before taking real payments. See https://caravelpay.app/docs/test-mode

## Switching from PayGate

PayGate offers no HostBill module (HostBill's built-in "Paygate" gateway appears to belong to an unrelated provider), so
there is nothing to migrate. If you sent PayGate payment links for HostBill invoices, stop sending new
ones once Caravel Pay works.

## Troubleshooting

- **The invoice page says the method is temporarily unavailable**: the Merchant ID or Secret is missing
  or malformed.
- **Invoices stay unpaid after paying**: the webhook isn't reaching the callback URL, or the
  credentials were replaced without listing the old pair under Previous credentials. Check the gateway
  log. Webhooks are retried for 24 hours.

Support: hello@caravelpay.app with your HostBill URL and the invoice number.

## Download

- [Latest release](https://github.com/caravelpay/caravel-pay-hostbill/releases/latest): `caravel-pay-hostbill.zip`, with `SHA256SUMS`.
- The same file is at <https://caravelpay.app/plugins/#hostbill>, and its checksum is in <https://caravelpay.app/download/SHA256SUMS>.

## Docs and support

- Guide: <https://caravelpay.app/docs/integrations#hostbill>
- API reference: <https://caravelpay.app/docs/>
- Questions and bug reports: [hello@caravelpay.app](mailto:hello@caravelpay.app), or open an issue here.

## Licence

MIT. See `LICENSE`.
