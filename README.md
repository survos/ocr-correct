# OCR correct

`survos/ocr-correct` makes conservative, deterministic post-corrections to OCR text. It fixes only
what a lexicon and a table of known confusions agree on, and leaves everything else as printed.
It needs PHP 8.4+, mbstring and the pinned English lexicon `spell-checker/dictionary-en` (0BSD).
It has no Symfony, no extension and no service dependency.

A wrong fix costs more than a missed one, because the output is judged against the printed page.
Every edit is returned with its offset, original, replacement, rule and cost, so it can be stored
as an alternative reading beside the source text, never in place of it.

```php
use Survos\OcrCorrect\ConfusionCorrector;

$corrector = ConfusionCorrector::english(allowlist: ['Sperryville']);   // ErrorSource::Ocr by default
$result = $corrector->correct('Tne meeting on Ttiesday at 2o minutes past l0');

$result->text;          // "The meeting on Tuesday at 20 minutes past 10"
$result->marked();      // "T[h]e meeting on T[u]esday at 2[0] minutes past [1]0"
$result->corrections;   // list<Correction>: offset, original, replacement, rule (digit|cents|shape|typing), cost
$result->ambiguous;     // unknown tokens with two near candidates, left alone, for review
ConfusionCorrector::VERSION;   // "confusion-v2": store it with the result
```

### Word counts: the frequency prior

Without counts, any lexicon word is a valid target, so "bellion" (the tail of "re-bellion") can
become "hellion". Count the collection's own OCR and pass the counts: a target must then occur
at least `minCount` times (default 5). Closed-class words are exempt.

```php
use Survos\OcrCorrect\WordCounts;

$counts = WordCounts::forLexicon(ConfusionCorrector::englishLexiconPath());
foreach ($blocks as $text) { $counts->add($text); }
$counts->write('word-counts.tsv', min: 2);

$corrector = new ConfusionCorrector(ConfusionCorrector::englishLexiconPath(),
    interleavedColumns: false, counts: WordCounts::read('word-counts.tsv'));
```

## Command line

```bash
bin/ocr-correct page.md                 # corrected text to stdout
bin/ocr-correct --marked page.md        # supplied characters in [brackets]
bin/ocr-correct --json page.md          # same body as POST /v1/correct
bin/ocr-correct --allow=Fauquier,Kilmarnock < page.md
```

## HTTP (for Parse Judge and other non-PHP tools)

```bash
composer serve          # php -S 127.0.0.1:8898 bin/serve.php  (no auth: keep it on 127.0.0.1)
```

| Request | Reply |
|---|---|
| `GET /health` | `{"ok": true, "corrector": {"name", "version", "lexicon", "lexiconSha256"}}` |
| `POST /v1/correct` `{"markdown": "...", "source": "ocr"\|"typing", "allowlist": [...], "interleavedColumns": true}` | `{"markdown", "text", "marked", "corrections": [...], "ambiguous": {...}, "corrector": {...}}` |

`text` is accepted in place of `markdown`. Send `"interleavedColumns": false` for the text of one
block or column (an ALTO TextBlock). By default a lower-case word opening a line is treated as the
tail of a word from another column and left alone, which is right for whole-page OCR and too
cautious for a single block. Bodies are limited to 2 MB. `OCR_CORRECT_LEXICON`
points the server at another lexicon. The contract lives in `src/Http.php`, so a Symfony
controller can call `Http::handle()` directly. A 2,700-word newspaper page takes about 70 ms
round trip, including the lexicon load. Ports 8895–8897 are in local use already (rusto, the
stored-text lookup), hence 8898.

## Where it is used

- **Parse Judge** (`~/sites/parsejudge`, branch `survos-local`): a wrapper provider in
  `packages/core/src/plugins.ts` calls an inner adapter (rusto, or `stored` for the ABBYY ALTO),
  then sends its markdown to `CORRECT_TEXT_URL` (`http://127.0.0.1:8898`) at `POST /v1/correct`.
  That gives presets like `rusto_ppocrv6_small_corrected` and `abbyy_finereader_alto_corrected`,
  scored beside the raw ones. The plugin itself belongs to the Parse Judge session.
- **media-depot** `.rend` files: `rend:word-counts` counts the collection's words, then `rend:correct` writes each
  corrected block as a `block_ocr` row (`kind = correction`, `basis = alto`, `source = ocr-correct-confusion-v2`).
  The row's `meta` holds every edit, `VERSION`, `lexiconSha256`, `countsSha256` and `inputSha256`. It runs with
  `interleavedColumns: false`, because a TextBlock is a single column. One 1863 Iowa issue (2,295 blocks) took 0.17 s.
  `block.ocr` is never changed. See media-depot `docs/rend-ocr.md`.
