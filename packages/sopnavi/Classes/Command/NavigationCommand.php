<?php
declare(strict_types=1);

namespace Sopnavi\Site\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Configuration\Loader\YamlFileLoader;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Workspaces\Service\StagesService;

#[AsCommand(name: 'sopnavi:navigation', description: 'Add the topic hierarchy and optional non-clinical demonstration after backup verification.')]
final class NavigationCommand extends Command
{
    private int $created = 0;
    private int $memberGroup = 0;

    public function __construct(private readonly ConnectionPool $pool)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Apply after verifying a current backup.')
            ->addOption('with-demo', null, InputOption::VALUE_NONE, 'Explicitly publish the original, non-clinical demonstration.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$input->getOption('apply')) {
            $output->writeln('No changes. Verify a current backup, then pass --apply.');
            return self::INVALID;
        }
        $baseline = GeneralUtility::makeInstance(YamlFileLoader::class)->load(
            Environment::getConfigPath() . '/sites/main/config.yaml.example'
        );
        if (!is_array($baseline['routeEnhancers']['SopnaviDocuments'] ?? null)) {
            throw new \RuntimeException('The SOPNavi route enhancer is missing from the site configuration baseline.');
        }
        Bootstrap::initializeBackendAuthentication();
        $this->workspace(0);
        $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier('main');
        if ($site->getRootPageId() !== 1) {
            throw new \RuntimeException('Expected site main with root page 1.');
        }
        $this->memberGroup = (int)($site->getConfiguration()['sopnavi']['memberGroupId'] ?? 0);
        if ($this->memberGroup <= 0) {
            throw new \RuntimeException('Configure SOPNavi membership before adding navigation.');
        }
        $source = file_get_contents(dirname(__DIR__, 2) . '/Resources/Private/Navigation/topics.json');
        if ($source === false) {
            throw new \RuntimeException('Could not read the topic seed.');
        }
        $topics = json_decode($source, true, flags: JSON_THROW_ON_ERROR)['topics'];
        $connection = $this->pool->getConnectionByName('Default');
        $connection->beginTransaction();
        try {
            $this->topics($topics, 1, '');
            if ($input->getOption('with-demo')) {
                $this->demo();
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        } finally {
            $this->workspace(0);
        }
        $configuration = $site->getConfiguration();
        $configuration['routeEnhancers']['SopnaviDocuments'] = $baseline['routeEnhancers']['SopnaviDocuments'];
        GeneralUtility::makeInstance(SiteWriter::class)->write('main', $configuration);
        $output->writeln("Created $this->created topic pages. Existing pages, accounts and document contents were preserved.");
        if ($input->getOption('with-demo')) {
            $output->writeln('Non-clinical demo: /home/demo-artikelaufbau-und-navigation');
        }
        return self::SUCCESS;
    }

    private function topics(array $topics, int $parent, string $prefix): void
    {
        $connection = $this->pool->getConnectionByName('Default');
        $previous = 0;
        foreach ($topics as $topic) {
            if (!is_string($topic['title']) || !is_string($topic['slug']) || !preg_match('/^[a-z0-9][a-z0-9-]*$/D', $topic['slug'])) {
                throw new \RuntimeException('Invalid topic seed.');
            }
            $slug = $prefix . '/' . $topic['slug'];
            $uid = (int)$connection->fetchOne('SELECT uid FROM pages WHERE pid = ? AND slug = ? AND deleted = 0', [$parent, $slug]);
            if ($uid === 0) {
                $handler = $this->write(['pages' => ['NEWtopic' => [
                    'pid' => $previous > 0 ? -$previous : $parent, 'title' => $topic['title'], 'slug' => $slug,
                    'doktype' => 1, 'nav_hide' => 0, 'hidden' => 0,
                    'fe_group' => (string)$this->memberGroup, 'extendToSubpages' => 1, 'perms_everybody' => 1,
                ]]]);
                $uid = (int)$handler->substNEWwithIDs['NEWtopic'];
                ++$this->created;
            } else {
                $this->write([], ['pages' => [$uid => ['move' => $previous > 0 ? -$previous : $parent]]]);
            }
            if (!$connection->fetchOne('SELECT uid FROM tt_content WHERE pid = ? AND CType = ? AND deleted = 0', [$uid, 'sopnavi_library'])) {
                $this->write(['tt_content' => ['NEWlibrary' => [
                    'pid' => $uid, 'CType' => 'sopnavi_library', 'header' => 'SOPNavi Bereich',
                    'header_layout' => 100, 'colPos' => 0,
                ]]]);
            }
            $this->topics($topic['children'], $uid, $slug);
            $previous = $uid;
        }
    }

