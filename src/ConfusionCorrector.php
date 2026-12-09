<?php

declare(strict_types=1);

namespace Survos\OcrCorrect;

/**
 * Conservative post-correction for OCR'd (or typed) text: fixes only what a lexicon and a
 * table of known confusions agree on, and leaves everything else as printed.
 *
 * Two passes, both deterministic:
 *  1. Digits. Inside a number-like token, letters shaped like digits become digits
 *     ("2o" → "20", "19l7" → "1917", "l9th" → "19th"), and a trailing "e" after a small
 *     number becomes "c" ("50e" → "50c"). The token must already hold at least as many
 *     real digits as look-alikes, so "lo", "Io" and "Ol" are never touched.
 *  2. Words. A token the lexicon does not know is rewritten only if the confusion table
 *     reaches exactly one known word cheaply. OCR costs come from letter shapes (most from
 *     Tesseract's eng.unicharambigs); typing costs from QWERTY neighbours.
 *
 * Guards, because a wrong fix costs more than a missed one:
 *  - known words are never changed (no real-word correction: "bad"/"had" stay as read);
 *  - Capitalised and ALL-CAPS tokens may only become a closed-class word, a day or a month
 *    ("Tne" → "The", "Ttiesday" → "Tuesday"), never an arbitrary dictionary word, so names
 *    such as "Fauquier" or "Kilmarnock" survive;
 *  - the caller's allowlist (forms attested across a publication) and the period spellings
 *    below count as known;
 *  - short tokens (5 letters or fewer) get one cheap edit at most, so "gaol" cannot walk to
 *    "goal" by two vowel swaps;
 *  - two near candidates means no change; the token is reported as ambiguous instead.
 *
 * Nothing here inserts or deletes letters that are not part of a shape confusion, so
 * "Novemer" (a dropped "b") is left alone: that is a deliberate miss.
 */
final class ConfusionCorrector
{
    /**
     * As read → as printed, with a cost. Shape splits and merges from Tesseract's
     * langdata/eng/eng.unicharambigs (Apache-2.0), plus newspaper-type additions marked (*).
     *
     * @var array<string, array<string, float>>
     */
    private const OCR_SHAPES = [
        'rn' => ['m' => 0.4], 'in' => ['m' => 0.6], 'ni' => ['m' => 0.6], 'iii' => ['m' => 0.5],
        'cl' => ['d' => 0.4], 'ri' => ['n' => 0.6], 'rr' => ['n' => 0.6], 'rm' => ['nn' => 0.6],
        'li' => ['h' => 0.4], 'lr' => ['h' => 0.5], 'lx' => ['h' => 0.6], 'ii' => ['u' => 0.4, 'n' => 0.5],
        'vv' => ['w' => 0.4], 'tl' => ['d' => 0.6], 'tr' => ['d' => 0.6, 'n' => 0.7],
        'ti' => ['u' => 0.5, 'd' => 0.6], 'ur' => ['in' => 0.6], 'un' => ['im' => 0.6], 'ux' => ['in' => 0.6],
        'xn' => ['m' => 0.6], 'di' => ['th' => 0.6], 'ld' => ['ki' => 0.6],
        // Single letters: real, but cheap enough to do damage, so they cost more.
        // Tesseract also lists a<->o, f->t, r->t and u->a. On the 1949 Rappahannock page they
        // made only wrong fixes ("foor" -> "foot", "staf" -> "stat", "spon" -> "span"), so they
        // stay out until an evaluation set says otherwise.
        'e' => ['c' => 0.7], 'c' => ['e' => 0.7],
        't' => ['f' => 0.8],                    // over the short-word budget: "tist" is not "fist"
        'n' => ['h' => 0.6],                    // (*) "tne": the ascender of h broken off
        'b' => ['h' => 0.6],                    // (*) "tbe"
        // Diacritics an engine invents on worn type.
        'ò' => ['o' => 0.3], 'ó' => ['o' => 0.3], 'à' => ['a' => 0.3], 'á' => ['a' => 0.3],
        'è' => ['e' => 0.3], 'é' => ['e' => 0.3], 'í' => ['i' => 0.3], 'ú' => ['u' => 0.3], 'ñ' => ['n' => 0.3],
        // Digits inside a word.
        '1' => ['l' => 0.5, 'i' => 0.5], '0' => ['o' => 0.4], '5' => ['s' => 0.6],
    ];

