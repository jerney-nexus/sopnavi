<?php
declare(strict_types=1);

namespace Sopnavi\Site\Backend;

use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Toolbar\ToolbarItemInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Page\PageRenderer;

final class ReviewInboxToolbar implements ToolbarItemInterface
{
    public function __construct(
        private readonly ReviewInbox $inbox,
        private readonly UriBuilder $uriBuilder,
        private readonly PageRenderer $pageRenderer,
        private readonly IconFactory $iconFactory,
    ) {}

    public function checkAccess(): bool
    {
        $user = $GLOBALS['BE_USER'];
        return $user instanceof BackendUserAuthentication && $this->inbox->mayAccess($user);
    }

    public function getItem(): string
    {
        $this->pageRenderer->loadJavaScriptModule('@sopnavi/review-inbox.js');
        return '<span class="toolbar-item-icon" aria-hidden="true">'
            . $this->iconFactory->getIcon('actions-envelope', IconSize::SMALL)->render('inline') . '</span>'
            . '<span class="toolbar-item-title">SOPNavi-Benachrichtigungen</span>'
            . '<span id="sopnavi-review-unread" class="badge badge-danger" hidden></span>';
    }

    public function hasDropDown(): bool
    {
        return true;
    }

    public function getDropDown(): string
    {
        $list = htmlspecialchars((string)$this->uriBuilder->buildUriFromRoute('ajax_sopnavi_review_inbox'), ENT_QUOTES);
        $read = htmlspecialchars((string)$this->uriBuilder->buildUriFromRoute('ajax_sopnavi_review_read'), ENT_QUOTES);
        return '<div id="sopnavi-review-inbox" data-list="' . $list . '" data-read="' . $read . '" '
            . 'style="width: 24rem; max-width: 90vw; max-height: 60vh; overflow: auto; padding: 1rem">'
            . '<strong>SOPNavi-Benachrichtigungen</strong>'
            . '<div data-items aria-live="polite">Laden …</div>'
            . '<button type="button" class="btn btn-default" data-more hidden>Weitere laden</button></div>';
    }

    public function getAdditionalAttributes(): array
    {
        return [];
    }

    public function getIndex(): int
    {
        return 55;
    }
}
