# TranslationQA development

TranslationQA requires PHP 8.4 or newer, MediaWiki master, and Translate.
Follow MediaWiki coding conventions and keep the extension self-contained.

The extension is off by default. Dry-run and live processing are explicit
configuration choices. Keep administrator review opt-in and require explicit
follow-up choices for edits and notifications. Use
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

## Review and ResourceLoader

Keep the queue and finding detail in one admin package. Guard each initializer
against missing markup. Each registered module adds startup metadata on every
page. Keep blocking styles separate for server-rendered controls and avoid
loading admin dependencies in the Translate editor.

With review enabled in live mode, the CSRF-protected `translationqa-assess`
POST accepts a single `followup` and the reviewer's previously displayed
`expected` verdict (or `none`). Supplying the expected verdict rejects stale
assessments and preserves the timestamp, duration and back-translation flag
when the verdict is unchanged. Existing assessment-only calls remain valid.

Call `ReviewQueue::page()` with the current authority on each request. By default it
lists confirmed candidates. Separate views cover screening findings
awaiting confirmation, source issues and low-severity findings. Each row
represents one translation revision. Filters match exact target language
codes and group IDs. A page inspects at most ten items in descending
admission order. Use the returned `next` cursor even on an empty page
because visibility and freshness checks can hide every row in a slice.

A disabled or unauthorized query returns null. A visible item requires
current public and reviewer access to every original revision across both
requests, including neighbouring inputs. The service rechecks eligibility,
source and translation revisions, documentation and model input fingerprints.
The list returns metadata and verdicts only. A direct `detail()` lookup checks
the same access and freshness conditions and rechecks every neighbouring input
in both requests before returning the validated context and stored decisions.
A stale neighbour can therefore make a listed finding unavailable. Never share
or cache results across viewers. Reading review pages does not change decisions.

## Development checks

Run from the root of the isolated wiki with core development dependencies installed.

```sh
composer install --working-dir extensions/TranslationQA --prefer-dist --no-progress
composer --working-dir extensions/TranslationQA validate --strict
composer --working-dir extensions/TranslationQA test
composer --working-dir extensions/TranslationQA phan
composer phpunit -- extensions/TranslationQA/tests/phpunit
```

For Wikimedia ESLint and Banana message checks, run the following in the extension directory.

```sh
npm ci --ignore-scripts
npm test
```

The [CI workflow](.github/workflows/qa.yml) checks installation, repeated
updates, disabled commands and dry-run persistence on SQLite and MariaDB.
After changing abstract schemas, regenerate SQL from the MediaWiki root.

```sh
for schema in extensions/TranslationQA/sql/tqa_*.json; do
    php maintenance/run.php generateSchemaSql --type=all --json "$schema" || break
done
```

Test the transport with `python3 -B -m unittest discover -s tests/fixtures/transport`.
Run the TranslationQA component of Special:JavaScriptTest for browser tests.
