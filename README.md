# SOPNavi

Private TYPO3 14.3 publication framework for an anaesthesiology team.
The interface uses Swiss Standard German (de-CH). No clinical content is
included or approved by this software. The optional demonstration article is
original, explicitly non-clinical content.

Copyright (c) 2026 Jerney Nexus. This project is licensed under the GNU General
Public License, version 2 or (at your option) any later version; see [LICENSE](LICENSE).
For local development and tests, see [CONTRIBUTING.md](CONTRIBUTING.md).

## Application

- Administrator-managed individual frontend accounts, restricted to the
  **SOPNavi Team** group. Backend editorial accounts are separate.
- Versioned SOP, guideline, checklist and information records, with categories,
  rich text, summaries, internal revision notes and attachments.
- Article details show the last editor and publishing reviewer of each version.
  Existing versions without recorded contributors show “Nicht bekannt”; a reviewer
  who publishes their own edits appears in both roles.
- Native TYPO3 Workspaces submission, return for revision and explicit reviewer
  publication. Reviewers may publish their own edits; neither editorial group
  may edit Live directly.
- Private downloads from storage outside the document root.
- Cascading topic menus, nested section pages, article breadcrumbs and readable
  URLs, with keyboard and touch support. The website header stays visible while
  scrolling.
- The frontend follows the system's light or dark appearance by default. The
  **Darstellung** selector can override this per browser or return to **System**.
  Article content remains on a light reading surface to preserve its formatting.
- Search over authorised document titles, summaries, body text, attachment names
  and PDF/DOCX/UTF-8 text contents. No external document processing or search
  service is used.

## Installation and deployment

Preserve the deployed `config/system/` files, database, `public/fileadmin/`,
`config/sites/main/config.yaml`, its local TypoScript files, `private/` and
`var/`. Never commit credentials, uploaded files or extracted text. The site
package is in `packages/sopnavi/`; dependencies are locked at the application
root. PHP needs DOM, mbstring and ZIP, and `/usr/bin/pdftotext` must be
available. There is no resident worker or frontend build requirement.

### Site configuration

For a fresh installation, copy `config/sites/main/config.yaml.example` to
`config/sites/main/config.yaml` only if no site configuration exists. Set its
`base` to the environment's URL. The baseline includes the default site set,
title, language and SOPNavi document route. Fresh-site provisioning creates the
environment-specific page/group IDs and `constants.typoscript` and
`setup.typoscript`. It requires site `main` with root page 1.

Existing site configurations are not replaced or automatically synchronized.
When the baseline changes, back up the site configuration and database, review
the differences and deliberately reconcile them with each environment's active
configuration. Preserve its base URL, root page, `sopnavi` IDs, other settings
and custom route enhancers. Do not copy the example over an existing site.
For an imported site, restore the matching site TypoScript files from backup or
reconstruct their IDs from that database; do not run empty-site provisioning.
After making changes, flush TYPO3 caches, run `site:validate`, and verify login,
navigation, article URLs and private downloads before reopening the site.

### Deployment

1. Make a private file and database backup before changing a deployed site.
   Verify checksums and test restoration in an isolated compatible environment.
2. Deploy tracked application files, including `config/sites/main/config.yaml.example`,
   without deleting persistent paths or overwriting environment-specific
   configuration. Reconcile baseline changes separately as described above.
3. Run `php scripts/prepare-assets.php`, then
   `composer install --no-dev --no-interaction`.
   The site package explicitly uses TYPO3's `mirror` asset-publishing strategy to
   match the installation's existing copied assets. The preparation script only
   removes generated, hash-named asset symlinks so they can be republished as
   copies; it never deletes source files or existing copied asset directories.
4. Run `vendor/bin/typo3 cache:flush`, then `vendor/bin/typo3 extension:setup`.
   Flush first when deploying new commands or TCA fields so schema setup uses the
   refreshed container and table definitions.
5. Apply only the migrations required for this deployment. The empty-site
   provisioning commands below are not routine updates.
6. Run `vendor/bin/typo3 cache:flush` and `vendor/bin/typo3 site:validate`.
7. Check the login, anonymous redirects and direct private-file denial over HTTPS,
   then test with dedicated member, editor and reviewer accounts.

### Fresh-site provisioning

After installing TYPO3, creating site `main` with root page 1 and completing
deployment steps 1–4, run:

```sh
vendor/bin/typo3 sopnavi:configure --apply
vendor/bin/typo3 sopnavi:page-content --apply
vendor/bin/typo3 language:update de
vendor/bin/typo3 cache:flush
vendor/bin/typo3 site:validate
```

The configure command creates the empty framework, including pages, private
storage, groups and the staging workspace; it grants no personal accounts.
It owns the site's language, dependencies, SOPNavi groups, root-page access and
site-level TypoScript. Do not run it against an existing imported site. Add
the topic hierarchy separately as described below, then complete the deployment
checks.

## Hierarchical navigation and article URLs

After backing up an existing installation, deploying the package and refreshing
its container/schema, run:

