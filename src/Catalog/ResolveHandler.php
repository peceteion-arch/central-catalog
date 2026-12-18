<?php

declare(strict_types=1);

namespace CentralCatalog\Catalog;

use CentralCatalog\Http\Request;
use CentralCatalog\Http\Response;

/**
 * Handler pentru GET/HEAD /iptv/{public_id}.m3u8.
 *
 * Linkul din playlistul master nu se schimbă niciodată; aici se decide, la fiecare
 * cerere, încotro trimitem playerul:
 *
 *   - public_id necunoscut            -> 404
 *   - stream valabil                  -> 302 spre stream
 *   - stream expirat / necercetat     -> 302 spre el (poate încă merge) + canalul e
 *                                        marcat pentru reîmprospătare de către scanner
 *   - niciun stream utilizabil        -> 503 + Retry-After (și canalul e marcat)
 *
 * Refererul (necesar la unele surse) NU se transmite prin redirect; el trebuie
 * pus în playlist (ex. #EXTVLCOPT:http-referrer=...).
 */
final class ResolveHandler
{
    /** @var StreamResolver */
    private $resolver;

    public function __construct(StreamResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    /**
     * @param array<int, string> $matches Grupurile capturate de rută; [1] = public_id.
     */
    public function handle(Request $request, array $matches): Response
    {
        $publicId = $matches[1] ?? '';

        try {
            $found = $this->resolver->find($publicId);
        } catch (\PDOException $e) {
            return Response::json(
                ['status' => 'error', 'error' => 'Serviciu ocupat, reîncearcă.'],
                503,
                ['Retry-After' => '5', 'Cache-Control' => 'no-store']
            );
        }

        if ($found === null) {
            return Response::notFound();
        }

        $this->resolver->markRequested($found);

        if ($found['stream'] === null) {
            return Response::json(
                ['status' => 'error', 'error' => 'Niciun stream disponibil momentan.'],
                503,
                ['Retry-After' => '30', 'Cache-Control' => 'no-store']
            );
        }

        return Response::redirect($found['stream']['url']);
    }
}
