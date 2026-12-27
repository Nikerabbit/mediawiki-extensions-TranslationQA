# TranslationQA

TranslationQA is an optional MediaWiki extension for identifying clear semantic
or functional errors in software translations. It prioritizes precision and
keeps source defects separate from translation findings.

**Offline dry run.** The worker discovers settled edits, prepares public
translation context and records request groups. It sends no data to models,
changes no translations and contacts no contributors. There is no live mode.
An opt-in, read-only administrator queue shows synthetic findings only.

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
To start an offline observation period, set the following in LocalSettings.php.

```php
$wgTranslationQAMode = 'dry-run';
```

Run the worker once to establish the start time, then repeat it periodically.
One invocation per minute is a starting point. Monitor processing time and
watermark lag during bursts. Each command prints one JSON object.

```sh
php maintenance/run.php TranslationQA:Worker >> ~/translation-qa-ticks.jsonl
php maintenance/run.php TranslationQA:Report --groups > ~/translation-qa-report.json
```

The first invocation starts at the current second. An existing run resumes
from its saved window, including after a period in off mode. To pause, stop
invoking the worker or switch to `off`. The report is read-only and returns
`no-run` before the first tick. A busy worker, invalid configuration or
processing failure returns a nonzero exit status. Retry a failed tick after
checking its operation and reason codes. Database failures and excessive
or unknown replica lag stop processing. Discovery retries individual read
failures only while the revision remains inside the overlap. Queued items
with temporary read failures wait five minutes before the next attempt.
The worker preserves an unfinished window and resumes the ready queue.

| Setting | Default | Meaning |
| --- | --- | --- |
| `$wgTranslationQAMode` | `'off'` | Only off and dry-run are recognized |
| `$wgTranslationQASettleSeconds` | 900 | Wait 15 minutes after the latest edit by default |
| `$wgTranslationQABatchSize` | 10 | One to ten messages per model request |

All public message groups are in scope. Discovery stores the original group
ID up to 512 bytes. It skips unrepresentable group IDs and language codes
with an exclusion reason so later edits can still be processed. Run the
schema updater before restarting an older MySQL or MariaDB dry run to
widen the group column.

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

The read-only `TranslationQA.ReviewQueue` service is disabled by default.
For development on a disposable wiki, enable dry-run mode and set
`$wgTranslationQAReviewEnabled = true;`. Grant `translationqa-review` only
to the intended administrator group in site configuration. The extension
grants it to no group. Ordinary translation review permissions do not
provide access.

Only the synthetic fixture scan supplies findings at this stage. The
ordinary dry run never produces model decisions. The integration tests
create real local message pages and synthetic decisions. The transport
simulator alone does not create reviewable wiki revisions.

With both settings enabled, authorized administrators can visit
`Special:TranslationQA`. It displays synthetic, unverified suggestions and
provides exact language and group filters and cursor-based navigation. Each
row represents one translation revision. Several revisions can share a
source defect. The page lists verdicts and links to translation pages.
Explanations, translation text and review actions are outside this first view.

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
It returns metadata and verdicts only. Never share or cache results across
viewers. Reading the queue does not change the stored decisions.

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
- Use report volumes and request fill with an external pricing model. A short
  run can reveal documentation and throughput issues. Use longer historical
  windows for volume estimates. An offline run cannot measure model quality
  or how many findings administrators will review.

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

  The report shows observed counts, request fill and queue ages. Pricing,
  model selection and any projected confirmation volume remain outside the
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
relationships. Production cleanup and review actions are still pending.
Plan for filtering and aggregating reports by message group. Choose composite
indexes after checking the review queries against representative MariaDB data.

## Offline screening exchange

Use a fresh disposable wiki with the updated schema. The updater adds a
nullable unique correlation ID to `tqa_request`. Run the updater before
using this revision with an older development database. The regular worker
continues to group dry-run requests without dispatching them.

From the MediaWiki root, run this once on a fresh fixture scan with Bash
and Python 3. The test command uses synthetic inputs and a separate scan.
Only the opaque ID and bounded chat body go to the standalone process.

```bash
set -euo pipefail
export TQA_SYNTHETIC=1
transport=extensions/TranslationQA/tests/fixtures/transport
exchange() {
    php maintenance/run.php "./$transport/Exchange.php" "$@"
}
reply=$(exchange --export | python3 -I "$transport/fake.py")
exchange --import <<< "$reply"
exchange --import <<< "$reply"
```

