# safe-unfurl

[![Tests](https://github.com/coslon/safe-unfurl/actions/workflows/tests.yml/badge.svg)](https://github.com/coslon/safe-unfurl/actions/workflows/tests.yml)

Link previews (title, description, site name, thumbnail) for PHP (Symfony), fetched on the server with protection against server-side request forgery (SSRF).

The reader never contacts the linked site, so its operator never sees the reader's IP address. Your server fetches the page, reads the Open Graph tags (with fallbacks), shrinks the image and serves it from your own domain.

- A framework-independent library: three classes and any PSR-6 cache.
- A Symfony bundle in the same package: services, a controller with two routes, a per-user rate limit and the browser files.
- A dependency-free browser script and stylesheet for the card.

## Requirements

PHP 8.3 or newer with `curl`, `dom` and `mbstring`. `gd` is needed by the default image resizer (`GdImageResizer`), `intl` to fetch domains with non-ASCII characters (IDN).

The bundle needs Symfony 7.3 or newer with `symfony/framework-bundle`, `symfony/security-bundle` and `symfony/rate-limiter`. The library alone needs none of them.

## Installation

```bash
composer require coslon/safe-unfurl
```

## Usage as a Symfony bundle

With Symfony Flex the bundle is registered on install. Otherwise add it to `config/bundles.php`:

```php
Coslon\SafeUnfurl\SafeUnfurlBundle::class => ['all' => true],
```

Import the routes with the prefix of your API:

```yaml
# config/routes/safe_unfurl.yaml
safe_unfurl:
    resource: '@SafeUnfurlBundle/config/routes.php'
    prefix: /api
```

That gives you:

| Route | Path | Answer |
|---|---|---|
| `safe_unfurl_preview` | `GET /api/unfurl?url=…` | `{url, title, description, siteName, image}` as JSON; `image` is the path of the thumbnail or `null` |
| `safe_unfurl_image` | `GET /api/unfurl/image/{key}` | the thumbnail as `image/jpeg` |

Refusals are HTTP exceptions: 404 if there is no preview (address not allowed, not reachable, not HTML, nothing to show), 422 if the address is missing or too long, 429 with `Retry-After` when the rate limit is reached. Answers carry `Cache-Control: private, max-age=3600`.

### Access

Both routes answer **signed-in users only**; anonymous requests are refused before anything is fetched, because every new address costs your server an outgoing request. To narrow access to a role, protect the prefix in `config/packages/security.yaml`:

```yaml
security:
    access_control:
        - { path: ^/api/unfurl, roles: ROLE_MEMBER }
```

### Configuration

Everything is optional.

```yaml
# config/packages/safe_unfurl.yaml
safe_unfurl:
    cache_pool: cache.app          # service id of the PSR-6 pool for previews and thumbnails

# config/packages/framework.yaml: the default is 60 new addresses per minute and user
framework:
    rate_limiter:
        safe_unfurl:
            policy: sliding_window
            limit: 20
            interval: '1 minute'
```

To fetch pages or shrink images differently, alias the interfaces to your own services:

```yaml
services:
    Coslon\SafeUnfurl\ImageResizer: '@App\Image\ImagickResizer'
    Coslon\SafeUnfurl\PageFetcher: '@App\Http\MyFetcher'
```

### Browser files

`assets:install` copies `safe-unfurl.js` and `safe-unfurl.css` to `public/bundles/safeunfurl/`:

```twig
<link rel="stylesheet" href="{{ asset('bundles/safeunfurl/safe-unfurl.css') }}">
<script src="{{ asset('bundles/safeunfurl/safe-unfurl.js') }}"></script>
```

See [Browser](#browser) for what the script offers.

## Usage as a library

```php
use Coslon\SafeUnfurl\CurlPageFetcher;
use Coslon\SafeUnfurl\Unfurler;

// $cache is any Psr\Cache\CacheItemPoolInterface (for example Symfony's cache.app)
$unfurler = new Unfurler(new CurlPageFetcher(), $cache);

$unfurl = $unfurler->unfurl('https://example.org/article');   // ?Unfurl
if ($unfurl === null) {
    // not allowed, not reachable, not HTML or nothing to show: render the link without a card
}

echo $unfurl->title, $unfurl->description, $unfurl->siteName;
// $unfurl->imageKey is null without an image; otherwise serve the thumbnail yourself:
$jpeg = $unfurler->imageJpeg($unfurl->imageKey);              // ?string, JPEG bytes
```

Without the bundle your application exposes the two endpoints itself, for example `GET /unfurl?url=…` (returns `{url, title, description, siteName, image}` as JSON, 404 if there is no preview) and `GET /unfurl/image/{key}` (returns `image/jpeg`). **Put authentication and a per-user rate limit in front of both**: every new address costs one outgoing request. `src/Controller/UnfurlController.php` shows how the bundle does it.

Results, including "no preview", are cached (`Unfurler::TTL` two days, `Unfurler::MISS_TTL` ten minutes). The thumbnail is cached with the preview and is at most 360 px on the long side and 150 KiB.

### Using another image library

`Unfurler` takes an `ImageResizer` as third argument. Implement `thumbnail(string $imageData, int $maxEdge, int $quality): ?string` (JPEG bytes or `null`) to use Imagick or an image service instead of GD.

## Browser

The files are in `public/` of the package.

```html
<link rel="stylesheet" href="/bundles/safeunfurl/safe-unfurl.css">
<script src="/bundles/safeunfurl/safe-unfurl.js"></script>
<script>
    // text → links and text as DOM nodes; the message stays plain text
    messageElement.append(...SafeUnfurl.nodes(message.text));

    const url = SafeUnfurl.firstUrl(message.text);
    if (url !== null) {
        fetch('/api/unfurl?url=' + encodeURIComponent(url))
            .then((response) => (response.ok ? response.json() : null))
            .then((data) => data && messageElement.after(SafeUnfurl.card(data)));
    }
</script>
```

Everything is inserted with `textContent`; links are `http(s)` only and get `rel="noopener noreferrer nofollow"`. Colors are CSS custom properties (`--unfurl-line`, `--unfurl-accent`, `--unfurl-text-muted`, `--unfurl-text-soft`) with fallbacks in `public/safe-unfurl.css`; set them anywhere above the card to match your site.

## Security model

The package sends requests to addresses supplied by users. `CurlPageFetcher` and `PublicUrl` therefore:

- allow only `http` and `https` on ports 80 and 443, without credentials in the URL;
- resolve the host name and accept it only if **every** address is public: no loopback, private, link-local (such as `169.254.169.254`), carrier-grade NAT, multicast, documentation or other special-purpose range. IPv6 is accepted only inside global unicast `2000::/3`, so IPv4-in-IPv6 forms such as `::ffff:127.0.0.1`, NAT64, 6to4 and Teredo never pass. Decimal, hex and octal IPv4 spellings are rejected;
- **pin** the checked address for the request (`CURLOPT_RESOLVE`), so a second DNS answer changes nothing, and build the request URL from the checked parts (trailing dots and IDN spellings cannot make curl look up a different name);
- follow redirects itself, at most three, and check **every** hop again; `FOLLOWLOCATION` stays off;
- stop after a total of ten seconds for the whole fetch including redirects, and drop peers that deliver less than 1 KiB/s for four seconds;
- read at most 512 KiB of a page and 1.5 MiB of an image (measured after decompression), send no cookies, accept only `text/html` pages and `image/*` images;
- never decode images above 20 million pixels.

Known limits: the DNS lookup itself (`gethostbynamel`) is not covered by the time limit, and the size limit applies while receiving, not from `Content-Length` in advance. See [SECURITY.md](SECURITY.md) to report a vulnerability and [SECURITY-REVIEW.md](SECURITY-REVIEW.md) for the review this design is based on.

## Tests

```bash
composer install
composer test        # PHPUnit; starts a local php -S server for the fetcher tests
composer test-js     # node --test
```

The bundle tests boot a minimal application (`tests/Bundle/TestKernel.php`) and call the routes. The fetcher tests run the real `CurlPageFetcher` against a local server. Host names ending in `.test` resolve to a public address and are redirected to that server through `CURLOPT_CONNECT_TO`, so the target checks run unchanged.

## License

MIT, see [LICENSE](LICENSE).
