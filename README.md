# TranslationQA

TranslationQA is an optional MediaWiki extension for identifying clear semantic
or functional errors in software translations. It prioritizes precision and
keeps source defects separate from translation findings.

**Offline development.** The extension provides discovery and context services,
a storage schema and CLI entry points. The worker does not yet run the services.
There is no production provider or user interface. The extension sends no data
to models, changes no translations and contacts no contributors.

## Installation for development

Use a disposable checkout of MediaWiki master with PHP 8.4 or newer.
Install matching versions of UniversalLanguageSelector and Translate, including
Translate's Composer dependencies. Check out this repository as
`extensions/TranslationQA`. Load the extensions in LocalSettings.php:

```php
wfLoadExtension( 'UniversalLanguageSelector' );
wfLoadExtension( 'Translate' );
wfLoadExtension( 'TranslationQA' );
```

From the MediaWiki root, install the six extension tables and check both commands.

```sh
php maintenance/run.php update --quick
php maintenance/run.php TranslationQA:Worker
php maintenance/run.php TranslationQA:Report
```

Both commands return `{"mode":"off","status":"disabled"}` by default.
Until discovery and scheduling are integrated, the dry-run worker exits
with a nonzero status and reports `not-implemented`.
The report reads the persistent dry-run scan ID and examined row count,
or returns `no-run`. Unsupported modes and invalid limits fail closed.

| Setting | Default | Meaning |
| --- | --- | --- |
| `$wgTranslationQAMode` | `'off'` | Only off and dry-run are recognized |
| `$wgTranslationQASettleSeconds` | 300 | Wait after the latest edit |
| `$wgTranslationQABatchSize` | 10 | One to ten messages per model request |

All public message groups are in scope. The planned worker scans only settled
edits that are still current. Each stage waits for a full request. A request
is full at the configured count or when the next item would exceed 65,536
bytes including instructions, schema and JSON escaping. Leave that item for
the next request. Skip and count an item that cannot fit alone. A partial
queue can wait indefinitely. Recheck eligibility before dispatch.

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

The [CI workflow](.github/workflows/qa.yml) also checks installation, repeated
updates and disabled commands. After changing abstract schemas, regenerate SQL from the MediaWiki root.

```sh
for schema in extensions/TranslationQA/sql/tqa_*.json; do
    php maintenance/run.php generateSchemaSql --type=all --json "$schema" || break
done
```

## Component boundaries and remaining work

- **B — Discovery** is available as `TranslationQA.Discovery`. It scans settled
  revisions, requires an exact source revision tag and rechecks the latest
  revision even when a subsequent edit has no tag. It also checks the
  visibility of original request dependencies, including neighboring items.
- **C — Context** is available as `TranslationQA.Context`. Its `prepare()` method
  returns a `PreparedContext` or an `Exclusion` with a reason code. It reads
  current public main-slot text and preserves both source and translation
  exactly, excluding either over 4,096 bytes. Revision IDs, omission codes
  and fingerprints stay local. Only `ModelInput` fields and request-local
  IDs enter a request.

  When Translate documentation is enabled, the service parses wikitext without
  invoking parser functions or arbitrary tag handlers. It expands simple local
  templates with positional and named arguments, skips Identical and Related,
  and quotes public, non-fuzzy target translations for supported `msg` and
  `msg-mw` references. Missing references contribute no fallback text.

  Raw documentation and individual templates are limited to 16,384 bytes.
  Expansion stops at 65,536 bytes, 12 levels, 64 template or argument nodes
  or 4,096 visited nodes. Unsafe dependencies, unsupported constructs or a
  cleaned result over 2,048 bytes cause the service to omit the documentation
  and record a reason. Missing or disabled documentation is normal.
- **D — Storage and scheduling** owns `src/Storage/` and `src/Scheduling/`.
  Use a single worker lock and one cursor per mode. Persist progress and
  admissions atomically. Call `ModelRequest::nextFull()` per stage and consume
  only the returned prefix. Store model and versions per request, fingerprints
  per member and verdicts per decision. Confirmation uses the saved verdict
  and severity even if the explanation was too long to store.
- **E — Integration** connects these services to the commands. Test restart,
  stale revisions, restrictions and failure recovery before any live work.

The test-only provider replays synthetic results. Only high translation issues
advance to independent confirmation. A second high translation issue produces
a private review candidate. Keep both judgments and their versions separately.
Treat reasons as untrusted plain text. Retain evaluation history indefinitely,
remove superseded work from active review and check public visibility before
showing results to administrators. On discovering a deleted or suppressed
input, hide the report and purge explanations for its request. Never
archive raw prompts or responses. Schema tests demonstrate the required
relationships. Production cleanup and administration are still pending.

## Future OpenRouter service

Keep networking outside MediaWiki. The planned transport runs as a separate
identity in a locked-down service or container. It reads approved queries and
returns bounded responses through private one-way channels. It has no wiki
database, repository or configuration access. Only the transport side may
reach OpenRouter through a fixed HTTPS gateway. MediaWiki owns scheduling,
spend reservations, validation and cleanup. Treat every response as untrusted.

Transport, spending controls, administrator review are
later milestones. No API credentials are required.

Licensed under GPL-2.0-or-later. See [COPYING](COPYING).
