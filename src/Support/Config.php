<?php

declare(strict_types=1);

namespace CentralCatalog\Support;

/**
 * Încarcă și expune configurarea aplicației.
 *
 * Clasa este o simplă fereastră de acces în jurul matricei returnate de
 * config/app.php. Nu conține logică de business și nu accesează direct
 * $_SERVER / $_ENV — sursa adevărată de configurare este fișierul PHP.
 */
class Config
{
    /** @var array<string, mixed> */
    private $values = [];

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values)
    {
        $this->values = $values;
    }

    /**
     * Încarcă configurarea din fișierul standard al proiectului.
     */
    public static function load(string $path = null): self
    {
        if ($path === null) {
            $path = dirname(__DIR__, 2) . '/config/app.php';
        }

        $values = require $path;
        if (!is_array($values)) {
            throw new \RuntimeException('Configurația trebuie să fie un array asociativ.');
        }

        return new self($values);
    }

    /**
     * @return mixed
     */
    public function get(string $key, $default = null)
    {
        return $this->values[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->values;
    }

    /**
     * Încarcă și validează tokenul scannerului dintr-un fișier de secrete.
     *
     * @param string $path Calea absolută către fișierul de secrete.
     * @return string|null Tokenul validat sau null.
     */
    public static function loadScannerToken(string $path): ?string
    {
        return self::loadSecret($path, 'scanner_token');
    }

    /**
     * Citește o valoare text din fișierul de secrete (return [...]).
     * Valoarea trebuie să fie un șir nevid, fără spații sau caractere de control.
     *
     * @return string|null Valoarea validată sau null (fișier lipsă, cheie lipsă, valoare invalidă).
     */
    public static function loadSecret(string $path, string $key): ?string
    {
        if (!is_file($path)) {
            return null;
        }

        try {
            $secrets = @include $path;

            if (
                is_array($secrets)
                && array_key_exists($key, $secrets)
                && is_string($secrets[$key])
                && $secrets[$key] !== ''
                && preg_match('/[\x00-\x20\x7F]/', $secrets[$key]) === 0
            ) {
                return $secrets[$key];
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }
}
