<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl;

/** Fetches a page or an image from the network for a link preview. Both calls return null if the fetch is not allowed or fails. */
interface PageFetcher
{
    /** An HTML page; if it is larger than the limit, the beginning is returned (the head with the meta tags is enough). */
    public function page(string $url): ?FetchedPage;

    /** An image; if it is larger than the limit, null is returned. */
    public function image(string $url): ?FetchedPage;
}
