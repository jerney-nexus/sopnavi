<?php
declare(strict_types=1);

$root = dirname(__DIR__);
foreach (['public/_assets', 'public/_assets_install'] as $relative) {
    $directory = $root . '/' . $relative;
    if (!is_dir($directory)) {
        continue;
    }
    if (is_link($directory)) {
        throw new RuntimeException('Refusing to modify a symlinked asset directory.');
    }
    foreach (new DirectoryIterator($directory) as $entry) {
        if ($entry->isLink() && preg_match('/^[a-f0-9]{16,64}$/D', $entry->getFilename())) {
            if (!unlink($entry->getPathname())) {
                throw new RuntimeException('Could not remove generated asset link: ' . $entry->getFilename());
            }
            echo 'Removed generated asset link: ' . $relative . '/' . $entry->getFilename() . PHP_EOL;
        }
    }
}
