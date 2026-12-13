<?php

namespace App\Modules\WhatsApp\Http\Controllers;

use App\Modules\WhatsApp\Application\DocumentLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * WHA-3 · RN-WHA-03 · Abre la boleta o constancia pedida por WhatsApp con el enlace de un solo uso (sin sesión; la
 * organización sale del host). Un enlace usado, vencido o inválido responde 404.
 */
final class PublicDocumentLinkController
{
    public function __construct(private readonly DocumentLinks $links) {}

    public function file(Request $request, string $token): Response
    {
        $file = $this->links->open($token, $request->ip());

        return response($file['contents'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'inline; filename="'.addcslashes($file['name'], '"\\').'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
