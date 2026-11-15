<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl;

/** What the card shows. imageKey is the cache key of the shrunken image (Unfurler::imageJpeg); null if there is no image. */
final readonly class Unfurl
{
    public function __construct(
        public string $url,
        public string $title,
        public string $description,
        public string $siteName,
        public ?string $imageKey,
    ) {
    }
}
