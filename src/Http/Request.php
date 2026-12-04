<?php

declare(strict_types=1);

namespace CentralCatalog\Http;

/**
 * Închide accesul direct la $_SERVER / $_GET / $_POST.
 *
 * Restul aplicației (Router, handleri) interagează cu Request, nu cu
 * superglobaluri. Acest lucru centralizează normalizarea URI-ului și a
 * metodei, și permite testare fără un server Apache.
 */
class Request
{
    /** @var string Metoda HTTP maiusculă (GET, POST, ...). */
    private $method;

    /** @var string Calea normalizată (ex: /api/health). */
    private $path;

    /** @var array<string, mixed> Parametri din query string. */
    private $query;

    /**
     * @param array<string, mixed> $query
     */
    public function __construct(string $method, string $path, array $query = [])
    {
        $this->method = strtoupper($method);
        $this->path   = self::normalizePath($path);
        $this->query  = $query;
    }

    /**
     * Construiește un Request din superglobalurile curente.
     */
    public static function fromGlobals(): self
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        // REQUEST_URI include query string; se ia doar calea.
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';

        return new self($method, $path, $_GET ?? []);
    }

    /**
     * Construiește un Request din date explicite (folosit în teste).
     *
     * @param array<string, mixed> $query
     */
    public static function make(string $method, string $path, array $query = []): self
    {
        return new self($method, $path, $query);
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * @return array<string, mixed>
     */
    public function getQuery(): array
    {
        return $this->query;
    }

    /**
     * Normalizăm calea: eliminăm query string, backslash, dublu slash,
     * păstrăm slash final, și garantăm un slash de pornire.
     */
    private static function normalizePath(string $path): string
    {
        // Scoatem query string / fragmentul.
        $path = (string) (parse_url($path, PHP_URL_PATH) ?: $path);

        // Convertește backslash (Windows) în slash.
        $path = str_replace('\\', '/', $path);

        // Eliminăm slashuri duble.
        while (strpos($path, '//') !== false) {
            $path = str_replace('//', '/', $path);
        }

        // Garantăm slash de pornire și eliminăm slash final.
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }

        return $path === '' ? '/' : $path;
    }
}
