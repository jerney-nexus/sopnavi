<?php
declare(strict_types=1);

namespace Sopnavi\Site\Service;

use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Site\Entity\Site;

final class Navigation
{
    private array $trees = [];

    public function __construct(private readonly PageRepository $pages) {}

    public function tree(Site $site): array
    {
        return $this->trees[$site->getIdentifier()] ??= $this->branch($site->getRootPageId(), $site);
    }

    public function menu(Site $site): array
    {
        return $this->visibleMenu($this->tree($site));
    }

    public function path(int $page, Site $site): ?array
    {
        $root = [['uid' => $site->getRootPageId(), 'title' => 'Bibliothek', 'url' => (string)$site->getBase()]];
        if ($page === 0 || $page === $site->getRootPageId()) {
            return $root;
        }
        $path = $this->find($page, $this->tree($site));
        return $path === null ? null : array_merge($root, $path);
    }

    public function children(int $page, Site $site): array
    {
        if ($page === $site->getRootPageId()) {
            return $this->menu($site);
        }
        $path = $this->find($page, $this->tree($site));
        return $path === null ? [] : $this->visibleMenu($path[array_key_last($path)]['children']);
    }

    public function contains(int $section, int $page, Site $site): bool
    {
        $path = $this->path($section, $site);
        return $path !== null && in_array($page, array_column($path, 'uid'), true);
    }

    private function branch(int $parent, Site $site): array
    {
        $items = [];
        foreach ($this->pages->getMenu($parent) as $page) {
            if ((int)$page['doktype'] !== 1 || (int)$page['uid'] === (int)$site->getConfiguration()['sopnavi']['loginPageId']) {
                continue;
            }
            $uid = (int)$page['uid'];
            $items[] = [
                'uid' => $uid,
                'title' => $page['nav_title'] ?: $page['title'],
                'url' => (string)$site->getRouter()->generateUri($uid),
                'navigationHidden' => (bool)$page['nav_hide'],
                'children' => $this->branch($uid, $site),
            ];
        }
        return $items;
    }

    private function visibleMenu(array $items): array
    {
        $visible = [];
        foreach ($items as $item) {
            if (!$item['navigationHidden']) {
                $item['children'] = $this->visibleMenu($item['children']);
                $visible[] = $item;
            }
        }
        return $visible;
    }

    private function find(int $page, array $items): ?array
    {
        foreach ($items as $item) {
            if ($item['uid'] === $page) {
                return [$item];
            }
            $path = $this->find($page, $item['children']);
            if ($path !== null) {
                return array_merge([$item], $path);
            }
        }
        return null;
    }
}
