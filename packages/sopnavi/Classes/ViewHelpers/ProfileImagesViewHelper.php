<?php
declare(strict_types=1);

namespace Sopnavi\Site\ViewHelpers;

use TYPO3\CMS\Core\Resource\FileRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

final class ProfileImagesViewHelper extends AbstractViewHelper
{
    public function initializeArguments(): void
    {
        $this->registerArgument('userId', 'int', 'Frontend user ID', true);
    }

    public function render(): array
    {
        return GeneralUtility::makeInstance(FileRepository::class)
            ->findByRelation('fe_users', 'image', $this->arguments['userId']);
    }
}
