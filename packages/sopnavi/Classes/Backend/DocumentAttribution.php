<?php
declare(strict_types=1);

namespace Sopnavi\Site\Backend;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Workspaces\Event\AfterRecordPublishedEvent;

final class DocumentAttribution
{
    private const TABLE = 'tx_sopnavi_domain_model_document';

    public function __construct(private readonly ConnectionPool $pool) {}

    public function processDatamap_postProcessFieldArray(
        string $status,
        string $table,
        int|string $id,
        array &$fields,
        DataHandler $handler,
    ): void {
        if ($table !== self::TABLE || $fields === []) {
            return;
        }
        $fields['last_editor'] = $this->name($handler->BE_USER);
        $fields['last_reviewer'] = '';
    }

    public function onRecordPublished(AfterRecordPublishedEvent $event): void
    {
        if ($event->getTable() !== self::TABLE) {
            return;
        }
        $user = $GLOBALS['BE_USER'] ?? null;
        $this->pool->getConnectionForTable(self::TABLE)->update(
            self::TABLE,
            ['last_reviewer' => $user instanceof BackendUserAuthentication ? $this->name($user) : ''],
            ['uid' => $event->getRecordId(), 'deleted' => 0]
        );
    }

    private function name(BackendUserAuthentication $user): string
    {
        return trim((string)($user->user['realName'] ?? ''))
            ?: trim((string)($user->user['username'] ?? ''));
    }
}
