<?php

namespace Samples\Security;

use Closure;

/**
 * An address a stranger typed, before the server opens it: only http(s), only a public host.
 * Without this a form would let anyone make the server read its own network (SSRF).
 *
 * It checks one address at one moment. The caller must switch redirects off, or check every
 * hop, and pin the resolved IP if DNS rebinding is a concern.
 */
class SafeUrl
{
    /** @param  (Closure(string): list<string>)|null  $resolver  host to IPs; DNS when not given */
    public function __construct(private readonly ?Closure $resolver = null) {}

    public function check(string $url): bool
    {
        $parts = parse_url(trim($url));

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return false;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if (isset($parts['port']) && ! in_array($parts['port'], [80, 443], true)) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::publicIp($host);
        }

        if (! str_contains($host, '.') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        $ips = $this->resolve($host);

        // Every address must be public: one private record among them is enough to refuse.
        foreach ($ips as $ip) {
            if (! self::publicIp($ip)) {
                return false;
            }
        }

        return $ips !== [];
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        if ($this->resolver !== null) {
            return ($this->resolver)($host);
        }

        $ips = [];

        foreach ((array) @dns_get_record($host, DNS_A | DNS_AAAA) as $record) {
            $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
        }

        return array_values(array_filter($ips));
    }

    private static function publicIp(string $ip): bool
    {
        // GLOBAL_RANGE also refuses IPv4 mapped in IPv6 (::ffff:127.0.0.1) and carrier NAT.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
