<?php
declare(strict_types=1);

namespace Sopnavi\Site\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Resource\FileRepository;

final readonly class ProfileImage implements MiddlewareInterface
{
    public function __construct(private Context $context, private FileRepository $files) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $query = $request->getQueryParams();
        $site = $request->getAttribute('site');
        $loginId = (int)($site?->getConfiguration()['sopnavi']['loginPageId'] ?? 0);
        if (!array_key_exists('sopnaviProfileImage', $query) || $loginId <= 0
            || rtrim($request->getUri()->getPath(), '/') !== rtrim($site->getRouter()->generateUri($loginId)->getPath(), '/')
        ) {
            return $handler->handle($request);
        }
        $referenceId = $query['sopnaviProfileImage'];
        $user = $request->getAttribute('frontend.user');
        if ($request->getMethod() !== 'GET'
            || !$this->context->getPropertyFromAspect('frontend.user', 'isLoggedIn', false)
            || !is_string($referenceId) || !preg_match('/^[1-9][0-9]*$/D', $referenceId)
            || (int)($user->user['uid'] ?? 0) <= 0
        ) {
            return new HtmlResponse('Bild nicht verfügbar.', 404);
        }
        foreach ($this->files->findByRelation('fe_users', 'image', (int)$user->user['uid']) as $reference) {
            if ($reference->getUid() !== (int)$referenceId) {
                continue;
            }
            $path = $reference->getOriginalFile()->getForLocalProcessing(false);
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
            if (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif'], true)) {
                return new HtmlResponse('Bildformat wird nicht unterstützt.', 415);
            }
            return (new Response())
                ->withHeader('Content-Type', $mime)
                ->withHeader('Content-Disposition', 'inline')
                ->withHeader('Content-Security-Policy', "default-src 'none'; sandbox")
                ->withBody(new Stream($path, 'rb'));
        }
        return new HtmlResponse('Bild nicht verfügbar.', 404);
    }
}