The first import returns `valid` and two decisions. The duplicate returns
`ignored` with the same count. The fake deliberately reverses item order.
A repeated export has no output once the two synthetic items are reserved.
Only the fixture scan can export. The fake uses standard input and output
without MediaWiki or credentials. Process separation alone provides no
OS confinement.

MediaWiki commits membership and fingerprints before writing the envelope.
It stores no raw payload. The importer accepts at most 65,536 bytes, matches
the scan and pending request, checks original visibility and rebuilds current
inputs before committing all decisions atomically. An invalid envelope
leaves the request pending. A malformed correlated result fails its screening request.
A changed input discards that request. A temporary read failure permits retrying
the same reply. If delivery is uncertain the request stays awaiting and is
never automatically resubmitted. Use a separate fresh database for the dispatcher simulation below. The offline exchange stops at screening.

## Simulated dispatcher

The integration workflow runs six separate invocations of
`Exchange.php --simulate SOCKET` against `tests/fixtures/transport/simulate.py`
on a disposable wiki with `TQA_SYNTHETIC=1`. The simulator exercises
gateway dispatch with synthetic provider responses. It blocks the first
budget check, accepts two screening requests in one batch, waits, imports
four decisions, acknowledges deletion and checks that the queue is idle.
See the [integration workflow](.github/workflows/qa.yml) for the commands.

The dispatcher only accepts fixture scans. One writer may have one batch
outstanding per scan. A failed preflight leaves work ready. The dispatcher
commits reservations before handing off requests. If the batch ID cannot
be recorded, the next tick stops for inspection. Polling and cleanup can
continue with an exhausted budget.

### Recover an interrupted simulation

Use the disposable fixture database with the simulator paused. Recovery
shares the dispatcher lock, reads only the fixture scan and never contacts
a provider. Inspect the current receipt first.

```sh
export TQA_SYNTHETIC=1
exchange=./extensions/TranslationQA/tests/fixtures/transport/Exchange.php
php maintenance/run.php "$exchange" --recover show
```

The result gives the next operation, number of requests and a token tied to
the current receipt. No token means there is no single recoverable batch.
For a change, supply the returned token with `--expect`. Reinspect after
each change. A stale token or incompatible action is refused.

| Action | Use only when |
| --- | --- |
| `--recover attach --batch BATCH --ids ID1,ID2` | A submission was accepted but the acknowledgement was lost. Verify the batch independently and supply its exact ordered request IDs. The next tick polls that batch. |
| `--recover confirmed-unsent` | You verified that the provider never accepted the unacknowledged submission. The next tick can submit fresh requests. A timeout alone is insufficient evidence. |
| `--recover fail-pending` | Outstanding results cannot be recovered. Mark pending requests as provider failures without resubmitting. Preserve imported decisions. A known batch still needs cleanup. |
| `--recover confirmed-deleted` | Cleanup is pending and you independently verified deletion in the correct workspace. Clear the local receipt only. |

If acceptance is uncertain, leave the reservation in place while investigating.
If you abandon a submission without a receipt, check separately for any remote
artifacts requiring deletion. These controls are synthetic-only.

## Offline OpenRouter batch protocol

`transport/batch.py` maps up to 50 screening envelopes to one inline
Chat Completions batch. The fake injects a simulated API. There is no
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
  (HTTP 404) need inspection because the workspace may have changed.


## Isolated transport

The scheduler sends one bounded JSON operation to the Python worker over
`/run/translationqa/gateway.sock`. The worker validates the configured model,
prompt, schema and request structure. MediaWiki validates results and owns
the decision to delete a batch.

The worker makes HTTP requests over `/run/openrouter/api.sock` only. The site
must supply a restricted reverse proxy that sets authentication, verifies
OpenRouter TLS and permits only key status, batch creation, polling and
cleanup. Keep the API key and network access out of the worker. Use a
dedicated workspace because batch ID syntax cannot establish ownership.
A configured proxy can incur charges.

Deploy the worker and its matching prompt and schema together. The worker
reads `TQA_MODEL`, `TQA_CEILING` (USD) and `TQA_RESET` (`never` or `monthly`).
The dry-run worker has no connection to the service. Live scheduling and
review actions remain separate steps.

Licensed under GPL-2.0-or-later. See [COPYING](COPYING).
