<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl\Tests;

use Coslon\SafeUnfurl\FetchedPage;
use Coslon\SafeUnfurl\PageFetcher;

/** A fetch without network: pages and images come from lists, every call is counted. */
final class FakePageFetcher implements PageFetcher
{
    public int $pageCalls = 0;
    public int $imageCalls = 0;

    /** @param array<string, string> $pages address => HTML  @param array<string, string> $images address => image data */
    public function __construct(public array $pages = [], public array $images = [])
    {
    }

    #[\Override]
    public function page(string $url): ?FetchedPage
    {
        ++$this->pageCalls;

        return isset($this->pages[$url]) ? new FetchedPage($url, 'text/html; charset=utf-8', $this->pages[$url], true) : null;
    }

    #[\Override]
    public function image(string $url): ?FetchedPage
    {
        ++$this->imageCalls;

        return isset($this->images[$url]) ? new FetchedPage($url, 'image/png', $this->images[$url], true) : null;
    }
}
