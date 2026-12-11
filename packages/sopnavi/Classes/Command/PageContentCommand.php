<?php
declare(strict_types=1);

namespace Sopnavi\Site\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[AsCommand(name: 'sopnavi:page-content', description: 'Migrate website copy to native page content after backup verification.')]
final class PageContentCommand extends Command
{
    public function __construct(private readonly ConnectionPool $pool)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Fill empty editorial content areas after verifying a backup.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$input->getOption('apply')) {
            $output->writeln('No changes. Verify a current backup, then pass --apply.');
            return self::INVALID;
        }
        Bootstrap::initializeBackendAuthentication();
        $GLOBALS['BE_USER']->setWorkspace(0);
        GeneralUtility::makeInstance(Context::class)->setAspect('workspace', new WorkspaceAspect(0));
        $finder = GeneralUtility::makeInstance(SiteFinder::class);
        $site = $finder->getSiteByIdentifier('main');
        $root = $site->getRootPageId();
        $login = (int)($site->getConfiguration()['sopnavi']['loginPageId'] ?? 0);
        $connection = $this->pool->getConnectionForTable('tt_content');
        if ($root !== 1 || $login <= 0
            || $finder->getSiteByPageId($login)->getIdentifier() !== 'main'
            || !$connection->fetchOne('SELECT uid FROM tt_content WHERE pid = ? AND CType = ? AND deleted = 0 AND t3ver_wsid = 0', [$login, 'felogin_login'])) {
            throw new \RuntimeException('Expected the configured SOPNavi site main, root page 1 and login content.');
        }
        $settingsFile = Environment::getConfigPath() . '/sites/main/settings.yaml';
        $settings = is_file($settingsFile) ? Yaml::parseFile($settingsFile) : [];
        if ($settings === null) {
            $settings = [];
        }
        if (!is_array($settings)) {
            throw new \RuntimeException('Expected a settings mapping.');
        }
        $copy = [
            'tagline' => 'Anästhesiologie · Wissen im Team',
            'footer' => 'Interne Wissensplattform · Nur für berechtigte Teammitglieder',
            'libraryEyebrow' => 'WISSEN. FINDEN. ANWENDEN.',
            'libraryTitle' => 'Unser Wissen.', 'libraryAccent' => 'Ein Ort.',
            'libraryDescription' => 'SOPs, Leitlinien und Checklisten für unser Anästhesiologie-Team.',
            'loginEyebrow' => 'WILLKOMMEN BEI SOPNAVI',
            'loginTitle' => 'Wissen verbindet.', 'loginAccent' => 'Sicher im Team.',
            'loginDescription' => 'Der geschützte Zugang zu unseren SOPs, Leitlinien und Checklisten.',
            'loginInstruction' => 'Bitte melden Sie sich mit Ihrem persönlichen Teamkonto an.',
            'loginHelp' => 'Noch kein Zugang oder Passwort vergessen? Bitte wenden Sie sich an die Administration Ihres Teams.',
            'accountEyebrow' => 'PERSÖNLICHER ZUGANG',
            'noticeTitle' => 'Redaktionell geprüft',
            'noticeText' => 'Neue Inhalte und Änderungen werden vor der Veröffentlichung durch die Redaktion freigegeben.',
        ];
        foreach ($copy as $key => $default) {
            $flatKey = 'sopnavi.editorial.' . $key;
            $nested = $settings['sopnavi']['editorial'] ?? [];
            if (!is_array($nested)) {
                throw new \RuntimeException('Expected an editorial settings mapping.');
            }
            $value = array_key_exists($flatKey, $settings) ? $settings[$flatKey]
                : (array_key_exists($key, $nested) ? $nested[$key] : $default);
            if (!is_string($value)) {
                throw new \RuntimeException('Expected text for editorial setting: ' . $key);
            }
            $copy[$key] = $value;
        }
        $pages = $connection->fetchAllAssociative(
            'SELECT DISTINCT p.uid, p.title, p.backend_layout FROM pages p'
            . ' INNER JOIN tt_content c ON c.pid = p.uid'
            . ' WHERE c.CType = ? AND c.deleted = 0 AND c.t3ver_wsid = 0 AND c.t3ver_state = 0'
            . ' AND p.deleted = 0 AND p.t3ver_wsid = 0 AND p.t3ver_state = 0 AND p.sys_language_uid = 0',
            ['sopnavi_library']
        );
        if (!in_array($root, array_map(static fn(array $page): int => (int)$page['uid'], $pages), true)) {
            throw new \RuntimeException('Expected the library on the SOPNavi root page.');
        }
        $connection->beginTransaction();
        try {
            foreach ($pages as $page) {
                $pid = (int)$page['uid'];
                if ($finder->getSiteByPageId($pid)->getIdentifier() !== 'main') {
                    continue;
                }
                $this->layout($pid, $pid === $root ? 'SopnaviLibrary' : 'SopnaviSection');
                $this->convertLegacyElements($pid);
                $this->area($pid, 10, [
                    ['CType' => 'sopnavi_slogan', 'header' => $copy['libraryEyebrow']],
                    ['CType' => 'sopnavi_intro', 'header' => $pid === $root ? $copy['libraryTitle'] : $page['title'],
                        'subheader' => $pid === $root ? $copy['libraryAccent'] : '',
                        'bodytext' => $this->text($copy['libraryDescription'])],
                ]);
            }
            $this->area($root, 20, [['CType' => 'sopnavi_notice', 'header' => $copy['noticeTitle'], 'bodytext' => $this->text($copy['noticeText'])]]);
            $this->area($login, 90, [['header' => 'Globale Kopfzeile', 'header_layout' => 100, 'bodytext' => $this->text($copy['tagline'])]]);
            $this->area($login, 91, [['header' => 'Globale Fusszeile', 'header_layout' => 100, 'bodytext' => $this->text($copy['footer'])]]);
            $this->layout($login, 'SopnaviLogin');
            $this->convertLegacyElements($login);
            $this->area($login, 10, [
                ['CType' => 'sopnavi_slogan', 'header' => $copy['loginEyebrow']],
                ['CType' => 'sopnavi_intro', 'header' => $copy['loginTitle'], 'subheader' => $copy['loginAccent'], 'bodytext' => $this->text($copy['loginDescription'])],
            ]);
            foreach ([30 => 'loginInstruction', 31 => 'loginHelp', 32 => 'accountEyebrow'] as $column => $key) {
                $this->area($login, $column, [$column === 32
                    ? ['CType' => 'sopnavi_slogan', 'header' => $copy[$key]]
                    : ['header' => $key === 'loginHelp' ? 'Hilfe zum Zugang' : 'Anmeldehinweis', 'header_layout' => 100, 'bodytext' => $this->text($copy[$key])]]);
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
        $remaining = $settings;
        foreach (array_keys($remaining) as $key) {
            if (is_string($key) && str_starts_with($key, 'sopnavi.editorial.')) {
                unset($remaining[$key]);
            }
        }
        if (isset($remaining['sopnavi']) && is_array($remaining['sopnavi'])) {
            unset($remaining['sopnavi']['editorial']);
            if ($remaining['sopnavi'] === []) {
                unset($remaining['sopnavi']);
            }
        }
        if ($remaining !== $settings) {
            GeneralUtility::makeInstance(SiteWriter::class)->writeSettings('main', $remaining);
        }
        GeneralUtility::makeInstance(CacheManager::class)->flushCaches();
        $output->writeln('Native page content is ready. Existing content, hidden records, article permissions and unrelated settings were preserved.');
        return self::SUCCESS;
    }

    private function layout(int $pid, string $identifier): void
    {
        $existing = (string)$this->pool->getConnectionForTable('pages')->fetchOne('SELECT backend_layout FROM pages WHERE uid = ?', [$pid]);
        if (!in_array($existing, ['', '-1', 'pagets__' . $identifier], true)) {
            throw new \RuntimeException('Existing page layout requires manual review on page ' . $pid);
        }
        if ($existing !== 'pagets__' . $identifier) {
            $this->write(['pages' => [$pid => ['backend_layout' => 'pagets__' . $identifier]]]);
        }
    }

    private function area(int $pid, int $column, array $records): void
    {
        if ($this->pool->getConnectionForTable('tt_content')->fetchOne(
            'SELECT uid FROM tt_content WHERE pid = ? AND colPos = ? AND deleted = 0 AND t3ver_wsid = 0 AND sys_language_uid = 0',
            [$pid, $column]
        )) {
            return;
        }
        $data = [];
        // DataHandler inserts each new record at the top of its page.
        foreach (array_reverse($records, true) as $index => $record) {
            $data['NEWcontent' . $index] = array_replace([
                'pid' => $pid, 'colPos' => $column, 'CType' => 'text',
                'header_layout' => 0,
            ], $record);
        }
        $this->write(['tt_content' => $data]);
    }

    private function convertLegacyElements(int $pid): void
    {
        $rows = $this->pool->getConnectionForTable('tt_content')->fetchAllAssociative(
            'SELECT uid, layout FROM tt_content WHERE pid = ? AND CType = ?'
            . ' AND colPos IN (10,20,32) AND layout IN (100,101,102)'
            . ' AND deleted = 0 AND t3ver_wsid = 0 AND t3ver_state = 0',
            [$pid, 'text']
        );
        $types = [100 => 'sopnavi_intro', 101 => 'sopnavi_slogan', 102 => 'sopnavi_notice'];
        $data = [];
        foreach ($rows as $row) {
            $data[(int)$row['uid']] = ['CType' => $types[(int)$row['layout']], 'layout' => 0];
        }
        if ($data !== []) {
            $this->write(['tt_content' => $data]);
        }
    }

    private function text(string $text): string
    {
        return $text === '' ? '' : '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false) . '</p>';
    }

    private function write(array $records): void
    {
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start($records, []);
        $handler->process_datamap();
        if ($handler->errorLog !== []) {
            throw new \RuntimeException(implode("\n", $handler->errorLog));
        }
    }
}
