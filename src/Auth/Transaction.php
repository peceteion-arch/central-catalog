<?php

declare(strict_types=1);

namespace CentralCatalog\Auth;

use PDO;

/**
 * Tranzacție cu BEGIN IMMEDIATE: blocajul de scriere se obține de la început, deci
 * „citește, apoi scrie” nu se poate intercala între două procese.
 */
final class Transaction
{
    /** @return mixed rezultatul callback-ului */
    public static function immediate(PDO $pdo, callable $work)
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $pdo->exec('COMMIT');

            return $result;
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable $ignored) {
                // SQLite poate fi anulat deja tranzacția.
            }
            throw $e;
        }
    }
}
