<?php

declare(strict_types=1);

namespace Survos\OcrCorrect;

final readonly class CorrectionResult
{
    /**
     * @param list<Correction>            $corrections applied, in text order
     * @param array<string, list<string>> $ambiguous   unknown tokens with two or more near candidates, left alone
     */
    public function __construct(
        public string $original,
        public string $text,
        public array $corrections,
        public array $ambiguous,
    ) {
    }

    /** The corrected text with every supplied character bracketed, for readers and review. */
    public function marked(): string
    {
        $out = '';
        $at = 0;
        foreach ($this->corrections as $c) {
            $out .= substr($this->original, $at, $c->offset - $at).$c->marked();
            $at = $c->offset + strlen($c->original);
        }

        return $out.substr($this->original, $at);
    }
}
