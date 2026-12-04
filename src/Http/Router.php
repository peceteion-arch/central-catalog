<?php

declare(strict_types=1);

namespace CentralCatalog\Http;

/**
 * Înregistrează și rezolvă rutele de tip „metodă + cale".
 *
 *  - register('GET', '/api/health', $closure)
 *  - dispatch($request) -> Response
 *
 * Răspunsurile:
 *  - 200 / statusul specificat de handler când se potrivește;
 *  - 405 dacă calea există dar metoda nu este permisă;
 *  - 404 dacă calea nu este înregistrată deloc.
 *
 * Handlerul primește Request-ul și returnează un Response.
 */
class Router
{
    /** @var array<string, array<string, callable>> */
    private $routes = [];

    /**
     * Înregistrează o rută.
     *
     * @param string   $method  Metoda HTTP (GET, POST, ...)
     * @param string   $path    Calea normalizată (ex: /api/health)
     * @param callable $handler Funcția (Request) => Response.
     */
    public function register(string $method, string $path, callable $handler): void
    {
        $method = strtoupper($method);
        $path   = Request::make('GET', $path)->getPath();

        if (!isset($this->routes[$path])) {
            $this->routes[$path] = [];
        }
        $this->routes[$path][$method] = $handler;
    }

    /**
     * Rezolvă cererea printr-un răspuns.
     */
    public function dispatch(Request $request): Response
    {
        $path = $request->getPath();

        if (!isset($this->routes[$path])) {
            return Response::notFound();
        }

        $allowed = $this->routes[$path];
        $method = $request->getMethod();

        if (!isset($allowed[$method])) {
            return Response::methodNotAllowed();
        }

        return $allowed[$method]($request);
    }

    /**
     * @return array<string, string[]> Căi pentru care există cel puțin o rută,
     *                                 cu metodele înregistrate.
     */
    public function allowedMethods(string $path): array
    {
        $path = Request::make('GET', $path)->getPath();
        return isset($this->routes[$path]) ? array_keys($this->routes[$path]) : [];
    }
}
