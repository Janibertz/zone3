<?php

namespace App\Services\Suunto;

use RuntimeException;

class SuuntoException extends RuntimeException
{
    /** Suunto nimmt den Zugang nicht mehr an (in der Suunto-App getrennt). */
    public function revoked(): bool
    {
        return in_array($this->getCode(), [400, 401, 403], true);
    }
}
