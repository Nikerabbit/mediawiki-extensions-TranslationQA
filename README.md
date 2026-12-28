# TranslationQA

TranslationQA is an optional MediaWiki extension for identifying clear semantic
or functional errors in software translations. It prioritizes precision and
keeps source defects separate from translation findings.

**Off by default.** Dry-run mode discovers settled edits, prepares public
translation context and records request groups locally. Live mode sends
screening requests through an isolated gateway. Neither mode changes
translations or contacts contributors.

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

From the MediaWiki root, install the extension tables and check both commands.

```sh
php maintenance/run.php update --quick
php maintenance/run.php TranslationQA:Worker
php maintenance/run.php TranslationQA:Report
```

Both commands return `{"mode":"off","status":"disabled"}` by default.
To enable dry-run processing, set the following in LocalSettings.php.

```php
$wgTranslationQAMode = 'dry-run';
```

Modes `collect` and `live` share a queue. Both discover edits, poll outstanding
batches and clean up completed work. Only `live` submits new batches. Switching
back to `collect` takes effect on the next invocation. Work accumulated during
collection is eligible for submission when live processing resumes.

The worker resumes its saved window after interruption or off mode. Switching
to `off` stops processing. The report is read-only and returns
`no-run` before the first tick. A busy worker, invalid configuration or
processing failure returns a nonzero exit status. Retry a failed tick after
checking its operation and reason codes. Database failures and excessive
or unknown replica lag stop processing. Discovery retries individual read
failures only while the revision remains inside the overlap. The worker
preserves an unfinished window and resumes the ready queue.

| Setting | Default | Meaning |
| --- | --- | --- |
| `$wgTranslationQAMode` | `'off'` | Choose `off`, `dry-run`, `collect` or `live` |
| `$wgTranslationQAScreeningModel` | `''` | Exact provider/model ID required for live screening |
| `$wgTranslationQAReviewEnabled` | false | Enable the restricted administrator queue |
| `$wgTranslationQASettleSeconds` | 900 | Wait 15 minutes after the latest edit by default |
| `$wgTranslationQABatchSize` | 10 | One to ten messages per model request |

All public message groups are in scope. Discovery stores the original group
ID up to 512 bytes. It skips unrepresentable group IDs and language codes
with an exclusion reason so later edits can still be processed.

The worker scans only settled edits that are still current. Each stage waits
for a full request. A request is full at the configured count or when the
next item would exceed 65,536 bytes including instructions, schema and JSON
escaping. Leave that item for the next request. Skip and count an item that
cannot fit alone. A partial queue can wait indefinitely. Recheck eligibility
before dispatch.

## Operational reporting

The report's `operational` section gives snapshot aggregates per stage.
`pending` includes both `due` and `deferred` items. `oldestDueSeconds` is
the age of the oldest due timestamp, or null when none is due. Request
outcomes count each request once. A restriction overrides its stored outcome.
Unknown outcomes are combined as `other`. The legacy `oldestReadySeconds`
includes future deadlines. Use `oldestDueSeconds` for due work.
Outstanding age covers unrestricted awaiting requests from reservation.
Request fill is measured in items per request, including requests with no
members. `currentBatch` counts requests with the one currently known provider
batch ID out of 50, including terminal and restricted requests pending cleanup.
It is null when no batch is known, after cleanup, or if multiple batch IDs
are present. Historical batch counts are unavailable.

`localObservedElapsedSeconds` measures reservation to the last decision,
including time waiting for the local worker. It selects at most the 500 most
recent valid, correlated, unrestricted requests with members per stage,
counting each complete request once. Incomplete requests and negative elapsed
times are excluded after selection, so fewer than 500 samples may contribute.
Mean and maximum are null without samples. These database snapshots may change
during a report or lag on a replica.

For synthetic fixture scans only, with dry-run enabled and the fixture gate set, run

```sh
TQA_SYNTHETIC=1 php maintenance/run.php TranslationQA:Report --fixture
```

Fixture output contains only the operational aggregates. `--groups` does not
add group details to it. The ordinary dry-run output and its optional group
breakdown remain available without `--fixture`.

## Administrator review

The `TranslationQA.ReviewQueue` service is disabled by default.
Review can remain enabled while processing is off. To enable it, set
`$wgTranslationQAReviewEnabled = true;`. Grant `translationqa-review` only
to the intended administrator group in site configuration. The extension
grants it to no group. Ordinary translation review permissions do not
provide access.

In dry-run mode the queue reads only synthetic fixtures. The
ordinary dry run never produces model decisions. The integration tests
create real local message pages and synthetic decisions. The transport
simulator alone does not create reviewable wiki revisions.

Authorized administrators can visit `Special:TranslationQA`. In live mode
it opens on unverified screening findings awaiting human review. The list
supports exact language, message group and translator username filters.
The translator filter uses the public author of the evaluated revision.
An unknown username returns no matches. Filters persist across pages and
finding details.

