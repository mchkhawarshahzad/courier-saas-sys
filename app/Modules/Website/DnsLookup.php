<?php

namespace App\Modules\Website;

/** Asks public DNS. Kept apart so tests can answer instead. */
class DnsLookup
{
    /** @return list<string> */
    public function txt(string $host): array
    {
        return array_values(array_map(fn ($r) => (string) ($r['txt'] ?? ''), @dns_get_record($host, DNS_TXT) ?: []));
    }

    /** @return list<string> IP addresses, after following aliases */
    public function addresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        if ($records === [] && ($v4 = @gethostbynamel($host))) {
            return $v4;
        }

        return array_values(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records)));
    }
}