    /** Look-alikes that become digits anywhere inside a number. */
    private const DIGIT_LIKE = ['o' => '0', 'O' => '0', 'ò' => '0', 'ó' => '0',
        'l' => '1', 'I' => '1', 'i' => '1', '|' => '1'];

    /**
     * Look-alikes that become digits only with a digit on each side ("1B9" → "189"). Not S: in
     * 1860s type "1S62" is 1862 and in later type "1S9" may be 159, so S is left as read.
     */
    private const DIGIT_LIKE_FLANKED = ['B' => '8', 'Z' => '2', 'z' => '2'];

    /** What a Capitalised or ALL-CAPS unknown token may become. Anything else may be a name. */
    private const CLOSED_CLASS = ['the', 'and', 'of', 'to', 'in', 'for', 'from', 'with', 'that', 'this',
        'which', 'what', 'when', 'where', 'who', 'will', 'was', 'were', 'has', 'have', 'had', 'his', 'her',
        'their', 'they', 'there', 'then', 'than', 'them', 'but', 'not', 'are', 'all', 'any', 'one', 'our',
        'mr', 'mrs', 'miss', 'messrs', 'county', 'court', 'church', 'school', 'street', 'notice',
        'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday',
        'january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september',
        'october', 'november', 'december'];

    /** Period spellings a modern lexicon lacks; they are words, not errors. Extend per corpus. */
    public const HISTORICAL_FORMS = ['gaol', 'gaoler', 'connexion', 'waggon', 'waggons', 'despatch',
        'despatched', 'burthen', 'shew', 'shewn', 'shewed', 'staid', 'clew', 'phrenzy', 'intrust',
        'inclose', 'inclosed', 'segar', 'segars', 'ancle', 'befal', 'controul', 'chesnut', 'dropt',
        'stopt', 'wrapt', 'mamma', 'papa', 'recal', 'surprize', 'teaze', 'visiter', 'visiters'];

    private const CLOSED_CLASS_BONUS = 0.15;

    private const QWERTY = ['qwertyuiop', 'asdfghjkl', 'zxcvbnm'];

    /** @var array<string, array{array<string, true>, array<string, true>}> lexicons by path, loaded once per process */
    private static array $lexicons = [];

    /** @var array<string, true> any entry, lower-cased: decides whether a token is already a word */
    private readonly array $known;
    /** @var array<string, true> entries the lexicon spells in lower case: the only valid targets */
    private readonly array $targets;
    /** @var array<string, true> */
    private readonly array $closed;
    /** @var array<string, array<string, float>> */
    private readonly array $table;
    private readonly int $minCount;
    /** @var list<string>|null lexicon words reversed and sorted, to count words ending in a tail */
    private ?array $reversed = null;

    /**
     * @param list<string>            $allowlist          forms known to be right here (recurring names, local words)
     * @param bool                    $interleavedColumns true for whole-page text, where a line can open with the tail of a
     *                                                    word from another column; false for one block or column of text
     *                                                    (an ALTO TextBlock), where a line start is just a line start
     * @param array<string, int>|null $counts             word counts from the collection itself (WordCounts); when given, a
     *                                                    target must occur at least $minPerMillion times per million counted
     *                                                    words, so "bellion" cannot become "hellion" in papers that never print it
     */
    public function __construct(
        string $lexiconPath,
        private readonly ErrorSource $source = ErrorSource::Ocr,
        array $allowlist = [],
        private readonly bool $interleavedColumns = true,
        private readonly ?array $counts = null,
        float $minPerMillion = 2.0,
    ) {
        $this->minCount = null === $counts ? 0 : max(5, (int) ceil(array_sum($counts) * $minPerMillion / 1e6));
        [$known, $targets] = self::lexicon($lexiconPath);
        foreach ([...self::HISTORICAL_FORMS, ...$allowlist] as $word) {
            $known[mb_strtolower($word)] = $targets[mb_strtolower($word)] = true;
        }
        $this->known = $known;
        $this->closed = array_fill_keys(self::CLOSED_CLASS, true);
        // "PRC", "Hal" and "Nam" are known, but "pre" must not become "prc"; the lexicon
        // capitalises "Tuesday" and "Mr", which closed-class targets put back.
        $this->targets = $targets + $this->closed;
        $this->table = ErrorSource::Ocr === $source ? self::OCR_SHAPES : self::qwertyTable();
    }

