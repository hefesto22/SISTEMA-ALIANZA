<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Models\Bodega;
use App\Models\Existencia;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

/**
 * El conteo de una bodega subido de un solo (Inventario → Kárdex): la
 * primera carga del inventario y los conteos para cuadrar. Solo cantidades:
 * los precios y los costos ya están en el catálogo.
 *
 *  1. plantilla(): el Excel de la bodega, un renglón por presentación de
 *     cada producto activo (las que se venden y las que tienen algo), con
 *     lo que dice el sistema y la columna «Contado» vacía para llenarla a
 *     mano o en el Excel.
 *  2. leer(): lo que se llenó. Las filas con «Contado» vacío no se tocan. Se
 *     reconoce cada fila por su ID o, si no viene (un Excel hecho aparte),
 *     por el código del producto y la presentación (CJ12, UN).
 *  3. revisar(): qué cambia (lo del sistema → lo contado), para verlo antes.
 *  4. aplicar(): deja cada una en lo contado (AjustarExistencia: un
 *     "Ajuste por conteo" en el kárdex con la nota). Todo o nada.
 *
 * El conteo mueve la existencia también en una bodega con stock infinito:
 * así se carga el inventario antes de apagarlo.
 *
 * @phpstan-type ConteoFila array{presentacionId: int, contado: int, fila: int}
 * @phpstan-type ConteoCambio array{codigo: string, producto: string, sigla: string, sistema: int, contado: int, diferencia: int}
 */
final class ConteoDeInventario
{
    /** Columnas de la plantilla (las que se leen: ID o Código y Presentación, y Contado). */
    public const ID = 'ID';

    public const CODIGO = 'Código';

    public const PRESENTACION = 'Presentación';

    public const CONTADO = 'Contado';

    /** Así empieza la línea de la plantilla que dice de qué bodega es. */
    public const BODEGA = 'Bodega:';

    public function __construct(private readonly AjustarExistencia $ajustar) {}

    /**
     * Las filas de la plantilla: por proveedor y producto, la presentación
     * más grande primero. [ID, Código, Producto, Proveedor, Presentación,
     * Trae (UN), En el sistema, Contado (vacío)].
     *
     * @return list<list<string|int|null>>
     */
    public static function plantilla(Bodega $bodega): array
    {
        $hay = self::hay($bodega->id);
        $conExistencia = array_keys(array_filter($hay, fn (int $cantidad): bool => $cantidad !== 0));

        $productos = Producto::query()
            ->where(fn (Builder $q): Builder => $q->where('activo', true)->orWhereHas('presentaciones', fn (Builder $p): Builder => $p->whereKey($conExistencia)))
            ->with(['proveedor:id,nombre', 'presentaciones.unidadMedida'])
            ->get()
            ->sort(fn (Producto $a, Producto $b): int => [$a->proveedor->nombre, $a->descripcion] <=> [$b->proveedor->nombre, $b->descripcion]);

        $filas = [];

        foreach ($productos as $producto) {
            foreach ($producto->presentaciones->sortByDesc('contenido') as $presentacion) {
                $cantidad = $hay[$presentacion->id] ?? 0;

                if (! $presentacion->activo && $cantidad === 0) {
                    continue;
                }

                $filas[] = [
                    $presentacion->id,
                    (string) $producto->codigo,
                    $producto->descripcion,
                    $producto->proveedor->nombre,
                    $presentacion->sigla(),
                    max(1, $presentacion->contenido),
                    $cantidad,
                    null,
                ];
            }
        }

        return $filas;
    }

    /**
     * Las líneas de arriba de la plantilla (la segunda dice la bodega: al
     * subirla se revisa que sea la misma).
     *
     * @return list<string>
     */
    public static function encabezado(Bodega $bodega, User $usuario): array
    {
        return [
            'Conteo de inventario',
            self::BODEGA." {$bodega->codigo} · {$bodega->nombre}",
            'Sacado el '.now()->format('d/m/Y h:i a').' por '.$usuario->name.'. En el sistema: lo que había al sacarla.',
            'Escriba en «Contado» lo que contó de cada presentación (las cajas cerradas y las unidades sueltas aparte). Deje vacío lo que no contó: no se toca. No cambie las columnas ID, Código ni Presentación.',
        ];
    }