- **Ink**: article bodies and the "OCR problems" review set. See ink
  `docs/ocr-post-correction.md`. Corrections are shown `[marked]` and never indexed as source text.
- **Harvest**: alongside the Aspell and Impresso scores and the OCRonos proposals in
  `BlockQualityPilot`.

## Design

### 1. What was already decided (don't redo)

There are no GitHub issues about spelling in the `survos` or `survos-sites` orgs (searched for
spell, pspell, aspell, hunspell and symspell). I found no earlier pspell discussion in the
handoff notes, docs or saved session transcripts either. If one happened, it was not written
down. The written decisions are:

| Where | Decided | Why |
|---|---|---|
| harvest `docs/bystander-block-quality-pilot.md`, `src/Periodical/AspellQuality.php` (2026-10-03) | **Aspell runs as one persistent subprocess per worker (`aspell -a --dont-suggest`), with no PHP extension.** The Dockerfile installs `aspell aspell-en`. | It avoids a custom PHP build. Used only for word-coverage scores. |
| same | **OCRonos proposals are stored, never promoted automatically.** | OCRonos turned *Iowa State Bystander Publishing Company* into *Iowa State Savings Banking Company*, and both quality scores improved. Dictionary coverage measures plausibility, not accuracy. |
| ink `src/Ocr/TextQuality.php` | **The English lexicon is a pinned Composer package** (`spell-checker/dictionary-en`, 119,789 entries) loaded in-process: about 12 ms and 9 MB. "No service and no daemon." | A score means the same thing on a laptop, in CI and in production. It already maps digits back to letters inside words. |
| ink `PLAN.md` "tagging OCR problems" (2026-09-16) | **Collect before correcting.** Tag real errors (bookmarks plus a kind), then choose a method by measuring it on that set. When corrections ship, **mark supplied characters** (`University [o]f Virginia`). | Corrections must stay auditable and reversible. |
| ink `docs/pressia-syndication-design.md` | **Model corrections are never indexed as source text.** | The same reason. |
| ai-tools `README.md` (Impresso OCR-QA) | A lexicon-coverage heuristic, not accuracy. Its lexicon accepts `tfc`, `etimes` and `vei`. | It cannot judge corrections. |

So this design keeps Aspell (via the pipe) for scoring and keeps Ink's pinned lexicon. It adds a
corrector that proposes edits with provenance, can render them as `[marked]` text, and stays
outside the indexed source text.

### 2. How we build PHP, and where a spell extension would go

We have no single custom PHP binary. Extensions get in by four routes:

1. **FrankenPHP images** (ink, fotostory, jardinado and others): `install-php-extensions …` for
   stock extensions, and `pie install vendor/pkg:version` for others. For example, ink's Dockerfile
   runs `pie install thomas-0816/pdo-duckdb-php:2.0.1.2`.
2. **Our own `php-ext` packages, installable with PIE**: `tacman/opencv-php` (`composer.json`
   `"type": "php-ext"`, with prebuilt binaries plus a phpize fallback). `docker/frankenphp.Dockerfile`
   shows the build from source.
3. **heroku/php buildpack apps**: the `survos/heroku-php-extensions` platform repository
   (`HEROKU_PHP_PLATFORM_REPOSITORIES=…?composer-repository-only=ext-pdo_duckdb`). It repackages
   prebuilt `.so` files.
4. **Local macOS**: Homebrew PHP 8.5 with `conf.d/30-pdo_duckdb.ini` and `80-opencv.ini`.

If we ever need a spelling extension, here is how each option fits those routes:

- **pspell**: moved out of php-src to PECL in PHP 8.4. It wraps Aspell but exposes no cost
  control. It would need route 1 or 2 plus `libaspell-dev` everywhere. **Not worth it.**
- **enchant**: still bundled with php-src. `install-php-extensions enchant` plus `hunspell-en-us`
  or `aspell-en` in the image (route 1). Homebrew already has `enchant-2` with the Aspell and
  AppleSpell providers. It returns suggestions but **not their costs**, so it cannot apply our
  confusion weights. It is a fallback for a plain "is this a word / suggest" API only.
- **A SymSpell or weighted-edit C extension**: would follow the opencv-php pattern (route 2 for
  images, route 3 for the buildpack). Only worth doing if this PHP library proves too slow, and
  it isn't (section 5).

