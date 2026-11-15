<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl\Tests;

use Coslon\SafeUnfurl\CurlPageFetcher;
use Coslon\SafeUnfurl\PublicUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The real fetch against a local test server (php -S). Names ending in .test resolve to a public address and are redirected to the test
 * server through CURLOPT_CONNECT_TO; the target check (PublicUrl) is the real one, nothing is loosened.
 */
final class CurlPageFetcherTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;
    private static string $hitLog = '';

    public static function setUpBeforeClass(): void
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            return;
        }
        self::$port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        self::$hitLog = (string) tempnam(sys_get_temp_dir(), 'fetcher-hits');
        $command = [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Support/fetcher-router.php'];
        $process = proc_open($command, [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, [
            'FETCHER_HIT_LOG' => self::$hitLog,
            'PHP_CLI_SERVER_WORKERS' => '4',
            'PATH' => (string) getenv('PATH'),
        ]);
        self::$server = is_resource($process) ? $process : null;
        for ($try = 0; self::$server !== null && $try < 50; ++$try) {
            $probe = @fsockopen('127.0.0.1', self::$port, $errno, $error, 0.1);
            if ($probe !== false) {
                fclose($probe);

                return;
            }
            usleep(100_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        if (self::$hitLog !== '') {
            @unlink(self::$hitLog);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            self::markTestSkipped('The local test server could not be started.');
        }
        file_put_contents(self::$hitLog, '');
    }

    private function fetcher(float $totalSeconds = CurlPageFetcher::TOTAL_SECONDS): CurlPageFetcher
    {
        return new CurlPageFetcher(
            static fn (string $host): array => str_ends_with($host, '.test') ? ['93.184.216.34'] : [],
            $totalSeconds,
            static fn (PublicUrl $target): array => [$target->host . ':' . $target->port . ':127.0.0.1:' . self::$port],
        );
    }

    /** @return list<string> the requests the test server has seen ("host path") */
    private function hits(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents(self::$hitLog))));
    }

    public function testFetchesAPage(): void
    {
        $page = $this->fetcher()->page('http://a.test/ok');

        self::assertNotNull($page);
        self::assertStringContainsString('<title>Hallo</title>', $page->body);
        self::assertStringContainsString('text/html', $page->contentType);
        self::assertTrue($page->complete);
        self::assertSame(['a.test /ok'], $this->hits());
    }

    public function testRejectsAPageThatIsNotHtml(): void
    {
        self::assertNull($this->fetcher()->page('http://a.test/json'));
    }

    public function testFollowsARedirectToAnotherPublicHost(): void
    {
        $page = $this->fetcher()->page('http://a.test/redirect?to=' . rawurlencode('http://b.test/ok'));

        self::assertNotNull($page);
        self::assertSame('http://b.test/ok', $page->url);
        self::assertSame(['a.test /redirect?to=http%3A%2F%2Fb.test%2Fok', 'b.test /ok'], $this->hits());
    }

    /** @return array<string, array{string}> */
    public static function forbiddenRedirects(): array
    {
        return [
            'Loopback' => ['http://127.0.0.1/ok'],
            'localhost' => ['http://localhost/ok'],
            'cloud metadata' => ['http://169.254.169.254/latest/meta-data'],
            'IPv6 loopback' => ['http://[::1]/ok'],
            'IPv4 in IPv6' => ['http://[::ffff:7f00:1]/ok'],
            'private network' => ['http://10.0.0.1/ok'],
            'name that does not resolve' => ['http://intern.example/ok'],
            'other port' => ['http://b.test:8080/ok'],
            'credentials' => ['http://user:pw@b.test/ok'],
            'FTP' => ['ftp://b.test/ok'],
            'file' => ['file:///etc/passwd'],
            'gopher' => ['gopher://b.test/'],
        ];
    }

    #[DataProvider('forbiddenRedirects')]
    public function testDoesNotFollowARedirectToAForbiddenTarget(string $target): void
    {
        self::assertNull($this->fetcher()->page('http://a.test/redirect?to=' . rawurlencode($target)));
        self::assertCount(1, $this->hits(), 'Only the first hop may reach the server.');
    }

    public function testStopsAfterTheMaximumNumberOfRedirects(): void
    {
        self::assertNull($this->fetcher()->page('http://a.test/loop'));
        self::assertCount(CurlPageFetcher::MAX_REDIRECTS + 1, $this->hits());
    }

    /** @return array<string, array{string, string}> an address as a user can write it, and the name the test server must see */
    public static function spellings(): array
    {
        return [
            'trailing dot' => ['http://a.test./ok', 'a.test'],
            'upper case' => ['HTTP://A.TEST/ok', 'a.test'],
            'several trailing dots' => ['http://a.test../ok', 'a.test'],
        ];
    }

    #[DataProvider('spellings')]
    public function testRequestsExactlyTheCheckedName(string $url, string $expectedHost): void
    {
        self::assertNotNull($this->fetcher()->page($url), $url);
        self::assertSame([$expectedHost . ' /ok'], $this->hits());
    }

    public function testCutsAPageOffAtTheSizeLimit(): void
    {
        $page = $this->fetcher()->page('http://a.test/big');

        self::assertNotNull($page);
        self::assertFalse($page->complete);
        self::assertSame(CurlPageFetcher::MAX_PAGE_BYTES, strlen($page->body));
    }

    public function testLimitsTheSizeAfterDecompression(): void
    {
        $page = $this->fetcher()->page('http://a.test/gzip');

        self::assertNotNull($page);
        self::assertFalse($page->complete);
        self::assertSame(CurlPageFetcher::MAX_PAGE_BYTES, strlen($page->body));
    }

    public function testFetchesAnImageAndRefusesAnIncompleteOne(): void
    {
        $image = $this->fetcher()->image('http://a.test/image');
        self::assertNotNull($image);
        self::assertSame('klein', $image->body);

        self::assertNull($this->fetcher()->image('http://a.test/bigimage'));
    }

    public function testCutsOffASlowServerAtTheTotalDeadline(): void
    {
        $start = microtime(true);
        $page = $this->fetcher(1.0)->page('http://a.test/slow');

        self::assertNull($page);
        self::assertLessThan(3.0, microtime(true) - $start);
    }

    public function testTheDeadlineCoversAllRedirects(): void
    {
        $start = microtime(true);
        $page = $this->fetcher(1.0)->page('http://a.test/redirect?to=' . rawurlencode('http://b.test/slow'));

        self::assertNull($page);
        self::assertLessThan(3.0, microtime(true) - $start);
    }
}
