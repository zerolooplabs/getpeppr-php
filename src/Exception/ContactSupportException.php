<?php

declare(strict_types=1);

namespace Getpeppr\Exception;

/**
 * An account or service issue needs attention (remediation `contact_support`).
 *
 * Keep the original request and key. Contact support with the request id.
 * A false `retryable` flag alone cannot distinguish this from a broken rule.
 */
class ContactSupportException extends GetpepprException
{
}
