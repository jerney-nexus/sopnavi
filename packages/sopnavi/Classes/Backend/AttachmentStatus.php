<?php
declare(strict_types=1);

namespace Sopnavi\Site\Backend;

use Sopnavi\Site\Service\AttachmentText;
use TYPO3\CMS\Backend\Form\Element\AbstractFormElement;
use TYPO3\CMS\Core\Resource\FileRepository;

final class AttachmentStatus extends AbstractFormElement
{
    public function __construct(private readonly FileRepository $files, private readonly AttachmentText $text) {}

    public function render(): array
    {
        $result = $this->initializeResultArray();
        $uid = $this->data['databaseRow']['uid'] ?? 0;
        if ($this->data['command'] === 'new' || !is_numeric($uid) || (int)$uid < 1) {
            $result['html'] = $this->wrapWithFieldsetAndLegend('<p>Nach dem Speichern werden die Anhänge geprüft.</p>');
            return $result;
        }
        $references = $this->files->findByRelation('tx_sopnavi_domain_model_document', 'attachments', (int)$uid);
        $html = $references === [] ? '<p>Keine gespeicherten Anhänge vorhanden.</p>' : '<ul>';
        foreach ($references as $reference) {
            try {
                $this->text->read($reference->getOriginalFile());
                $message = 'Volltext verfügbar';
            } catch (\RuntimeException $exception) {
                $message = 'FEHLER: ' . $exception->getMessage();
            }
            $html .= '<li>' . htmlspecialchars($reference->getName() . ': ' . $message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</li>';
        }
        if ($references !== []) {
            $html .= '</ul>';
        }
        $html .= '<p>Vor der Freigabe speichern und diese Prüfung erneut öffnen. Dateien dürfen nicht nachträglich ersetzt werden.</p>';
        $result['html'] = $this->wrapWithFieldsetAndLegend($html);
        return $result;
    }
}
