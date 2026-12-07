<?php

declare(strict_types=1);

namespace CentralCatalog\Security;

use CentralCatalog\Http\Request;
use CentralCatalog\Http\Response;

/**
 * Autentificarea scannerului prin Bearer Token.
 *
 * Verifică headerul Authorization: Bearer TOKEN.
 * Tokenul este comparat exact (case-sensitive) folosind hash_equals().
 *
 * Nu loghează niciodată tokenul, headerul Authorization sau valoarea primită.
 */
class ScannerAuthenticator
{
    /** @var string|null Tokenul secret configurat; null = neconfigurat. */
    private $token;

    /**
     * @param string|null $token Tokenul secret din config/secrets.php.
     */
    public function __construct(?string $token)
    {
        $this->token = $token;
    }

    /**
     * Returnează valoarea originală a tokenului configurat.
     */
    public function getOriginalToken(): ?string
    {
        return $this->token;
    }

    /**
     * Alege autentificarea bazată pe headerul Authorization al cererii.
     *
     * @return Response|null Răspuns la eșec; null la succes.
     */
    public function authenticate(Request $request): ?Response
    {
        // Configurație absentă sau invalidă → 503.
        if (!$this->isConfigured()) {
            return Response::json(
                ['status' => 'error', 'error' => 'Autentificarea nu este configurată.'],
                503
            );
        }

        $authHeader = $request->getHeader('Authorization');

        // Header absent sau gol → 401.
        if ($authHeader === null || $authHeader === '') {
            return $this->unauthorized();
        }

        // Parsează formatul strict "Bearer <token>".
        $tokenValue = '';
        if (!self::parseBearer($authHeader, $tokenValue)) {
            return $this->unauthorized();
        }

        // Comparație constant-time, case-sensitive.
        if (!hash_equals($this->token, $tokenValue)) {
            return $this->unauthorized();
        }

        return null;
    }

    /**
     * Indică dacă tokenul este configurat corect (nu este gol sau invalid).
     */
    private function isConfigured(): bool
    {
        if ($this->token === null || $this->token === '') {
            return false;
        }
        // Un token valid trebuie să fie alfanumeric fără whitespace/caractere de control.
        return !self::hasInvalidCharacters($this->token);
    }

    /**
     * Verifică prezența spațiului sau a caracterelor de control într-un token.
     * Un token valid trebuie să fie o secvență continuă fără whitespace intern.
     */
    private static function hasInvalidCharacters(string $value): bool
    {
        // Caracterele de control: 0x00-0x1F, 0x7F; plus spațiul 0x20.
        return preg_match('/[\x00-\x20\x7F]/', $value) === 1;
    }

    /**
     * Parsează strict formatul "Bearer <token>".
     *
     * @param string $authHeader Valoarea completă a headerului Authorization.
     * @param string $tokenOutput Tokenul extras.
     * @return bool True dacă formatul este corect; false în caz contrar.
     */
    private static function parseBearer(string $authHeader, string &$tokenOutput): bool
    {
        $tokenOutput = '';

        // Trebuie să înceapă cu "Bearer " (case-insensitive).
        // Verificăm lungimea minimă: "Bearer " (7) + cel puțin un caracter pentru token.
        if (strlen($authHeader) < 8) {
            return false;
        }

        // Schema trebuie să fie exact "Bearer" (case-insensitive).
        if (stripos($authHeader, 'Bearer ') !== 0) {
            return false;
        }

        // Separatorul trebuie să fie un singur spațiu (caracterul la indexul 6).
        if ($authHeader[6] !== ' ') {
            return false;
        }

        // Extragem tokenul după "Bearer ".
        $tokenValue = substr($authHeader, 7);

        // Tokenul nu poate conține whitespace sau caractere de control.
        if (self::hasInvalidCharacters($tokenValue)) {
            return false;
        }

        // Tokenul nu poate fi gol.
        if ($tokenValue === '') {
            return false;
        }

        $tokenOutput = $tokenValue;
        return true;
    }

    /**
     * Răspuns 401 generic cu headerul WWW-Authenticate.
     */
    private function unauthorized(): Response
    {
        return Response::json(
            ['status' => 'error', 'error' => 'Neautentificat.'],
            401,
            ['WWW-Authenticate' => 'Bearer']
        );
    }
}
