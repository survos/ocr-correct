<?php

declare(strict_types=1);

namespace Survos\OcrCorrect\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Survos\OcrCorrect\ConfusionCorrector;
use Survos\OcrCorrect\ErrorSource;

final class ConfusionCorrectorTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function fixes(): iterable
    {
        yield 'digits in a time' => ['at 2o minutes past l0', 'at 20 minutes past 10'];
        yield 'year' => ['in 19l7 the', 'in 1917 the'];
        yield 'accented zero' => ['2ò cents', '20 cents'];
        yield 'cents' => ['price 50e a dozen', 'price 50c a dozen'];
        yield 'ordinal' => ['the l9th of May', 'the 19th of May'];
        yield 'broken h' => ['Tne meeting of tne board', 'The meeting of the board'];
        yield 'li for h' => ['in tlie court', 'in the court'];
        yield 'rn for m' => ['this rnorning', 'this morning'];
        yield 'ti for u' => ['on Ttiesday last', 'on Tuesday last'];
    }

    #[DataProvider('fixes')]
    public function testFixes(string $read, string $printed): void
    {
        self::assertSame($printed, (new ConfusionCorrector(ConfusionCorrector::englishLexiconPath()))->correct($read)->text);
    }

    /** @return iterable<string, array{string}> */
    public static function leftAlone(): iterable
    {
        yield 'period spelling' => ['taken to the gaol'];
        yield 'names' => ['Mr. Fauquier of Kilmarnock'];
        yield 'short letter tokens' => ['lo and behold, Io'];
        yield 'period ordinal' => ['the 3d inst.'];
        yield 'decade' => ['the 1880s'];
        yield 'dropped letter is not a shape error' => ['Novemer'];
        yield 'real words stay' => ['he bad a horse'];
    }

    #[DataProvider('leftAlone')]
    public function testLeavesAlone(string $text): void
    {
        $result = (new ConfusionCorrector(ConfusionCorrector::englishLexiconPath()))->correct($text);
        self::assertSame($text, $result->text, json_encode($result->corrections) ?: '');
    }

    public function testMarksSuppliedCharacters(): void
    {
        $result = (new ConfusionCorrector(ConfusionCorrector::englishLexiconPath()))->correct('on Ttiesday at 2o past l0');
        self::assertSame('on T[u]esday at 2[0] past [1]0', $result->marked());
        self::assertSame(['shape', 'digit', 'digit'], array_map(static fn ($c) => $c->rule, $result->corrections));
    }

    public function testAllowlistProtectsLocalForms(): void
    {
        $corrector = new ConfusionCorrector(ConfusionCorrector::englishLexiconPath(), allowlist: ['tne']);
        self::assertSame('tne', $corrector->correct('tne')->text);
    }

    public function testTypingUsesKeyboardNeighbours(): void
    {
        $corrector = new ConfusionCorrector(ConfusionCorrector::englishLexiconPath(), ErrorSource::Typing);
        self::assertSame('the house', $corrector->correct('the hpuse')->text);   // p is next to o
        self::assertSame('2o', $corrector->correct('2o')->text, 'no digit pass for typed text');
    }

    public function testTypingWithoutFrequenciesStaysConservative(): void
    {
        // "hoise" is one keystroke from "house" and "noise"; with no frequencies it is left alone.
        $result = (new ConfusionCorrector(ConfusionCorrector::englishLexiconPath(), ErrorSource::Typing))->correct('a hoise in teh langauge');
        self::assertSame('a hoise in the language', $result->text);
        self::assertArrayHasKey('hoise', $result->ambiguous);
    }

    public function testOneColumnBlocksCorrectLineStarts(): void
    {
        $page = new ConfusionCorrector(ConfusionCorrector::englishLexiconPath());
        $block = new ConfusionCorrector(ConfusionCorrector::englishLexiconPath(), interleavedColumns: false);
        self::assertSame("the 4-H\nelub met", $page->correct("the 4-H\nelub met")->text);
        self::assertSame("the 4-H\nclub met", $block->correct("the 4-H\nelub met")->text);
        self::assertSame("Rappahan-\nnock", $block->correct("Rappahan-\nnock")->text, 'a hyphenated tail is still a fragment');
    }

    public function testCountsKeepRareWordsOutOfReach(): void
    {
        $path = ConfusionCorrector::englishLexiconPath();
        $plain = new ConfusionCorrector($path, interleavedColumns: false);
        self::assertSame('a hellion', $plain->correct('a bellion')->text, 'without counts, any lexicon word will do');

        $counts = new \Survos\OcrCorrect\WordCounts(['rebellion' => true, 'club' => true]);
        $counts->add(str_repeat('the rebellion and the club ', 10));
        $counted = new ConfusionCorrector($path, interleavedColumns: false, counts: $counts->counts());
        self::assertSame('a bellion of the club', $counted->correct('a bellion of the elub')->text);
    }

    public function testSIsNotADigit(): void
    {
        self::assertSame('in 1S62', (new ConfusionCorrector(ConfusionCorrector::englishLexiconPath()))->correct('in 1S62')->text);
    }
}
