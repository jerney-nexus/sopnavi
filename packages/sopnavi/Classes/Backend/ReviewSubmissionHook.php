<?php
declare(strict_types=1);

namespace Sopnavi\Site\Backend;

use Psr\Log\LoggerInterface;
use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Workspaces\Event\AfterRecordPublishedEvent;
use TYPO3\CMS\Workspaces\Service\StagesService;

final class ReviewSubmissionHook
{
    private const TABLE = 'tx_sopnavi_domain_model_document';
    private array $pending = [];
    private array $publications = [];

    public function __construct(
        private readonly ConnectionPool $pool,
        private readonly StagesService $stages,
        private readonly StageNotificationRecipients $recipients,
        private readonly LoggerInterface $logger,
    ) {}

    public function processCmdmap_beforeStart(DataHandler $handler): void
    {
        $this->pending = [];
        $this->publications = [];
        if (empty($handler->cmdmap[self::TABLE])) {
            return;
        }
        $workspace = $handler->BE_USER->checkWorkspace($handler->BE_USER->workspace);
        if (!is_array($workspace) || ($workspace['title'] ?? '') !== 'SOPNavi Staging') {
            return;
        }
        $users = null;
        foreach ($handler->cmdmap[self::TABLE] ?? [] as $id => $commands) {
            $version = $commands['version'] ?? [];
            if (in_array($version['action'] ?? '', ['publish', 'swap'], true)) {
                $draftId = (int)($version['swapWith'] ?? 0);
                $record = $this->pool->getConnectionForTable(self::TABLE)->select(
                    ['uid', 'title', 't3ver_wsid'], self::TABLE, ['uid' => $draftId]
                )->fetchAssociative();
                if ($record && (int)$record['t3ver_wsid'] === (int)$workspace['uid']) {
                    $this->publications[(int)$id] = [
                        'workspace' => (int)$workspace['uid'],
                        'comment' => (string)($version['comment'] ?? ''),
                        'users' => $this->recipients->publication($workspace, $version, (int)$id, $draftId),
                    ];
                }
                continue;
            }
            if (($version['action'] ?? '') !== 'setStage' || !isset($version['stageId'])) {
                continue;
            }
            $stage = (int)$version['stageId'];
            if (!in_array($stage, [StagesService::STAGE_EDIT_ID, StagesService::STAGE_PUBLISH_ID], true)) {
                continue;
            }
            $record = $this->pool->getConnectionForTable(self::TABLE)->select(
                ['uid', 'title', 't3ver_stage', 't3ver_wsid'],
                self::TABLE,
                ['uid' => (int)$id]
            )->fetchAssociative();
            if (!$record || (int)$record['t3ver_wsid'] !== (int)$workspace['uid']) {
                continue;
            }
            $currentStage = (int)$record['t3ver_stage'];
            if ($stage === StagesService::STAGE_EDIT_ID) {
                if ($currentStage !== StagesService::STAGE_PUBLISH_ID) {
                    continue;
                }
                $this->pending[(int)$id] = [
                    'record' => $record,
                    'users' => $this->recipients->returned($workspace, $version, (int)$id),
                    'comment' => (string)($version['comment'] ?? ''),
                    'stage' => $stage,
                    'event_type' => 'returned',
                ];
                continue;
            }
            if ($currentStage === StagesService::STAGE_PUBLISH_ID) {
                continue;
            }
            if ($users === null) {
                $ids = $this->stages->resolveBackendUserIds((string)$workspace['adminusers']);
                $users = [];
                if ($ids !== []) {
                    $query = $this->pool->getQueryBuilderForTable('be_users');
                    $users = $query->select('uid', 'email', 'lang')->from('be_users')
                        ->where($query->expr()->in('uid', $query->createNamedParameter($ids, ArrayParameterType::INTEGER)))
                        ->executeQuery()->fetchAllAssociative();
                }
                if ($users === []) {
                    $this->logger->error('No active workspace reviewers are configured for review notifications.');
                }
            }
            $recipients = [];
            foreach ($version['notificationAlternativeRecipients'] ?? [] as $recipient) {
                if (isset($recipient['email']) && GeneralUtility::validEmail((string)$recipient['email'])) {
                    $recipients[$recipient['email']] = $recipient;
                }
            }
            foreach ($users as $user) {
                $email = (string)($user['email'] ?? '');
                if (!GeneralUtility::validEmail($email)) {
                    $this->logger->warning('Reviewer {uid} has no valid notification email address.', ['uid' => (int)$user['uid']]);
                    continue;
                }
                $recipients[$email] = ['email' => $email, 'lang' => $user['lang'] ?? ''];
            }
            if ((int)$workspace['stagechg_notification'] !== 1) {
                $this->logger->error('Workspace stage notifications are disabled; review emails will not be sent.');
            }
            $handler->cmdmap[self::TABLE][$id]['version']['notificationAlternativeRecipients'] = array_values($recipients);
            $this->pending[(int)$id] = [
                'record' => $record,
                'users' => $users,
                'comment' => (string)($version['comment'] ?? ''),
                'stage' => $stage,
                'event_type' => 'review',
            ];
        }
    }

    public function processCmdmap_postProcess(
        string $command,
        string $table,
        int|string $id,
        mixed $value,
        DataHandler $handler,
    ): void {
        if ($command !== 'version' || $table !== self::TABLE || !isset($this->pending[(int)$id])) {
            return;
        }
        $pending = $this->pending[(int)$id];
        unset($this->pending[(int)$id]);
        $record = $this->pool->getConnectionForTable(self::TABLE)->select(
            ['t3ver_stage', 't3ver_wsid'], self::TABLE, ['uid' => (int)$id]
        )->fetchAssociative();
        if (!$record || (int)$record['t3ver_stage'] !== $pending['stage']
            || (int)$record['t3ver_wsid'] !== (int)$pending['record']['t3ver_wsid']
        ) {
            return;
        }
        $connection = $this->pool->getConnectionForTable('tx_sopnavi_review_notification');
        foreach ($pending['users'] as $user) {
            $connection->insert('tx_sopnavi_review_notification', [
                'recipient' => (int)$user['uid'],
                'document_uid' => (int)$id,
                'workspace_uid' => (int)$record['t3ver_wsid'],
                'document_title' => (string)$pending['record']['title'],
                'event_type' => $pending['event_type'],
                'comment' => $pending['comment'],
                'created_at' => time(),
            ]);
        }
    }

    public function onRecordPublished(AfterRecordPublishedEvent $event): void
    {
        if ($event->getTable() !== self::TABLE) {
            return;
        }
        $id = $event->getRecordId();
        $pending = $this->publications[$id] ?? null;
        unset($this->publications[$id]);
        if ($pending === null || $event->getWorkspaceId() !== $pending['workspace']) {
            return;
        }
        $record = $this->pool->getConnectionForTable(self::TABLE)->select(
            ['title'], self::TABLE, ['uid' => $id]
        )->fetchAssociative();
        if (!$record) {
            $this->logger->warning('Published document {uid} is unavailable for its notification.', ['uid' => $id]);
            return;
        }
        $connection = $this->pool->getConnectionForTable('tx_sopnavi_review_notification');
        foreach ($pending['users'] as $user) {
            $connection->insert('tx_sopnavi_review_notification', [
                'recipient' => (int)$user['uid'],
                'document_uid' => $id,
                'workspace_uid' => $pending['workspace'],
                'document_title' => (string)$record['title'],
                'event_type' => 'published',
                'comment' => $pending['comment'],
                'created_at' => time(),
            ]);
        }
    }
}
