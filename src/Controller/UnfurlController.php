<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl\Controller;

use Coslon\SafeUnfurl\PublicUrl;
use Coslon\SafeUnfurl\Unfurler;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The two endpoints of a link preview (routes: config/routes.php). The reader never contacts the linked site: this server fetches the page
 * (Unfurler) and serves the shrunken image itself.
 *
 * Both need a signed-in user: every new address costs an outgoing request, so nobody anonymous may trigger one, and the rate limit
 * (framework.rate_limiter.safe_unfurl) counts per user. To narrow access further, protect the route prefix with access_control.
 * Refusals are HTTP exceptions; if there is no preview (address not allowed, page not reachable, nothing in it) the answer is 404 and
 * the client shows the link without a card.
 */
final class UnfurlController
{
    public const ROUTE_PREVIEW = 'safe_unfurl_preview';
    public const ROUTE_IMAGE = 'safe_unfurl_image';
    /** Preview and image rarely change and belong to one user: the browser may keep them for an hour, shared caches may not. */
    public const CACHE_SECONDS = 3600;

    public function __construct(
        private readonly Unfurler $unfurler,
        private readonly UrlGeneratorInterface $urls,
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    /** GET ?url=https://… answers {"url", "title", "description", "siteName", "image": "<address of the thumbnail>"|null}. */
    public function preview(#[CurrentUser] UserInterface $user, #[MapQueryParameter] string $url = ''): JsonResponse
    {
        if ($url === '' || strlen($url) > PublicUrl::MAX_LENGTH) {
            throw new UnprocessableEntityHttpException('The address is missing or too long.');
        }
        $limit = $this->limiter->create($user->getUserIdentifier())->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many requests. Please wait a moment.');
        }

        $unfurl = $this->unfurler->unfurl($url) ?? throw new NotFoundHttpException('No preview.');

        return $this->forThisBrowser(new JsonResponse([
            'url' => $unfurl->url,
            'title' => $unfurl->title,
            'description' => $unfurl->description,
            'siteName' => $unfurl->siteName,
            'image' => $unfurl->imageKey === null ? null : $this->urls->generate(self::ROUTE_IMAGE, ['key' => $unfurl->imageKey]),
        ]));
    }

    /** The thumbnail of a preview (JPEG). */
    public function image(#[CurrentUser] UserInterface $user, string $key): Response
    {
        $jpeg = $this->unfurler->imageJpeg($key) ?? throw new NotFoundHttpException('Image not found.');

        return $this->forThisBrowser(new Response($jpeg, Response::HTTP_OK, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff']));
    }

    /**
     * @template T of Response
     *
     * @param T $response
     *
     * @return T
     */
    private function forThisBrowser(Response $response): Response
    {
        return $response->setPrivate()->setMaxAge(self::CACHE_SECONDS);
    }
}
