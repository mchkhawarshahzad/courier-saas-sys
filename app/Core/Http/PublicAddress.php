<?php

namespace App\Core\Http;

use App\Core\Exceptions\DomainRuleViolation;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Requests to addresses that companies and merchants enter. They may only reach the public internet, never
 * this server's own network; and the address that was checked is the one connected to, so a name that changes
 * its answer in between gains nothing.
 */
class PublicAddress
{
    /** @return string the IP address to connect to */
    public static function of(string $host): string
    {
        $host = trim($host, '[]');
        $found = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [...(@gethostbynamel($host) ?: []), ...array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6')];

        if ($found === []) {
            throw new UnreachableAddress(__('The address :host is not found.', ['host' => $host]));
        }

        foreach ($found as $ip) {
            // One private answer among several is enough to refuse.
            if (! config('services.outbound.allow_private') && ! self::isPublic($ip)) {
                throw new UnreachableAddress(__('The address :host is not on the public internet.', ['host' => $host]));
            }
        }

        return $found[0];
    }

    /** @throws DomainRuleViolation for an address that can never work */
    public static function check(string $url): void
    {
        $parts = parse_url($url);
        $private = (bool) config('services.outbound.allow_private');

        if (! isset($parts['host'], $parts['scheme']) || isset($parts['user']) || isset($parts['pass']) || ! in_array($parts['scheme'], $private ? ['https', 'http'] : ['https'], true) || (! $private && ! in_array($parts['port'] ?? 443, [443, 8443], true))) {
            throw new DomainRuleViolation(__('Enter an address that starts with https://, without a password in it.'));
        }

        self::of($parts['host']);
    }

    /** Do not add the option "stream": it leaves cURL, and with it the address that was checked. */
    public static function http(string $url, int $timeout = 10, int $most = 20_000_000): PendingRequest
    {
        self::check($url);
        $parts = parse_url($url);
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);
        $ip = self::of($host);

        return Http::timeout($timeout)->connectTimeout(5)->withOptions(['allow_redirects' => false, 'proxy' => '', 'progress' => static fn ($total, $got) => $got > $most ? throw new UnreachableAddress(__('The answer is too long.')) : null, 'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:".(str_contains($ip, ':') ? "[{$ip}]" : $ip)]]]);
    }

    private static function isPublic(string $ip): bool
    {
        // Written as IPv6, an IPv4 address of this network would pass the check below.
        if (str_contains($ip, ':')) {
            $bytes = (string) inet_pton($ip);
            $first = ord($bytes[0]);

            // Global unicast is 2000::/3; within it 6to4 and Teredo carry IPv4 addresses.
            return $first >= 0x20 && $first <= 0x3F && ! str_starts_with($bytes, "\x20\x02") && ! str_starts_with($bytes, "\x20\x01\x00\x00") && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        $long = ip2long($ip);
        $in = fn (string $net, int $bits) => ($long & (-1 << (32 - $bits))) === ip2long($net);

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && ! $in('100.64.0.0', 10) && ! $in('192.0.0.0', 24) && ! $in('198.18.0.0', 15) && ! $in('224.0.0.0', 4);
    }
}
