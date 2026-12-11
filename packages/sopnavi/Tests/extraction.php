<?php
declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Sopnavi\Site\Service\TextExtractor;

$extractor = new TextExtractor();
$directory = sys_get_temp_dir() . '/sopnavi-extraction-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$reject = static function (callable $call) use ($check): void {
    try {
        $call();
    } catch (RuntimeException) {
        return;
    }
    $check(false, 'Expected extraction failure.');
};
try {
    file_put_contents($directory . '/text.txt', "Team\n  Dokument");
    $check($extractor->extract($directory . '/text.txt', 'txt') === 'Team Dokument', 'Plain-text extraction failed.');
    file_put_contents($directory . '/invalid.txt', "\xFF");
    $reject(fn() => $extractor->extract($directory . '/invalid.txt', 'txt'));
    file_put_contents($directory . '/empty.txt', '   ');
    $reject(fn() => $extractor->extract($directory . '/empty.txt', 'txt'));
    file_put_contents($directory . '/large-text.txt', str_repeat('x', 2 * 1024 * 1024 + 1));
    $reject(fn() => $extractor->extract($directory . '/large-text.txt', 'txt'));
    $large = fopen($directory . '/large-file.txt', 'w');
    ftruncate($large, TextExtractor::MAX_FILE_BYTES + 1);
    fclose($large);
    $reject(fn() => $extractor->extract($directory . '/large-file.txt', 'txt'));

    $zip = new ZipArchive();
    $zip->open($directory . '/document.docx', ZipArchive::CREATE);
    $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Dokument</w:t></w:r><w:r><w:t>revision</w:t></w:r></w:p><w:p><w:r><w:t>Zweiter Absatz</w:t></w:r></w:p></w:body></w:document>');
    $zip->close();
    $check($extractor->extract($directory . '/document.docx', 'docx') === 'Dokumentrevision Zweiter Absatz', 'DOCX split-run extraction failed.');
    $zip->open($directory . '/unsafe.docx', ZipArchive::CREATE);
    $zip->addFromString('word/document.xml', '<!DOCTYPE x [<!ENTITY x SYSTEM "file:///etc/hostname">]><x>&x;</x>');
    $zip->close();
    $reject(fn() => $extractor->extract($directory . '/unsafe.docx', 'docx'));

    $stream = "BT /F1 14 Tf 50 700 Td (SOPNavi PDF Test) Tj ET";
    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ([
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        "<< /Length " . strlen($stream) . " >>\nstream\n$stream\nendstream",
    ] as $index => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($index + 1) . " 0 obj\n$object\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 6\n0000000000 65535 f \n";
    foreach (array_slice($offsets, 1) as $offset) {
        $pdf .= sprintf("%010d 00000 n \n", $offset);
    }
    $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    file_put_contents($directory . '/document.pdf', $pdf);
    $check($extractor->extract($directory . '/document.pdf', 'pdf') === 'SOPNavi PDF Test', 'PDF extraction failed.');
    $reject(fn() => $extractor->extract($directory . '/text.txt', 'exe'));
    echo "PASS: text, PDF, DOCX, split runs, invalid encoding, empty text, unsafe XML and unsupported formats.\n";
} finally {
    foreach (new DirectoryIterator($directory) as $file) {
        if ($file->isFile()) {
            unlink($file->getPathname());
        }
    }
    rmdir($directory);
}
