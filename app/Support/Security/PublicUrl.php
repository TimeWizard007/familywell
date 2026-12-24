<?php

namespace App\Support\Security;

/**
 * Shared SSRF checks for user-controlled outbound fetches.
 */
final class PublicUrl
{
    /**
     * Resolve a host to public addresses only. Literal IPs are checked as-is.
     * Every A and AAAA answer must be globally routable; one private answer refuses the host.
     *
     * @param  (callable(string): list<string>)|null  $resolveUsing
     * @return list<string>
     */
    public static function publicAddresses(string $host, ?callable $resolveUsing = null): array
    {
        $host = strtolower(trim($host, '[]'));
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } elseif ($resolveUsing) {
            $ips = $resolveUsing($host);
        } else {
            $ips = self::lookup($host);
        }

        $public = [];
        foreach ($ips as $ip) {
            if (! is_string($ip) || $ip === '') {
                continue;
            }
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                return [];
            }
            $public[] = $ip;
        }

        // Prefer IPv4 for CURLOPT_RESOLVE, whose host:port:address form is ambiguous with IPv6 colons.
        usort($public, fn (string $a, string $b) => (int) (bool) filter_var($b, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            <=> (int) (bool) filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4));

        return $public;
    }

    /** @return list<string> */
    public static function lookup(string $host): array
    {
        $ips = [];
        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type) ?: [];
            foreach ($records as $record) {
                if (! empty($record['ip'])) {
                    $ips[] = $record['ip'];
                }
                if (! empty($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }
        if ($ips === []) {
            $fallback = gethostbynamel($host) ?: [];
            $ips = $fallback;
        }

        return array_values(array_unique($ips));
    }
}
