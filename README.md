# getpeppr-php

Send the UBL invoices you already generate in PHP over the Peppol network.

You build the invoice with [`num-num/ubl-invoice`](https://github.com/num-num/ubl-invoice), [`josemmo/einvoicing`](https://github.com/josemmo/einvoicing) or any other tool. This package hands the XML to [getpeppr](https://getpeppr.dev), which checks it against the Peppol rulebooks by default and submits it for delivery to the recipient's access point. The package does not generate, rewrite or repair your document.

- **Send** a UBL Invoice or CreditNote, for your own company or for one of your platform's customers.
- **Read** a document's status.
- **Manage** your platform's customers (Legal Entities).
- **Verify** webhook signatures without writing cryptography.
- **Handle errors** using the exception class, result code and request id.

It is a thin PSR-18 client: it uses the HTTP client your application already has (Guzzle, Symfony HttpClient, …), and it never retries on its own.

## Install

```bash
composer require getpeppr/getpeppr-php
```

If your project has no PSR-18 client yet, add one, for example `composer require guzzlehttp/guzzle`. It is found automatically.

Create an account and a sandbox key (`sk_sandbox_…`) at **[console.getpeppr.dev](https://console.getpeppr.dev/sign-up?source=php)**. Sandbox documents travel on the Peppol test network, to test participants.

## Support

Version 0.2.2 supports PHP **8.2** (the minimum), 8.3, 8.4 and 8.5. The next minor release will require PHP 8.3 or later.

- For package bugs or questions, open a [GitHub issue](https://github.com/zerolooplabs/getpeppr-php/issues). Keep API keys and invoice data out of public issues.
- For help sending an invoice or with your account, email [support@getpeppr.dev](mailto:support@getpeppr.dev).

## Send an invoice made with num-num/ubl-invoice

```php
use NumNum\UBL;

$invoice = (new UBL\Invoice())
    ->setCustomizationId('urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0')
    ->setProfileId('urn:fdc:peppol.eu:2017:poacc:billing:01:1.0')
    ->setId('INV-2026-001')
    // … supplier, customer, lines and totals, as you already do
;
$xml = (new UBL\Generator())->invoice($invoice, 'EUR');
```

Pass the generated XML to [Send the stored invoice](#send-the-stored-invoice).

The sandbox demos [`send-with-num-num.php`](examples/send-with-num-num.php) and [`send-with-josemmo.php`](examples/send-with-josemmo.php) start a **new send** each time. Do not rerun them to retry a send.

## Send an invoice made with josemmo/einvoicing

```php
use Einvoicing\Invoice;
use Einvoicing\Presets\Peppol;
use Einvoicing\Writers\UblWriter;

$invoice = new Invoice(Peppol::class);
// … number, seller, buyer, lines, as you already do
$xml = (new UblWriter())->export($invoice);
```

## Send the stored invoice

Use the XML from either example above. The following application code assumes you have a stable internal `$invoiceId` and two storage functions of your own. The package does not provide these functions.

- `beginAttempt()` stores the request and a random operation id together if there is no live send. It returns `null` if the invoice was already sent or retries are on hold. For a pending send it commits the attempt count and returns the stored values, even if another worker wrote them. See [Resending safely](#resending-safely).
- `markSent()` records the document id and marks that operation as sent. An exception leaves the send pending. Do not retry every pending send automatically. On `DuplicateDocumentException`, stop all retries for that send and contact [support](mailto:support@getpeppr.dev).

```php
use Getpeppr\Client;

$getpeppr = new Client((string) getenv('GETPEPPR_API_KEY'));
$sender = null; // For a platform customer, use the Sender shown below.
$skipValidation = false;
$send = beginAttempt($invoiceId, $xml, 'INV-2026-001.xml', '9925:BE0314595348', $sender, $skipValidation);
if ($send === null) {
    return; // already sent or on hold
}

$sent = $getpeppr->importInvoice(
    $send['xml'],
    $send['filename'],
    $send['recipient'],
    sender: $send['sender'],
    idempotencyKey: $send['operationId'],
    skipValidation: $send['skipValidation'],
);
markSent($send['operationId'], $sent->providerDocumentId);
```

The third argument, the recipient's Peppol id (`scheme:identifier`), decides where the document goes. If it disagrees with the customer address in the XML, an accepted import carries a `recipient_endpoint_mismatch` warning in `$sent->warnings`.

## Read the status

```php
$document = $getpeppr->getInvoice($sent->providerDocumentId);

echo $document->status; // submitted, delivered, accepted, rejected, failed, …
```

A successful import means getpeppr accepted the document for transmission. Delivery can still fail. Read the status, or listen to the `invoice.*` [webhooks](#webhooks).

## Platforms: send for your customers

With a **master key**, create each customer once, then name it as the sender:

```php
use Getpeppr\Sender;

$customer = $getpeppr->createLegalEntity([
    'externalId'  => 'customer_8412',          // your own reference
    'companyName' => 'Bright Health Ltd',
    'country'     => 'GB',
    'address'     => ['line1' => '10 King Street', 'city' => 'London', 'zip' => 'EC2V 8EA'],
    'identifier'  => ['scheme' => 'GB:VAT', 'value' => 'gb123456789'],
]);
// $customer->created is false when that externalId already existed.

// Use this instead of null in "Send the stored invoice".
$sender = Sender::externalSubTenant('customer_8412'); // or Sender::legalEntity($customer->id)

$page = $getpeppr->listLegalEntities(externalId: 'customer_8412');
$one  = $getpeppr->getLegalEntity($customer->id);
```

Wait for the customer to reach `active` before sending. The supplier written in the document must be that customer: getpeppr never rewrites your document, so a disagreement is refused. With a standard key, omit `sender` to send for your own company. Naming a sender raises `InvalidRequestException` (`403 authz.scope_denied`). In the sandbox you can test without a real company: see [the sandbox pilot guide](https://getpeppr.dev/docs/platform/sandbox-pilot/).

### Send-only (Belgium)

A customer that already receives its invoices at another Peppol access point, and keeps doing so, can be created `send_only`: getpeppr only sends for it, and keeps checking that the other access point still receives for it. In the sandbox, send-only is open to every platform account. In production it is **enabled per account by getpeppr**; otherwise the call throws `ContactSupportException` with `legal_entities.send_only_not_enabled`. The role and `customerReference` are fixed at creation.

```php
$customer = $getpeppr->createLegalEntity([
    'externalId'        => 'be-customer-7',
    'companyName'       => 'Example BV',
    'country'           => 'BE',
    'address'           => ['line1' => 'Rue de la Loi 1', 'city' => 'Bruxelles', 'zip' => '1000'],
    // Sandbox test range; with a live key, the enterprise number the company already receives on.
    'identifiers'       => [['scheme' => '0208', 'value' => '0000500044']],
    'networkRole'       => 'send_only',
    'customerReference' => 'CTR-2026-0412',          // your contract reference, required with a live key
]);

$customer = $getpeppr->getLegalEntity($customer->id);
$customer->networkRole;              // 'send_only'
$customer->receiving?->handledBy;    // 'elsewhere', 'none' or 'unknown' ('getpeppr' for send_and_receive)
if ($customer->status === 'suspended') {
    $customer->suspension?->reasons; // e.g. ['receiving_registration_lost']
}
```

`networkRole`, `customerReference`, `receiving`, `suspension` and `authorisation` are read-only and never filled in: an absent `networkRole` is `null` (unknown, not `send_and_receive`), and a `receiving`, `suspension` or `authorisation` with any malformed member is `null` as a whole, its raw value still in `toArray()`. Their vocabularies are open strings. In production a send-only customer does not reach `active` and cannot send yet: the authorisation it needs is not open. In the sandbox its authorisation is simulated and its receiving is checked on the Peppol test network within minutes: a test-range number that no access point serves ends `suspended`, while getpeppr's sandbox proof identity `0208:0000146389` counts as received elsewhere, becomes `active` and can send to a test buyer. A send while the customer is suspended throws `ContactSupportException` (`invoices.sender_sending_suspended`). For the first 30 days after activation the limit is 50 documents per UTC day. The next send throws `RetryableException` (`invoices.send_only_daily_limit`, with `retryAfter` until midnight UTC). The sandbox limit does not apply when the latest signed Platform agreement includes unlimited test documents. The rules, in order, are on [the Legal Entities page](https://getpeppr.dev/docs/platform/legal-entities/#network-role).

## When a call fails

API and transport exceptions extend `Getpeppr\Exception\GetpepprException`. Invalid arguments can raise `\InvalidArgumentException` before the call. A refusal only describes the attempt that received it.

| Exception | What happened | What to do |
|---|---|---|
| `TransportException` | No response arrived (network, timeout), or the API host answered `429`/`5xx` on its own. | The document **may have been sent**. Check the status or webhooks first. Retry only with the same key and body. |
| `DocumentTooLargeException` | The API host refused a request over the size limit before getpeppr saw it. (When getpeppr refuses it, `request.body_too_large`, you get an `InvalidRequestException`, its parent class.) | Allow about 3 MB for the document. This attempt did not send it. |
| `DuplicateDocumentException` | The same invoice was already sent moments ago (`409`). | **Stop all retries for this send.** Check `$e->duplicateOf` if available and [contact support](mailto:support@getpeppr.dev). |
| `IdempotencyKeyException` | The key was reused for another body, or was blank. | Check the stored request. Never switch keys to bypass a refusal. |
| `InvalidRequestException` | Check the document or request, e.g. a broken Peppol rule or a `sender` with a standard key. | Keep the request and key. Follow [Resending safely](#resending-safely) before making a correction. |
| `ContactSupportException` | An account or service issue needs attention. | Keep the request and key. Contact support with the request id. |
| `AuthenticationException` | The API key was refused. | Check the key. |
| `RetryableException` | The API allows a retry, e.g. a rate limit, `502 provider.unavailable` or `409 idempotency.concurrent_request`. | Check for a receipt first. If you retry, use the same key and body and wait `$e->retryAfter` seconds when set. |
| `UnsupportedOperationException` | The operation is not supported. | Do not resend. |
| `RequestNotSentException` | Your PSR-7/PSR-17 implementation could not build the request. | This attempt sent nothing. Fix the HTTP setup and reuse the stored request and key. |
| `UnreadableResponseException` | The call succeeded but its response could not be read. | It **may have taken effect**. Check the status or webhooks before retrying with the same key and body. |
| `GetpepprException` itself | A response this version cannot interpret. | Do not guess: keep the document and quote `$e->requestId` to support. |

The API sends `Getpeppr-Remediation`. Check the exception class and `resultCode`, since the HTTP status and `retryable` flag alone can mislead. For example, `502 provider.unexpected` requires support, while `502 provider.unavailable` allows a retry. A host 502 without a result code raises `TransportException`. Duplicate documents and misused keys have their own exceptions. `DocumentTooLargeException` is also an `InvalidRequestException`.

A recipient SIREN that fails its check digit can cause `422 invoices.recipient_identifier_check_digit_invalid` in production (`InvalidRequestException`). An already claimed key goes through the replay checks instead. In the sandbox, look for `recipient_siren_check_digit` in the warnings of an accepted import.

Each `GetpepprException` also exposes `status`, `resultCode` (for example `invoices_import.validation_failed`), `remediation`, `retryable`, `requestId`, `resultDocs` (a link to the [result catalogue](https://getpeppr.dev/docs/api-results/)), `retryAfter`, `publicMessage` (the catalogue's fixed sentence) and `vercelId` (when the host answered without getpeppr). Any of them may be `null`.

**What the package keeps out of exceptions:** your API key, the document (raw or base64), the sender, the invoice number, the idempotency key or the response body. The message is built from the response headers only, the PSR-18 exception is not chained (it may carry your request), and the package's parameters are marked `#[\SensitiveParameter]` so they stay out of stack traces. The package writes no logs. The rules a rejected document broke are therefore not on the exception: open `resultDocs`, or check the document against the [validation endpoint](https://getpeppr.dev/reference).

## Resending safely

Before the first call, **store one request and one random operation id together in a single atomic write**. Use a database uniqueness constraint for one live send per invoice, scoped to the customer on a platform. Both `pending` and `sent` count as live. Only `closed` frees the slot. Call the API only for a pending send. Concurrent workers must read the same stored record. Save the exact XML, file name, recipient, any `sender` and the validation setting. Never derive the key from the invoice number. Different customers may use the same number.

Atomically increment the attempt count and commit it before each call. If the write fails, stop. Keep the reservation after success to avoid sending a second copy on a later run. Record the time, exception class, `resultCode` and `requestId` when available. The package never retries on its own. Check whether your HTTP client does.

**After a timeout, unreadable response or uncertain `409`**, check the status if you have a document id. Without an id, look for a matching webhook. Even if you find no webhook or matching record, the invoice may have gone out.

**If you still want the stored invoice sent** and the error allows a retry, use the exact stored request and the same key. A replay can return the original `201` with the same document id. A `409 idempotency.concurrent_request` can mean another attempt is running or its outcome is uncertain, even after a successful send if you lost sending rights. If it persists, contact support.

**If the invoice needs to change**, never resend it just to find out what happened. That could send it. A retry may fail authentication, eligibility or supplier checks before the API checks the key. Even `idempotency.key_reused` tells you nothing about delivery of the original request.

No exception automatically closes a send. Stop the workers for that invoice before checking the attempt history. You can close a pending send yourself **only when all three conditions hold**:

1. There was exactly one attempt.
2. Your HTTP client does not retry automatically.
3. That attempt returned `invoices_import.validation_failed` in `$e->resultCode`. This check runs before the API claims the send or contacts the access point.

Only after closing that send can you store the corrected invoice as a new send with a new key. **In every other case**, keep the original send pending with its key. Send nothing for that invoice under another key. Write to [support@getpeppr.dev](mailto:support@getpeppr.dev) with the operation id, invoice number, time of each attempt and any request ids. Wait for support to confirm the outcome before closing the send.

The duplicate check is a separate safeguard. It looks back 30 days for the same sender, recipient, number and document type. A repeat within 15 minutes under another key or no key can raise `DuplicateDocumentException`. On that exception, stop all retries across workers, keep the send pending with its key and write to [support@getpeppr.dev](mailto:support@getpeppr.dev). Even a retry of the refused attempt can send a second copy once the 15 minutes have passed. In that case, `$sent->duplicateOf` can point to the earlier document. Concurrent calls with different keys can both go through.

## Webhooks

```php
use Getpeppr\Webhook;
use Getpeppr\Exception\WebhookVerificationException;

$rawBody = file_get_contents('php://input');           // the raw body, never a re-encoded one
$header  = $_SERVER['HTTP_GETPEPPR_SIGNATURE'] ?? '';

try {
    $event = Webhook::verify($rawBody, $header, getenv('GETPEPPR_WEBHOOK_SECRET'));
} catch (WebhookVerificationException $e) {
    http_response_code(400);                           // $e->reason says why
    exit;
}

// Deliveries are at least once: the same event can arrive again, with the same id.
// Reserve the id and apply the effect in ONE transaction: if handling fails, the
// reservation is rolled back and the redelivery is handled, not skipped.
// (PostgreSQL shown; INSERT IGNORE on MySQL.)
$pdo->beginTransaction();
try {
    $reserve = $pdo->prepare('INSERT INTO getpeppr_events (id) VALUES (?) ON CONFLICT (id) DO NOTHING');
    $reserve->execute([$event->id]);
    if ($reserve->rowCount() === 1) {
        handle($event->type, $event->data);            // invoice.sent, invoice.error, …
    }
    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    http_response_code(500);                           // getpeppr delivers it again
    exit;
}
http_response_code(200);
```

If the effect cannot live in the same transaction (an email, a call to another service), delete the reservation when handling fails, so that the next delivery is not mistaken for a duplicate.

`verify()` checks the HMAC-SHA256 signature in constant time and refuses a timestamp more than 300 seconds away (`toleranceSeconds:` changes it). It proves the event comes from getpeppr and is recent; it cannot prove it is new, so a legitimate redelivery verifies too. After a failed delivery (non-2xx or a 5-second timeout), getpeppr schedules up to three retries with delays of 1, 5 and 30 minutes. A runnable endpoint: [`examples/webhook-endpoint.php`](examples/webhook-endpoint.php). Event types: [getpeppr.dev/docs/webhooks](https://getpeppr.dev/docs/webhooks).

## Configuration

```php
$getpeppr = new Client(
    apiKey: getenv('GETPEPPR_API_KEY'),     // sk_sandbox_… or sk_live_…: the API decides the environment from the key
    baseUrl: 'https://api.getpeppr.dev/v1', // the default
    httpClient: $psr18Client,               // optional; set your timeouts on it
    requestFactory: $psr17Factory,          // optional
    streamFactory: $psr17Factory,           // optional
);
```

`importInvoice()` also takes `skipValidation: true`, which sends without the Peppol rulebook check for that call (`x-skip-validation`). Use it only for a document you validated yourself.

Every result (`ImportResult`, `Invoice`, `LegalEntity`, `LegalEntityList`) exposes `requestId`, `resultCode` and `httpStatus`, and `toArray()` returns the decoded response for fields this version does not map. Invalid arguments throw `\InvalidArgumentException` before anything is sent: a blank, `.` or `..` id, an API key or idempotency key that cannot be an HTTP header value, or text that is not valid UTF-8 (convert Latin-1 with `mb_convert_encoding()` first). A response that succeeded but cannot be read throws `UnreadableResponseException`: the call may have taken effect, so check before repeating it.

## Scope and limits

- This package sends UBL you already have. To send invoices described as JSON, use the API directly or the [TypeScript SDK](https://www.npmjs.com/package/@getpeppr/sdk).
- Countries and document types depend on the getpeppr service, not on this package: see [getpeppr.dev/countries](https://getpeppr.dev/countries).
- Version 0.x: the interface may still change between minor versions.

## Links

- Documentation: [getpeppr.dev/docs](https://getpeppr.dev/docs)
- API reference: [getpeppr.dev/reference](https://getpeppr.dev/reference)
- Result codes: [getpeppr.dev/docs/api-results](https://getpeppr.dev/docs/api-results/)
- Account and API keys: [console.getpeppr.dev](https://console.getpeppr.dev/sign-up?source=php)
- Security: [SECURITY.md](SECURITY.md)

## License

MIT. See [LICENSE](LICENSE).
