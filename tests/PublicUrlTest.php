<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl\Tests;

use Coslon\SafeUnfurl\PublicUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the server may fetch for a link preview: only public targets on http/https, ports 80 and 443. */
final class PublicUrlTest extends TestCase
{
    private function parse(string $url): ?PublicUrl
    {
        $dns = [
            'example.org' => ['93.184.216.34'],
            'v6.example.org' => ['2606:2800:220:1:248:1893:25c8:1946'],
            'both.example.org' => ['2606:2800:220:1:248:1893:25c8:1946', '93.184.216.34'],
            'internal.test' => ['10.0.0.5'],
            'mixed.test' => ['93.184.216.34', '127.0.0.1'],
            'mapped.test' => ['::ffff:127.0.0.1'],
            'cgnat.test' => ['100.64.0.1'],
            'nat64.test' => ['64:ff9b::7f00:1'],
            'xn--bcher-kva.example' => ['93.184.216.34'],
            'xn--fa-hia.example' => ['93.184.216.34'],
        ];

        return PublicUrl::parse($url, static fn (string $host): array => $dns[$host] ?? []);
    }

    /** @return array<string, array{string}> */
    public static function allowed(): array
    {
        return [
            'https' => ['https://example.org/path?x=1'],
            'http' => ['http://example.org/'],
            'port 443 with http' => ['http://example.org:443/'],
            'upper case' => ['HTTPS://EXAMPLE.ORG/A'],
            'IPv6 host name' => ['https://v6.example.org/'],
            'public IP' => ['http://93.184.216.34/'],
            'umlaut domain' => ['https://bücher.example/'],
            'IPv4 just before 172.16/12' => ['http://172.15.255.255/'],
            'IPv4 just after 172.16/12' => ['http://172.32.0.1/'],
            'IPv4 just before carrier-grade NAT' => ['http://100.63.255.255/'],
            'IPv4 just after carrier-grade NAT' => ['http://100.128.0.1/'],
            'IPv4 just before benchmarking range' => ['http://198.17.255.255/'],
            'IPv4 just after benchmarking range' => ['http://198.20.0.1/'],
            'IPv4 last before multicast' => ['http://223.255.255.255/'],
            'public IPv6' => ['http://[2606:4700:4700::1111]/'],
            'public IPv6 (2a00)' => ['http://[2a00:1450:4001::1]/'],
            'trailing dot' => ['http://example.org./'],
        ];
    }

    #[DataProvider('allowed')]
    public function testAllowsPublicTargets(string $url): void
    {
        self::assertNotNull($this->parse($url), $url);
    }

    /** @return array<string, array{string}> */
    public static function forbidden(): array
    {
        return [
            'empty' => [''],
            'loopback IP' => ['http://127.0.0.1/'],
            'loopback IPv6' => ['http://[::1]/'],
            'cloud metadata service' => ['http://169.254.169.254/latest/meta-data'],
            'private network by IP' => ['http://192.168.1.1/'],
            'private network by name' => ['https://internal.test/'],
            'one private answer among several' => ['https://mixed.test/'],
            'IPv4 in IPv6' => ['https://mapped.test/'],
            'carrier-grade NAT' => ['https://cgnat.test/'],
            'NAT64' => ['https://nat64.test/'],
            'localhost' => ['http://localhost/'],
            'unknown name' => ['https://gibt-es-nicht.invalid/'],
            'FTP' => ['ftp://example.org/'],
            'file' => ['file:///etc/passwd'],
            'javascript' => ['javascript:alert(1)'],
            'no scheme' => ['example.org/x'],
            'credentials in the address' => ['http://user:pw@example.org/'],
            'Port 8080' => ['http://example.org:8080/'],
            'Port 22' => ['http://example.org:22/'],
            'space' => ['http://example.org/a b'],
            'line break' => ["http://example.org/a\r\nHost: x"],
            'decimal IP' => ['http://2130706433/'],
            'hex IP' => ['http://0x7f000001/'],
            'octal IP' => ['http://0177.0.0.1/'],
            'short-form IP' => ['http://127.1/'],
            'multicast IPv4' => ['http://224.0.0.1/'],
            'Broadcast' => ['http://255.255.255.255/'],
            'reserved 240/4' => ['http://240.0.0.1/'],
            'benchmarking range' => ['http://198.18.0.1/'],
            'documentation 192.0.2.0/24' => ['http://192.0.2.1/'],
            'documentation 198.51.100.0/24' => ['http://198.51.100.1/'],
            'documentation 203.0.113.0/24' => ['http://203.0.113.1/'],
            '6to4 relay' => ['http://192.88.99.1/'],
            'carrier-grade NAT by IP' => ['http://100.64.0.1/'],
            'unspecified IPv6' => ['http://[::]/'],
            'IPv4-compatible ::a.b.c.d' => ['http://[::127.0.0.1]/'],
            'IPv4-compatible hex' => ['http://[::7f00:1]/'],
            'IPv4-mapped' => ['http://[::ffff:127.0.0.1]/'],
            'IPv4-mapped hex' => ['http://[::ffff:7f00:1]/'],
            'NAT64 by IP' => ['http://[64:ff9b::7f00:1]/'],
            'NAT64 local-use' => ['http://[64:ff9b:1::1]/'],
            'Teredo' => ['http://[2001::1]/'],
            'ORCHID' => ['http://[2001:10::1]/'],
            'documentation IPv6' => ['http://[2001:db8::1]/'],
            'documentation 3fff' => ['http://[3fff::1]/'],
            '6to4 by IP' => ['http://[2002:7f00:1::1]/'],
            'ULA' => ['http://[fd00::1]/'],
            'Link-Local IPv6' => ['http://[fe80::1]/'],
            'Site-Local' => ['http://[fec0::1]/'],
            'Multicast IPv6' => ['http://[ff02::1]/'],
            'discard prefix' => ['http://[100::1]/'],
            'unassigned 5f00' => ['http://[5f00::1]/'],
            'zone id' => ['http://[fe80::1%25eth0]/'],
            'too long' => ['https://example.org/' . str_repeat('a', PublicUrl::MAX_LENGTH)],
        ];
    }

