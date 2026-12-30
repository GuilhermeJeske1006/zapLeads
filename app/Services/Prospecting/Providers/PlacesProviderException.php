<?php

namespace App\Services\Prospecting\Providers;

use RuntimeException;

/** The provider didn't answer a page. The code is the HTTP status, 0 without one (timeout, budget). */
class PlacesProviderException extends RuntimeException
{
    /** The key itself was refused (401/403): no other keyword or page would work either. */
    public function refused(): bool
    {
        return in_array($this->getCode(), [401, 403], true);
    }
}
