<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl;

/** The result of a fetch: the address after all redirects, the content type, the body and whether it arrived completely. */
final readonly class FetchedPage
{
    public function __construct(
        public string $url,
        public string $contentType,
        public string $body,
        public bool $complete,
    ) {
    }
}
