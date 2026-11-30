<?php

declare(strict_types=1);

namespace App\Domain\Reportes;

use App\Models\BrandingSetting;
use App\Models\DatosFiscales;

/**
 * El membrete de las hojas que se imprimen (sublistas, resumen, bitácora): el
 * logo de Configuración (o las iniciales, si no hay), el nombre, la razón
 * social si es otra, el RTN, el teléfono, el correo y la dirección.
 *
 * @phpstan-type MembreteDatos array{nombre: string, razon: string|null, contacto: string, direccion: string|null, logo: string|null, iniciales: string}
 */
final class Membrete
{
    /** Palabras que no cuentan para las iniciales. */
    private const SIN_INICIAL = ['DE', 'DEL', 'LA', 'LAS', 'LOS', 'EL', 'Y', 'S.', 'R.L.', 'S.A.', 'C.V.'];

    /**
     * @return MembreteDatos
     */
    public static function actual(): array
    {
        $fiscales = DatosFiscales::actual();
        $nombre = $fiscales->nombreParaMostrar();
        $razon = filled($fiscales->razon_social) && $fiscales->razon_social !== $nombre ? (string) $fiscales->razon_social : null;
        $contacto = array_filter([
            filled($fiscales->rtn) ? 'RTN '.$fiscales->rtn : null,
            filled($fiscales->telefono) ? 'Tel. '.$fiscales->telefono : null,
            filled($fiscales->correo) ? (string) $fiscales->correo : null,
        ]);

        return [
            'nombre'    => $nombre,
            'razon'     => $razon,
            'contacto'  => implode(' · ', $contacto),
            'direccion' => filled($fiscales->direccion) ? (string) $fiscales->direccion : null,
            'logo'      => BrandingSetting::current()->getLogoUrlAttribute(),
            'iniciales' => self::iniciales($nombre),
        ];
    }

    /**
     * "DISTRIBUIDORA ALIANZA HOZANA" → "DA".
     */
    private static function iniciales(string $nombre): string
    {
        $iniciales = '';

        foreach (preg_split('/\s+/u', mb_strtoupper($nombre)) ?: [] as $palabra) {
            if ($palabra === '' || in_array($palabra, self::SIN_INICIAL, true) || ! preg_match('/^\p{L}/u', $palabra)) {
                continue;
            }

            $iniciales .= mb_substr($palabra, 0, 1);

            if (mb_strlen($iniciales) === 2) {
                break;
            }
        }

        return $iniciales === '' ? 'A' : $iniciales;
    }
}
