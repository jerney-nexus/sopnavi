<?php
declare(strict_types=1);

namespace Sopnavi\Site\Backend;

use Doctrine\DBAL\ParameterType;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;

final class ReviewInbox
{
    private const TABLE = 'tx_sopnavi_review_notification';

    public function __construct(private readonly ConnectionPool $pool) {}

    public function mayAccess(BackendUserAuthentication $user): bool
    {
        $userId = (int)($user->user['uid'] ?? 0);
        if ($userId < 1) {
            return false;
        }
        if ((int)$this->pool->getConnectionForTable(self::TABLE)->count('*', self::TABLE, ['recipient' => $userId]) > 0) {
            return true;
        }
        $workspace = $this->pool->getConnectionForTable('sys_workspace')->select(
            ['uid'], 'sys_workspace', ['title' => 'SOPNavi Staging', 'deleted' => 0]
        )->fetchAssociative();
        if (!$workspace) {
            return false;
        }
        $access = $user->checkWorkspace((int)$workspace['uid']);
        return is_array($access);
    }

    public function list(int $userId, int $before = 0): array
    {
        $query = $this->pool->getQueryBuilderForTable(self::TABLE);
        $query->getRestrictions()->removeAll();
        $query->select('uid', 'document_uid', 'workspace_uid', 'document_title', 'event_type', 'comment', 'created_at', 'read_at')
            ->from(self::TABLE)
            ->where($query->expr()->eq('recipient', $query->createNamedParameter($userId, ParameterType::INTEGER)))
            ->orderBy('uid', 'DESC')
            ->setMaxResults(51);
        if ($before > 0) {
            $query->andWhere($query->expr()->lt('uid', $query->createNamedParameter($before, ParameterType::INTEGER)));
        }
        return $query->executeQuery()->fetchAllAssociative();
    }

    public function unreadCount(int $userId): int
    {
        return (int)$this->pool->getConnectionForTable(self::TABLE)->count(
            '*', self::TABLE, ['recipient' => $userId, 'read_at' => 0]
        );
    }

    public function markRead(int $userId, int $notificationId): bool
    {
        return $this->pool->getConnectionForTable(self::TABLE)->update(
            self::TABLE,
            ['read_at' => time()],
            ['uid' => $notificationId, 'recipient' => $userId, 'read_at' => 0]
        ) > 0;
    }
}
