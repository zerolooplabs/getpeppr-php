<?php

declare(strict_types=1);

namespace Getpeppr\Exception;

/**
 * The API allows a retry (remediation `retry` or `retry_after`).
 *
 * A 409 `idempotency.concurrent_request` can mean an earlier send succeeded.
 * Check the status or webhooks first. Retry only with the same key and body,
 * after `retryAfter` seconds when set. The package never retries on its own.
 */
class RetryableException extends GetpepprException
{
}
