<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl;

use Coslon\SafeUnfurl\Controller\UnfurlController;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The library as a Symfony bundle: the services (Unfurler, PageFetcher, ImageResizer), the controller with its two routes
 * (config/routes.php), a rate limiter and the browser files (public/, installed by assets:install).
 *
 *     # config/bundles.php
 *     Coslon\SafeUnfurl\SafeUnfurlBundle::class => ['all' => true],
 *
 *     # config/routes/safe_unfurl.yaml
 *     safe_unfurl:
 *         resource: '@SafeUnfurlBundle/config/routes.php'
 *         prefix: /api
 *
 * Without the bundle the classes work on their own: new Unfurler(new CurlPageFetcher(), $cache).
 */
final class SafeUnfurlBundle extends AbstractBundle
{
    /** Name of the rate limiter (framework.rate_limiter) the controller counts against. */
    public const LIMITER = 'safe_unfurl';

    #[\Override]
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('cache_pool')
                    ->info('Service id of the PSR-6 cache pool that remembers previews and thumbnails.')
                    ->defaultValue('cache.app')
                    ->cannotBeEmpty()
                ->end()
            ->end();
    }

    /**
     * The default rate limit: 60 new addresses per minute and user. Prepended, so the application overrides it by configuring
     * framework.rate_limiter.safe_unfurl itself.
     */
    #[\Override]
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', [
            'rate_limiter' => [self::LIMITER => ['policy' => 'sliding_window', 'limit' => 60, 'interval' => '1 minute']],
        ]);
    }

    /** @param array{cache_pool: string} $config */
    #[\Override]
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        $services->set(CurlPageFetcher::class);
        $services->alias(PageFetcher::class, CurlPageFetcher::class);
        $services->set(GdImageResizer::class);
        $services->alias(ImageResizer::class, GdImageResizer::class);

        $services->set(Unfurler::class)
            ->args([service(PageFetcher::class), service($config['cache_pool']), service(ImageResizer::class)]);

        $services->set(UnfurlController::class)
            ->args([service(Unfurler::class), service('router'), service('limiter.' . self::LIMITER)])
            ->tag('controller.service_arguments');
    }
}
