<?php
declare(strict_types=1);

namespace Sopnavi\Site\DataProcessing;

use Sopnavi\Site\Service\Navigation;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\ContentObject\DataProcessorInterface;

final readonly class NavigationProcessor implements DataProcessorInterface
{
    public function __construct(private Navigation $navigation) {}

    public function process(ContentObjectRenderer $cObj, array $contentObjectConfiguration, array $processorConfiguration, array $processedData): array
    {
        $processedData['mainNavigation'] = $this->navigation->menu($cObj->getRequest()->getAttribute('site'));
        return $processedData;
    }
}
