<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl;

/**
 * An address the server may fetch for a link preview: only http and https on ports 80 and 443, without credentials in the address, and the
 * host name must point exclusively to public IP addresses. Everything else (own network, loopback, link-local such as the cloud metadata
 * service at 169.254.169.254, carrier-grade NAT) is forbidden, otherwise someone could query internal services through a link.
 * The checked addresses are pinned during the fetch (pin(), used by CurlPageFetcher), so a second DNS answer can no longer change anything.
 */
final class PublicUrl
{
    public const MAX_LENGTH = 2048;

    /** Non-public IPv4 ranges: this-network, private, carrier-grade NAT, loopback, link-local, protocol assignments, documentation, benchmarking, 6to4 relay, multicast, reserved/broadcast. */
    private const RESERVED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
        '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /** Special ranges inside 2000::/3: protocol assignments (Teredo, ORCHID), documentation, 6to4, documentation 3fff::/20. */
    private const RESERVED_V6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    /**
     * @param string       $url        the address as given (without fragment); basis for relative references
     * @param string       $requestUrl the address that goes to curl: built from the checked parts, host name in ASCII and exactly the pinned one
     * @param list<string> $ips
     */
    private function __construct(
        public readonly string $url,
        public readonly string $requestUrl,
        public readonly string $host,
        public readonly int $port,
        public readonly array $ips,
    ) {
    }

    /**
     * @param \Closure(string): list<string> $resolve returns the IP addresses of a host name (empty if it does not exist)
     *
     * @return self|null null if the address may not be fetched
     */
    public static function parse(string $url, \Closure $resolve): ?self
    {
        if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($port !== 80 && $port !== 443) {
            return null;
        }

        $host = self::asciiHost($parts['host']);
        if ($host === null) {
            return null;
        }
        $ips = self::isIp($host) ? [$host] : (preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $host) === 1 ? $resolve($host) : []);
        if ($ips === [] || array_filter($ips, static fn (string $ip): bool => !self::isPublic($ip)) !== []) {
            return null;
        }

        // Curl never gets the original address: spellings such as "example.org." or umlauts could yield a different name there than the
        // checked and pinned one, and curl would then ask DNS itself.
        $authority = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . $host . ']' : $host;
        $requestUrl = $scheme . '://' . $authority . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . (($parts['path'] ?? '') === '' ? '/' : $parts['path']) . (isset($parts['query']) ? '?' . $parts['query'] : '');

        return new self(self::withoutFragment($url), $requestUrl, $host, $port, array_values($ips));
    }

    /** The address without its fragment ("#section"): the fragment never reaches a server and is not part of what gets fetched or cached. */
    public static function withoutFragment(string $url): string
    {
        return explode('#', $url, 2)[0];
    }

    /**
     * The CURLOPT_RESOLVE entry ("host:port:address") that pins the checked address for the request, so curl does not ask DNS again.
     * IPv4 preferably (works in curl without brackets), otherwise the first IPv6 in brackets. Null if the host is an IP address itself:
     * there is nothing to resolve.
     */
    public function pin(): ?string
    {
        if (self::isIp($this->host)) {
            return null;
        }
        foreach ($this->ips as $ip) {
            if (!str_contains($ip, ':')) {
                return $this->host . ':' . $this->port . ':' . $ip;
            }
        }

        return $this->host . ':' . $this->port . ':[' . $this->ips[0] . ']';
    }

    /** The address a reference (Location header, og:image) points to from the page $base; empty if that is not possible. */
    public static function absolute(string $base, string $reference): string
    {
        $reference = trim($reference);
        if ($reference === '' || preg_match('/[\x00-\x1f\x7f]/', $reference) === 1) {
            return '';
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $reference) === 1) {
            return $reference;
        }
        $parts = parse_url($base);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($reference, '//')) {
            return $parts['scheme'] . ':' . $reference;
        }
        if (str_starts_with($reference, '/')) {
            return $origin . self::withoutDots($reference);
        }
        if ($reference[0] === '?') {
            return $origin . ($parts['path'] ?? '/') . $reference;
        }
        $directory = substr($parts['path'] ?? '/', 0, (int) strrpos($parts['path'] ?? '/', '/') + 1);

        return $origin . self::withoutDots($directory . $reference);
    }

    /** "/a/b/../c/./d?x=1" becomes "/a/c/d?x=1". */
    private static function withoutDots(string $pathAndQuery): string
    {
        [$path, $rest] = array_pad(explode('?', $pathAndQuery, 2), 2, null);
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        $clean = implode('/', $segments);

        return ($clean === '' || $clean[0] !== '/' ? '/' : '') . $clean . ($rest === null ? '' : '?' . $rest);
    }

    private static function asciiHost(string $host): ?string
    {
        $host = strtolower(trim($host, '[]'));
        $host = rtrim($host, '.');
        if ($host === '' || strlen($host) > 253) {
            return null;
        }
        if (preg_match('/[^\x00-\x7f]/', $host) === 1) {
            $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($host, IDNA_DEFAULT | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) : false;

            return $ascii === false ? null : $ascii;
        }

        return $host;
    }

    /**
     * IPv4: everything except the special-purpose ranges (RFC 6890) is public. IPv6: only global unicast (2000::/3) minus the special ranges;
     * loopback, link-local, ULA, multicast, embedded IPv4 (::ffff:, ::/96), NAT64 and everything unassigned drop out by themselves.
     */
    private static function isPublic(string $ip): bool
    {
        $bytes = self::isIp($ip) ? inet_pton($ip) : false;
        if ($bytes === false) {
            return false;
        }
        if (strlen($bytes) === 4) {
            return !self::inAny($bytes, self::RESERVED_V4);
        }

        return self::inAny($bytes, ['2000::/3']) && !self::inAny($bytes, self::RESERVED_V6);
    }

    private static function isIp(string $text): bool
    {
        return filter_var($text, FILTER_VALIDATE_IP) !== false;
    }

    /** @param list<string> $ranges */
    private static function inAny(string $bytes, array $ranges): bool
    {
        foreach ($ranges as $range) {
            [$base, $bits] = explode('/', $range);
            $prefix = inet_pton($base);
            if ($prefix === false || strlen($prefix) !== strlen($bytes)) {
                continue;
            }
            $whole = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;
            if (substr($bytes, 0, $whole) !== substr($prefix, 0, $whole)) {
                continue;
            }
            if ($rest === 0 || ((ord($bytes[$whole]) ^ ord($prefix[$whole])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }

        return false;
    }
}
