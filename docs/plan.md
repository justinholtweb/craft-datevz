# Datevz — build plan

## The shape of the problem

A German shop's bookkeeping is done by a Steuerberater in DATEV. What the practice wants from the
shop is a **Buchungsstapel**: a CSV in the DATEV-Format, one line per booking, that imports into
DATEV Rechnungswesen. Everything else — the chart of accounts, the tax treatment, the debtor
numbers — is decided by the practice, and the plugin's job is to produce their file from Commerce's
data without inventing anything.

## Decisions

1. **Write the file, do not proxy an API.** DATEVconnect/DUO is partner-gated; the Buchungsstapel
   is what every practice can already read.
2. **Presets, not advice.** SKR03/SKR04 numbers are offered as starting points and every one is
   editable. The plugin never asserts that a given account is right for a given client.
3. **Refuse rather than guess.** Anything that would import wrong — an unmapped account, a batch
   over a year-end, postings that do not reconcile — stops the export and names the order.
4. **Preview and export share one code path.** `services\Postings::buildForOrder()`.
5. **One edition, $99.** A shop that needs a DATEV file needs OSS, mapping rules, debtor accounts
   and payment postings too — discovering at month-end that the tier you bought cannot book a
   refund is not a decision anyone should have to make. Renewal is $79/yr.

## Phases

1. Format layer — `Csv`, `Fields`, `Header`, `Writer`, `Money`, `Text`, `Eu`, `Dates`. ✅
2. Domain — `Posting`, `PostingSet`, `Batch`, `Debtor`, `Settings`, `Treatment`. ✅
3. Services — `Accounts`, `Postings`, `Debtors`, `Batches`, `Validation`, `Log`. ✅
4. Control panel — settings, export screen with preview, batches, debtors, log, order panel. ✅
5. Console — export, debtor export, log pruning. ✅
6. Checks — 174 integration checks in the plugin-testing harness. ✅

## Not in scope (yet)

- Uploading to DATEV Unternehmen online. Needs partner credentials and a published contract.
- Invoice PDFs alongside the postings (the DATEV XML "Rechnungsdatenservice" bundle).
- Anzahlungen / Teilzahlungen as their own posting type.
- Multi-currency postings with Basis-Umsatz and Kurs — currently refused rather than approximated.
