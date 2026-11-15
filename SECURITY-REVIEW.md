# Security review

Review of the code as extracted from its original application, before any rebuild: `PublicUrl`, `CurlPageFetcher`, the preview service, `LinkMetadata` and the browser script. Method: reading the code plus experiments with PHP 8.3 and libcurl 8.5.0 (a local server stood in for the target).

## Status

| Finding | Status | Evidence |
|---|---|---|
| 1. IP pinning bypassed (trailing dot, IDN spellings) | fixed: `PublicUrl::$requestUrl` is built from the checked parts; IDN uses UTS46 non-transitional processing | `PublicUrlTest::testBuildsTheRequestUrlFromTheCheckedParts`, `CurlPageFetcherTest::testRequestsExactlyTheCheckedName` (fails with the old behaviour) |
| 2. IP check had gaps | fixed: IPv4 block list per RFC 6890; IPv6 only inside `2000::/3` minus special ranges | over 40 cases in `PublicUrlTest` (forbidden, and allowed just outside each range) |
| 3. No overall time budget | fixed: `TOTAL_SECONDS` (10 s) across all hops, minimum speed 1 KiB/s | `testCutsOffASlowServerAtTheTotalDeadline`, `testTheDeadlineCoversAllRedirects` (fail without the deadline) |
| No tests for `CurlPageFetcher` | added, against a local `php -S` server, test seam `$connectTo` | redirects to 12 forbidden targets, hop limit, size and gzip limit, image handling |
| Open | name resolution (`gethostbynamel`) has no time limit; the size limit applies while receiving, `Content-Length` is not checked in advance | |

## Original findings

### 1. High: IP pinning could be bypassed (DNS rebinding)

`PublicUrl` checked the normalised host name (trailing dot removed, IDN converted to ASCII), but `CurlPageFetcher` handed curl the original URL and pinned only the normalised name (`CURLOPT_RESOLVE`). When the two differ, the pin entry does not match and curl asks DNS itself, so an attacker controlling a DNS zone could answer the check with a public address and curl with an internal one.

Demonstrated (resolver returns `93.184.216.34` for every name, `CURLOPT_RESOLVE` points to a local server):

| URL | checked and pinned name | result |
|---|---|---|
| `http://example.org./` | `example.org` | curl: `Could not resolve host: example.org.` (not pinned) |
| `http://example.org../` | `example.org` | same, and the URL was accepted |
| `http://faß.example/` | `fass.example` (PHP, transitional UTS46) | curl resolves `xn--fa-hia.example` itself |
| `http://bücher.example/` | `xn--bcher-kva.example` | pinned (consistent) |

Fix: the request URL is built from the checked parts, so the name curl sees is always the pinned one.

### 2. Medium: the IP check let reserved ranges through

Allowed before the fix: IPv4 `224.0.0.1` (multicast), `198.18.0.1`, `192.0.2.1`, `198.51.100.1`, `203.0.113.1`, `192.88.99.1`; IPv6 `::127.0.0.1` and `::7f00:1` (IPv4-compatible), `2001::1` (Teredo), `fec0::1`, `ff02::1`, `100::1`, `2001:20::1`, `3fff::1`, `5f00::1`. Most of them are not routable to loopback on Linux, but a block list with gaps is fragile. The fix is a complete IPv4 list and a positive IPv6 rule.

Already rejected correctly: `127.1`, `2130706433`, `0x7f000001`, `017700000001`, `0177.0.0.1`, `10.1`, `::1`, `::ffff:127.0.0.1`, `::ffff:7f00:1`, `64:ff9b::/96`, `fc00::/7`, `fe80::/10`, `169.254.169.254`, carrier-grade NAT.

### 3. Medium: no overall time budget

Each hop could take 8 s, up to four hops, then the image fetch: about 64 s per request in the worst case, and DNS had no limit. With 60 requests per minute and user, that can occupy every PHP worker. Fix: one deadline across all hops, timeouts derived from the remaining time, and a minimum transfer speed.

### 4. Low

- The size limit counts decompressed bytes (the write callback sees decoded data), so gzip bombs are bounded.
- `LinkMetadata` uses `LIBXML_NONET` and does not load entities; the browser script inserts text with `textContent`, only `http(s)` links, `rel="noopener noreferrer nofollow"`.

## Confirmed fine

- Every redirect hop goes through `PublicUrl::parse` again; `FOLLOWLOCATION` is off; only http and https.
- No parser difference between `parse_url` and curl found for backslash, `@`, `?`, `#`, `%00`, non-breaking space or port `:0080`.
- Image keys are strictly `[0-9a-f]{64}`; the preview URL comes only from the accepted request.

## Tests added for the fetcher

Redirect to a private or loopback address is not followed (server sees one request); more than three hops give `null`; trailing-dot and upper-case spellings reach the server with the checked name; size limit and decompressed size limit; incomplete images are refused; a slow server is cut off at the total deadline, also across redirects.