```sh
vendor/bin/typo3 sopnavi:navigation --apply --no-interaction
vendor/bin/typo3 sopnavi:page-content --apply --no-interaction
vendor/bin/typo3 cache:flush
vendor/bin/typo3 asset:publish
vendor/bin/typo3 site:validate
```

Add `--with-demo` only if a demonstration is wanted. The optional example is
created in Staging and explicitly published using
native Workspaces. Rerunning the command does not create duplicate topics or
overwrite an existing demo. It restores the seeded topics' ordering and owns
the `SopnaviDocuments` route enhancer, while preserving accounts and other
document contents.

The navigation seed creates empty topic placeholders, not medical articles.

Administrators maintain the topic hierarchy as normal TYPO3 pages, each with
the SOPNavi library content element. Keep them restricted to SOPNavi Team.
Editorial roles remain unable to change the page tree or edit Live.
Editors continue to store records in **SOPNavi Dokumente**, select their
**Navigationsbereich** and set a unique **URL-Name**. A blank navigation
assignment keeps a record in the root library. Existing records without URL
names retain their query-string links until an editor supplies a URL name.

Section listings and searches include authorised articles in that section and
its descendants; the root library searches across sections. Hidden, scheduled
or group-restricted topic ancestors remove their articles from search, detail
and downloads. TYPO3's separate **Hide in menus** setting only hides menu
entries; it does not revoke otherwise valid article access.

The original, non-clinical example is available to members at
`/home/demo-artikelaufbau-und-navigation` when explicitly provisioned.

## Accounts and access

In the TYPO3 backend, an administrator creates **Website Users** in the
**SOPNavi Konten** folder, enables the account, sets a strong password and assigns
**SOPNavi Team**. Deliver credentials through the team's approved secure channel;
do not place them in issues, logs or this repository. Disable an account to revoke
access. For forgotten passwords, an administrator resets the password through
the backend and communicates it securely. No public registration is provided.
The account page shows populated profile fields and images to the account owner.
Profile images support PNG, JPEG, GIF, WebP and AVIF; use private file storage
for images that must not be publicly accessible.

Assign backend users **SOPNavi Staging Editors** or **SOPNavi Staging Reviewers**,
not administrator privileges. Additional groups and user TSconfig are additive:
check effective permissions before adding any. Administrators retain TYPO3's
unrestricted access and can bypass editorial protections.

All frontend content except the login page requires Team membership. Preview
also requires a real backend editorial login with access to that workspace;
shared preview tokens alone are insufficient. The browser must therefore be
logged into both the frontend and backend for editorial preview.
If enabled, the MCP endpoint uses separate token authentication and does not
grant anonymous library access.

## Editable website text

Administrators edit normal **Page Content** records in the **Layout** module,
in the **Live** workspace:

- **SOPNavi** start page: introduction and editorial notice.
- Topic pages: their own introduction; the notice inherits from the start page
  unless local content is added to its notice area.
- **Anmelden**: introduction, login instructions, access/password help and the
  slogan shown after login, plus the shared global header and footer. Shared
  public content lives here so anonymous visitors do not need access to the
  protected start page.