**Recommendation:** no extension. The corrector is a plain PHP class over the lexicon Ink
already pins, and this package pins the same one.

### 3. Prior art for the confusion costs (used, not invented)

- **OCR letter shapes: Tesseract `langdata/eng/eng.unicharambigs`** (Apache-2.0, 87 rules).
  It lists `rn→m`, `cl→d`, `li→h`, `vv→w`, `ii→u`, `in→m`, `ri→n`, `tl→d`, accented look-alikes
  (`ò→o`) and **`ti→u`**, which is exactly "Ttiesday". This library uses its multi-letter
  rules and adds two newspaper-type rules seen in our output: `n→h` ("tne") and `b→h` ("tbe").
- **Keyboard (typing)**: Aspell already does keyboard-aware typo analysis
  (`--sug-typo-analysis --keyboard=standard`, from `standard.kbd`). Hunspell `.aff` files encode
  the same idea with `KEY qwertyuiop|asdfghjkl|zxcvbnm`, `REP` (common replacements) and `MAP`
  (similar characters). The QWERTY table here is the same adjacency, with staggered rows.
- **Weighted candidate search**: SymSpell (symmetric delete, needs a frequency dictionary) and
  weighted Damerau–Levenshtein libraries. We don't need general edit distance: candidates come
  only from the confusion table, so the search is small and bounded.
- **Literature worth reading before tuning**: the ICDAR 2017/2019 post-OCR competitions; TICCL
  (Reynaert), which uses the corpus's own frequent forms as the lexicon, as our allowlist
  should; and the Chronicling-America error analyses (Nguyen, Jatowt et al.), which give
  confusion statistics for historical newspapers.

### 4. How it corrects

Two deterministic passes over tokens, applied in place (`ConfusionCorrector::correct()`). Each
pass returns `Correction{offset, original, replacement, rule, cost}`. `cost` is after the
closed-class bonus.

**Digit pass (OCR only).** Inside a number-like token, `o O ò ó → 0` and `l I i | → 1`
everywhere. `B Z z → 8 2` only with a digit on each side. S is left alone: in 1860s type
"1S62" is 1862, not 1562. Suffixes `st nd rd th d s c`
are kept ("3d" is a period ordinal), and a trailing `e` after a 2–3 digit number becomes `c`
("50e" → "50c"). The token must already hold at least as many real digits as look-alikes, so
"lo", "Io" and "Ol" are never touched. Results: "2o"→"20", "l0"→"10", "19l7"→"1917",
"l9th"→"19th", "2ò"→"20".

**Word pass.** A token the lexicon doesn't know is rewritten only when the confusion table
reaches **exactly one** lexicon word within budget. The budget is 0.7 for five letters or fewer,
1.2 above that, and at most two table edits. Guards:

- Known words are never changed. Real-word errors ("bad" for "had") are out of scope.
- Capitalised and ALL-CAPS tokens, and tokens of three letters or fewer, may only become a
  **closed-class word, a day or a month** ("Tne"→"The", "Ttiesday"→"Tuesday"). This keeps names
  such as Fauquier, Kilmarnock and Sperryville safe.
- Targets must be spelled **lower-case in the lexicon**. "PRC", "Hal" and "Nam" are known
  words, but "pre" must not become "prc".
- **Fragments are skipped.** A fragment is a token next to a hyphen, a token that joins its
  neighbour into a word ("dis trict"), a lower-case token opening a line, or a token that is the
  ending of two or more lexicon words ("ber", "ner", "liated"). Multi-column pages put a word's
  head in another column. Joining is a layout problem.
- **Period spellings count as words** (`HISTORICAL_FORMS`: gaol, connexion, waggon, despatch,
  burthen, shew …), and so does a caller-supplied allowlist (forms that recur across a
  publication). Without this, "gaol" is two vowel swaps from "goal".
- **Ambiguity means no change.** If a second candidate is within 0.25, the token is reported
  in `ambiguous` for review instead. Closed-class words get a 0.15 bonus as a crude frequency
  prior ("tlie" is "the" before it is "die").
- Letters dropped or inserted outside a shape rule are not repaired ("Novemer" stays). This is
  a deliberate miss.

