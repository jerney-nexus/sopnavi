<?php
declare(strict_types=1);

namespace Sopnavi\Site\Backend;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Resource\Exception\FileDoesNotExistException;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Workspaces\Service\WorkspaceService as CoreWorkspaceService;

readonly class WorkspaceService extends CoreWorkspaceService
{
    protected function isFileAccessibleForCurrentUser(string $table, array $record): bool
    {
        // TYPO3 otherwise requires permission to overwrite the file just to list its reference.
        if ($table !== 'sys_file_reference') {
            return parent::isFileAccessibleForCurrentUser($table, $record);
        }
        $reference = BackendUtility::getRecord($table, $record['uid']);
        if (!$reference
            || $reference['tablenames'] !== 'tx_sopnavi_domain_model_document'
            || !in_array($reference['fieldname'], ['attachments', 'inline_images'], true)
            || (int)$reference['uid_local'] <= 0
        ) {
            return parent::isFileAccessibleForCurrentUser($table, $record);
        }
        try {
            $file = GeneralUtility::makeInstance(ResourceFactory::class)->getFileObject((int)$reference['uid_local']);
        } catch (FileDoesNotExistException) {
            return false;
        }
        return $file->getStorage()->checkFileActionPermission('read', $file);
    }
}