The native backend layouts select matching PAGEVIEW frontend templates.
[Content Blocks](https://docs.typo3.org/p/friendsoftypo3/content-blocks/main/en-us/)
provides three dedicated content types in the **New Content Element** wizard,
each with a purpose-built editing form and backend preview:

- **SOPNavi Einleitung**: **Titel**, **Hervorgehobene Titelzeile**, **Beschreibung**.
- **SOPNavi Slogan**: a short introductory or account slogan.
- **SOPNavi Redaktioneller Hinweis**: **Titel des Hinweises** and **Hinweistext**.

These are real content types, not layout variants of Regular Text. They reuse
TYPO3's existing content fields; no separate content storage is introduced.
Plain copy such as login help and footer text remains ordinary rich-text content.
Other native content types also work in the content areas. Sorting,
hiding and scheduling use normal TYPO3 controls. Introductions/notices appear
on listings, not on article-detail views. To suppress an inherited notice,
use a local empty text element (hiding it allows inheritance again).

After a verified backup and package deployment, run
`vendor/bin/typo3 sopnavi:page-content --apply` once, including after provisioning
new topic pages. This narrow migration fills only empty editorial areas, preserves
existing and hidden records and refuses unrelated page layouts. Legacy SOPNavi
Text/layout variants 100–102 in the editorial areas are converted in place to
the corresponding Content Blocks, preserving UIDs, wording and access controls.
Reruns do not duplicate or overwrite content, but deliberately fill areas with
no records. The migration transfers saved `sopnavi.editorial.*` values
(including blank values) and removes only those retired Site Settings; unrelated
settings remain unchanged.

For a manually added topic page, select **SOPNavi Bereich** as its backend layout
in page properties, add the SOPNavi library element to **Dokumentenbibliothek**
and SOPNavi Content Blocks to **Einleitung**. Keep the page restricted to
**SOPNavi Team**.

These are administrator-only website changes, not article drafts. Login and
global header/footer content are publicly visible: do not include confidential
information. Functional labels, system messages, the SOPNavi brand and TYPO3
attribution remain part of the UI. Article Editor/Reviewer permissions and the
publication process are unchanged.

## Editorial procedure

1. Select **SOPNavi Staging**, then **Content > Records**, folder
   **SOPNavi Dokumente**. Create or edit a SOPNavi document.
2. Add attachments and content images only from **SOPNavi Privat**. Upload revisions as new files,
   never replace existing bytes. Ordinary editorial roles cannot overwrite,
   replace, move, rename or delete files, so an upload cannot silently change a
   previously published revision.
3. Save and preview the actual document while signed in as a member. Verify
   attachment search and resolve every extraction error before submitting.
   Imported content images appear as HTML objects in the editor; verify them in
   the authenticated frontend preview and retain their related image records.
   The **Volltextprüfung** panel checks the saved attachment revisions; save
   and reopen the document after changing attachments.
4. In **Publish**, select **SOPNavi Dokumente** and use the arrow on the document
   row to send it to **Ready to publish**. Confirm the stage dialog. This is the
   review queue, not publication; include related records when applicable.
5. A reviewer inspects the content and attachments, uses the left arrow to return
   it to **Editing** with a comment when changes are needed, or uses the right
   arrow on the approved record to publish it and its dependent references.
   Select notification recipients and optionally add a comment in the dialog.
   Reviewers can also directly publish an Editing-stage record using the publish
   button and its confirmation; this skips review and does not send publication
   notifications. Reviewers may perform these steps on their own changes.

Submitting a document to **Ready to publish** creates a personal backend
notification for each active owner of **SOPNavi Staging** and sends a workspace
email to their configured addresses. Publishing also creates backend
notifications for the backend users selected in the publication dialog.
Returning an article also creates backend notifications for the backend users
selected in the return dialog.
Additional email addresses without a selected backend user receive email only.
Recipients can open the envelope in the backend toolbar to view comments and
follow the link, or mark notifications as read. Review links open the Publish
overview for the document folder, as do return links; select **SOPNavi Staging** if another
workspace is active. Publication links open the article in a new tab. Returning
a document and submitting it again creates another notification.

Administrators must enable workspace stage-change notifications, provide valid
email addresses for every reviewer, configure a valid default sender and a
working mail transport, and verify actual delivery. Missing reviewer addresses
and disabled workspace notifications are logged. Native Workspaces comments
and queues remain the source of truth; do not rely on email or the inbox as
proof that a submission was received. Inbox entries contain document titles and
comments and remain accessible to their recipients even if workspace access is
later removed. Article links remain subject to normal TYPO3 permissions.

The page-version action is available only to users with access to TYPO3's page
module. The relations expander appears only when a document has related workspace
versions. SOPNavi attachment and image revisions are shown only when the user
can read the underlying file; viewing them does not grant file overwrite access.
Existing live references do not necessarily appear there.

Readers see only the current authorised published version. **Stand dieser
Fassung** is the modification date carried by that version, not a separately
audited clinical review or publication date. Backend History contains changes
and internal revision notes. To restore content, review a historical revision,
restore the intended fields into a new staging change, inspect its attachments,
and publish it through the same review process. Keep original files while
historical references or backups still need them.

## Search and file limits

Search uses an AND match of case-insensitive terms. It filters authorised current
records first, then reads private cached extraction results; unpublished,
deleted, scheduled or group-restricted records cannot be discovered through a
stale global search index. The first 50 results are shown with an explicit count
and refinement message. Queries are limited to 200 characters; malformed input
and unknown categories are rejected. Category options come from the document TCA.

Extraction accepts searchable PDF, DOCX (body, headers, footers, footnotes and
endnotes), and UTF-8 plain text. Scans require prior OCR and are not processed.
Limits are 10 MB per input, 2 MB extracted/XML text, 1,000 DOCX ZIP entries and
10 seconds per PDF extraction. DOCX external XML entities are rejected.
Search reports incomplete extraction explicitly and logs the affected document
and file IDs.

Text is cached under `var/sopnavi-text/`, outside the public directory, by file
content hash and format. The first uncached search or backend validation performs
extraction. This simple approach targets a small internal library; measure
latency before growing it into a large document repository. Discarding obsolete
private extraction-cache files is safe; the next access regenerates them.
Confidential files, extracted text and database backups must share the team's
retention and access policies. No uploaded patient-identifiable data is needed.

## Recovery

During maintenance, restore the matching database dump, code, Composer lock and
persistent files from the same verified backup. Keep backups outside the public
root with restricted permissions. Restore configuration secrets only on the
server. Run the matching Composer install and flush TYPO3 caches after restoring.
Verify anonymous/member access, private downloads and workflow before reopening.
Do not restore an old database over new publications without an explicit decision
about the intervening changes.

Test disaster recovery in an isolated, compatible environment before relying on
a backup.

## Dependency maintenance

Run `composer audit` and address applicable advisories before publishing
confidential clinical material and during ongoing maintenance.
