<?php

declare(strict_types=1);

namespace Getpeppr\Exception;

/**
 * The request or the document must be fixed (remediation `fix_request`).
 *
 * A refusal says nothing about earlier attempts. Keep the key and follow
 * "Resending safely" in the README before correcting a send.
 * Typical causes include a broken Peppol rule (`invoices_import.validation_failed`), a wrong
 * recipient or supplier identity, or a standard key sending `sender`
 * (`403 authz.scope_denied`).
 */
class InvalidRequestException extends GetpepprException
{
}
