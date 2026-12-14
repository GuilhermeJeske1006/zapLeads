<?php

namespace App\Services\WhiteLabel\Contracts;

/** DNS lookup abstraction so domain ownership verification is testable without external DNS calls. */
interface DnsLookup
{
    /** @return list<string> TXT record values for $host */
    public function txtRecords(string $host): array;

    /** @return list<string> normalized lowercase CNAME targets for $host (without trailing dot) */
    public function cnameTargets(string $host): array;
}
