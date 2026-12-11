<?php

namespace App\Exceptions;

use App\Models\Property;
use RuntimeException;

class MissingFeeAgreementException extends RuntimeException
{
    public function __construct(public readonly Property $property, public readonly string $date, bool $unconfirmed = false)
    {
        parent::__construct($unconfirmed
            ? "The fee agreement for {$property->official_name} on {$date} has not been confirmed."
            : "No fee agreement is in force for {$property->official_name} on {$date}.");
    }
}
