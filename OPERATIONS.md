# Operating TranslationQA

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

The worker scans only settled edits that are still current. Screening waits
for a full request. A request is full at the configured count or when the
next item would exceed 65,536 bytes including instructions, schema and JSON
escaping. Leave that item for the next request. Skip and count an item that
cannot fit alone. A partial queue can wait indefinitely. Recheck eligibility
before dispatch.

Only screening is scheduled for new work. The `needs-confirmation` item state
is retained for high screening findings and now means awaiting human review.
Confirmation requests and decisions already stored in the database remain
readable as legacy evidence but are not reprocessed or required for eligibility.

## Operational reporting

The report's `operational` section gives snapshot aggregates for the active
screening stage. Historical confirmation requests remain in storage but are
not included as an active stage in new report output.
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

## Follow-up recovery

A pending claim blocks another attempt. The notification callback runs after
commit, so the API may report pending before Echo accepts the request. Reload
to check status. Reconcile unresolved claims against the actual revision or
notification history before any manual recovery. Never replay an uncertain
operation automatically.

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
