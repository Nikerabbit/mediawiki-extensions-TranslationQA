# TranslationQA development

TranslationQA requires PHP 8.4 or newer, MediaWiki master, and Translate.
Follow MediaWiki coding conventions and keep the extension self-contained.

The extension is off by default. Dry-run and live processing are explicit
configuration choices. Keep administrator review opt-in and limit review writes to assessments. Use
synthetic fixtures for tests, and keep credentials and deployment outside the
extension.

- **Discovery** owns delayed revision scans, exact source lookup, eligibility
  and freshness checks. Return typed results for the caller to persist.
- **Context** owns public content extraction, bounded canonical inputs and
  fingerprints. Omit optional context when dependency visibility is unknown.
- **Storage and scheduling** own atomic progress, idempotent admissions,
  worker locking, bounded batching and aggregate counts. Preserve request
  membership and revision dependencies so restrictions can purge derived
  explanations across the request.

Keep credentials, private fixtures, source and translation text, raw model
exchanges and explanations out of logs and aggregate reports. Store only
defined operational metadata and validated decisions.
