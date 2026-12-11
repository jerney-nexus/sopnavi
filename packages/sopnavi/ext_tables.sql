CREATE TABLE tx_sopnavi_domain_model_document (
    title varchar(255) DEFAULT '' NOT NULL,
    document_type varchar(32) DEFAULT 'sop' NOT NULL,
    category varchar(64) DEFAULT 'allgemein' NOT NULL,
    navigation_page int unsigned DEFAULT 0 NOT NULL,
    summary text,
    bodytext mediumtext,
    inline_images int unsigned DEFAULT 0 NOT NULL,
    attachments int unsigned DEFAULT 0 NOT NULL,
    revision_note text,
    last_editor varchar(255) DEFAULT '' NOT NULL,
    last_reviewer varchar(255) DEFAULT '' NOT NULL,
    fe_group varchar(255) DEFAULT '' NOT NULL
);

CREATE TABLE tx_sopnavi_review_notification (
    uid int unsigned NOT NULL auto_increment,
    recipient int unsigned DEFAULT 0 NOT NULL,
    document_uid int unsigned DEFAULT 0 NOT NULL,
    workspace_uid int unsigned DEFAULT 0 NOT NULL,
    document_title varchar(255) DEFAULT '' NOT NULL,
    event_type varchar(16) DEFAULT 'review' NOT NULL,
    comment text,
    created_at int unsigned DEFAULT 0 NOT NULL,
    read_at int unsigned DEFAULT 0 NOT NULL,
    PRIMARY KEY (uid),
    KEY recipient_read (recipient, read_at)
);
