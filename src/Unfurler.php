<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl;

use Psr\Cache\CacheItemPoolInterface;

/**
 * Builds the preview for an address and remembers it: TTL seconds if there was one, MISS_TTL seconds if not (no hammering of a broken
 * page). The image is never passed on from the remote site to the reader; it is shrunk here and stored in the cache as well, and the
 * reader gets it from your server (imageJpeg). The key is the SHA-256 of the address without fragment.
 *
 * What the cache holds per address: the preview as an array with fixed keys (the thumbnail base64-encoded, so any cache backend can
 * store it), or false if the page gave no preview. An array rather than an object, so entries survive a renamed class.
 *
 * @phpstan-type Entry array{title: string, description: string, siteName: string, image: string|null}
 */
final class Unfurler
{
    public const TTL = 172800;
    public const MISS_TTL = 600;
    public const THUMBNAIL_EDGE = 360;
    /** Larger images are not decoded at all (a small PNG can otherwise expand enormously). */
    public const MAX_IMAGE_PIXELS = 20_000_000;
    public const MAX_THUMBNAIL_BYTES = 153600;
    public const JPEG_QUALITY = 80;
    /** What an image key looks like, as a regular expression without delimiters and anchors (also the route requirement of the bundle). */
    public const KEY_PATTERN = '[0-9a-f]{64}';

    private const CACHE_PREFIX = 'unfurl.';

    private readonly ImageResizer $resizer;

    /** @param ImageResizer|null $resizer null: GdImageResizer (needs ext-gd) */
    public function __construct(
        private readonly PageFetcher $fetcher,
        private readonly CacheItemPoolInterface $cache,
        ?ImageResizer $resizer = null,
    ) {
        $this->resizer = $resizer ?? new GdImageResizer();
    }

    public function unfurl(string $url): ?Unfurl
    {
        $url = PublicUrl::withoutFragment(trim($url));
        if ($url === '') {
            return null;
        }
        $key = self::keyOf($url);
        $item = $this->cache->getItem(self::CACHE_PREFIX . $key);
        if (!$item->isHit()) {
            $entry = $this->build($url);
            $item->set($entry ?? false)->expiresAfter($entry === null ? self::MISS_TTL : self::TTL);
            $this->cache->save($item);
        }
        $entry = $item->get();

        return is_array($entry) ? new Unfurl($url, $entry['title'], $entry['description'], $entry['siteName'], $entry['image'] === null ? null : $key) : null;
    }

    /** The shrunken image for a key from a preview, or null (no image, expired, not a valid key). */
    public function imageJpeg(string $key): ?string
    {
        if (preg_match('/^' . self::KEY_PATTERN . '$/', $key) !== 1) {
            return null;
        }
        $item = $this->cache->getItem(self::CACHE_PREFIX . $key);
        $entry = $item->isHit() ? $item->get() : false;
        $jpeg = is_array($entry) && $entry['image'] !== null ? base64_decode($entry['image'], true) : false;

        return $jpeg === false ? null : $jpeg;
    }

    private static function keyOf(string $url): string
    {
        return hash('sha256', $url);
    }

    /** @return Entry|null null if the page cannot be fetched or has nothing to show */
    private function build(string $url): ?array
    {
        $page = $this->fetcher->page($url);
        if ($page === null) {
            return null;
        }
        $meta = LinkMetadata::fromHtml($page->body, $page->contentType, $page->url);
        $title = $meta->title !== '' ? $meta->title : ($meta->description === '' ? '' : $meta->siteName);
        if ($title === '' && $meta->description === '') {
            return null;
        }

        $thumbnail = $meta->imageUrl === null ? null : $this->thumbnail($meta->imageUrl);

        return [
            'title' => $title,
            'description' => $meta->description,
            'siteName' => $meta->siteName,
            'image' => $thumbnail === null ? null : base64_encode($thumbnail),
        ];
    }

    private function thumbnail(string $imageUrl): ?string
    {
        $image = $this->fetcher->image($imageUrl);
        $size = $image === null ? false : @getimagesizefromstring($image->body);
        if ($image === null || $size === false || $size[0] * $size[1] > self::MAX_IMAGE_PIXELS) {
            return null;
        }
        $jpeg = $this->resizer->thumbnail($image->body, self::THUMBNAIL_EDGE, self::JPEG_QUALITY);

        return $jpeg !== null && strlen($jpeg) <= self::MAX_THUMBNAIL_BYTES ? $jpeg : null;
    }
}
