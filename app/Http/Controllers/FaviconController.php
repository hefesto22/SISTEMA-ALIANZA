<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\MarcaDelPanel;
use Illuminate\Http\Response;

/**
 * {dominio}/favicon.svg: el ícono de la pestaña cuando no hay uno cargado
 * en Configuración, con las iniciales del sistema ("DH", "DA") en el color
 * del tema (MarcaDelPanel). Público: también sale en la pantalla de entrar.
 */
class FaviconController extends Controller
{
    public function __invoke(): Response
    {
        return response(MarcaDelPanel::favicon(), 200, [
            'Content-Type'  => 'image/svg+xml',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
