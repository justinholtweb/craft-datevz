# Release Notes for Datevz

## 5.0.0

Initial release.

### Added

- **Buchungsstapel export** in the DATEV-Format: a 31-field header line, the column headings, and
  one row per posting, semicolon separated, CRLF terminated and Windows-1252 encoded (or UTF-8
  with a BOM). Format versions 13 (125 columns) and 12 (121 columns).
- **One code path from an order to its postings**, shared by the preview, the export screen, the
  console command, the order panel and the Twig API.
- **VAT treatment** worked out per order: domestic, EU distance sale (OSS), EU reverse charge,
  export, tax free — from the destination country and the customer's Organization Tax ID.
- **SKR03 and SKR04 account presets**, editable everywhere, that never overwrite a number already
  set.
- **Revenue bucketing** per account and tax rate, with the rate read from the tax adjustment's own
  snapshot rather than inferred, and inclusive tax taken back out of the net.
- **Discounts** either netted off the revenue or booked to their own account, with the recorded
  tax split so a discounted sale keeps exactly the VAT Commerce charged.
- **Reconciliation** of every order against its total, in integer cents, with an optional rounding
  account and a tolerance.
- **Preflight validation**: practice numbers, account lengths, unmapped accounts, fiscal-year
  straddle, duplicate document numbers, currency mismatch and row-width checks.
- **Batch archive** with the file stored whole, a sha256 of the delivered bytes, the settings it
  was produced under and the problems it was produced despite.
- **Re-export guard** — an order already in a batch stays out of the next one; deleting a batch
  releases its orders.
- **Debtor accounts**: one collective account, or (Pro) a personal account per customer allocated
  from a range and keyed on the customer or their email.
- **Debitoren/Kreditoren master-data export** (Pro).
- **Account mapping rules** by SKU (with wildcards), product type, category or shipping method
  (Pro).
- **One Stop Shop** destination accounts per member state (Pro).
- **Payment postings** per gateway, with gateway fees when the gateway records one (Pro).
- **Refunds** as a money movement plus a proportional credit note (Pro).
- **Log** of exports, downloads and refusals, with retention (Pro).
- Panel on Commerce's order screen showing the treatment, the debtor account, the postings and the
  export history.
- Console commands: `datevz/export/run`, `datevz/export/list`, `datevz/debtors/export`,
  `datevz/debtors/list`, `datevz/log/prune`.
- `craft.datevz.*` Twig API: `postings()`, `orderState()`, `isExported()`, `treatment()`,
  `treatmentLabel()`, `batches()`, `settingsProblems()`.
- German translations for the control panel.
