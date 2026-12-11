<?php
declare(strict_types=1);

namespace Sopnavi\Site\Backend;

use TYPO3\CMS\Workspaces\Event\AfterDataGeneratedForWorkspaceEvent;
use TYPO3\CMS\Workspaces\Event\GetVersionedDataEvent;
use TYPO3\CMS\Workspaces\Service\StagesService;

final class WorkspaceActions
{
    public function __invoke(AfterDataGeneratedForWorkspaceEvent $event): void
    {
        $rows = $event->getData();
        foreach ($rows as &$row) {
            if ($row['table'] !== 'tx_sopnavi_domain_model_document') {
                continue;
            }
            if (!$row['allowedAction_publish']) {
                $row['actions']['publish']['visible'] = false;
            }
            if ((int)$row['stage'] === StagesService::STAGE_PUBLISH_ID
                && (int)$row['value_nextStage'] === StagesService::STAGE_PUBLISH_EXECUTE_ID
                && $row['allowedAction_publish']
                && ($row['Workspaces_CollectionParent'] ?? '') === ''
            ) {
                $row['actions']['publish']['visible'] = false;
                $row['actions']['nextstage'] = [
                    'group' => 'version',
                    'icon' => 'actions-arrow-right',
                    'title' => $GLOBALS['LANG']->sL('LLL:EXT:workspaces/Resources/Private/Language/locallang.xlf:publish_execute_action_option'),
                ];
            }
            if ((int)$row['stage'] === StagesService::STAGE_PUBLISH_ID
                && (int)($row['value_prevStage'] ?? 0) === StagesService::STAGE_EDIT_ID
                && $row['allowedAction_publish']
                && ($row['Workspaces_CollectionParent'] ?? '') === ''
            ) {
                $row['actions']['prevstage'] = [
                    'group' => 'version',
                    'icon' => 'actions-arrow-left',
                    'title' => 'Zur Korrektur zurückgeben',
                ];
            }
            if ((int)$row['stage'] === StagesService::STAGE_EDIT_ID
                && (int)$row['value_nextStage'] === StagesService::STAGE_PUBLISH_ID
                && $row['allowedAction_edit']
            ) {
                $language = $GLOBALS['LANG'];
                $row['actions']['nextstage'] = [
                    'group' => 'version',
                    'icon' => 'actions-arrow-right',
                    'title' => $language->sL('LLL:EXT:workspaces/Resources/Private/Language/locallang.xlf:actionSendToStage')
                        . ' "' . $language->sL('LLL:EXT:workspaces/Resources/Private/Language/locallang_mod.xlf:stage_ready_to_publish') . '"',
                ];
            }
        }
        unset($row);
        $event->setData($rows);
    }

    public function hideUnavailableActions(GetVersionedDataEvent $event): void
    {
        $rows = $event->getDataArrayPart();
        foreach ($rows as &$row) {
            foreach (['version', 'expand', 'publish'] as $action) {
                if (($row['actions'][$action]['enabled'] ?? true) === false) {
                    $row['actions'][$action]['visible'] = false;
                }
            }
        }
        unset($row);
        $event->setDataArrayPart($rows);
    }
}
