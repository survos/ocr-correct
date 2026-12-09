<?php

declare(strict_types=1);

/*
 * Router for PHP's built-in server, for local tools such as Parse Judge:
 *
 *   php -S 127.0.0.1:8898 bin/serve.php        (or: composer serve)
 *
 * Bind to 127.0.0.1: there is no authentication. OCR_CORRECT_LEXICON overrides the
 * pinned English lexicon. The contract is in src/Http.php.
 */

use Survos\OcrCorrect\Http;

foreach ([dirname(__DIR__).'/vendor/autoload.php', dirname(__DIR__, 3).'/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        break;
    }
}

$lexicon = getenv('OCR_CORRECT_LEXICON');
[$status, $body] = (new Http(false === $lexicon || '' === $lexicon ? null : $lexicon))
    ->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/', (string) file_get_contents('php://input'));

http_response_code($status);
header('Content-Type: application/json; charset=utf-8');
echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
