<?php
declare(strict_types=1);

namespace Sopnavi\Site\Service;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final readonly class AttachmentText
{
    public function __construct(private TextExtractor $extractor) {}

    public function read(FileInterface $file): string
    {
        if ($file->getStorage()->isPublic()) {
            throw new \RuntimeException('Anhang liegt in einem oeffentlichen Speicher. Bitte in den privaten SOPNavi-Speicher verschieben.');
        }
        if ($file->getSize() > TextExtractor::MAX_FILE_BYTES) {
            throw new \RuntimeException('Anhang ist groesser als 10 MB.');
        }
        $path = $file->getForLocalProcessing(false);
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new \RuntimeException('Anhang konnte nicht gelesen werden.');
        }
        $directory = Environment::getVarPath() . '/sopnavi-text';
        GeneralUtility::mkdir_deep($directory);
        $cache = $directory . '/v1-' . $file->getExtension() . '-' . $hash . '.txt';
        if (is_file($cache)) {
            $text = file_get_contents($cache);
            if ($text === false) {
                throw new \RuntimeException('Volltext-Cache konnte nicht gelesen werden.');
            }
            return $text;
        }
        $text = $this->extractor->extract($path, $file->getExtension());
        $temporary = tempnam($directory, 'extract-');
        if ($temporary === false) {
            throw new \RuntimeException('Volltext-Cache konnte nicht angelegt werden.');
        }
        try {
            if (file_put_contents($temporary, $text) === false || !rename($temporary, $cache)) {
                throw new \RuntimeException('Volltext-Cache konnte nicht gespeichert werden.');
            }
            chmod($cache, 0600);
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        return $text;
    }
}
