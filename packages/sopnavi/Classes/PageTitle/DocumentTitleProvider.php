<?php
declare(strict_types=1);

namespace Sopnavi\Site\PageTitle;

use TYPO3\CMS\Core\PageTitle\AbstractPageTitleProvider;

final class DocumentTitleProvider extends AbstractPageTitleProvider
{
    public function setTitle(string $title): void
    {
        $this->title = $title;
    }
}
