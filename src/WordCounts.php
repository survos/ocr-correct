<?php

declare(strict_types=1);

namespace Survos\OcrCorrect;

/**
 * How often each lexicon word occurs in a corpus: the frequency prior for ConfusionCorrector.
 *
 * Count the collection's own OCR (TICCL-style), not a modern web list: an 1863 paper says
 * "rebellion" a hundred times and "hellion" never. Only words the lexicon knows are counted,
 * so OCR junk never becomes a target. A count says a word is *used*, not that a given
 * reading is right, which is why it only filters and ranks candidates.
 *
 * File format: one "word<TAB>count" per line, most frequent first, lower case.
 */
final class WordCounts
{
    /** @var array<string, int> */
    private array $counts = [];

    /** @param array<string, true>|null $lexicon lower-cased words to count; null counts every token */
    public function __construct(private readonly ?array $lexicon = null)
    {
    }

    public static function forLexicon(string $lexiconPath): self
    {
        $words = [];
        foreach (file($lexiconPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $word = trim(explode('/', $line, 2)[0]);
            if ('' !== $word && !str_starts_with($word, '#')) {
                $words[mb_strtolower($word)] = true;
            }
        }

        return new self($words);
    }

    public function add(string $text): void
    {
        preg_match_all('/\p{L}+(?:[\'’]\p{L}+)*/u', $text, $m);
        foreach ($m[0] as $token) {
            $word = mb_strtolower($token);
            if (null === $this->lexicon || isset($this->lexicon[$word])) {
                $this->counts[$word] = ($this->counts[$word] ?? 0) + 1;
            }
        }
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        arsort($this->counts);

        return $this->counts;
    }

    public function write(string $path, int $min = 1): void
    {
        $out = '';
        foreach ($this->counts() as $word => $count) {
            if ($count >= $min) {
                $out .= $word."\t".$count."\n";
            }
        }
        if (false === file_put_contents($path, $out)) {
            throw new \RuntimeException('Cannot write '.$path);
        }
    }

    /** @return array<string, int> */
    public static function read(string $path): array
    {
        $handle = @fopen($path, 'rb') ?: throw new \RuntimeException('Word counts are unavailable: '.$path);
        $counts = [];
        while (($line = fgets($handle)) !== false) {
            $parts = explode("\t", rtrim($line, "\r\n"));
            if (2 === count($parts) && ctype_digit($parts[1])) {
                $counts[(string) $parts[0]] = (int) $parts[1];
            }
        }
        fclose($handle);

        return $counts;
    }
}
