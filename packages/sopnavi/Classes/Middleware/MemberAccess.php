<?php
declare(strict_types=1);

namespace Sopnavi\Site\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Frontend\Authentication\FrontendBackendUserAuthentication;

final readonly class MemberAccess implements MiddlewareInterface
{
    public function __construct(private Context $context) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $site = $request->getAttribute('site');
        $configuration = $site?->getConfiguration()['sopnavi'] ?? null;
        if (!is_array($configuration)) {
            return $handler->handle($request);
        }
        $groupId = (int)($configuration['memberGroupId'] ?? 0);
        $loginId = (int)($configuration['loginPageId'] ?? 0);
        if ($groupId <= 0 || $loginId <= 0) {
            throw new \RuntimeException('SOPNavi access configuration is incomplete.');
        }
        $loginUri = $site->getRouter()->generateUri($loginId);
        $query = $request->getQueryParams();
        $isLogin = rtrim($request->getUri()->getPath(), '/') === rtrim($loginUri->getPath(), '/')
            && (!isset($query['id']) || (is_scalar($query['id']) && (string)$query['id'] === (string)$loginId));
        if (!$isLogin) {
            if (!$this->context->getPropertyFromAspect('frontend.user', 'isLoggedIn', false)) {
                return $this->privateResponse(new RedirectResponse((string)$loginUri, 303));
            }
            if (!in_array($groupId, $this->context->getPropertyFromAspect('frontend.user', 'groupIds', []), true)) {
                return $this->privateResponse(new HtmlResponse('Kein Zugriff. Bitte wenden Sie sich an die Administration.', 403));
            }
            $workspace = (int)$this->context->getPropertyFromAspect('workspace', 'id', 0);
            $backendUser = $GLOBALS['BE_USER'] ?? null;
            if ($workspace > 0 && (!$backendUser instanceof FrontendBackendUserAuthentication || !$backendUser->checkWorkspace($workspace))) {
                return $this->privateResponse(new HtmlResponse('Vorschau nur mit einem berechtigten Redaktionskonto.', 403));
            }
        }
        return $this->privateResponse($handler->handle($request));
    }

    private function privateResponse(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('Cache-Control', 'private, no-store, max-age=0')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->withHeader('Referrer-Policy', 'same-origin')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
