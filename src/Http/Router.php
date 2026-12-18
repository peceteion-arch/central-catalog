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

    /** @var array<int, array{method: string, regex: string, handler: callable}> */
    private $patterns = [];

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
     * Înregistrează o rută cu parametri, potrivită printr-o expresie regulată
     * aplicată pe calea normalizată (ex: '#^/iptv/([a-f0-9]{16})\\.m3u8$#').
     *
     * Rutele exacte au prioritate. Handlerul primește (Request, array $matches),
     * unde $matches e rezultatul preg_match (grupurile capturate).
     *
     * @param callable $handler Funcția (Request, array) => Response.
     */
    public function registerPattern(string $method, string $regex, callable $handler): void
    {
        $this->patterns[] = [
            'method'  => strtoupper($method),
            'regex'   => $regex,
            'handler' => $handler,
        ];
    }

    /**
     * Rezolvă cererea printr-un răspuns.
     */
    public function dispatch(Request $request): Response
    {
        $path = $request->getPath();

        if (!isset($this->routes[$path])) {
            return $this->dispatchPattern($request, $path);
        }

        $allowed = $this->routes[$path];
        $method = $request->getMethod();

        if (!isset($allowed[$method])) {
            return Response::methodNotAllowed();
        }

        return $allowed[$method]($request);
    }

    private function dispatchPattern(Request $request, string $path): Response
    {
        $pathMatched = false;

        foreach ($this->patterns as $pattern) {
            if (preg_match($pattern['regex'], $path, $matches) !== 1) {
                continue;
            }
            $pathMatched = true;
            if ($pattern['method'] === $request->getMethod()) {
                return ($pattern['handler'])($request, $matches);
            }
        }

        return $pathMatched ? Response::methodNotAllowed() : Response::notFound();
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
