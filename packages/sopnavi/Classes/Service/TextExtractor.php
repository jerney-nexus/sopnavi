<?php
declare(strict_types=1);

namespace Sopnavi\Site\Service;

use Symfony\Component\Process\Process;

final class TextExtractor
{
    public const MAX_FILE_BYTES = 10 * 1024 * 1024;
    private const MAX_TEXT_BYTES = 2 * 1024 * 1024;

    public function extract(string $path, string $extension): string
    {
        if (!is_file($path) || !is_readable($path) || filesize($path) > self::MAX_FILE_BYTES) {
            throw new \RuntimeException('Datei ist nicht lesbar oder groesser als 10 MB.');
        }
        $text = match (strtolower($extension)) {
            'txt' => file_get_contents($path),
            'pdf' => $this->pdf($path),
            'docx' => $this->docx($path),
            default => throw new \RuntimeException('Dateiformat wird nicht unterstuetzt.'),
        };
        if (!is_string($text) || strlen($text) > self::MAX_TEXT_BYTES || !mb_check_encoding($text, 'UTF-8')) {
            throw new \RuntimeException('Extrahierter Text ist zu gross oder nicht UTF-8-kodiert.');
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            throw new \RuntimeException('Kein durchsuchbarer Text. Scans benoetigen vorgaengige OCR.');
        }
        return $text;
    }

    private function pdf(string $path): string
    {
        $process = new Process(['/usr/bin/pdftotext', '-enc', 'UTF-8', '-nopgbrk', $path, '-']);
        $process->setTimeout(10);
        $output = '';
        $process->mustRun(static function (string $type, string $buffer) use (&$output): void {
            if ($type === Process::OUT) {
                $output .= $buffer;
                if (strlen($output) > self::MAX_TEXT_BYTES) {
                    throw new \RuntimeException('PDF-Text ueberschreitet 2 MB.');
                }
            }
        });
        return $output;
    }

    private function docx(string $path): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('DOCX-Datei ist kein gueltiges ZIP-Archiv.');
        }
        try {
            if ($zip->numFiles > 1000 || $zip->locateName('word/document.xml') === false) {
                throw new \RuntimeException('DOCX-Struktur ist ungueltig oder zu umfangreich.');
            }
            $text = '';
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name) || !preg_match('~^word/(document|header[0-9]+|footer[0-9]+|footnotes|endnotes)\.xml$~', $name)) {
                    continue;
                }
                $stat = $zip->statIndex($i);
                $total += $stat['size'];
                if ($total > self::MAX_TEXT_BYTES) {
                    throw new \RuntimeException('Entpackter DOCX-Text ueberschreitet 2 MB.');
                }
                $xml = $zip->getFromIndex($i);
                if ($xml === false || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
                    throw new \RuntimeException('DOCX enthaelt unzulaessige XML-Daten.');
                }
                $previous = libxml_use_internal_errors(true);
                try {
                    $document = new \DOMDocument();
                    if (!$document->loadXML($xml, LIBXML_NONET)) {
                        throw new \RuntimeException('DOCX enthaelt fehlerhaftes XML.');
                    }
                    $xpath = new \DOMXPath($document);
                    $namespace = $document->documentElement?->namespaceURI;
                    if (!in_array($namespace, ['http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'http://purl.oclc.org/ooxml/wordprocessingml/main'], true)) {
                        throw new \RuntimeException('DOCX verwendet einen unbekannten XML-Namensraum.');
                    }
                    $xpath->registerNamespace('w', $namespace);
                    foreach ($xpath->query('//w:p') as $paragraph) {
                        $text .= $paragraph->textContent . "\n";
                    }
                } finally {
                    libxml_clear_errors();
                    libxml_use_internal_errors($previous);
                }
            }
            return $text;
        } finally {
            $zip->close();
        }
    }
}