Each row represents one translation revision. Several revisions can share a
source defect. The compact list links to a finding detail with the
validated model inputs, separate decisions and available explanations. Detail
links preserve the filters and cursor for the return to the queue. Edit, history
and revision comparison links use ordinary MediaWiki page actions. On request, back-translation
sends the reviewed translation to all configured Translate machine translation
providers supporting the language pair to English. It does not send the source
or finding explanation. Results are displayed without being stored.

The queue defaults to findings with no human assessment. Saving High priority,
Low priority, Incorrect or Unsure records the reviewer's latest assessment, estimated
visible time when available and whether back-translation was requested.
It advances to the next finding without editing the translation or notifying
anyone. Other administrators can record independent assessments.

Call `page()` with the current authority on each request. By default it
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

## Comparing documentation

Run `php maintenance/run.php TranslationQA:Compare --limit 250` to recheck
the oldest saved dry-run screening members in request order (maximum 2,000).
This reads the existing scan without changing its queue or contacting a model.
Normal MediaWiki caches can warm during preprocessing.

Only still-eligible items contribute to both sides of the comparison.
Transitions compare stored coverage with current documentation, including
any intervening wiki edits. Previously omitted documentation has no saved
revision ID. The bytes section gives counts, median, 95th percentile and maximum
for raw, expanded and cleaned documentation reaching each stage, including
oversize results measured before rejection. Parser-aborted expansions do
not contribute a completed size. The documentationBytes total covers only
included text. Warnings count parser keys and missing templates without arguments.
The elapsed time includes eligibility checks.

## Interpreting a dry run

- Worker `scanned`, `excluded` and `grouped` describe one invocation. Queue
  counts are snapshots. A null window means no new settled interval was
  available. Times are UTC Unix seconds. Monitor the gap between the current
  time and the report watermark relative to the settling delay.
- Report totals cover the whole run. Use `admitted` for unique revisions and
  `stages.screening.items` for grouped volume. Scans overlap and include
  repeated visits. Under sustained load, run additional ticks if the
  watermark keeps falling behind.
- For items currently grouped, `documentation.included` counts usable documentation,
  `documentation.missing` counts absent or disabled documentation and
  `contextOmissions` breaks down omitted context by reason.
  Add `--groups` to the report for the same breakdown by message group.
  Group identifiers are omitted by default. Per-group omission reasons are
  available for items grouped since this feature was installed.
- The worker skips revisions already admitted to the run during discovery.
  `excluded.already-admitted` counts those repeat visits. `deferred` counts
  screening items waiting to retry and `pending` includes those items.
- Worker `discoveryMs` and `groupingMs` measure elapsed time. `requests` and
  `bytes` cover only groups committed in that tick. The source, translation
  and documentation sizes are UTF-8 bytes. The encoded body size includes
  instructions, the schema and JSON escaping. These per-tick measurements
  are available only in the worker output. Keep detailed logs for at most
  30 days. Database counts remain authoritative after an interrupted tick.
- Use report volumes and request fill to understand processing behavior. A
  short run can reveal documentation and throughput issues. An offline run
  cannot measure model quality or how many findings administrators will review.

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

  Documentation uses MediaWiki's native wikitext preprocessing and the
  site's parser functions. This assumes a public wiki with trusted parser
  extensions. Identical and Related are skipped. Documentation expansion is
  independent of the target language. The `msg` and `msg-*` templates become
  neutral inline references or disappear from navigation lists. Missing
  templates contribute no text and are counted in comparison diagnostics.
  Fix broken markup, unescaped parameter examples and project-specific
  template errors on the wiki so translators benefit from the same fixes.

  Limits are 16,384 raw documentation bytes, 65,536 expanded bytes
  and 2,048 cleaned bytes. MediaWiki controls transclusion,
  depth, node and expensive function limits. Special page inclusion is
  disabled. Template loops, node or depth exhaustion and size violations
  omit documentation with a reason. Other warnings are diagnostic only.
- **D — Storage and scheduling** provides `OfflineWorker::tick()` and
  `ScanReport::read()`. The worker takes a nonblocking database lock scoped to
  the wiki. Its first tick initializes the scan at the current UTC second.
  Each tick examines up to 500 revisions and up to 500 ready items. A fixed
  window survives restarts. The next window revisits up to ten minutes to
  catch late tags. Scanned and excluded counts include repeat visits.
  Admissions are unique per translation revision within a scan.

  Both stages recheck ready items in order. A group closes at the configured
  count or the 65,536-byte encoded request limit. Partial groups wait across
  ticks. Each group records dependencies, version identifiers, membership and
  input fingerprints. Dry runs use the model label `dry-run` and stop after
  grouping. Synthetic tests use `fixture` and exercise decisions at both stages.

  The report shows observed counts, request fill and queue ages. Model
  selection and any projected confirmation volume remain outside the
  extension.
- **E — Integration** connects the worker and report commands to these
  services. Integration tests exercise tagged synthetic edits, supersession,
  a partial queue, restart, replay and recovery from a discovery failure.

