<?php

namespace App\Services\WhiteLabel\Contracts;

use Carbon\CarbonInterface;

interface CertificateProbe
{
    /** Expiry of the certificate served on $hostname:443, or null unless it is trusted and matches the name. */
    public function validCertificateExpiry(string $hostname): ?CarbonInterface;
}
