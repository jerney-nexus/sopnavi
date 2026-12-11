<?php
declare(strict_types=1);

return [
    'ctrl' => [
        'title' => 'SOPNavi: Dokumente',
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'versioningWS' => true,
        'enablecolumns' => ['disabled' => 'hidden', 'starttime' => 'starttime', 'endtime' => 'endtime', 'fe_group' => 'fe_group'],
        'typeicon_classes' => ['default' => 'mimetypes-text'],
        'searchFields' => 'title,summary,bodytext',
    ],
    'types' => [
        '0' => [
            'showitem' => 'title,slug,navigation_page,document_type,category,summary,bodytext,inline_images,attachments,revision_note,attachment_status,--div--;Zugriff,hidden,starttime,endtime,fe_group',
        ],
    ],
    'columns' => [
        'tstamp' => ['config' => ['type' => 'passthrough']],
        'last_editor' => ['config' => ['type' => 'passthrough']],
        'last_reviewer' => ['config' => ['type' => 'passthrough']],
        'title' => ['label' => 'Titel', 'config' => ['type' => 'input', 'required' => true, 'max' => 255]],
        'slug' => [
            'label' => 'URL-Name',
            'config' => [
                'type' => 'slug',
                'generatorOptions' => ['fields' => ['title'], 'replacements' => ['/' => '-']],
                'fallbackCharacter' => '-',
                'eval' => 'uniqueInSite',
            ],
        ],
        'navigation_page' => [
            'label' => 'Navigationsbereich',
            'description' => 'Leer: nur in der Bibliothek. Unterbereiche werden auf ihren übergeordneten Seiten mit angezeigt.',
            'config' => [
                'type' => 'select', 'renderType' => 'selectTree',
                'foreign_table' => 'pages',
                'foreign_table_where' => 'AND {#pages}.{#doktype}=1 AND {#pages}.{#nav_hide}=0',
                'items' => [['label' => 'Bibliothek', 'value' => 0]],
                'maxitems' => 1,
                'treeConfig' => ['parentField' => 'pid', 'startingPoints' => '1', 'appearance' => ['expandAll' => false]],
                'default' => 0,
            ],
        ],
        'document_type' => [
            'label' => 'Dokumenttyp',
            'config' => ['type' => 'select', 'renderType' => 'selectSingle', 'items' => [
                ['label' => 'SOP', 'value' => 'sop'],
                ['label' => 'Leitlinie', 'value' => 'guideline'],
                ['label' => 'Checkliste', 'value' => 'checklist'],
                ['label' => 'Information', 'value' => 'information'],
            ]],
        ],
        'category' => [
            'label' => 'Themenbereich',
            'config' => ['type' => 'select', 'renderType' => 'selectSingle', 'items' => [
                ['label' => 'Allgemein', 'value' => 'allgemein'],
                ['label' => 'Perioperatives Management', 'value' => 'perioperativ'],
                ['label' => 'Atemweg', 'value' => 'atemweg'],
                ['label' => 'Regionalanästhesie', 'value' => 'regional'],
                ['label' => 'Notfallsituationen', 'value' => 'notfall'],
                ['label' => 'Monitoring', 'value' => 'monitoring'],
            ]],
        ],
        'summary' => ['label' => 'Kurzbeschreibung', 'config' => ['type' => 'text', 'rows' => 3]],
        'bodytext' => ['label' => 'Inhalt', 'config' => ['type' => 'text', 'enableRichtext' => true, 'richtextConfiguration' => 'sopnavi']],
        'inline_images' => [
            'label' => 'Geschützte Bilder im Inhalt',
            'description' => 'Nur den privaten SOPNavi-Speicher verwenden. Referenzierte Bilder nicht ersetzen.',
            'config' => ['type' => 'file', 'allowed' => 'png,jpg,jpeg,gif', 'maxitems' => 100],
        ],
        'attachments' => [
            'label' => 'Geschützte Anhänge',
            'description' => 'Nur den privaten SOPNavi-Speicher verwenden. Neue Revisionen als neue Datei hochladen; bestehende Dateien nicht ersetzen.',
            'config' => ['type' => 'file', 'allowed' => 'pdf,docx,txt', 'maxitems' => 20],
        ],
        'revision_note' => ['label' => 'Änderungsnotiz (intern)', 'config' => ['type' => 'text', 'rows' => 3]],
        'attachment_status' => [
            'label' => 'Volltextprüfung',
            'config' => ['type' => 'user', 'renderType' => 'sopnaviAttachmentStatus'],
        ],
        'hidden' => ['label' => 'Verborgen', 'config' => ['type' => 'check', 'renderType' => 'checkboxToggle']],
        'starttime' => ['label' => 'Veröffentlichen ab', 'config' => ['type' => 'datetime']],
        'endtime' => ['label' => 'Ausblenden ab', 'config' => ['type' => 'datetime']],
        'fe_group' => [
            'label' => 'Zusätzliche Benutzergruppen',
            'config' => ['type' => 'select', 'renderType' => 'selectMultipleSideBySide', 'foreign_table' => 'fe_groups'],
        ],
    ],
];
