# Datevz — Craft CMS 5 Plugin

## Project Overview

Datevz turns Craft Commerce orders into a **DATEV-Format Buchungsstapel** a German tax practice can
import, plus a Debitoren/Kreditoren master-data file. Distributed as
`justinholtweb/craft-datevz`. **One edition, $99** (renews $79/yr) — there is no free tier and no
feature gate; a shop that needs a DATEV file needs all of it.

## Why it exists

The German market's other options are an accounting SaaS in the middle (see the sibling plugins
`[[project_craft_lexies]]`, `[[project_craft_bird]]`, `[[project_craft_sager]]`) or a CSV a
developer hand-rolls per client. Datevz writes the file the Steuerberater actually asks for,
directly, and puts every posting on a screen first.

## Tech Stack

- **PHP 8.2+**, **Craft CMS 5.3+**, **Craft Commerce 5.0+**, Yii2, Twig
- No build step: no asset bundles, no JS beyond one inline `{% js %}` block on the settings screen

## Architecture

### Namespace & package

- Namespace: `justinholtweb\datevz`
- Package: `justinholtweb/craft-datevz`
- Handle: `datevz`

### The invariants

1. **`services\Postings::buildForOrder()` is the only place an order becomes postings.** The CP
   preview, the export, the console command, the order panel and `craft.datevz` all go through it,
   so a preview is identical to the file.
2. **A `Posting`'s amount is gross and unsigned**; direction lives in `debitCredit`. On an invoice
   posting `account` is always the debtor, which makes `signedAmount()` the receivable movement and
   lets a batch reconcile against the order total by addition.
3. **Everything is done in integer cents.** `helpers\Money::distribute()` splits a weighted amount
   so the parts add back up exactly; floats are for display only.
4. **The column layout is data** (`format\Fields`). A row is a keyed array and only becomes a line
   by walking that list, and `format\Writer` throws on a key the layout does not have.

### Data model

- `{{%datevz_batches}}` — the file, stored whole, with a sha256 of the **delivered** bytes.
- `{{%datevz_batchorders}}` — unique on `(batchId, orderId)`; the index *is* the re-export guard.
- `{{%datevz_orderstate}}` — per-order export count, batch, debtor account and treatment.
- `{{%datevz_debtors}}` — allocated personal accounts, unique on `account`, never reused.
- `{{%datevz_log}}`.

Batch content is stored as **UTF-8** and converted to CP1252 at delivery — CP1252 bytes are not
valid UTF-8 and a utf8mb4 column rejects them outright (`1366 Incorrect string value`).

### Format notes (verified against real imports' constraints, not guessed)

- Header line: 31 fields, `"EXTF"`, header version 700, category 21 `Buchungsstapel`.
- **`Belegdatum` is `TTMM`** — the year comes from the fiscal year in the header. That is why a
  batch may not straddle a fiscal year, and why `services\Validation` makes it an error.
- **Debtor accounts are Sachkontenlänge + 1.** Checked before anything is written.
- Preset revenue accounts are **Automatikkonten** (8400/8300, 4400/4300), so the BU-Schlüssel
  columns stay empty. Passing a BU key alongside one is a conflict, not a belt-and-braces measure.
- Empty text cells are written empty, not as `""`.
- The number of data columns must match the format version in the header: v13 = 125, v12 = 121.
  If a DATEV release moves a column, `format\Fields` is the only thing to fix.

### Commerce specifics

- The tax **rate** is read from the adjustment's `sourceSnapshot['rate']` — the rate as it stood
  when the order was placed — not inferred from the money.
- Order-level tax with `taxable` of `shipping`/`order_total_shipping` follows the shipping bucket;
  anything else is spread across revenue by net, and said out loud.
- **Order-level tax can be `included` too.** Adding it without taking it back out of the net
  inflates every gross in the batch by the VAT. Found against real fixture data, not in a unit.
- Shipping is accumulated before it is bucketed: its net and its tax arrive as separate
  adjustments, and bucketing each on the rate it carries puts the cost on a 0% line and its tax on
  a 19% one.
- In `separate` discount mode the recorded tax is **extrapolated, not partitioned**: the revenue
  line carries the tax on the full price and the discount line takes its share back off.

## Traps found while building this

- **`PostingSet::hasErrors()` is a fatal.** `craft\base\Model::hasErrors($attribute = null)` already
  exists with a different signature, and the incompatible override is a compile error at load time,
  not a runtime bug. It is `hasProblems()`.
- **Craft namespaces plugin settings HTML itself.** A raw `<input name="settings[foo]">` inside
  `settingsHtml()` renders as `settings[settings][foo]` and silently never saves. Field names in
  `settings.twig` and `_macros.twig` are bare.
- **A CP controller needs `requireCpRequest()`.** Without it, an action posted to the site URL
  renders a CP template in *site* mode and 500s on a template it cannot find.
- **`DateTimeHelper::toDateTime()` assumes UTC.** "1 August" typed in Berlin comes back as 31 July,
  so a monthly batch carries the last day of the previous month and misses its own. Everything
  goes through `helpers\Dates::parse()`, which assumes the system time zone.
- **One project config write per process.** A second `Plugins::switchEdition()` in the same script
  throws `StaleResourceException`. While the plugin still had two editions the checks flipped
  `$plugin->edition` in memory instead — which is what `Plugin::is()` actually reads — and never
  touched project config. Kept here because it applies to every plugin in the family.
- **`savePluginSettings()` is a project config write too.** A suite that changed settings sixty
  times spent its run on YAML and eventually lost its database connection; test overrides are set
  on the live settings model.
- **`Transactions::createTransaction()` reads the gateway off the order**, so fixtures that never
  went through a checkout have to build the `Transaction` model by hand.
- **Search indexing deadlocks the harness.** Fixture saves pass `updateSearchIndex: false`; the
  queue runner writing `searchindex` at the same time produces `1213 Deadlock found`.
- **Plugin console commands are not listed by `craft help <handle>`** — they run as
  `datevz/export/run`.

See `[[craft-plugin-gotchas]]` for family-wide traps and `[[craft-commerce-shipping-gotchas]]` for
Commerce ones.

## Testing

No local PHP on this Mac. Everything runs inside the plugin-testing container:

```sh
cd ~/Sites/plugin-testing
ddev exec php /var/www/craft-datevz/tests/integration/checks.php   # 173 checks
ddev exec bash -c 'find /var/www/craft-datevz/src -name "*.php" -print0 | xargs -0 -n1 php -l'
```

The suite builds real Commerce orders with hand-written adjustments (recalculation off, so the
numbers are exactly what a real tax setup would produce), and removes every fixture in a `finally`. It
books in whatever currency the harness store trades in, because a currency mismatch is now an
error in its own right.

## Coding conventions

- `Craft::t('datevz', '…')` for user-facing strings; `src/translations/en|de/datevz.php` list them
- Business logic in services; controllers stay thin
- Never nest a `<form>` in a CP template — the export screen uses two sibling forms
- Never mark plugin settings `required`
- Problems travel with the postings rather than being thrown: a batch of 400 orders with one
  unmapped product should show the merchant the other 399 and exactly which order to fix
