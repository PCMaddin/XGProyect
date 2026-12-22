<?php

declare(strict_types=1);

namespace App\Services\Premium;

use RuntimeException;
use Throwable;

/**
 * Money or tokens that need the operators' hand. Each one is its own entry
 * in the error monitor (reference: the order, payment or transfer) and is
 * mailed at once: grouped with the others by their numbers taken out, the
 * second unpaid player was only a counter on the first one's line.
 */
class PaymentProblemException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reference, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
