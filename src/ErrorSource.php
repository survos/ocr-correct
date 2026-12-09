<?php

declare(strict_types=1);

namespace Survos\OcrCorrect;

/** Where an error came from, which decides what counts as a near miss. */
enum ErrorSource: string
{
    /** Letter shapes: "rn" for "m", "ti" for "u", "n" for a broken "h". */
    case Ocr = 'ocr';
    /** QWERTY neighbours and swapped letters: "og" for "of". */
    case Typing = 'typing';
}