    /** Names this rule set in stored provenance; bump when the table or a guard changes. */
    public const VERSION = 'confusion-v2';

    /** The English lexicon this package pins: spell-checker/dictionary-en's en.dic (0BSD). */
    public static function englishLexiconPath(): string
    {
        $dir = \Composer\InstalledVersions::isInstalled('spell-checker/dictionary-en')
            ? \Composer\InstalledVersions::getInstallPath('spell-checker/dictionary-en')
            : null;
        $path = null === $dir ? '' : realpath($dir.'/en.dic');

        return $path ?: throw new \RuntimeException('spell-checker/dictionary-en is not installed; pass a lexicon path instead.');
    }

    /** @param list<string> $allowlist */
    public static function english(ErrorSource $source = ErrorSource::Ocr, array $allowlist = [], bool $interleavedColumns = true): self
    {
        return new self(self::englishLexiconPath(), $source, $allowlist, $interleavedColumns);
    }

    public function correct(string $text): CorrectionResult
    {
        $corrections = [];
        $ambiguous = [];
        preg_match_all('/[\p{L}\p{N}|](?:[\p{L}\p{N}|\'’]|[.,:\/](?=[\p{L}\p{N}|]))*/u', $text, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$token, $offset]) {
            $fix = ErrorSource::Ocr === $this->source ? $this->digits($token, $offset) : null;
            $fix ??= $this->word($token, $offset, $text, $ambiguous);
            if (null !== $fix) {
                $corrections[] = $fix;
            }
        }

        $out = '';
        $at = 0;
        foreach ($corrections as $c) {
            $out .= substr($text, $at, $c->offset - $at).$c->replacement;
            $at = $c->offset + strlen($c->original);
        }