    /**
     * Lo que se llenó en el archivo (Excel o CSV). Las filas sin «Contado»
     * no vienen. Si algo no se entiende, no se sube nada: dice qué fila.
     *
     * @return list<ConteoFila>
     *
     * @throws ReglaNegocioException
     */
    public static function leer(string $ruta, Bodega $bodega): array
    {
        try {
            $celdas = IOFactory::load($ruta)->getActiveSheet()->toArray(null, true, false, false);
        } catch (Throwable) {
            throw new ReglaNegocioException('No se pudo leer el archivo: súbalo en Excel (.xlsx), como la plantilla.');
        }

        // Filas y columnas contadas desde 0.
        $hoja = array_values(array_map(array_values(...), $celdas));

        [$titulos, $columnas] = self::columnas($hoja, $bodega);
        $errores = [];
        $filas = [];
        $vistas = [];
        $porCodigo = self::porCodigo($hoja, $titulos, $columnas);
        $existen = self::existen($hoja, $titulos, $columnas);

        foreach ($hoja as $i => $fila) {
            if ($i <= $titulos) {
                continue;
            }

            $numero = $i + 1;
            $contado = $fila[$columnas[self::CONTADO]] ?? null;
            $escrito = trim((string) $contado);

            if ($escrito === '') {
                continue;
            }

            $presentacion = self::presentacionDe($fila, $columnas, $porCodigo, $existen);

            if ($presentacion === null) {
                $errores[] = "Fila {$numero}: no se encontró el producto (revise el ID, o el código y la presentación).";

                continue;
            }

            if (! is_numeric($contado) || (float) $contado < 0 || floor((float) $contado) !== (float) $contado) {
                $errores[] = "Fila {$numero}: «{$escrito}» no es una cantidad (un número entero, de 0 en adelante).";

                continue;
            }

            if (isset($vistas[$presentacion])) {
                $errores[] = "Fila {$numero}: esa presentación ya viene en la fila {$vistas[$presentacion]}.";

                continue;
            }

            $vistas[$presentacion] = $numero;
            $filas[] = ['presentacionId' => $presentacion, 'contado' => (int) $contado, 'fila' => $numero];
        }

        if ($errores !== []) {
            throw new ReglaNegocioException(implode(' ', array_slice($errores, 0, 8)).(count($errores) > 8 ? ' Y '.(count($errores) - 8).' más.' : ''));
        }

        if ($filas === []) {
            throw new ReglaNegocioException('El archivo no trae nada en «Contado».');
        }

        return $filas;
    }

    /**
     * Qué cambia en la bodega con ese conteo, del producto con más diferencia
     * al de menos.
     *
     * @param list<ConteoFila> $filas
     *
     * @return array{cambios: list<ConteoCambio>, iguales: int, entran: int, salen: int}
     */
    public static function revisar(Bodega $bodega, array $filas): array
    {
        $hay = self::hay($bodega->id);
        $presentaciones = Presentacion::query()
            ->with(['producto:id,codigo,descripcion', 'unidadMedida'])
            ->whereKey(array_column($filas, 'presentacionId'))
            ->get()
            ->keyBy('id');

        $cambios = [];
        $iguales = 0;
        $entran = 0;
        $salen = 0;

        foreach ($filas as $fila) {
            $presentacion = $presentaciones->get($fila['presentacionId']);

            if (! $presentacion instanceof Presentacion) {
                continue;
            }

            $sistema = $hay[$presentacion->id] ?? 0;
            $diferencia = $fila['contado'] - $sistema;

            if ($diferencia === 0) {
                $iguales++;

                continue;
            }

            $entran += $diferencia > 0 ? 1 : 0;
            $salen += $diferencia < 0 ? 1 : 0;
            $cambios[] = [
                'codigo'     => (string) $presentacion->producto->codigo,
                'producto'   => $presentacion->producto->descripcion,
                'sigla'      => $presentacion->sigla(),
                'sistema'    => $sistema,
                'contado'    => $fila['contado'],
                'diferencia' => $diferencia,
            ];
        }

        usort($cambios, fn (array $a, array $b): int => [abs($b['diferencia']), $a['producto']] <=> [abs($a['diferencia']), $b['producto']]);

        return ['cambios' => $cambios, 'iguales' => $iguales, 'entran' => $entran, 'salen' => $salen];
    }

    /**
     * Deja cada presentación en lo contado (todo o nada). Devuelve cuántas cambiaron.
     *
     * @param list<ConteoFila> $filas
     */
    public function aplicar(Bodega $bodega, array $filas, User $usuario, string $nota): int
    {
        $presentaciones = Presentacion::query()->with(['producto', 'unidadMedida'])->whereKey(array_column($filas, 'presentacionId'))->get()->keyBy('id');

        // En orden de presentación: dos conteos al mismo tiempo bloquean en el mismo orden.
        usort($filas, fn (array $a, array $b): int => $a['presentacionId'] <=> $b['presentacionId']);

        return DB::transaction(function () use ($bodega, $filas, $usuario, $nota, $presentaciones): int {
            $cambiaron = 0;

            foreach ($filas as $fila) {
                $presentacion = $presentaciones->get($fila['presentacionId']);

                if ($presentacion instanceof Presentacion && $this->ajustar->ejecutar($bodega->id, $presentacion, $fila['contado'], $usuario, $nota) !== null) {
                    $cambiaron++;
                }
            }

            return $cambiaron;
        });
    }

    /**
     * Lo que hay de cada presentación en la bodega.
     *
     * @return array<int, int>
     */
    private static function hay(int $bodegaId): array
    {
        return array_map(intval(...), Existencia::query()->where('bodega_id', $bodegaId)->pluck('cantidad', 'presentacion_id')->all());
    }

