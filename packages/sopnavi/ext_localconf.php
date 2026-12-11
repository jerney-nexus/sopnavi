<?php
declare(strict_types=1);

use Sopnavi\Site\Controller\DocumentController;
use Sopnavi\Site\Backend\WorkspaceService;
use Sopnavi\Site\Backend\ReviewSubmissionHook;
use Sopnavi\Site\Backend\AttachmentStatus;
use Sopnavi\Site\Backend\DocumentAttribution;
use TYPO3\CMS\Extbase\Utility\ExtensionUtility;
use TYPO3\CMS\Workspaces\Service\WorkspaceService as CoreWorkspaceService;

$GLOBALS['TYPO3_CONF_VARS']['SYS']['SystemResources']['filesystemPublishingType'] = 'mirror';
$GLOBALS['TYPO3_CONF_VARS']['RTE']['Presets']['sopnavi'] = 'EXT:sopnavi/Configuration/RTE/Sopnavi.yaml';
$GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][CoreWorkspaceService::class]['className'] = WorkspaceService::class;
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass'][] = ReviewSubmissionHook::class;
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass'][] = DocumentAttribution::class;
$GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['nodeRegistry']['sopnaviAttachmentStatus'] = [
    'nodeName' => 'sopnaviAttachmentStatus',
    'priority' => 40,
    'class' => AttachmentStatus::class,
];

ExtensionUtility::configurePlugin(
    'Sopnavi',
    'Library',
    [DocumentController::class => 'index, show, download, image'],
    [DocumentController::class => 'index, show, download, image'],
);

$GLOBALS['TYPO3_CONF_VARS']['FE']['cacheHash']['excludedParameters'][] = 'q';
$GLOBALS['TYPO3_CONF_VARS']['FE']['cacheHash']['excludedParameters'][] = 'category';
