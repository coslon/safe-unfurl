<?php declare(strict_types=1);

use Coslon\SafeUnfurl\Controller\UnfurlController;
use Coslon\SafeUnfurl\Unfurler;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * The routes of the bundle. Import them with the prefix of your API:
 *
 *     safe_unfurl:
 *         resource: '@SafeUnfurlBundle/config/routes.php'
 *         prefix: /api
 */
return static function (RoutingConfigurator $routes): void {
    $routes->add(UnfurlController::ROUTE_PREVIEW, '/unfurl')
        ->controller([UnfurlController::class, 'preview'])
        ->methods(['GET'])
        ->format('json');

    $routes->add(UnfurlController::ROUTE_IMAGE, '/unfurl/image/{key}')
        ->controller([UnfurlController::class, 'image'])
        ->methods(['GET'])
        ->requirements(['key' => Unfurler::KEY_PATTERN]);
};