    private function demo(): void
    {
        $connection = $this->pool->getConnectionByName('Default');
        $table = 'tx_sopnavi_domain_model_document';
        $slug = 'demo-artikelaufbau-und-navigation';
        if ($connection->fetchOne("SELECT uid FROM $table WHERE slug = ? AND deleted = 0", [$slug])) {
            return;
        }
        $pid = (int)$connection->fetchOne('SELECT uid FROM pages WHERE title = ? AND deleted = 0', ['SOPNavi Dokumente']);
        $section = (int)$connection->fetchOne('SELECT uid FROM pages WHERE slug = ? AND deleted = 0', ['/home']);
        if ($pid <= 0 || $section <= 0) {
            throw new \RuntimeException('Demo storage or section is missing.');
        }
        $this->workspace(5);
        $handler = $this->write([$table => ['NEWdemo' => [
            'pid' => $pid, 'title' => 'DEMO: Artikelaufbau und Navigation', 'slug' => $slug,
            'navigation_page' => $section, 'document_type' => 'information', 'category' => 'allgemein',
            'summary' => 'Nicht klinisch verwenden. Eigenständiges Demonstrationsbeispiel für Menüführung, Artikelaufbau und Freigabe.',
            'bodytext' => '<h2>Demonstration – keine klinische Anweisung</h2>'
                . '<p>Diese Seite enthält ausschliesslich technische Beispieltexte. Sie ist keine SOP für die Patientenversorgung und enthält keine Behandlungs- oder Dosierungsempfehlungen.</p>'
                . '<h2>Zweck dieses Beispiels</h2><p>Das Beispiel zeigt eine Artikelseite im Bereich Home. Die Menüführung, der Navigationspfad und die Suche führen zu demselben Artikel.</p>'
                . '<h2>Aufbau eines eigenen Artikels</h2><p>Die Redaktion ergänzt einen eindeutigen Titel, eine Kurzbeschreibung und klar gegliederte Abschnitte. Fachliche Inhalte müssen von der zuständigen Stelle unabhängig erstellt und geprüft werden.</p>'
                . '<h2>Redaktioneller Ablauf</h2><ol><li>Änderungen in SOPNavi Staging erfassen.</li><li>Inhalt und gegebenenfalls private Anhänge prüfen.</li><li>Zur Freigabe einreichen; eine berechtigte Person prüft und veröffentlicht.</li></ol>'
                . '<h2>Hinweis zur Herkunft</h2><p>Dieser Demonstrationstext wurde für SOPNavi neu erstellt. Es wurden keine fremden medizinischen Artikel übernommen.</p>',
            'revision_note' => 'Original non-clinical navigation demo; publication explicitly requested.',
        ]]]);
        $draft = (int)$handler->substNEWwithIDs['NEWdemo'];
        $this->write([], [$table => [$draft => ['version' => ['action' => 'setStage', 'stageId' => StagesService::STAGE_PUBLISH_ID]]]]);
        $liveId = (int)$connection->fetchOne("SELECT t3ver_oid FROM $table WHERE uid = ?", [$draft]) ?: $draft;
        $this->write([], [$table => [$liveId => ['version' => ['action' => 'swap', 'swapWith' => $draft]]]]);
    }

    private function workspace(int $id): void
    {
        $GLOBALS['BE_USER']->setWorkspace($id);
        GeneralUtility::makeInstance(Context::class)->setAspect('workspace', new WorkspaceAspect($id));
    }

    private function write(array $records, array $commands = []): DataHandler
    {
        $handler = GeneralUtility::makeInstance(DataHandler::class);
        $handler->start($records, $commands);
        $handler->process_datamap();
        $handler->process_cmdmap();
        if ($handler->errorLog !== []) {
            throw new \RuntimeException(implode("\n", $handler->errorLog));
        }
        return $handler;
    }
}
