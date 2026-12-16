<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl\Tests\Bundle;

use Coslon\SafeUnfurl\Controller\UnfurlController;
use Coslon\SafeUnfurl\CurlPageFetcher;
use Coslon\SafeUnfurl\GdImageResizer;
use Coslon\SafeUnfurl\ImageResizer;
use Coslon\SafeUnfurl\PageFetcher;
use Coslon\SafeUnfurl\SafeUnfurlBundle;
use Coslon\SafeUnfurl\Unfurler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/** What the bundle registers: its services, the configurable cache pool and a default rate limit the application can replace. */
final class SafeUnfurlBundleTest extends TestCase
{
    /** A container with the parameters a kernel always sets (Symfony 7 reads kernel.environment when it prepares the extensions). */
    private function newBuilder(): ContainerBuilder
    {
        return new ContainerBuilder(new ParameterBag(['kernel.environment' => 'test', 'kernel.build_dir' => sys_get_temp_dir(), 'kernel.debug' => false]));
    }

    /** @param array<string, mixed> $config */
    private function load(array $config = []): ContainerBuilder
    {
        $builder = $this->newBuilder();
        (new SafeUnfurlBundle())->getContainerExtension()->load([$config], $builder);

        return $builder;
    }

    public function testRegistersTheServices(): void
    {
        $builder = $this->load();

        self::assertSame(CurlPageFetcher::class, (string) $builder->getAlias(PageFetcher::class));
        self::assertSame(GdImageResizer::class, (string) $builder->getAlias(ImageResizer::class));
        self::assertSame(
            [PageFetcher::class, 'cache.app', ImageResizer::class],
            array_map('strval', $builder->getDefinition(Unfurler::class)->getArguments()),
        );
        self::assertSame(
            [Unfurler::class, 'router', 'limiter.safe_unfurl'],
            array_map('strval', $builder->getDefinition(UnfurlController::class)->getArguments()),
        );
        self::assertTrue($builder->getDefinition(UnfurlController::class)->hasTag('controller.service_arguments'));
    }

    public function testTheCachePoolIsConfigurable(): void
    {
        self::assertSame('cache.unfurl', (string) $this->load(['cache_pool' => 'cache.unfurl'])->getDefinition(Unfurler::class)->getArgument(1));
    }

    public function testBringsADefaultRateLimitTheApplicationCanOverride(): void
    {
        $builder = $this->newBuilder();
        // What the application configured itself comes later in the list and wins when the configurations are merged.
        $builder->prependExtensionConfig('framework', ['rate_limiter' => ['safe_unfurl' => ['limit' => 5]]]);

        $bundle = new SafeUnfurlBundle();
        $bundle->getContainerExtension()->prepend($builder);

        self::assertSame(
            [
                ['rate_limiter' => ['safe_unfurl' => ['policy' => 'sliding_window', 'limit' => 60, 'interval' => '1 minute']]],
                ['rate_limiter' => ['safe_unfurl' => ['limit' => 5]]],
            ],
            $builder->getExtensionConfig('framework'),
        );
    }
}