The test-only provider replays synthetic results. Only high translation issues
advance to independent confirmation. A second high translation issue produces
a private review candidate. Keep both judgments and their versions separately.
Treat reasons as untrusted plain text. Retain evaluation history indefinitely,
remove superseded work from active review and check public visibility before
showing results to administrators. On discovering a deleted or suppressed
input, hide the report and purge explanations for its request. Never
archive raw prompts or responses. Schema tests demonstrate the required
relationships. Production cleanup is still pending.
Plan for filtering and aggregating reports by message group. Choose composite
indexes after checking the review queries against representative MariaDB data.

## Exchange and recovery

The transport exchanges bounded JSON envelopes containing opaque request IDs
and validated chat bodies. Synthetic fixtures exercise this contract without
credentials or provider access.

MediaWiki commits membership and fingerprints before writing the envelope.
It stores no raw payload. The importer matches the scan and pending request,
checks original visibility and rebuilds current inputs before committing all
decisions atomically. Invalid input remains pending; malformed correlated
results fail only their request. If delivery is uncertain, the request stays
awaiting and is never automatically resubmitted.

In live mode, inspect the receipt with `TranslationQA:Worker --recover show`.
Supply the returned token with `--expect` for changes. Recovery only updates
local state.

| Action | Use only when |
| --- | --- |
| `--recover attach --batch BATCH --ids ID1,ID2` | A submission was accepted but the acknowledgement was lost. Verify the batch independently and supply its exact ordered request IDs. The next tick polls that batch. |
| `--recover confirmed-unsent` | You verified that the provider never accepted the unacknowledged submission. The next tick can submit fresh requests. A timeout alone is insufficient evidence. |
| `--recover fail-pending` | Outstanding results cannot be recovered. Mark pending requests as provider failures without resubmitting. Preserve imported decisions. A known batch still needs cleanup. |
| `--recover confirmed-deleted` | Cleanup is pending and you independently verified deletion in the provider account. Clear the local receipt only. |

If acceptance is uncertain, leave the reservation in place while investigating.
Only clear a receipt after independently confirming the corresponding provider
state.

## OpenRouter batch protocol

`transport/batch.py` maps bounded screening envelopes to one inline Chat
Completions batch. The fake injects a simulated API. There is no
HTTP client, secret or network access in the adapter. Run its tests with
`python3 -B -m unittest discover -s tests/fixtures/transport`.

- Submit once. A failed socket connection before writing, local rejection,
  failed second budget check or HTTP 402 releases the provisional reservation.
  The next tick rebuilds the inputs. A lost acknowledgement or ambiguous
  error requires inspection. Never replay a possibly accepted submission.
- Save the returned batch ID and ordered correlation IDs before polling.
  MediaWiki restores the receipt through `BatchReceipt` on each tick.
- Poll the same batch roughly once per minute. Back off on 429 and server
  errors. A completed batch can still be waiting for its inline results.
  The gateway restores submission order. Unknown or duplicate IDs and
  missing entries in completed batches require inspection before import.
  Failed, expired or cancelled batches preserve successful replies and
  classify missing entries as provider failures.
- Each ordered reply has an `id` and `status`. Only the `response` status carries
  a bounded response object for MediaWiki to validate. Both `malformed` and
  `provider-failure` carry no response. Provider errors and unavailable
  inference, including non-`stop` finish reasons other than `length`, are
  provider failures. Truncated completions (`length`) and unsafe, invalid or
  oversized model JSON are malformed. Neither failure carries provider text.
  A malformed reply with a trusted ID fails only that request. MediaWiki
  checks all IDs in order before importing any results.
- Only delete remote artifacts after every reply has been consumed or
  deliberately discarded. A retryable import must keep its batch available.
  A poll returning HTTP 410 treats outstanding results as expired provider
  failures. Retry transient cleanup failures independently. Missing batches
  (HTTP 404) need inspection because the provider state may have changed.

## Isolated transport

The scheduler sends one bounded JSON operation to the Python worker over
`/run/translationqa/gateway.sock`. The worker validates the configured model,
prompt, schema and request structure. MediaWiki validates results and owns
the decision to delete a batch.

The worker makes HTTP requests over `/run/openrouter/api.sock` only. The site must supply a restricted reverse proxy that sets authentication,
verifies OpenRouter TLS and permits only key status, batch creation, polling
and cleanup. Keep the API key and network access out of the worker. Batch ID
syntax does not establish ownership.

Deploy the worker and its matching prompt and schema together. The worker
reads `TQA_MODEL`. Configure the key limit and reset period in OpenRouter.
Submissions require a finite key limit and positive remaining budget
for both the key and any reported effective budget.
Both budget and submit operations must carry the matching expected model.
The gateway chooses the model from its own configuration. The dry-run worker
has no connection to the service.

Licensed under GPL-2.0-or-later. See [COPYING](COPYING).
