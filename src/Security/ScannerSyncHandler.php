<?php

declare(strict_types=1);

namespace CentralCatalog\Security;

use CentralCatalog\Database\Connection;
use CentralCatalog\Http\Request;
use CentralCatalog\Http\Response;

/**
 * Handler pentru POST /api/scanner/sync.
 *
 * Responsabilități:
 * - Autentificare (ScannerAuthenticator)
 * - Verificare limită body (413)
 * - Parsare și validare JSON (PayloadValidator)
 * - Procesare SQLite (SyncProcessor)
 */
class ScannerSyncHandler
{
    private $authenticator;
    private $connection;

    public function __construct(ScannerAuthenticator $authenticator, Connection $connection)
    {
        $this->authenticator = $authenticator;
        $this->connection = $connection;
    }

    /**
     * @return Response
     */
    public function handle(Request $request): Response
    {
        // 1. Autentificare.
        $authResponse = $this->authenticator->authenticate($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        // 2. Verifică limita corpului.
        if ($request->exceedsBodyLimit()) {
            return Response::json(
                ['status' => 'error', 'error' => 'Conținut prea mare.'],
                413
            );
        }

        // 3. Citire și validare JSON.
        $rawBody = $request->getBody();
        if ($rawBody === null || trim($rawBody) === '') {
            return Response::json(
                ['status' => 'error', 'error' => 'Corp gol.'],
                400
            );
        }

        $validated = PayloadValidator::validate($rawBody);
        if (is_string($validated)) {
            return Response::json(
                ['status' => 'error', 'error' => $validated],
                400
            );
        }

        // 4. Procesare SQLite.
        try {
            $processor = new SyncProcessor($this->connection);
            $result = $processor->process($validated);
            
            if (isset($result['error']) && $result['error'] === 'database_locked') {
                return Response::json(
                    ['status' => 'error', 'error' => 'Server ocupat, reîncearcă mai târziu.'],
                    503
                );
            }
        } catch (\Throwable $e) {
            return Response::json(
                ['status' => 'error', 'error' => 'Eroare internă la salvarea datelor.'],
                500
            );
        }

        // Baza de date este blocată (SQLITE_BUSY) — nu e duplicat, e eroare controlată.
        if (!empty($result['error']) && $result['error'] === 'database_locked') {
            return Response::json(
                ['status' => 'error', 'error' => 'Baza de date este blocată. Reîncercați mai târziu.'],
                503
            );
        }

        return Response::json([
            'status'           => 'ok',
            'scan_id'          => $result['scan_id'],
            'source'           => $result['source'],
            'duplicate'        => $result['duplicate'],
            'channels_received' => $result['channels_received'],
            'streams_received'  => $result['streams_received'],
        ] + (isset($result['ambiguous_channels'])
            ? ['ambiguous_channels' => $result['ambiguous_channels']]
            : []), 200);
    }
}
