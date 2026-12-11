<?php
declare(strict_types=1);

namespace Sopnavi\Site\Domain\Repository;

use TYPO3\CMS\Extbase\Persistence\Repository;

/** @extends Repository<\Sopnavi\Site\Domain\Model\Document> */
final class DocumentRepository extends Repository
{
    protected $defaultOrderings = ['title' => \TYPO3\CMS\Extbase\Persistence\QueryInterface::ORDER_ASCENDING];

    public function findInLibrary(int $uid): ?\Sopnavi\Site\Domain\Model\Document
    {
        $query = $this->createQuery();
        return $query->matching($query->equals('uid', $uid))->execute()->getFirst();
    }
}
