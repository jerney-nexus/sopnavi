<?php
declare(strict_types=1);

namespace Sopnavi\Site\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[AsController]
final class ReviewInboxController
{
    private const TABLE = 'tx_sopnavi_domain_model_document';

    public function __construct(
        private readonly ReviewInbox $inbox,
        private readonly ConnectionPool $pool,
        private readonly UriBuilder $uriBuilder,
        private readonly SiteFinder $sites,
    ) {}

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $user = $GLOBALS['BE_USER'];
        if (!$user instanceof BackendUserAuthentication || !$this->inbox->mayAccess($user)) {
            return new JsonResponse(['error' => 'Kein Zugriff.'], 403);
        }
        $userId = (int)$user->user['uid'];
        $before = max(0, (int)($request->getQueryParams()['before'] ?? 0));
        $items = $this->inbox->list($userId, $before);
        $more = count($items) > 50;
        $items = array_slice($items, 0, 50);
        foreach ($items as &$item) {
            $item['url'] = $this->documentUrl($item);
            unset($item['workspace_uid'], $item['document_uid']);
        }
        unset($item);
        return new JsonResponse([
            'items' => $items,
            'more' => $more,
            'unread' => $this->inbox->unreadCount($userId),
        ]);
    }

    private function documentUrl(array $item): ?string
    {
        $id = (int)$item['document_uid'];
        $record = $this->pool->getConnectionForTable(self::TABLE)->select(
            ['uid', 'pid', 'navigation_page', 't3ver_wsid', 't3ver_oid'], self::TABLE, ['uid' => $id, 'deleted' => 0]
        )->fetchAssociative();
        if (!$record) {
            return null;
        }
        if (in_array($item['event_type'], ['review', 'returned'], true)) {
            if ((int)$record['t3ver_wsid'] !== (int)$item['workspace_uid']) {
                return null;
            }
            $page = (int)$record['pid'];
            if ($page < 0) {
                $page = (int)$this->pool->getConnectionForTable(self::TABLE)->select(
                    ['pid'], self::TABLE, ['uid' => (int)$record['t3ver_oid'], 'deleted' => 0]
                )->fetchOne();
            }
            return (string)$this->uriBuilder->buildUriFromRoute('workspaces_publish', $page > 0 ? ['id' => $page] : []);
        }
        if ($item['event_type'] !== 'published' || (int)$record['t3ver_wsid'] !== 0) {
            return null;
        }
        $site = $this->sites->getSiteByIdentifier('main');
        $page = (int)$record['navigation_page'] ?: $site->getRootPageId();
        $context = clone GeneralUtility::makeInstance(Context::class);
        $context->setAspect('workspace', new WorkspaceAspect(0));
        return (string)$site->getRouter($context)->generateUri($page, [
            'tx_sopnavi_library' => ['controller' => 'Document', 'action' => 'show', 'document' => $id],
        ]);
    }

    public function markRead(ServerRequestInterface $request): ResponseInterface
    {
        $user = $GLOBALS['BE_USER'];
        if (!$user instanceof BackendUserAuthentication || !$this->inbox->mayAccess($user)) {
            return new JsonResponse(['error' => 'Kein Zugriff.'], 403);
        }
        $body = $request->getParsedBody();
        $id = is_array($body) ? (int)($body['id'] ?? 0) : 0;
        if ($id < 1 || !$this->inbox->markRead((int)$user->user['uid'], $id)) {
            return new JsonResponse(['error' => 'Benachrichtigung nicht gefunden oder bereits gelesen.'], 404);
        }
        return new JsonResponse(['success' => true]);
    }
}