    /**
     * La fila de los títulos y dónde está cada columna que se lee. Revisa
     * que el archivo sea de esa bodega (si dice de cuál es).
     *
     * @param array<int, array<int, mixed>> $hoja
     *
     * @return array{0: int, 1: array<string, int>}
     *
     * @throws ReglaNegocioException
     */
    private static function columnas(array $hoja, Bodega $bodega): array
    {
        foreach ($hoja as $i => $fila) {
            $textos = array_map(fn (mixed $celda): string => self::comparable((string) $celda), $fila);

            foreach ($textos as $texto) {
                if (preg_match('/^bodega:\s*([^\s·]+)/u', $texto, $bodegaDelArchivo) === 1 && mb_strtoupper($bodegaDelArchivo[1]) !== mb_strtoupper(self::comparable($bodega->codigo))) {
                    throw new ReglaNegocioException('Este archivo es del conteo de la bodega '.mb_strtoupper($bodegaDelArchivo[1]).", no de {$bodega->codigo} · {$bodega->nombre}.");
                }
            }

            $columnas = [];

            foreach ([self::ID, self::CODIGO, self::PRESENTACION, self::CONTADO] as $titulo) {
                $donde = array_search(self::comparable($titulo), $textos, true);

                if ($donde !== false) {
                    $columnas[$titulo] = (int) $donde;
                }
            }

            if (isset($columnas[self::CONTADO]) && (isset($columnas[self::ID]) || (isset($columnas[self::CODIGO]) && isset($columnas[self::PRESENTACION])))) {
                return [(int) $i, $columnas];
            }
        }

        throw new ReglaNegocioException('El archivo no trae las columnas «ID» (o «Código» y «Presentación») y «Contado»: use la plantilla.');
    }

    /**
     * Para comparar títulos: sin tildes, en minúsculas y sin espacios de más.
     */
    private static function comparable(string $texto): string
    {
        return Str::lower(Str::ascii(trim($texto)));
    }

    /**
     * Los ID de presentación del archivo que existen (de una sola consulta).
     *
     * @param array<int, array<int, mixed>> $hoja
     * @param array<string, int> $columnas
     *
     * @return array<int, true>
     */
    private static function existen(array $hoja, int $titulos, array $columnas): array
    {
        if (! isset($columnas[self::ID])) {
            return [];
        }

        $ids = [];

        foreach ($hoja as $i => $fila) {
            $id = $fila[$columnas[self::ID]] ?? null;

            if ($i > $titulos && is_numeric($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        return array_fill_keys(array_map(intval(...), Presentacion::query()->whereKey(array_values(array_unique($ids)))->pluck('id')->all()), true);
    }

    /**
     * Para las filas sin ID: [código del producto => [sigla => presentación]].
     *
     * @param array<int, array<int, mixed>> $hoja
     * @param array<string, int> $columnas
     *
     * @return array<string, array<string, int>>
     */
    private static function porCodigo(array $hoja, int $titulos, array $columnas): array
    {
        if (! isset($columnas[self::CODIGO], $columnas[self::PRESENTACION])) {
            return [];
        }

        $codigos = [];

        foreach ($hoja as $i => $fila) {
            $codigo = mb_strtoupper(trim((string) ($fila[$columnas[self::CODIGO]] ?? '')));

            if ($i > $titulos && $codigo !== '') {
                $codigos[] = $codigo;
            }
        }

        $porCodigo = [];

        // Sin importar mayúsculas: «j1» es el J1.
        $productos = Producto::query()->whereIn(DB::raw('upper(codigo)'), array_values(array_unique($codigos)))->with('presentaciones.unidadMedida')->get();

        foreach ($productos as $producto) {
            foreach ($producto->presentaciones as $presentacion) {
                $porCodigo[mb_strtoupper((string) $producto->codigo)][mb_strtoupper($presentacion->sigla())] = $presentacion->id;
            }
        }

        return $porCodigo;
    }

    /**
     * La presentación de una fila: por su ID o, si no trae, por el código y la sigla.
     *
     * @param array<int, mixed> $fila
     * @param array<string, int> $columnas
     * @param array<string, array<string, int>> $porCodigo
     * @param array<int, true> $existen
     */
    private static function presentacionDe(array $fila, array $columnas, array $porCodigo, array $existen): ?int
    {
        $id = isset($columnas[self::ID]) ? ($fila[$columnas[self::ID]] ?? null) : null;

        if (is_numeric($id) && (int) $id > 0) {
            return isset($existen[(int) $id]) ? (int) $id : null;
        }

        if (! isset($columnas[self::CODIGO], $columnas[self::PRESENTACION])) {
            return null;
        }

        $codigo = mb_strtoupper(trim((string) ($fila[$columnas[self::CODIGO]] ?? '')));
        $sigla = mb_strtoupper(trim((string) ($fila[$columnas[self::PRESENTACION]] ?? '')));

        return $porCodigo[$codigo][$sigla] ?? null;
    }
}
