<?php

namespace App\Services\WhiteLabel;

use App\Services\WhiteLabel\Contracts\DnsLookup;

class PhpDnsLookup implements DnsLookup
{
    public function txtRecords(string $host): array
    {
        $records = @dns_get_record($host, DNS_TXT);
        if (!is_array($records)) {
            return [];
        }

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
        $records = @dns_get_record($host, DNS_CNAME);
        if (!is_array($records)) {
            return [];
        }

        $targets = [];
        foreach ($records as $record) {
            if (isset($record['target']) && is_string($record['target'])) {
                $targets[] = rtrim(strtolower(trim($record['target'])), '.');
            }
        }

        return $targets;
    }
}
