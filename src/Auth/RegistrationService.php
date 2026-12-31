<?php

declare(strict_types=1);

namespace CentralCatalog\Auth;

use CentralCatalog\Database\Connection;

/**
 * Creare cont pe baza unei invitații și verificarea parolei.
 */
final class RegistrationService
{
    const MIN_PASSWORD = 10;
    const MAX_PASSWORD = 72; // bcrypt ignoră octeții de după 72

    private Connection $connection;

    /** @var callable|null apelat între pre-verificare și tranzacție (doar pentru testul de concurență) */
    private $beforeClaim;

    public function __construct(Connection $connection, ?callable $beforeClaim = null)
    {
        $this->connection = $connection;
        $this->beforeClaim = $beforeClaim;
    }

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /** @return string[] erori de formular (nu spun nimic despre baza de date) */
    public static function validate(string $email, string $password, string $confirmation): array
    {
        $errors = [];
        $email = self::normalizeEmail($email);
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Adresa de e-mail nu este validă.';
        }
        if (strlen($password) < self::MIN_PASSWORD || strlen($password) > self::MAX_PASSWORD
            || strpos($password, "\0") !== false) {
            $errors[] = 'Parola trebuie să aibă între 10 și 72 de caractere (diacriticele ocupă două).';
        }
        if ($password !== $confirmation) {
            $errors[] = 'Parolele nu coincid.';
        }

        return $errors;
    }

    /**
     * Datele trebuie să fi trecut de validate().
     *
     * @return int|null id-ul contului; null pentru orice refuz (cod sau e-mail), fără detalii
     */
    public function register(string $code, string $email, string $password, ?int $now = null): ?int
    {
        $codeHash = InviteService::hashCode($code);
        if ($codeHash === null) {
            return null;
        }
        $pdo = $this->connection->getPdo();
        $stamp = InviteService::timestamp($now ?? time());

        // Pre-verificare: nu calculăm bcrypt pentru coduri inexistente.
        $stmt = $pdo->prepare(
            'SELECT 1 FROM invite_codes WHERE code_hash = ? AND used_at IS NULL AND revoked_at IS NULL AND expires_at > ?'
        );
        $stmt->execute([$codeHash, $stamp]);
        $found = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($found === false) {
            return null;
        }

        // Hash în afara tranzacției, ca să nu ținem baza blocată.
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $email = self::normalizeEmail($email);

        if ($this->beforeClaim !== null) {
            ($this->beforeClaim)();
        }

        return Transaction::immediate($pdo, function () use ($pdo, $codeHash, $stamp, $email, $passwordHash): ?int {
            $exists = $pdo->prepare('SELECT 1 FROM users WHERE email = ?');
            $exists->execute([$email]);
            $taken = $exists->fetchColumn() !== false;
            $exists->closeCursor();
            if ($taken) {
                return null; // codul rămâne disponibil
            }

            // Revendicare condiționată: aici se decide cine folosește codul.
            $claim = $pdo->prepare(
                'UPDATE invite_codes SET used_at = ?
                  WHERE code_hash = ? AND used_at IS NULL AND revoked_at IS NULL AND expires_at > ?'
            );
            $claim->execute([$stamp, $codeHash, $stamp]);
            if ($claim->rowCount() !== 1) {
                return null;
            }

            $pdo->prepare('INSERT INTO users (email, password_hash, created_at) VALUES (?, ?, ?)')
                ->execute([$email, $passwordHash, $stamp]);
            $userId = (int)$pdo->lastInsertId();

            $pdo->prepare('UPDATE invite_codes SET used_by_user_id = ? WHERE code_hash = ?')
                ->execute([$userId, $codeHash]);

            return $userId;
        });
    }

    /** Pentru etapa de login (încă fără rută). */
    public function verifyCredentials(string $email, string $password): ?int
    {
        $stmt = $this->connection->getPdo()->prepare('SELECT id, password_hash FROM users WHERE email = ?');
        $stmt->execute([self::normalizeEmail($email)]);
        $row = $stmt->fetch();
        $stmt->closeCursor();

        return $row && password_verify($password, $row['password_hash']) ? (int)$row['id'] : null;
    }
}
