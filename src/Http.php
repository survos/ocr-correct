<?php

declare(strict_types=1);

namespace Survos\OcrCorrect;

/**
 * The JSON contract behind bin/serve.php, kept apart from the server so it can be tested
 * and reused (a Symfony controller can call handle() directly).
 *
 *   GET  /health      → {"ok": true, "corrector": {...}}
 *   POST /v1/correct  {"markdown": "...", "source": "ocr"|"typing", "allowlist": ["Fauquier"], "interleavedColumns": true}
 *                     → {"markdown", "marked", "corrections": [...], "ambiguous": {...}, "corrector": {...}}
 *
 * "text" is accepted as a synonym for "markdown"; the reply carries both names.
 */
final class Http
{
    public const MAX_BYTES = 2_000_000;

    /** @var array<string, ConfusionCorrector> keyed by source; allowlisted requests get their own */
    private array $correctors = [];

    public function __construct(private readonly ?string $lexiconPath = null)
    {
    }

    /** @return array{int, array<string, mixed>} status and JSON body */
    public function handle(string $method, string $path, string $body): array
    {
        $path = rtrim(parse_url($path, PHP_URL_PATH) ?: '/', '/') ?: '/';
        if ('/health' === $path && 'GET' === $method) {
            return [200, ['ok' => true, 'corrector' => $this->about()]];
        }
        if ('/v1/correct' !== $path) {
            return [404, ['error' => 'Not found: use POST /v1/correct or GET /health']];
        }
        if ('POST' !== $method) {
            return [405, ['error' => 'POST only']];
        }
        if (strlen($body) > self::MAX_BYTES) {
            return [413, ['error' => 'Body over '.self::MAX_BYTES.' bytes']];
        }
        try {
            $in = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [400, ['error' => 'Invalid JSON: '.$e->getMessage()]];
        }
        $text = is_array($in) ? ($in['markdown'] ?? $in['text'] ?? null) : null;
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
            return [400, ['error' => 'Send {"markdown": "<UTF-8 text>"}']];
        }
        $source = ErrorSource::tryFrom((string) ($in['source'] ?? 'ocr'));
        if (null === $source) {
            return [400, ['error' => 'source must be "ocr" or "typing"']];
        }
        $allowlist = array_values(array_filter((array) ($in['allowlist'] ?? []), 'is_string'));
        $interleaved = (bool) ($in['interleavedColumns'] ?? true);   // false for one ALTO block or column

        $result = $this->corrector($source, $allowlist, $interleaved)->correct($text);

        return [200, [
            'markdown' => $result->text,
            'text' => $result->text,
            'marked' => $result->marked(),
            'corrections' => array_map(static fn (Correction $c): array => [
                'offset' => $c->offset, 'original' => $c->original, 'replacement' => $c->replacement,
                'rule' => $c->rule, 'cost' => $c->cost,
            ], $result->corrections),
            'ambiguous' => (object) $result->ambiguous,
            'corrector' => $this->about() + ['source' => $source->value, 'interleavedColumns' => $interleaved],
        ]];
    }

    /** @param list<string> $allowlist */
    private function corrector(ErrorSource $source, array $allowlist, bool $interleaved): ConfusionCorrector
    {
        $path = $this->lexiconPath ?? ConfusionCorrector::englishLexiconPath();
        if ([] !== $allowlist) {
            return new ConfusionCorrector($path, $source, $allowlist, $interleaved);   // the lexicon itself stays cached
        }

        return $this->correctors[$source->value.($interleaved ? ':page' : ':block')] ??= new ConfusionCorrector($path, $source, [], $interleaved);
    }

    /** @return array<string, string> */
    private function about(): array
    {
        $path = $this->lexiconPath ?? ConfusionCorrector::englishLexiconPath();

        return ['name' => 'survos/ocr-correct', 'version' => ConfusionCorrector::VERSION, 'lexicon' => basename($path),
            'lexiconSha256' => hash_file('sha256', $path) ?: ''];
    }
}
