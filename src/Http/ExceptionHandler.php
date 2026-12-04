<?php

declare(strict_types=1);

namespace CentralCatalog\Http;

/**
 * Handler global pentru excepții necaptate (HTTP 500).
 *
 * Detaliile (clasă, mesaj, fișier, linie) se loghează doar în log.
 * Clientul primește exclusiv un răspuns JSON generic, cu headerele de
 * securitate standard ale aplicației.
 *
 * Este înregistrat din public/index.php prin
 * set_exception_handler([ExceptionHandler::class, 'handle']).
 */
final class ExceptionHandler
{
    const GENERIC_MESSAGE = 'Eroare internă.';

    public static function handle(\Throwable $t): void
    {
        // error_log folosește destinația configurată de Logger::configure().
        error_log(sprintf('%s: %s la %s:%d', get_class($t), $t->getMessage(), $t->getFile(), $t->getLine()));

        $response = new Response(500, ['status' => 'error', 'error' => self::GENERIC_MESSAGE]);

        if (!headers_sent()) {
            http_response_code($response->getStatus());
            foreach ($response->getHeaders() as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        echo $response->serialize();
    }
}
