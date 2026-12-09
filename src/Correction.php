<?php

declare(strict_types=1);

namespace Survos\OcrCorrect;

/** One change to the text: where, what was printed (as read), what replaced it, and why. */
final readonly class Correction
{
    public function __construct(
        /** Byte offset of the token in the input text. */
        public int $offset,
        public string $original,
        public string $replacement,
        /** 'digit', 'cents', 'shape' or 'typing'. */
        public string $rule,
        public float $cost,
    ) {
    }

    /** The replacement with the supplied characters bracketed: "T[u]esday", "2[0]". */
    public function marked(): string
    {
        $a = mb_str_split($this->original);
        $b = mb_str_split($this->replacement);
        $prefix = 0;
        while ($prefix < count($a) && $prefix < count($b) && $a[$prefix] === $b[$prefix]) {
            ++$prefix;
        }
        $suffix = 0;
        while ($suffix < count($a) - $prefix && $suffix < count($b) - $prefix
            && $a[count($a) - 1 - $suffix] === $b[count($b) - 1 - $suffix]) {
            ++$suffix;
        }

        return implode('', array_slice($b, 0, $prefix))
            .'['.implode('', array_slice($b, $prefix, count($b) - $prefix - $suffix)).']'
            .implode('', array_slice($b, count($b) - $suffix));
    }
}
