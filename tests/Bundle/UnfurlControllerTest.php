<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl\Tests\Bundle;

use Coslon\SafeUnfurl\Tests\FakePageFetcher;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The bundle in a real kernel (TestKernel): only signed-in users, limited per user, 404 instead of an error message,
 * the image from this server, answers kept by the browser only.
 */
final class UnfurlControllerTest extends WebTestCase
{
    private const URL = 'https://example.org/article';
    private const PREVIEW = '/api/unfurl';
    private const IMAGE = '/api/unfurl/image/';

    private KernelBrowser $client;
    private FakePageFetcher $fetcher;

    protected function setUp(): void
    {
        // Previews and rate-limit counters live in the cache directory and would otherwise survive into the next test.
        (new Filesystem())->remove(sys_get_temp_dir() . '/safe-unfurl-tests');
        $this->client = static::createClient();
        $this->client->disableReboot();

        $image = imagecreatetruecolor(40, 40);
        ob_start();
        imagepng($image);
        $this->fetcher = static::getContainer()->get(FakePageFetcher::class);
        $this->fetcher->pages = [self::URL => '<head><meta property="og:title" content="Title"><meta property="og:image" content="https://example.org/a.png"></head>'];
        $this->fetcher->images = ['https://example.org/a.png' => (string) ob_get_clean()];
    }

    private function as(string $name): self
    {
        $this->client->loginUser(new InMemoryUser($name, 'x', ['ROLE_USER']));

        return $this;
    }

    private function get(string $path): Response
    {
        $this->client->request('GET', $path);

        return $this->client->getResponse();
    }

    private function preview(string $url = self::URL): Response
    {
        return $this->get(self::PREVIEW . '?url=' . rawurlencode($url));
    }

    private function assertKeptByTheBrowserOnly(Response $response): void
    {
        self::assertSame('3600', $response->headers->getCacheControlDirective('max-age'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
    }

    public function testAnonymousRequestsAreRefusedWithoutFetching(): void
    {
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->preview()->getStatusCode());
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->get(self::IMAGE . hash('sha256', self::URL))->getStatusCode());
        self::assertSame(0, $this->fetcher->pageCalls);
    }

    public function testReturnsThePreviewWithAnImageAddressOnThisServer(): void
    {
        $response = $this->as('anna')->preview();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            ['url' => self::URL, 'title' => 'Title', 'description' => '', 'siteName' => 'example.org', 'image' => self::IMAGE . hash('sha256', self::URL)],
            json_decode((string) $response->getContent(), true),
        );
        $this->assertKeptByTheBrowserOnly($response);
    }

    public function testServesTheThumbnail(): void
    {
        $this->as('anna')->preview();

        $response = $this->get(self::IMAGE . hash('sha256', self::URL));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('image/jpeg', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame("\xFF\xD8", substr((string) $response->getContent(), 0, 2));
        $this->assertKeptByTheBrowserOnly($response);
    }

    public function testUnknownAndMalformedImageKeysAre404(): void
    {
        $this->as('anna');

        self::assertSame(Response::HTTP_NOT_FOUND, $this->get(self::IMAGE . str_repeat('a', 64))->getStatusCode());
        self::assertSame(Response::HTTP_NOT_FOUND, $this->get(self::IMAGE . 'not-a-key')->getStatusCode(), 'The route only matches keys.');
    }

    public function testNoPreviewIsA404(): void
    {
        self::assertSame(Response::HTTP_NOT_FOUND, $this->as('anna')->preview('https://example.org/missing')->getStatusCode());
    }

    public function testAMissingOrOverlongAddressIsRejectedWithoutFetching(): void
    {
        $this->as('anna');

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->get(self::PREVIEW)->getStatusCode());
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->preview('https://example.org/' . str_repeat('a', 2100))->getStatusCode());
        self::assertSame(0, $this->fetcher->pageCalls);
    }

    public function testRequestsAreLimitedPerUser(): void
    {
        $this->as('anna');
        foreach (range(1, TestKernel::RATE_LIMIT) as $ignored) {
            self::assertSame(Response::HTTP_OK, $this->preview()->getStatusCode());
        }
        $limited = $this->preview();

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $limited->getStatusCode());
        self::assertGreaterThanOrEqual(1, (int) $limited->headers->get('Retry-After'));
        self::assertSame(1, $this->fetcher->pageCalls, 'Repeats come from the cache but still count.');
        self::assertSame(Response::HTTP_OK, $this->as('ben')->preview()->getStatusCode(), 'Another user has their own budget.');
    }
}
