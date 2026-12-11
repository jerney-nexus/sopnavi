<?php
declare(strict_types=1);

namespace Sopnavi\Site\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Configuration\Loader\YamlFileLoader;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[AsCommand(name: 'sopnavi:configure', description: 'Configure the empty SOPNavi framework after backup verification.')]
final class ConfigureCommand extends Command
{
    public function __construct(private readonly ConnectionPool $pool)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription('Configure the empty SOPNavi framework; requires a verified backup.')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Apply configuration after backup verification.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$input->getOption('apply')) {
            $output->writeln('No changes. Verify a database/file backup, then pass --apply.');
            return self::INVALID;
        }
        $baseline = GeneralUtility::makeInstance(YamlFileLoader::class)->load(
            Environment::getConfigPath() . '/sites/main/config.yaml.example'
        );
        if (!is_array($baseline['dependencies'] ?? null)
            || !is_string($baseline['websiteTitle'] ?? null)
            || !is_array($baseline['languages'] ?? null)
        ) {
            throw new \RuntimeException('The SOPNavi site configuration baseline is incomplete.');
        }
        Bootstrap::initializeBackendAuthentication();
        $GLOBALS['BE_USER']->setWorkspace(0);
        $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier('main');
        if ($site->getRootPageId() !== 1) {
            throw new \RuntimeException('Expected site main with root page 1.');
        }
        $accounts = $this->record('pages', 'title', 'SOPNavi Konten', [
            'pid' => 1, 'title' => 'SOPNavi Konten', 'doktype' => 254, 'nav_hide' => 1, 'hidden' => 0,
        ]);
        $documents = $this->record('pages', 'title', 'SOPNavi Dokumente', [
            'pid' => 1, 'title' => 'SOPNavi Dokumente', 'doktype' => 254, 'nav_hide' => 1, 'hidden' => 0,
        ]);
        $login = $this->record('pages', 'slug', '/anmelden', [
            'pid' => 1, 'title' => 'Anmelden', 'slug' => '/anmelden', 'nav_hide' => 1, 'hidden' => 0,
        ]);
        $group = $this->record('fe_groups', 'title', 'SOPNavi Team', [
            'pid' => $accounts, 'title' => 'SOPNavi Team',
        ]);
        $private = Environment::getProjectPath() . '/private/documents/';
        GeneralUtility::mkdir_deep($private);
        $storage = $this->record('sys_file_storage', 'name', 'SOPNavi Privat', [
            'pid' => 0, 'name' => 'SOPNavi Privat', 'driver' => 'Local',
            'is_public' => 0, 'is_online' => 1, 'is_browsable' => 1, 'is_writable' => 1,
            'configuration' => '<?xml version="1.0" encoding="utf-8" standalone="yes" ?>'
                . '<T3FlexForms><data><sheet index="sDEF"><language index="lDEF">'
                . '<field index="basePath"><value index="vDEF">' . htmlspecialchars($private, ENT_XML1) . '</value></field>'
                . '<field index="pathType"><value index="vDEF">absolute</value></field>'
                . '<field index="caseSensitive"><value index="vDEF">1</value></field>'
                . '</language></sheet></data></T3FlexForms>',
        ]);
        $mount = $this->record('sys_filemounts', 'title', 'SOPNavi Privat', [
            'pid' => 0, 'title' => 'SOPNavi Privat', 'identifier' => $storage . ':/', 'read_only' => 0, 'hidden' => 0,
        ]);
        foreach (['SOPNavi Staging Editors', 'SOPNavi Staging Reviewers'] as $title) {
            $this->record('be_groups', 'title', $title, [
                'pid' => 0, 'title' => $title, 'workspace_perms' => 0,
                'db_mountpoints' => '1', 'file_mountpoints' => (string)$mount,
                'file_permissions' => 'readFolder,readFile,addFile,addFolder',
                'tables_select' => 'pages,tx_sopnavi_domain_model_document,sys_file_reference,sys_file,sys_file_metadata',
                'tables_modify' => 'tx_sopnavi_domain_model_document,sys_file_reference',
                'groupMods' => 'content,records,page_preview,workspaces_publish,media,media_management',
                'non_exclude_fields' => 'sys_file_reference:title,sys_file_reference:description,sys_file_reference:alternative',
                'TSconfig' => "options.workspaces.default = 5\noptions.clearCache.pages = 0\n",
            ]);
        }
        $this->record('sys_workspace', 'title', 'SOPNavi Staging', [
            'pid' => 0, 'title' => 'SOPNavi Staging',
            'adminusers' => 'be_groups_' . $this->id('be_groups', 'title', 'SOPNavi Staging Reviewers'),
            'members' => 'be_groups_' . $this->id('be_groups', 'title', 'SOPNavi Staging Editors'),
            'db_mountpoints' => '1', 'file_mountpoints' => (string)$mount,
            'live_edit' => 0, 'publish_access' => 6, 'previewlink_lifetime' => 1,
            'stagechg_notification' => 1,
            'publish_allow_notificaton_settings' => 1,
            'publish_notification_preselection' => 1,
        ]);
        $this->write('pages', $documents, ['perms_everybody' => 31, 'fe_group' => (string)$group]);
        $this->write('pages', 1, ['title' => 'SOPNavi', 'slug' => '/', 'fe_group' => (string)$group, 'perms_everybody' => 1]);
        $this->write('pages', $login, ['fe_group' => '', 'extendToSubpages' => 0]);
        $this->record('tt_content', 'header', 'SOPNavi Bibliothek', [
            'pid' => 1, 'header' => 'SOPNavi Bibliothek', 'header_layout' => 100,
            'CType' => 'sopnavi_library', 'colPos' => 0, 'hidden' => 0,
        ]);
        $this->record('tt_content', 'header', 'SOPNavi Anmeldung', [
            'pid' => $login, 'header' => 'SOPNavi Anmeldung', 'header_layout' => 100,
            'CType' => 'felogin_login', 'colPos' => 0, 'hidden' => 0,
        ]);
        $configuration = $site->getConfiguration();
        foreach (['dependencies', 'websiteTitle', 'languages'] as $key) {
            $configuration[$key] = $baseline[$key];
        }
        $configuration['sopnavi'] = ['memberGroupId' => $group, 'loginPageId' => $login];
        GeneralUtility::makeInstance(SiteWriter::class)->write('main', $configuration);
        $path = Environment::getConfigPath() . '/sites/main/';
        $constants = "sopnavi.accountsPid = $accounts\nsopnavi.loginPid = $login\n";
        $setup = "plugin.tx_sopnavi_library.persistence.storagePid = $documents\n";
        foreach (['constants.typoscript' => $constants, 'setup.typoscript' => $setup] as $file => $value) {
            if (file_put_contents($path . $file, $value) === false) {
                throw new \RuntimeException('Could not write site TypoScript: ' . $file);
            }
        }
        $output->writeln("Configured: accounts=$accounts documents=$documents login=$login memberGroup=$group storage=$storage");
        return self::SUCCESS;
    }

    private function id(string $table, string $field, string $value): int
    {
        $query = $this->pool->getQueryBuilderForTable($table);
        $query->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return (int)$query->select('uid')->from($table)
            ->where($query->expr()->eq($field, $query->createNamedParameter($value)))
            ->executeQuery()->fetchOne();
    }

    private function record(string $table, string $field, string $value, array $data): int
    {
        $uid = $this->id($table, $field, $value);
        $key = $uid > 0 ? $uid : 'NEWsopnavi';
        $handler = $this->write($table, $key, $data);
        return $uid > 0 ? $uid : (int)$handler->substNEWwithIDs[$key];
    }

    private function write(string $table, int|string $uid, array $data): DataHandler
    {
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start([$table => [$uid => $data]], []);
        $handler->process_datamap();
        if ($handler->errorLog !== []) {
            throw new \RuntimeException(implode("\n", $handler->errorLog));
        }
        return $handler;
    }
}
