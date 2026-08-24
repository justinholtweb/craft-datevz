# Plugin Store promo images

Marketing images for the Datevz listing on the Craft Plugin Store, rendered in the same theme as
the plugin's marketing page at
[justinholt.com/plugins/craft-datevz](https://justinholt.com/plugins/craft-datevz).

## Building

```bash
./build.sh          # all slides
./build.sh "2 5"    # just slides 2 and 5
```

Output lands in `out/` as `datevz-promo-N.png`, 1920×1080 (rendered at 2× in headless Chrome, then
downsampled so the type stays crisp). `out/` and the generated `fonts.css` are gitignored — the
sources are `slides.html` and `assets/`.

## Slides

| # | Slide | Shows |
|---|-------|-------|
| 1 | Cover — name, tagline, app icon, price | — |
| 2 | One order, one posting | the eight columns that carry the meaning |
| 3 | Read it before you send it | the preview table, and that it reconciles |
| 4 | Knows where the goods went | the four VAT treatments and their accounts |
| 5 | Adds up, to the cent | the four steps from order to reconciled postings |
| 6 | Refuses, rather than guesses | three real refusal messages |
| 7 | Fails loudly, not quietly | the console, including a non-zero dry run |

Every slide is pure CSS and type — there are no control-panel screenshots. When the CP settles,
screenshot slides can be added alongside these without redoing anything.

## Notes for whoever edits these next

**The watermark is a ruled ledger sheet, not the app icon.** The icon's bars are 4–5 units thick in
a 100-unit viewBox, which at watermark scale is ~55px of solid fill — it reads as a hard-edged grey
box sitting behind the copy, not as texture. Hairlines at 0.6 units come out ~7px, which reads as
paper. The same trap bit Abacus, whose watermark is the icon with its frame stripped.

**The watermark bleeds off all four edges.** It is 2500px on a 1920×1080 slide, deliberately: sized
to fit, its last rule lands mid-canvas and reads as a cut line.

**Panels sit above the watermark.** Now that the sheet covers the whole slide rather than one
corner, `.panel` and `.term` need `z-index: 2` against the pseudo-element's `1`, or the rules show
through the tables.

**The wordmark gradient stays in the cool family.** Interpolating blue→brass across a word as short
as *Datevz* passes straight through olive and lands on the last two letters. The brass stop is at
104%, so only the tail warms.

**Terminal lines wrap badly past ~55 characters.** The long dry-run command is split with a shell
continuation (`\`) rather than shrunk — real terminals do that, and it keeps the type at a size
that survives the Plugin Store's thumbnails.
