<?php

declare(strict_types=1);

namespace Getpeppr\Exception;

/**
 * The call succeeded (2xx) but its response could not be read, or named
 * nothing the call should return.
 *
 * The request may have taken effect: for a send, the document may have left.
 * Check the status or webhooks first. If you still want the same send, retry
 * only with the same Idempotency-Key and body. A retry can itself be refused
 * before the API checks the earlier outcome. Quote `requestId` or `vercelId`
 * to support.
 */
class UnreadableResponseException extends GetpepprException
{
}
