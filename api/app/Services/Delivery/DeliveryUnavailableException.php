<?php

namespace App\Services\Delivery;

use RuntimeException;
use Throwable;

/** The drop-off is outside the delivery area (or the shop has no location). $previous is Bolt's error when Bolt said so. */
class DeliveryUnavailableException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
