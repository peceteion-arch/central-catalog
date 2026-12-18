<?php

declare(strict_types=1);

namespace CentralCatalog\Http;

/**
 * Răspuns HTTP serializat ca JSON.
 *
 * Toate răspunsurile API-ului acestui proiect folosesc
 * Content-Type: application/json; charset=utf-8.
 */
class Response
{
    const HEADER_JSON = 'application/json; charset=utf-8';

    /** @var int */
    private $status;

    /** @var array<string, string> */
    private $headers;

    /** @var array<string, mixed> */
    private $payload;

    /** @var bool Răspuns fără corp (ex.: redirect). */
    private $emptyBody = false;

    public function __construct(int $status = 200, array $payload = [], array $headers = [])
    {
        $this->status  = $status;
        $this->payload = $payload;
        $this->headers = array_merge([
            'Content-Type' => self::HEADER_JSON,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
        ], $headers);
    }

    public static function json(array $payload, int $status = 200, array $headers = []): self
    {
        return new self($status, $payload, $headers);
    }

    /**
     * Redirect HTTP fără corp. Nu se pune în cache: ținta se schimbă în timp.
     *
     * @throws \InvalidArgumentException dacă codul nu e 3xx sau Location conține
     *         spații / caractere de control (protecție contra injectării de headere).
     */
    public static function redirect(string $location, int $status = 302): self
    {
        if ($status < 300 || $status > 399) {
            throw new \InvalidArgumentException('Cod de redirect invalid.');
        }
        if ($location === '' || preg_match('/[\x00-\x20\x7F]/', $location) === 1) {
            throw new \InvalidArgumentException('Location invalid.');
        }

        $response = new self($status, [], [
            'Location'      => $location,
            'Cache-Control' => 'no-store, max-age=0',
        ]);
        $response->emptyBody = true;
        unset($response->headers['Content-Type']);

        return $response;
    }

    public static function notFound(string $message = 'Resursă negăsită.'): self
    {
        return new self(404, ['error' => $message]);
    }

    public static function methodNotAllowed(string $message = 'Metodă HTTP nepermisă.'): self
    {
        return new self(405, ['error' => $message]);
    }

    public static function serviceUnavailable(string $message = 'Serviciu indisponibil.'): self
    {
        return new self(503, ['status' => 'error', 'error' => $message]);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * Serializează payloadul ca JSON cu UNICODE și slash-uri neescapate.
     */
    public function serialize(): string
    {
        if ($this->emptyBody) {
            return '';
        }

        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $json = json_encode($this->payload, $flags);

        // În mod normal nu trebuie să nu reușească, dar dacă apare (ex:
        // date cyclic), oferim o placaj minim.
        if ($json === false) {
            $json = json_encode(['error' => 'Eroare de serializare JSON.'], $flags);
        }

        return $json;
    }
}