    #[DataProvider('forbidden')]
    public function testRejectsEverythingElse(string $url): void
    {
        self::assertNull($this->parse($url), $url);
    }

    public function testKeepsHostPortAndAddressesAndDropsTheFragment(): void
    {
        $url = $this->parse('https://Example.org/a#frag');

        self::assertNotNull($url);
        self::assertSame('https://Example.org/a', $url->url);
        self::assertSame('example.org', $url->host);
        self::assertSame(443, $url->port);
        self::assertSame(['93.184.216.34'], $url->ips);
    }

    /** @return array<string, array{string, ?string}> the address and the entry that pins its checked IP address for curl */
    public static function pins(): array
    {
        return [
            'name on https' => ['https://example.org/a', 'example.org:443:93.184.216.34'],
            'name on http' => ['http://example.org/a', 'example.org:80:93.184.216.34'],
            'the checked name, not the spelling in the address' => ['https://EXAMPLE.org./a', 'example.org:443:93.184.216.34'],
            'IDN in ASCII' => ['https://bücher.example/', 'xn--bcher-kva.example:443:93.184.216.34'],
            'IPv6 only, in brackets' => ['https://v6.example.org/', 'v6.example.org:443:[2606:2800:220:1:248:1893:25c8:1946]'],
            'IPv4 before IPv6' => ['https://both.example.org/', 'both.example.org:443:93.184.216.34'],
            'IPv4 literal: nothing to resolve' => ['https://93.184.216.34/', null],
            'IPv6 literal: nothing to resolve' => ['https://[2606:2800:220:1:248:1893:25c8:1946]/', null],
        ];
    }

    #[DataProvider('pins')]
    public function testPinsTheCheckedAddress(string $url, ?string $pin): void
    {
        self::assertSame($pin, $this->parse($url)?->pin());
    }

    public function testWithoutFragment(): void
    {
        self::assertSame('https://example.org/a?x=1', PublicUrl::withoutFragment('https://example.org/a?x=1#top#more'));
        self::assertSame('https://example.org/a', PublicUrl::withoutFragment('https://example.org/a'));
        self::assertSame('', PublicUrl::withoutFragment('#only'));
    }

    /** @return array<string, array{string, string}> the original address and the address that goes to curl: the name in it is always the checked one, in ASCII and without trailing dot */
    public static function requests(): array
    {
        return [
            'unchanged' => ['https://example.org/path?x=1', 'https://example.org/path?x=1'],
            'upper case' => ['HTTPS://EXAMPLE.ORG/A', 'https://example.org/A'],
            'trailing dot' => ['http://example.org./x', 'http://example.org/x'],
            'several trailing dots' => ['http://example.org../', 'http://example.org/'],
            'umlaut' => ['https://bücher.example/a', 'https://xn--bcher-kva.example/a'],
            'sharp s stays sharp s (like browsers)' => ['http://faß.example/', 'http://xn--fa-hia.example/'],
            'no path' => ['http://example.org', 'http://example.org/'],
            'port kept' => ['http://example.org:443/a', 'http://example.org:443/a'],
            'port without number' => ['http://example.org:/a', 'http://example.org/a'],
            'fragment dropped' => ['https://example.org/a#frag', 'https://example.org/a'],
            'IPv6 address' => ['http://[2606:4700:4700::1111]/a', 'http://[2606:4700:4700::1111]/a'],
        ];
    }

    #[DataProvider('requests')]
    public function testBuildsTheRequestUrlFromTheCheckedParts(string $url, string $expected): void
    {
        $target = $this->parse($url);

        self::assertNotNull($target, $url);
        self::assertSame($expected, $target->requestUrl);
    }

    /** @return array<string, array{string, string, string}> */
    public static function references(): array
    {
        return [
            'absolute' => ['https://a.org/x/y', 'https://b.org/z', 'https://b.org/z'],
            'scheme-relative' => ['https://a.org/x/y', '//cdn.b.org/i.png', 'https://cdn.b.org/i.png'],
            'root path' => ['https://a.org/x/y?q=1', '/img/a.png', 'https://a.org/img/a.png'],
            'relative' => ['https://a.org/x/y', 'a.png', 'https://a.org/x/a.png'],
            'relative with dots' => ['https://a.org/x/y/z', '../../a.png', 'https://a.org/a.png'],
            'query only' => ['https://a.org/x/y', '?p=2', 'https://a.org/x/y?p=2'],
            'with port' => ['http://a.org:80/x', '/i.png', 'http://a.org:80/i.png'],
            'too far up' => ['https://a.org/x', '/../../i.png', 'https://a.org/i.png'],
            'empty' => ['https://a.org/x', '  ', ''],
        ];
    }

    #[DataProvider('references')]
    public function testResolvesReferences(string $base, string $reference, string $expected): void
    {
        self::assertSame($expected, PublicUrl::absolute($base, $reference));
    }
}
