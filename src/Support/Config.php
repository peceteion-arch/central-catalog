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
     * Încarcă un fișier PHP specific ca configurare privată.
     *
     * @param string $path Calea absolută către fișierul PHP care returnează un array.
     * @return array<string, mixed>
     */
    public static function loadPrivate(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $result = include $path;
        return is_array($result) ? $result : [];
    }
}
