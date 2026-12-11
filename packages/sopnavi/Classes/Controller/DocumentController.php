<?php
declare(strict_types=1);

namespace Sopnavi\Site\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Sopnavi\Site\Domain\Model\Document;
use Sopnavi\Site\Domain\Repository\DocumentRepository;
use Sopnavi\Site\PageTitle\DocumentTitleProvider;
use Sopnavi\Site\Service\AttachmentText;
use Sopnavi\Site\Service\Navigation;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;

final class DocumentController extends ActionController
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly AttachmentText $attachmentText,
        private readonly LoggerInterface $logger,
        private readonly Navigation $navigation,
        private readonly DocumentTitleProvider $pageTitle,
    ) {}

    public function indexAction(): ResponseInterface
    {
        $this->assignOptions();
        $input = $this->request->getQueryParams();
        if ((isset($input['q']) && !is_string($input['q'])) || (isset($input['category']) && !is_string($input['category']))) {
            return new HtmlResponse('Ungültige Suchanfrage.', 400);
        }
        $query = trim($input['q'] ?? '');
        $category = $input['category'] ?? '';
        $categories = array_column($GLOBALS['TCA']['tx_sopnavi_domain_model_document']['columns']['category']['config']['items'], 'value');
        if (mb_strlen($query) > 200 || ($category !== '' && !in_array($category, $categories, true))) {
            return new HtmlResponse('Ungültige Suchanfrage. Maximal 200 Zeichen und einen gültigen Themenbereich verwenden.', 400);
        }
        $terms = preg_split('/\s+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $site = $this->request->getAttribute('site');
        $page = $this->request->getAttribute('frontend.page.information')->getId();
        $breadcrumbs = $this->navigation->path($page, $site);
        if ($breadcrumbs === null) {
            return new HtmlResponse('Bereich nicht verfügbar.', 404);
        }
        $results = [];
        $incomplete = false;
        foreach ($this->documents->findAll() as $document) {
            if (!$this->navigation->contains($document->getNavigationPage(), $page, $site)) {
                continue;
            }
            if ($category !== '' && $document->getCategory() !== $category) {
                continue;
            }
            $text = $document->getTitle() . ' ' . $document->getSummary() . ' '
                . html_entity_decode(strip_tags($document->getBodytext()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($query !== '') {
                foreach ($document->getAttachments() as $reference) {
                    $file = $reference->getOriginalResource()->getOriginalFile();
                    $text .= ' ' . $file->getName();
                    try {
                        $text .= ' ' . $this->attachmentText->read($file);
                    } catch (\RuntimeException $exception) {
                        $incomplete = true;
                        $this->logger->error('SOPNavi attachment extraction failed', [
                            'document' => $document->getUid(),
                            'file' => $file->getUid(),
                            'exception' => $exception,
                        ]);
                    }
                }
            }
            $matches = true;
            $text = mb_strtolower($text);
            foreach ($terms as $term) {
                if (!str_contains($text, $term)) {
                    $matches = false;
                    break;
                }
            }
            if ($matches) {
                $results[] = $document;
            }
        }
        $this->view->assignMultiple([
            'documents' => array_slice($results, 0, 50),
            'count' => count($results),
            'query' => $query,
            'category' => $category,
            'incomplete' => $incomplete,
            'breadcrumbs' => $breadcrumbs,
            'sectionTitle' => $breadcrumbs[array_key_last($breadcrumbs)]['title'],
            'isLibrary' => $page === $site->getRootPageId(),
            'sections' => $this->navigation->children($page, $site),
        ]);
        return $this->htmlResponse();
    }

    public function showAction(int $document): ResponseInterface
    {
        $this->assignOptions();
        $record = $this->documents->findInLibrary($document);
        $breadcrumbs = $record === null ? null : $this->navigation->path($record->getNavigationPage(), $this->request->getAttribute('site'));
        if ($record === null || $breadcrumbs === null) {
            return new HtmlResponse('Dokument nicht verfügbar.', 404);
        }
        $this->pageTitle->setTitle($record->getTitle());
        $this->view->assign('document', $record);
        $this->view->assign('breadcrumbs', $breadcrumbs);
        $this->view->assign('bodytext', $this->inlineImages($record));
        return $this->htmlResponse();
    }

    public function imageAction(int $document, int $file): ResponseInterface
    {
        $record = $this->documents->findInLibrary($document);
        if ($record !== null && $this->navigation->path($record->getNavigationPage(), $this->request->getAttribute('site')) !== null) {
            foreach ($record->getInlineImages() as $reference) {
                $image = $reference->getOriginalResource()->getOriginalFile();
                if ($image->getUid() !== $file) {
                    continue;
                }
                if ($image->getStorage()->isPublic()) {
                    $this->logger->error('SOPNavi refused public inline image storage', ['file' => $file]);
                    throw new PropagateResponseException(new HtmlResponse('Bild ist nicht sicher konfiguriert. Bitte Administration informieren.', 503), 1733850003);
                }
                $path = $image->getForLocalProcessing(false);
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
                if (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif'], true)) {
                    $this->logger->error('SOPNavi refused unsupported inline image', ['file' => $file, 'mime' => $mime]);
                    throw new PropagateResponseException(new HtmlResponse('Bildformat wird nicht unterstützt.', 415), 1733850004);
                }
                $response = (new Response())
                    ->withHeader('Content-Type', $mime)
                    ->withHeader('Content-Disposition', 'inline')
                    ->withHeader('Content-Security-Policy', "default-src 'none'; sandbox")
                    ->withBody(new Stream($path, 'rb'));
                throw new PropagateResponseException($response, 1733850001);
            }
        }
        throw new PropagateResponseException(new HtmlResponse('Bild nicht verfügbar.', 404), 1733850005);
    }

    public function downloadAction(int $document, int $attachment): ResponseInterface
    {
        $record = $this->documents->findInLibrary($document);
        if ($record !== null && $this->navigation->path($record->getNavigationPage(), $this->request->getAttribute('site')) !== null) {
            foreach ($record->getAttachments() as $reference) {
                if ($reference->getUid() !== $attachment) {
                    continue;
                }
                $file = $reference->getOriginalResource()->getOriginalFile();
                if ($file->getStorage()->isPublic()) {
                    $this->logger->error('SOPNavi refused public attachment storage', ['file' => $file->getUid()]);
                    throw new PropagateResponseException(new HtmlResponse('Anhang ist nicht sicher konfiguriert. Bitte Administration informieren.', 503), 1733850006);
                }
                $response = (new Response())
                    ->withHeader('Content-Type', 'application/octet-stream')
                    ->withHeader('Content-Disposition', "attachment; filename*=UTF-8''" . rawurlencode($file->getName()))
                    ->withBody(new Stream($file->getForLocalProcessing(false), 'rb'));
                throw new PropagateResponseException($response, 1733850002);
            }
        }
        throw new PropagateResponseException(new HtmlResponse('Anhang nicht verfügbar.', 404), 1733850007);
    }

    private function assignOptions(): void
    {
        $columns = $GLOBALS['TCA']['tx_sopnavi_domain_model_document']['columns'];
        $this->view->assignMultiple([
            'categories' => array_column($columns['category']['config']['items'], 'label', 'value'),
            'types' => array_column($columns['document_type']['config']['items'], 'label', 'value'),
        ]);
    }

    private function inlineImages(Document $record): string
    {
        $ids = [];
        foreach ($record->getInlineImages() as $reference) {
            $ids[$reference->getOriginalResource()->getOriginalFile()->getUid()] = true;
        }
        $body = preg_replace_callback(
            '~(<img\b[^>]*\s+src\s*=\s*["\'])/__sopnavi_image__/([1-9][0-9]*)(["\'])~i',
            function (array $matches) use ($record, $ids): string {
                $id = (int)$matches[2];
                if (!isset($ids[$id])) {
                    throw new \RuntimeException('Ein referenziertes Bild gehört nicht zu diesem Dokument.');
                }
                $uri = $this->uriBuilder->reset()->uriFor(
                    'image', ['document' => $record->getUid(), 'file' => $id], 'Document', 'Sopnavi', 'Library'
                );
                return $matches[1] . htmlspecialchars($uri, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . $matches[3];
            },
            $record->getBodytext()
        );
        if ($body === null) {
            throw new \RuntimeException('Bildreferenzen konnten nicht verarbeitet werden.');
        }
        return $body;
    }
}
