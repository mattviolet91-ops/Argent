<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Response;

/** Réponse PDF : jamais gardée en cache, affichée dans le navigateur (ou partagée, ou téléchargée). */
trait SendsPdf
{
    protected function pdfResponse(string $content, string $name, bool $download = false): Response
    {
        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; object-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
        ]);
    }
}
