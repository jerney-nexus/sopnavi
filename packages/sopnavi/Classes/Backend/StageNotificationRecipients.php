<?php
declare(strict_types=1);

namespace Sopnavi\Site\Backend;

use Doctrine\DBAL\ArrayParameterType;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Workspaces\Service\StagesService;

final class StageNotificationRecipients
{
    public function __construct(
        private readonly ConnectionPool $pool,
        private readonly StagesService $stages,
        private readonly LoggerInterface $logger,
    ) {}

    public function publication(array $workspace, array $version, int $liveId, int $draftId): array
    {
        return $this->resolve($workspace, $version, $liveId, $draftId, StagesService::STAGE_PUBLISH_EXECUTE_ID);
    }

    public function returned(array $workspace, array $version, int $draftId): array
    {
        return $this->resolve($workspace, $version, 0, $draftId, StagesService::STAGE_EDIT_ID);
    }

    private function resolve(array $workspace, array $version, int $liveId, int $draftId, int $stageId): array
    {
        if (empty($version['notificationAlternativeRecipients'])) {
            return [];
        }
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if (!$request instanceof ServerRequestInterface) {
            $this->logger->warning('Cannot identify selected stage notification recipients without a workspace request.');
            return [];
        }
        try {
            $calls = json_decode((string)$request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            $this->logger->warning('Cannot read selected stage notification recipients.', ['exception' => $exception]);
            return [];
        }
        if (!is_array($calls)) {
            $this->logger->warning('Workspace publication request has an unexpected format.');
            return [];
        }
        if (isset($calls['method'])) {
            $calls = [$calls];
        }
        $candidates = [];
        $matched = [];
        foreach ($calls as $call) {
            if (!is_array($call)) {
                continue;
            }
            $method = $call['method'] ?? '';
            $parameters = $call['data'][0] ?? null;
            if (!is_array($parameters)) {
                continue;
            }
            $stage = $method === 'sendCollectionToStage'
                ? ($parameters['stageId'] ?? null)
                : ($parameters['affects']['nextStage'] ?? null);
            if (!in_array($method, ['sendToNextStageExecute', 'sendToPrevStageExecute', 'sendToSpecificStageExecute', 'sendCollectionToStage'], true)
                || $stage === null || (int)$stage !== $stageId
            ) {
                continue;
            }
            $candidates[] = $parameters;
            $affects = $parameters['affects'] ?? [];
            if (!is_array($affects)) {
                continue;
            }
            $elements = in_array($method, ['sendToNextStageExecute', 'sendToPrevStageExecute'], true) ? [$affects]
                : ($method === 'sendToSpecificStageExecute' ? ($affects['elements'] ?? [])
                    : ($affects['tx_sopnavi_domain_model_document'] ?? []));
            if (!is_array($elements)) {
                continue;
            }
            foreach ($elements as $element) {
                if (!is_array($element)) {
                    continue;
                }
                $table = $element['table'] ?? 'tx_sopnavi_domain_model_document';
                if ($table === 'tx_sopnavi_domain_model_document'
                    && (($draftId > 0 && (int)($element['uid'] ?? 0) === $draftId)
                        || ($liveId > 0 && (int)($element['t3ver_oid'] ?? 0) === $liveId))
                ) {
                    $matched[] = $parameters;
                    break;
                }
            }
        }
        $matches = count($matched) === 1 ? $matched : (count($matched) === 0 && count($candidates) === 1 ? $candidates : []);
        if (count($matches) !== 1) {
            $this->logger->warning('Cannot unambiguously identify selected stage notification recipients.');
            return [];
        }
        $prefix = $stageId === StagesService::STAGE_EDIT_ID ? 'edit' : 'execute';
        $allowed = $this->stages->resolveBackendUserIds(
            (string)($workspace[$prefix . '_notification_defaults'] ?? '') . ','
            . (string)$workspace['adminusers'] . ',' . (string)$workspace['members']
        );
        $selected = [];
        foreach (is_array($matches[0]['recipients'] ?? null) ? $matches[0]['recipients'] : [] as $recipient) {
            if ((is_int($recipient) || (is_string($recipient) && ctype_digit($recipient))) && (int)$recipient > 0) {
                $selected[] = (int)$recipient;
            }
        }
        $selected = array_values(array_intersect($selected, $allowed));
        if (!((int)($workspace[$prefix . '_allow_notificaton_settings'] ?? 0) & 2)) {
            $preselection = (int)($workspace[$prefix . '_notification_preselection'] ?? 0);
            $defaults = (string)($workspace[$prefix . '_notification_defaults'] ?? '')
                . (($preselection & 1) ? ',' . $workspace['adminusers'] : '')
                . (($preselection & 2) ? ',' . $workspace['members'] : '');
            $selected = array_merge($selected, $this->stages->resolveBackendUserIds($defaults));
        }
        $selected = array_values(array_unique($selected));
        if ($selected === []) {
            return [];
        }
        $query = $this->pool->getQueryBuilderForTable('be_users');
        $users = $query->select('uid', 'email')->from('be_users')
            ->where($query->expr()->in('uid', $query->createNamedParameter($selected, ArrayParameterType::INTEGER)))
            ->executeQuery()->fetchAllAssociative();
        $emails = array_column($version['notificationAlternativeRecipients'] ?? [], 'email');
        return array_values(array_filter($users, static fn(array $user): bool =>
            GeneralUtility::validEmail((string)$user['email']) && in_array($user['email'], $emails, true)
        ));
    }
}
