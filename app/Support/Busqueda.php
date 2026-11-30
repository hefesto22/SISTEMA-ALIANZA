<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Búsqueda sin importar tildes ni mayúsculas: "belen" encuentra "BELÉN" y
 * "pina" encuentra "PIÑA". En la base se compara cada columna sin tildes y
 * en mayúsculas (translate + upper de Postgres, sin extensiones) contra el
 * texto buscado igual de limpio.
 *
 * Cada palabra tiene que estar en alguna de las columnas buscadas, en
 * cualquier orden: "belen abarroteria" encuentra "ABARROTERÍA BELÉN".
 */
final class Busqueda
{
    private const CON_TILDE = 'ÁÉÍÓÚÜÑÀÈÌÒÙáéíóúüñàèìòù';

    private const SIN_TILDE = 'AEIOUUNAEIOUaeiouunaeiou';

    /**
     * "  Belén " → "BELEN".
     */
    public static function normalizar(string $texto): string
    {
        return strtoupper(Str::ascii(trim($texto)));
    }

    /**
     * Cada palabra de $texto en alguna de las columnas (sin tildes).
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $query
     * @param array<literal-string> $columnas columnas fijas del código ("clientes.nombre"), nunca algo que escribió el usuario
     *
     * @return Builder<TModel>
     */
    public static function en(Builder $query, array $columnas, string $texto): Builder
    {
        $palabras = preg_split('/\s+/', self::normalizar($texto), -1, PREG_SPLIT_NO_EMPTY);

        foreach ($palabras === false ? [] : $palabras as $palabra) {
            $patron = self::patron($palabra);

            $query->where(function (Builder $q) use ($columnas, $patron): void {
                foreach ($columnas as $columna) {
                    $q->orWhereRaw(self::condicion($columna), [$patron]);
                }
            });
        }

        return $query;
    }

    /**
     * La columna sin tildes y en mayúsculas, comparada con LIKE (el patrón va como parámetro).
     *
     * @param literal-string $columna
     *
     * @return literal-string
     */
    private static function condicion(string $columna): string
    {
        return 'upper(translate('.$columna.'::text, \''.self::CON_TILDE.'\', \''.self::SIN_TILDE.'\')) like ? escape \'!\'';
    }

    private static function patron(string $palabra): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $palabra).'%';
    }
}
