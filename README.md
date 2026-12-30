# TranslationQA

TranslationQA helps translatewiki.net administrators find errors in software
translations. It checks recent edits to public messages after they have settled
(15 minutes by default). An AI model compares the current translation with the
source and available message documentation. It flags possible meaning or
formatting errors and reports problems with the source separately.

Screening alone never changes a translation or contacts a translator.

## Reviewing findings

Open **Special:TranslationQA** to review unassessed findings. Filter by language,
message group or translator. Each finding shows the text the model evaluated
and its explanation. If you request an English back-translation, Translate sends
the translation to configured providers that support the language pair.

Choose **High priority**, **Low priority**, **Incorrect** or **Unsure**.
You can save the assessment alone or select a follow-up before saving.
To act later, filter by **Reviewed** and **No action taken**.

- **Edit** opens the message in Translate in a new tab. Save the edit there.
- **Mark as outdated** has FuzzyBot mark the translation for revision.
  Translators see the AI explanation above the translation field alongside
  validation warnings.
- **Notify the translator** sends the original author an Echo notification.
  Only that author can see the explanation for a notification alone.
  Delivery depends on their preferences.

If you cannot judge the meaning in a language, choose **Unsure** and notify
the translator. This is the only follow-up available for that assessment.
Follow-ups require live mode and a current translation finding.

## Running on translatewiki.net

TranslationQA requires MediaWiki 1.48 or later, PHP 8.4 or later and Translate.
Echo is optional. Load the extension with `wfLoadExtension( 'TranslationQA' );`.
Processing and review are disabled independently by default.

Set `$wgTranslationQAMode` to `dry-run` to prepare requests locally, `collect`
to queue edits and poll existing batches, or `live` to submit screening batches
through the isolated OpenRouter gateway. Set `$wgTranslationQAScreeningModel` to
match the gateway model for live screening. Use `off` to stop processing.

Run `php maintenance/run.php TranslationQA:Worker` periodically from the
MediaWiki root. Use `php maintenance/run.php TranslationQA:Report` for queue
and screening statistics. See [Operations](OPERATIONS.md) for gateway setup,
report interpretation and recovery.

To enable the review queue, set `$wgTranslationQAReviewEnabled = true;` and
grant `translationqa-review` to the intended administrator group. Marking a
translation outdated also requires `translate-manage` and edit access.

Licensed under GPL-2.0-or-later. See [COPYING](COPYING).
