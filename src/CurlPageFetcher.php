<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl;

/**
 * The fetch via curl. Every address (every redirect too) goes through PublicUrl, and the checked IP address is pinned (CURLOPT_RESOLVE):
 * curl does not ask DNS again. The code follows redirects itself, at most MAX_REDIRECTS. Limited in time and size, no cookies, only http
 * and https. The time applies to the whole fetch including redirects (totalSeconds), not per hop; the name resolution itself (PHP DNS)
 * is not covered by it.
 */
final class CurlPageFetcher implements PageFetcher
{
    public const MAX_PAGE_BYTES = 524288;
    public const MAX_IMAGE_BYTES = 1572864;
    public const MAX_REDIRECTS = 3;
    /** Upper limit for a whole fetch (page or image) across all redirects. */
    public const TOTAL_SECONDS = 10.0;
    public const HOP_SECONDS = 8.0;
    public const CONNECT_SECONDS = 4.0;
    /** A peer that delivers less than 1 KiB/s for four seconds is cut off. */
    public const MIN_BYTES_PER_SECOND = 1024;
    public const MIN_SPEED_SECONDS = 4;

    /** @var \Closure(string): list<string> */
    private readonly \Closure $resolve;

    /**
     * @param (\Closure(string): list<string>)|null $resolve   name resolution; null: the server's DNS (different only in tests)
     * @param (\Closure(PublicUrl): list<string>)|null $connectTo extra CURLOPT_CONNECT_TO entries ("host:port:targethost:targetport"); for tests only,
     *                                                           so a local test server can appear as a public target without loosening the check
     */
    public function __construct(
        ?\Closure $resolve = null,
        private readonly float $totalSeconds = self::TOTAL_SECONDS,
        private readonly ?\Closure $connectTo = null,
    ) {
        $this->resolve = $resolve ?? self::dns(...);
    }

    #[\Override]
    public function page(string $url): ?FetchedPage
    {
        $page = $this->request($url, self::MAX_PAGE_BYTES, 'text/html,application/xhtml+xml');

        return $page !== null && (str_contains($page->contentType, 'text/html') || str_contains($page->contentType, 'application/xhtml')) ? $page : null;
    }

    #[\Override]
    public function image(string $url): ?FetchedPage
    {
        $image = $this->request($url, self::MAX_IMAGE_BYTES, 'image/jpeg,image/png,image/webp,image/gif');

        return $image !== null && $image->complete && str_starts_with($image->contentType, 'image/') ? $image : null;
    }

    private function request(string $url, int $maxBytes, string $accept): ?FetchedPage
    {
        $deadline = microtime(true) + $this->totalSeconds;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; ++$hop) {
            $left = $deadline - microtime(true);
            $target = $left > 0 ? PublicUrl::parse($url, $this->resolve) : null;
            if ($target === null) {
                return null;
            }

            $body = '';
            $complete = true;
            $location = '';
            $contentType = '';
            $handle = curl_init($target->requestUrl);
            $options = [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) (min(self::CONNECT_SECONDS, $left) * 1000)),
                CURLOPT_TIMEOUT_MS => max(1, (int) (min(self::HOP_SECONDS, $left) * 1000)),
                CURLOPT_LOW_SPEED_LIMIT => self::MIN_BYTES_PER_SECOND,
                CURLOPT_LOW_SPEED_TIME => self::MIN_SPEED_SECONDS,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; SafeUnfurl/1.0 (+https://github.com/coslon/safe-unfurl))',
                CURLOPT_HTTPHEADER => ['Accept: ' . $accept, 'Accept-Language: en,*;q=0.5'],
                CURLOPT_ENCODING => '',
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$location, &$contentType): int {
                    if (stripos($line, 'location:') === 0) {
                        $location = trim(substr($line, 9));
                    } elseif (stripos($line, 'content-type:') === 0) {
                        $contentType = strtolower(trim(substr($line, 13)));
                    }

                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$complete, $maxBytes): int {
                    $room = $maxBytes - strlen($body);
                    if (strlen($chunk) > $room) {
                        $body .= substr($chunk, 0, max(0, $room));
                        $complete = false;

                        return 0; // aborts the transfer
                    }
                    $body .= $chunk;

                    return strlen($chunk);
                },
            ];
            $pin = $target->pin();
            if ($pin !== null) {
                $options[CURLOPT_RESOLVE] = [$pin];
            }
            if ($this->connectTo !== null) {
                $options[CURLOPT_CONNECT_TO] = ($this->connectTo)($target);
            }
            curl_setopt_array($handle, $options);
            $ok = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

            if ($status >= 300 && $status < 400 && $location !== '') {
                $url = PublicUrl::absolute($target->url, $location);

                continue;
            }
            if ($status !== 200 || ($ok === false && $complete)) {
                return null;
            }

            return new FetchedPage($target->url, $contentType, $body, $complete);
        }

        return null;
    }

    /** @return list<string> */
    private static function dns(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
