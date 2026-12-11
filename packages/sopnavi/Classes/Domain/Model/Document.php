<?php
declare(strict_types=1);

namespace Sopnavi\Site\Domain\Model;

use TYPO3\CMS\Extbase\Domain\Model\FileReference;
use TYPO3\CMS\Extbase\DomainObject\AbstractEntity;
use TYPO3\CMS\Extbase\Persistence\ObjectStorage;

final class Document extends AbstractEntity
{
    protected string $title = '';
    protected string $documentType = 'sop';
    protected string $category = 'allgemein';
    protected int $navigationPage = 0;
    protected string $summary = '';
    protected string $bodytext = '';
    protected int $tstamp = 0;
    protected string $lastEditor = '';
    protected string $lastReviewer = '';
    /** @var ObjectStorage<FileReference> */
    protected ObjectStorage $attachments;
    /** @var ObjectStorage<FileReference> */
    protected ObjectStorage $inlineImages;

    public function __construct()
    {
        $this->attachments = new ObjectStorage();
        $this->inlineImages = new ObjectStorage();
    }

    public function getTitle(): string { return $this->title; }
    public function getDocumentType(): string { return $this->documentType; }
    public function getCategory(): string { return $this->category; }
    public function getNavigationPage(): int { return $this->navigationPage; }
    public function getSummary(): string { return $this->summary; }
    public function getBodytext(): string { return $this->bodytext; }
    public function getTstamp(): int { return $this->tstamp; }
    public function getLastEditor(): string { return $this->lastEditor; }
    public function getLastReviewer(): string { return $this->lastReviewer; }
    /** @return ObjectStorage<FileReference> */
    public function getAttachments(): ObjectStorage { return $this->attachments; }
    /** @return ObjectStorage<FileReference> */
    public function getInlineImages(): ObjectStorage { return $this->inlineImages; }
}
