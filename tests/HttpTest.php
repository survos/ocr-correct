<?php

declare(strict_types=1);

namespace Survos\OcrCorrect\Tests;

use PHPUnit\Framework\TestCase;
use Survos\OcrCorrect\ConfusionCorrector;
use Survos\OcrCorrect\Http;

final class HttpTest extends TestCase
{
    public function testCorrectsMarkdownWithProvenance(): void
    {
        [$status, $body] = (new Http())->handle('POST', '/v1/correct', '{"markdown":"on Ttiesday at 2o past l0"}');

        self::assertSame(200, $status);
        self::assertSame('on Tuesday at 20 past 10', $body['markdown']);
        self::assertSame($body['markdown'], $body['text']);
        self::assertSame('on T[u]esday at 2[0] past [1]0', $body['marked']);
        self::assertSame(['offset' => 3, 'original' => 'Ttiesday', 'replacement' => 'Tuesday', 'rule' => 'shape', 'cost' => 0.35], $body['corrections'][0]);
        self::assertSame(ConfusionCorrector::VERSION, $body['corrector']['version']);
        self::assertSame(64, strlen($body['corrector']['lexiconSha256']));
    }

    public function testAllowlistAndErrors(): void
    {
        $http = new Http();
        self::assertSame('tne', $http->handle('POST', '/v1/correct', '{"text":"tne","allowlist":["tne"]}')[1]['markdown']);
        self::assertSame(400, $http->handle('POST', '/v1/correct', '{"markdown":3}')[0]);
        self::assertSame(400, $http->handle('POST', '/v1/correct', '{"markdown":"x","source":"ink"}')[0]);
        self::assertSame(400, $http->handle('POST', '/v1/correct', 'nope')[0]);
        self::assertSame(405, $http->handle('GET', '/v1/correct', '')[0]);
        self::assertSame(404, $http->handle('POST', '/v2', '')[0]);
        self::assertTrue($http->handle('GET', '/health', '')[1]['ok']);
    }
}
