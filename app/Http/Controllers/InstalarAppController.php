<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;

/**
 * Instalar el sistema como app en el celular (Android o iPhone). Sirve igual
 * en cada dominio (alianza.hozana.cloud, hosana.hozana.cloud…): el link es
 * {dominio}/instalar, todo va relativo al dominio y el nombre es el del
 * panel, así cada uno se instala aparte con su propio nombre.
 */
class InstalarAppController extends Controller
{
    /**
     * La página del link: en Android, el botón de instalar de Chrome; en
     * iPhone, los pasos de Safari (Apple no deja que una página instale sola).
     */
    public function pagina(): View
    {
        return view('instalar', ['nombre' => self::nombre()]);
    }

    /**
     * Lo que Chrome y Safari leen para instalar: nombre, íconos y que abra
     * sin la barra del navegador.
     */
    public function manifest(): JsonResponse
    {
        $nombre = self::nombre();

        return response()->json([
            'id'               => '/',
            'name'             => $nombre,
            'short_name'       => $nombre,
            'lang'             => 'es',
            'start_url'        => '/',
            'scope'            => '/',
            'display'          => 'standalone',
            'background_color' => '#ffffff',
            'theme_color'      => '#ffffff',
            'icons'            => [
                ['src' => '/pwa/icono-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/pwa/icono-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/pwa/icono-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Nombre del panel en este dominio ("Hosana", "Alianza Hozana PRUEBAS"…).
     */
    public static function nombre(): string
    {
        $marca = filament()->getBrandName();

        return trim(strip_tags($marca instanceof Htmlable ? $marca->toHtml() : $marca));
    }
}
