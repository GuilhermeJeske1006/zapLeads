<?php

namespace App\Services\WhiteLabel;

use App\Services\WhiteLabel\Contracts\DnsLookup;
use App\Services\WhiteLabel\Contracts\DnsLookupException;

class PhpDnsLookup implements DnsLookup
{
    public function txtRecords(string $host): array
    {
        $records = $this->records($host, DNS_TXT);

        $values = [];
        foreach ($records as $record) {
            if (isset($record['txt']) && is_string($record['txt'])) {
                $values[] = trim($record['txt']);
            }
        }

        return $values;
    }

    public function cnameTargets(string $host): array
    {
        $records = $this->records($host, DNS_CNAME);

        $targets = [];
        foreach ($records as $record) {
            if (isset($record['target']) && is_string($record['target'])) {
                $targets[] = rtrim(strtolower(trim($record['target'])), '.');
            }
        }

        return $targets;
    }

    /** @return list<array<string, mixed>> */
    private function records(string $host, int $type): array
    {
        $records = @dns_get_record($host, $type);
        if (!is_array($records)) {
            throw new DnsLookupException("Consulta DNS de {$host} não respondeu; nada foi alterado.");
        }

        return $records;
    }
}