        return new CorrectionResult($text, $out.substr($text, $at), $corrections, $ambiguous);
    }

    private function digits(string $token, int $offset): ?Correction
    {
        $like = implode('', array_map(static fn (string $c): string => preg_quote($c, '/'),
            [...array_keys(self::DIGIT_LIKE), ...array_keys(self::DIGIT_LIKE_FLANKED)]));
        if (1 !== preg_match('/^(?<core>[0-9'.$like.'][0-9'.$like.',.:\/]*?)(?<suffix>st|nd|rd|th|d|s|c|e)?$/u', $token, $p)) {
            return null;
        }
        $chars = mb_str_split($p['core']);
        $real = count(array_filter($chars, static fn (string $c): bool => ctype_digit($c)));
        $out = [];
        $swapped = 0;
        foreach ($chars as $i => $c) {
            if (isset(self::DIGIT_LIKE[$c])) {
                $out[] = self::DIGIT_LIKE[$c];
                ++$swapped;
            } elseif (isset(self::DIGIT_LIKE_FLANKED[$c])
                && ctype_digit($chars[$i - 1] ?? '') && ctype_digit($chars[$i + 1] ?? '')) {
                $out[] = self::DIGIT_LIKE_FLANKED[$c];
                ++$swapped;
            } else {
                $out[] = $c;
            }
        }
        $core = implode('', $out);
        if (0 === $real || $real < $swapped || 1 !== preg_match('/^[0-9][0-9,.:\/]*$/', $core)) {
            return null;
        }
        $suffix = $p['suffix'] ?? '';
        $rule = 'digit';
        if ('e' === $suffix) {
            if (strlen($core) < 2 || strlen($core) > 3 || !ctype_digit($core)) {
                return null;           // "1880e" is not a price, and "(5e" was "(See"
            }
            $suffix = 'c';
            $rule = 0 === $swapped ? 'cents' : 'digit';
        }
        $replacement = $core.$suffix;

        return $replacement === $token ? null : new Correction($offset, $token, $replacement, $rule, 0.0);
    }

    /** @param array<string, list<string>> $ambiguous */
    private function word(string $token, int $offset, string $text, array &$ambiguous): ?Correction
    {
        // Letters first; no apostrophes, inner punctuation or mostly-digit tokens.
        if (1 !== preg_match('/^\p{L}[\p{L}\p{N}]+$/u', $token) || mb_strlen($token) < 3) {
            return null;
        }
        $lower = mb_strtolower($token);
        if (isset($this->known[$lower])) {
            return null;
        }
        if ($this->isFragment($token, $offset, $text)) {
            return null;
        }
        $shape = $this->caseShape($token);
        $closedOnly = 'lower' !== $shape || mb_strlen($token) <= 3;   // "tae" is not "toe"
        $budget = mb_strlen($token) <= 5 ? 0.7 : 1.2;

        $found = [];
        foreach ($this->candidates($lower, $budget) as $candidate => $cost) {
            if (!isset($this->targets[$candidate])) {
                continue;
            }
            if (($closedOnly || mb_strlen($candidate) <= 3) && !isset($this->closed[$candidate])) {
                continue;   // short words are where OCR junk lives: "tlio" is not "tho", "iiii" is not "mi"
            }
            if (null !== $this->counts && !isset($this->closed[$candidate]) && ($this->counts[$candidate] ?? 0) < $this->minCount) {
                continue;   // a word this collection does not use is not a plausible reading
            }
            // A crude frequency prior: closed-class words are the commonest in any paper, so
            // "tlie" is "the" before it is "die". A corpus unigram table should replace this.
            $found[$candidate] = isset($this->closed[$candidate]) ? max(0.0, $cost - self::CLOSED_CLASS_BONUS) : $cost;
        }
        if ([] === $found) {
            return null;
        }
        asort($found);
        $best = array_key_first($found);
        $near = array_keys(array_filter($found, static fn (float $c): bool => $c <= $found[$best] + 0.25));
        if (count($near) > 1) {
            $ambiguous[$token] = $near;

            return null;
        }

        return new Correction($offset, $token, $this->recase($best, $shape), ErrorSource::Ocr === $this->source ? 'shape' : 'typing', $found[$best]);
    }

    /**
     * Half of a word broken across a line or column: "Rappahan-" / "nock", "dis trict".
     * Multi-column pages interleave columns line by line, so the other half is often not on
     * the line before; a lower-case unknown word opening a line that follows any line-break
     * hyphen is therefore treated as a fragment too. Fragments are a joining problem, not a
     * spelling one, and are left for the layout step.
     */
    private function isFragment(string $token, int $offset, string $text): bool
    {
        $before = substr($text, max(0, $offset - 200), min(200, $offset));
        if (str_starts_with(substr($text, $offset + strlen($token), 1), '-') || 1 === preg_match('/-\s*$/u', $before)) {
            return true;
        }
        if (1 === preg_match('/(\p{L}+)\s+$/u', $before, $m) && isset($this->known[mb_strtolower($m[1].$token)])) {
            return true;                                   // "dis trict", "Novem ber"
        }
        // Opening a line in lower case: on a multi-column page, usually the tail of a word
        // whose head is in the next column ("nock", "erated", "trict"). Measured on the 1949
        // page, every such rewrite was wrong.
        if ($this->interleavedColumns && 1 === preg_match('/(?:^|\n)[ \t>#*]*$/u', $before) && mb_strtolower($token) === $token) {
            return true;
        }

        // The ending of several words ("ber", "ner", "liated"): most likely a word's tail whose
        // head the engine put elsewhere, whatever the line looks like.
        return $this->endsWords(mb_strtolower($token)) >= 2;
    }

    /** How many lexicon words (longer than $tail) end in $tail; two binary searches over reversed words. */
    private function endsWords(string $tail): int
    {
        if (null === $this->reversed) {
            $reversed = array_map(static fn (string $w): string => implode('', array_reverse(mb_str_split($w))), array_keys($this->targets));
            sort($reversed, SORT_STRING);
            $this->reversed = $reversed;
        }
        $key = implode('', array_reverse(mb_str_split($tail)));
        $lo = $this->lowerBound($key);
        $hi = $this->lowerBound($key."\u{10FFFF}");
        $exact = ($this->reversed[$lo] ?? null) === $key ? 1 : 0;

        return $hi - $lo - $exact;
    }

    private function lowerBound(string $key): int
    {
        [$lo, $hi] = [0, count($this->reversed ?? [])];
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if (strcmp($this->reversed[$mid], $key) < 0) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo;
    }

    /**
     * Every string reachable from $word by at most two table edits within $budget, with its cheapest cost.
     *
     * @return array<string, float>
     */
    private function candidates(string $word, float $budget): array
    {
        $seen = [$word => 0.0];
        $frontier = [$word => 0.0];
        $depth = ErrorSource::Ocr === $this->source ? 2 : 1;
        for ($d = 0; $d < $depth; ++$d) {
            $next = [];
            foreach ($frontier as $w => $cost) {
                foreach ($this->edits($w) as $candidate => $step) {
                    $total = $cost + $step;
                    if ($total <= $budget + 1e-9 && $total < ($seen[$candidate] ?? INF)) {
                        $seen[$candidate] = $next[$candidate] = $total;
                    }
                }
            }
            $frontier = $next;
        }
        unset($seen[$word]);

        return $seen;
    }

    /** @return iterable<string, float> */
    private function edits(string $w): iterable
    {
        foreach ($this->table as $from => $tos) {
            $from = (string) $from;   // "1", "0" and "5" arrive as int keys
            $at = 0;
            while (($at = strpos($w, $from, $at)) !== false) {
                foreach ($tos as $to => $cost) {
                    yield substr($w, 0, $at).(string) $to.substr($w, $at + strlen($from)) => $cost;
                }
                ++$at;
            }
        }
        if (ErrorSource::Typing === $this->source) {
            $chars = mb_str_split($w);
            for ($i = 0; $i < count($chars) - 1; ++$i) {   // swapped neighbours: "teh"
                $t = $chars;
                [$t[$i], $t[$i + 1]] = [$t[$i + 1], $t[$i]];
                yield implode('', $t) => 0.5;
            }
        }
    }

    /** QWERTY: each key → its physical neighbours at cost 0.5. @return array<string, array<string, float>> */
    private static function qwertyTable(): array
    {
        $pos = [];
        foreach (self::QWERTY as $r => $row) {
            foreach (str_split($row) as $c => $key) {
                $pos[$key] = [$r, $c + 0.5 * $r];   // rows are staggered by half a key
            }
        }
        $table = [];
        foreach ($pos as $a => [$ra, $ca]) {
            foreach ($pos as $b => [$rb, $cb]) {
                if ($a !== $b && abs($ra - $rb) <= 1 && abs($ca - $cb) <= 1.0) {
                    $table[$a][$b] = 0.5;
                }
            }
        }

        return $table;
    }

    private function caseShape(string $token): string
    {
        return match (true) {
            mb_strtolower($token) === $token => 'lower',
            mb_strtoupper($token) === $token => 'upper',
            default => 'capital',
        };
    }

    private function recase(string $word, string $shape): string
    {
        return match ($shape) {
            'upper' => mb_strtoupper($word),
            'capital' => mb_strtoupper(mb_substr($word, 0, 1)).mb_substr($word, 1),
            default => $word,
        };
    }

    /** @return array{array<string, true>, array<string, true>} [any entry lower-cased, lower-case entries] */
    private static function lexicon(string $path): array
    {
        if (isset(self::$lexicons[$path])) {
            return self::$lexicons[$path];
        }
        $handle = @fopen($path, 'rb') ?: throw new \RuntimeException('Lexicon is unavailable: '.$path);
        $words = $lower = [];
        while (($line = fgets($handle)) !== false) {
            $word = trim(explode('/', $line, 2)[0]);   // tolerate Hunspell affix flags
            if ('' !== $word && !str_starts_with($word, '#')) {
                $words[mb_strtolower($word)] = true;
                if (mb_strtolower($word) === $word) {
                    $lower[$word] = true;
                }
            }
        }
        fclose($handle);

        return self::$lexicons[$path] = [$words, $lower];
    }
}
