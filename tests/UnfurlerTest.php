<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl\Tests;

use Coslon\SafeUnfurl\ImageResizer;
use Coslon\SafeUnfurl\Unfurler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/** The preview for an address: built from the page, with a shrunken image, remembered for two days. */
final class UnfurlerTest extends TestCase
{
    private const URL = 'https://example.org/artikel';

    private function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function page(string $image = '<meta property="og:image" content="https://example.org/a.png">'): string
    {
        return '<head><meta property="og:title" content="Titel"><meta property="og:description" content="Text">' . $image . '</head>';
    }

    private function service(FakePageFetcher $fetcher): Unfurler
    {
        return new Unfurler($fetcher, new ArrayAdapter());
    }

    public function testBuildsThePreviewWithAResizedImage(): void
    {
        $fetcher = new FakePageFetcher([self::URL => $this->page()], ['https://example.org/a.png' => $this->png(1200, 600)]);
        $service = $this->service($fetcher);

        $preview = $service->unfurl(self::URL);

        self::assertNotNull($preview);
        self::assertSame('Titel', $preview->title);
        self::assertSame('Text', $preview->description);
        self::assertSame('example.org', $preview->siteName);
        self::assertSame(hash('sha256', self::URL), $preview->imageKey);

        $jpeg = $service->imageJpeg((string) $preview->imageKey);
        self::assertNotNull($jpeg);
        $size = getimagesizefromstring($jpeg);
        self::assertSame('image/jpeg', $size['mime']);
        self::assertSame(360, $size[0]);
        self::assertSame(180, $size[1]);
    }

    public function testUsesTheGivenImageResizer(): void
    {
        $resizer = new class implements ImageResizer {
            public ?int $maxEdge = null;

            public function thumbnail(string $imageData, int $maxEdge, int $quality): ?string
            {
                $this->maxEdge = $maxEdge;

                return 'eigenes-jpeg';
            }
        };
        $fetcher = new FakePageFetcher([self::URL => $this->page()], ['https://example.org/a.png' => $this->png(100, 100)]);
        $service = new Unfurler($fetcher, new ArrayAdapter(), $resizer);

        $preview = $service->unfurl(self::URL);

        self::assertNotNull($preview);
        self::assertSame('eigenes-jpeg', $service->imageJpeg((string) $preview->imageKey));
        self::assertSame(Unfurler::THUMBNAIL_EDGE, $resizer->maxEdge);
    }

    public function testNoImageWhenTheResizerCannotReadIt(): void
    {
        $resizer = new class implements ImageResizer {
            public function thumbnail(string $imageData, int $maxEdge, int $quality): ?string
            {
                return null;
            }
        };
        $fetcher = new FakePageFetcher([self::URL => $this->page()], ['https://example.org/a.png' => $this->png(100, 100)]);

        $preview = (new Unfurler($fetcher, new ArrayAdapter(), $resizer))->unfurl(self::URL);

        self::assertNotNull($preview);
        self::assertNull($preview->imageKey);
    }

    public function testTheFragmentIsNotPartOfTheAddress(): void
    {
        $fetcher = new FakePageFetcher([self::URL => $this->page('')]);
        $service = $this->service($fetcher);

        self::assertNotNull($service->unfurl(self::URL . '#abschnitt'));
        self::assertNotNull($service->unfurl(self::URL));
        self::assertSame(1, $fetcher->pageCalls);
    }

    public function testAnswersComeFromTheCacheAfterTheFirstCall(): void
    {
        $fetcher = new FakePageFetcher([self::URL => $this->page()], ['https://example.org/a.png' => $this->png(100, 100)]);
        $service = $this->service($fetcher);

        $service->unfurl(self::URL);
        $service->unfurl(self::URL);

        self::assertSame(1, $fetcher->pageCalls);
        self::assertSame(1, $fetcher->imageCalls);
    }

    public function testAFailedFetchIsRememberedToo(): void
    {
        $fetcher = new FakePageFetcher();
        $service = $this->service($fetcher);

        self::assertNull($service->unfurl(self::URL));
        self::assertNull($service->unfurl(self::URL));
        self::assertSame(1, $fetcher->pageCalls);
    }

    public function testAPageWithoutAnythingToShowGivesNoPreview(): void
    {
        $service = $this->service(new FakePageFetcher([self::URL => '<html><body>Nur Text</body></html>']));

        self::assertNull($service->unfurl(self::URL));
    }

    public function testAPageWithoutImageGivesAPreviewWithoutImageKey(): void
    {
        $preview = $this->service(new FakePageFetcher([self::URL => $this->page('')]))->unfurl(self::URL);

        self::assertNotNull($preview);
        self::assertNull($preview->imageKey);
    }

    public function testAnUnreadableOrHugeImageIsLeftOut(): void
    {
        $fetcher = new FakePageFetcher([self::URL => $this->page()], ['https://example.org/a.png' => 'kein Bild']);
        self::assertNull($this->service($fetcher)->unfurl(self::URL)?->imageKey);

        // 5000 x 5000 pixels are more than MAX_IMAGE_PIXELS; a single-colour PNG of that size is tiny, decoding it would not be.
        $fetcher = new FakePageFetcher([self::URL => $this->page()], ['https://example.org/a.png' => $this->png(5000, 5000)]);
        $preview = $this->service($fetcher)->unfurl(self::URL);
        self::assertNotNull($preview);
        self::assertNull($preview->imageKey);
    }

    public function testThereIsNoImageForARememberedMissOrAPreviewWithoutImage(): void
    {
        $service = $this->service(new FakePageFetcher(['https://example.org/plain' => $this->page('')]));
        self::assertNull($service->unfurl(self::URL));
        self::assertNotNull($service->unfurl('https://example.org/plain'));

        self::assertNull($service->imageJpeg(hash('sha256', self::URL)));
        self::assertNull($service->imageJpeg(hash('sha256', 'https://example.org/plain')));
    }

    public function testThePreviewAndItsImageComeBackFromTheCacheUnchanged(): void
    {
        $cache = new ArrayAdapter();
        $fetcher = new FakePageFetcher([self::URL => $this->page()], ['https://example.org/a.png' => $this->png(100, 100)]);
        $first = (new Unfurler($fetcher, $cache))->unfurl(self::URL);

        // A second service on the same cache, without any pages: everything it answers was stored.
        $second = new Unfurler(new FakePageFetcher(), $cache);

        self::assertEquals($first, $second->unfurl(self::URL));
        self::assertSame("\xFF\xD8", substr((string) $second->imageJpeg((string) $first?->imageKey), 0, 2));
    }

    public function testImageLookupOnlyAcceptsKnownKeys(): void
    {
        $service = $this->service(new FakePageFetcher());

        self::assertNull($service->imageJpeg('nicht-hex'));
        self::assertNull($service->imageJpeg('../../etc/passwd'));
        self::assertNull($service->imageJpeg(str_repeat('a', 64)));
        self::assertNull($service->imageJpeg(''));
    }
}
