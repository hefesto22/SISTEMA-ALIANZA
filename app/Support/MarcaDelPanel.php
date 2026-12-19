<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\TemaPanel;
use App\Models\BrandingSetting;
use Throwable;

/**
 * La marca del sistema cuando no hay logo ni favicon cargados en
 * Configuración: las iniciales del nombre ("Distribuidora Hosana" → "DH",
 * "Distribuidora Alianza" → "DA") en un cuadrito del color del tema.
 * Así sale en el menú (filament/menu/marca) y, desde el 2026-12-19, en la
 * pestaña del navegador (FaviconController; pedido del cliente: "que el
 * ícono por defecto sea DH y DA para que se vea bonito").
 */
final class MarcaDelPanel
{
    /** Si el tema no trae un color que se pueda leer. */
    private const COLOR_DE_RESPALDO = '#18181b';

    /**
     * El nombre del sistema (APP_BRAND_NAME), sin etiquetas.
     */
    public static function nombre(): string
    {
        return trim(strip_tags(config()->string('app.brand_name', 'Olympo')));
    }

    /**
     * "Distribuidora Hosana" → "DH": la primera letra de las dos primeras palabras.
     */
    public static function iniciales(string $nombre): string
    {
        $iniciales = '';

        foreach (preg_split('/\s+/u', trim($nombre)) ?: [] as $palabra) {
            if ($palabra === '') {
                continue;
            }

            $iniciales .= mb_strtoupper(mb_substr($palabra, 0, 1));

            if (mb_strlen($iniciales) === 2) {
                break;
            }
        }

        return $iniciales;
    }

    /**
     * El color del cuadrito: el 600 del tema escogido en Configuración (el
     * mismo del menú), en hexadecimal.
     */
    public static function color(): string
    {
        try {
            $tema = TemaPanel::tryFrom((string) BrandingSetting::query()->value('tema'));
        } catch (Throwable) {
            $tema = null;
        }

        return self::hex(($tema ?? TemaPanel::Default)->paleta()[600] ?? '');
    }

    /**
     * El favicon: las iniciales en un cuadrito redondeado del color del
     * tema; en blanco o, si el color es claro (amarillo), en negro.
     */
    public static function favicon(): string
    {
        $fondo = self::color();
        $letras = self::iniciales(self::nombre());
        $letras = $letras === '' ? 'S' : $letras;
        $texto = self::luminancia($fondo) > 0.45 ? '#18181b' : '#ffffff';
        $tamano = mb_strlen($letras) > 1 ? 30 : 38;

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            .'<rect width="64" height="64" rx="14" fill="'.$fondo.'"/>'
            .'<text x="32" y="33" text-anchor="middle" dominant-baseline="central" font-family="Arial, Helvetica, sans-serif" font-size="'.$tamano.'" font-weight="700" letter-spacing="-1" fill="'.$texto.'">'
            .htmlspecialchars($letras, ENT_XML1 | ENT_QUOTES)
            .'</text></svg>';
    }

    /**
     * Lo que va en <link rel="icon">: el favicon cargado en Configuración
     * o, si no hay, el de las iniciales. Este lleva una versión, para que
     * el navegador lo cambie cuando cambian el nombre o el tema.
     */
    public static function urlDelFavicon(): string
    {
        try {
            $cargado = BrandingSetting::current()->getFaviconUrlAttribute();
        } catch (Throwable) {
            $cargado = null;
        }

        return $cargado !== null && $cargado !== '' ? $cargado : route('favicon', ['v' => substr(md5(self::favicon()), 0, 8)]);
    }

    /**
     * "oklch(0.609 0.225 264)", como vienen los temas, → "#…" (un "#…" se
     * queda igual). De OKLCH a sRGB con las fórmulas de OKLab.
     */
    public static function hex(string $color): string
    {
        $color = trim($color);

        if (preg_match('/^#[0-9a-f]{6}$/i', $color) === 1) {
            return strtolower($color);
        }

        if (preg_match('/^oklch\(\s*([\d.]+)(%?)\s+([\d.]+)\s+([\d.]+)/i', $color, $partes) !== 1) {
            return self::COLOR_DE_RESPALDO;
        }

        $luz = (float) $partes[1] / ($partes[2] === '%' ? 100 : 1);
        $tono = deg2rad((float) $partes[4]);
        $a = (float) $partes[3] * cos($tono);
        $b = (float) $partes[3] * sin($tono);

        $l = (float) (($luz + 0.3963377774 * $a + 0.2158037573 * $b) ** 3);
        $m = (float) (($luz - 0.1055613458 * $a - 0.0638541728 * $b) ** 3);
        $s = (float) (($luz - 0.0894841775 * $a - 1.2914855480 * $b) ** 3);

        $canales = [
            4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
            -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
            -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
        ];

        return '#'.implode('', array_map(fn (float $canal): string => sprintf('%02x', (int) round(255 * self::conGamma($canal))), $canales));
    }

    /**
     * De lineal a sRGB (0 a 1).
     */
    private static function conGamma(float $canal): float
    {
        $canal = max(0.0, min(1.0, $canal));

        return $canal <= 0.0031308 ? 12.92 * $canal : 1.055 * ($canal ** (1 / 2.4)) - 0.055;
    }

    /**
     * Qué tan claro es un "#rrggbb" (0 negro, 1 blanco).
     */
    private static function luminancia(string $hex): float
    {
        $total = 0.0;

        foreach ([0.2126, 0.7152, 0.0722] as $i => $peso) {
            $canal = hexdec(substr($hex, 1 + 2 * $i, 2)) / 255;
            $total += $peso * ($canal <= 0.04045 ? $canal / 12.92 : (($canal + 0.055) / 1.055) ** 2.4);
        }

        return $total;
    }
}
