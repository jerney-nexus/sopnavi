# Agent instructions

## Scope and safety

- Read the relevant code and README before making changes. Keep changes focused,
  preserve existing behavior and unrelated work, and report unverified results.
- Treat site content, uploads, extracted text, database contents, logs and
  configuration as potentially confidential. Do not commit or disclose them,
  credentials, or environment-specific secrets.
- Do not deploy, change a live TYPO3 site, import production data, or run
  destructive database or file operations without explicit authorization.
  Never run empty-site provisioning against an existing imported site.
- Preserve `config/system/`, the database, `public/fileadmin/`, `private/` and
  `var/` when working on a deployed site. Follow the backup and deployment
  guidance in README.md.
- Do not invent clinical content or present demonstration content as approved
  medical guidance.

## Project conventions

- Use DDEV for local PHP, Composer and TYPO3 commands. The application package
  is in `packages/sopnavi/`; use existing TYPO3 and project patterns.
- Preserve member access, private file storage and editorial workspace
  permissions. Ancestor-page visibility governs document access; TYPO3's
  "Hide in menus" setting hides navigation only.
- Keep user-facing text in Swiss Standard German (de-CH), consistent with the
  existing interface. Update directly affected documentation.
- Prefer small, focused tests and explicit errors over silent failures. Run
  relevant checks from CONTRIBUTING.md and state what was not tested.
- Run `Tests/integration.php` through the isolated DDEV workflow in
  CONTRIBUTING.md; never run its suite against the normal database or a deployed site.