**Output.** `CorrectionResult::text` (plain, for benchmark scoring), `::marked()`
(`T[u]esday`, `2[0]`, as Ink's PLAN asks), `::corrections` (with provenance) and `::ambiguous`.
In Ink, corrections belong beside the source text, like OCRonos proposals, never in place of it.

**Typing source** (`ErrorSource::Typing`): QWERTY neighbours plus swapped neighbours, one edit,
no digit pass. "hpuse"→"house" and "langauge"→"language" work. "hoise" (house or noise) is left
alone. This needs word frequencies before it is useful (section 6).

### 5. First measurement: Rappahannock News, 1949-11-03, page 1

This is the page from the Parse Judge comparison (the main session's scratchpad `r1949/`). I
counted wrong fixes by reading each edit in context. This is not a gold alignment.

| Version | rusto tiny | rusto small | rusto small (reading order) | ABBYY (LVA) |
|---|---|---|---|---|
| First cut, all Tesseract single-letter rules | 45 fixes, ~25 wrong | 39, ~20 wrong | — | 20, ~13 wrong |
| + lower-case targets, ≤3 letters closed-class, drop a↔o r→t u→a f→t | 31, ~11 wrong | 27, ~9 wrong | — | 8, ~4 wrong |
| + line-initial and word-tail fragments, `t→f` over short budget, cents needs 2 digits | **18, 0 wrong** | **17, 0 wrong** | **17, 0 wrong** | **4, 0 wrong** |

Mistral OCR 4.1 and Reducto got 0 fixes, as they should: there was nothing in the table to fix.
The fixes that survive are mostly **e→c** ("elub", "eream", "pieture", "characteristie",
"eounty", "Sehool", "whieh", "exeeption"), plus n→h ("tne", "neld"), stray accents ("bóard",
"pólls", "séparate"), "2ò"→"20", "50e"→"50c" and ABBYY's "Ttiesday". Speed: about 65 ms a
page including the lexicon load, and about 300k words/s once loaded (60k words in 0.2 s).

Every wrong fix in the first cut was a **column fragment or a short word**. Not one was a
name, which the capitalisation guard handled from the start.

**1863 Iowa issue (media-depot `.rend`, one block at a time, v2 with word counts from 674 issues):**
98 edits in 0.17 s, and about 8 of the 66 distinct edits are doubtful. Two changes came from
this issue. S was dropped from the digit rules ("1S62" is 1862). Word counts and the rule that
short results must be closed-class were added, because without them "bellion" became "hellion",
"iiii" became "mi" and "tlio" became "tho".

### 6. Evaluation plan

1. **Gold set.** Take 20–30 pages across the range we hold (1880s, 1900s, 1920s, 1949, 1970s,
   2009 Rappahannock, plus one Iowa or Bystander issue). Hand-correct 2–3 columns per page
   against the image. Add Ink's "OCR problems" bookmarks as they accumulate (collect before
   correcting).
2. **Runs.** For each engine (rusto tiny and small, ABBYY, Mistral, Reducto), run: no
   correction, digit pass only, digit + word pass, and OCRonos-Vintage.
3. **Metrics.** CER/WER against gold, before and after. **Edit precision**: correct edits
   divided by all edits, per rule (`digit`, `cents`, each shape rule). Count each wrong edit
   twice in a combined "net gain" figure. Also track edits per 1,000 words and ambiguous tokens
   per 1,000 words.
4. **Gate.** A rule stays on only if its precision is at least 0.98 over at least 50 edits on
   the gold set. Rules below that (the dropped a↔o, r→t, u→a, f→t) stay as data, off.
5. **Parse Judge.** Feed `->text` as a post-processed variant of each parser's output, so the
   judge scores corrected and raw side by side.

### 7. Next steps (in order of value)

1. **Corpus unigram frequencies** (per publication, from our own OCR, TICCL-style). These
   replace the closed-class bonus, break ties ("hoise", "teh"), and make the typing source
   usable. The frequent forms in a paper also become its allowlist: names that recur are names.
2. **A historical lexicon** grown from high-frequency OOV forms in pre-1920 issues, reviewed
   once, then pinned beside `HISTORICAL_FORMS`.
3. **Hyphen and column joining** belongs in the layout or reading-order step (rusto
   `layout_reading`, ALTO `HYP`). After that, the fragment guards can relax.
4. Wire it in as a media-depot `block_ocr` pass and a Harvest or Ink proposal step, with stored
   provenance, only after the gold set passes the gate (see "Where it is used" above).

Out of scope: real-word errors, missing words ("University f Virginia"), and anything a
language model would have to guess. OCRonos stays the tool for those, as a reviewed proposal.

## Tests

```bash
composer install && vendor/bin/phpunit
```
