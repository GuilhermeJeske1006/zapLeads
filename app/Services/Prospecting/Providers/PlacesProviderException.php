<?php

namespace App\Services\Prospecting\Providers;

use RuntimeException;

/** The provider refused the key itself (401/403): no other keyword or page would work either. */
class PlacesProviderException extends RuntimeException
{
}
