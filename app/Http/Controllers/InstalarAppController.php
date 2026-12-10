<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * Instalar el sistema como app en el celular (Android o iPhone). Sirve igual
 * en cada dominio (alianza.hozana.cloud, hosana.hozana.cloud…): el link es
 * {dominio}/instalar, todo va relativo al dominio y el nombre es el del
 * panel, así cada uno se instala aparte con su propio nombre.
 */
class InstalarAppController extends Controller
{
    /** Palabras del nombre que no dicen de quién es ("Distribuidora Alianza" → la A). */
    private const GENERICAS = ['distribuidora', 'distribuciones', 'comercial', 'inversiones', 'grupo'];

    /**
     * La página del link: en Android, el botón de instalar de Chrome; en
     * iPhone, los pasos de Safari (Apple no deja que una página instale sola).
     */
    public function pagina(): View
    {
        return view('instalar', ['nombre' => self::nombre(), 'iconos' => self::carpetaIconos()]);
    }

    /**
     * Lo que Chrome y Safari leen para instalar: nombre, íconos y que abra
     * sin la barra del navegador.
     */
    public function manifest(): JsonResponse
    {
        $nombre = self::nombre();
        $iconos = self::carpetaIconos();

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
                ['src' => $iconos.'/icono-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $iconos.'/icono-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $iconos.'/icono-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Nombre del panel en este dominio ("Hosana", "Alianza Hozana"…): APP_BRAND_NAME.
     */
    public static function nombre(): string
    {
        $marca = filament()->getBrandName();

        return trim(strip_tags($marca instanceof Htmlable ? $marca->toHtml() : $marca));
    }

    /**
     * Íconos de este dominio, por la primera letra del nombre sin
     * "Distribuidora" ("Distribuidora Alianza" → /pwa/a con una A,
     * "Distribuidora Hosana" → /pwa/h con una H), para que en el celular no
     * se confundan. Si no hay íconos de esa letra, los de la H.
     */
    public static function carpetaIconos(): string
    {
        $palabras = array_values(array_filter(
            preg_split('/\s+/u', mb_strtolower(self::nombre())) ?: [],
            fn (string $palabra): bool => $palabra !== '' && ! in_array($palabra, self::GENERICAS, true),
        ));
        $letra = mb_substr(Str::ascii($palabras[0] ?? ''), 0, 1);

        return preg_match('/^[a-z]$/', $letra) === 1 && is_dir(public_path('pwa/'.$letra)) ? '/pwa/'.$letra : '/pwa/h';
    }
}
