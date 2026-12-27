# TranslationQA development

TranslationQA requires PHP 8.4 or newer, MediaWiki master, and
Translate. Follow MediaWiki coding conventions and keep the extension
self-contained.

Run `composer test`, `npm test` and affected PHPUnit
tests before handoff. Use an isolated MediaWiki installation with Translate for
database and maintenance tests. Exercise fresh installation and repeated update
when changing the schema. Generate SQL from the abstract schema with
MediaWiki's `generateSchemaSql` maintenance command.

## Offline milestone

The extension defaults to off. Keep active work
in bounded maintenance commands and use synthetic fixtures for model decisions.
Live transport, spending, save hooks, deployment and notifications are
outside this milestone. Keep administrator review read-only, opt-in and
restricted to synthetic findings. Use the review service for access checks.

- **Discovery** owns delayed revision scans, exact source lookup, eligibility and
  freshness checks. Return typed results for the caller to persist.
- **Context** owns public content extraction, bounded canonical inputs and
  fingerprints. Omit optional context when the visibility of its dependencies
  cannot be verified.
- **Storage and scheduling** own atomic scan progress, idempotent admissions,
  one worker lock, batching by count or encoded size and aggregate counts. Preserve request
  membership and revision dependencies so that restricting an input can purge
  derived explanations across its entire request.

Use synthetic text and revisions in tests. Keep credentials, private fixtures,
source and translation text, raw model exchanges and explanations out of logs
and aggregate reports. Store only the defined operational metadata and
validated decisions.
