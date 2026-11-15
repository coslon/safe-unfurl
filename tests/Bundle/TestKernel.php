<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl\Tests\Bundle;

use Coslon\SafeUnfurl\PageFetcher;
use Coslon\SafeUnfurl\SafeUnfurlBundle;
use Coslon\SafeUnfurl\Tests\FakePageFetcher;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The smallest application that uses the bundle the way the README describes: the bundle, its routes under /api, a firewall with two
 * users, and a rate limit of three requests so a test can reach it. Pages come from FakePageFetcher instead of the network: the
 * application replaces the PageFetcher alias, which is also how a real application would bring its own fetcher.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public const RATE_LIMIT = 3;

    #[\Override]
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new SafeUnfurlBundle();
    }

    #[\Override]
    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2);
    }

    #[\Override]
    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/safe-unfurl-tests/cache';
    }

    #[\Override]
    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/safe-unfurl-tests/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'rate_limiter' => [SafeUnfurlBundle::LIMITER => ['policy' => 'fixed_window', 'limit' => self::RATE_LIMIT, 'interval' => '1 hour']],
        ]);
        $container->extension('security', [
            'providers' => ['users' => ['memory' => ['users' => ['anna' => ['password' => 'x', 'roles' => ['ROLE_USER']], 'ben' => ['password' => 'x', 'roles' => ['ROLE_USER']]]]]],
            'firewalls' => ['main' => ['provider' => 'users', 'http_basic' => null]],
            'password_hashers' => [InMemoryUser::class => 'plaintext'],
        ]);

        $services = $container->services();
        // Refused requests are expected here; without a logger service Symfony would write each of them to stderr.
        $services->set('logger', NullLogger::class);
        $services->set(FakePageFetcher::class)->public();
        $services->alias(PageFetcher::class, FakePageFetcher::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@SafeUnfurlBundle/config/routes.php')->prefix('/api');
    }
}
