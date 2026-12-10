<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Precios\PreciosDeBodega;
use App\Models\Bodega;
use App\Models\Existencia;
use App\Models\Presentacion;
use App\Models\Producto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

/**
 * Con el conteo de una bodega (la plantilla del Kárdex, ya llenada), deja
 * como que no se venden en ella los productos que no traen stock: los que
 * vienen vacíos o en 0 (2026-12-10, pedido del cliente con los conteos de
 * Santa Rosa de Copán de alianza y de hosana). No toca cantidades ni precios.
 *
 * No se tocan, y se dice cuáles son:
 *  - los que hoy tienen existencia en la bodega (entró algo después del conteo);
 *  - los que se venden sin límite ahí (stock infinito del producto, o de él en esa bodega).
 * Los que no vienen en el archivo tampoco se tocan. Cada uno se vuelve a
 * vender en Productos y precios («Se vende», con la bodega escogida).
 *
 * Lo corre `inventario:sin-stock-no-se-venden`.
 *
 * @phpstan-type RevisionSinStock array{archivo: int, conStock: int, sinStock: int, yaNoSeVendian: int, conExistencia: list<string>, sinLimite: list<string>, dejan: list<int>, nombres: list<string>}
 */
final class SinStockNoSeVenden
{
    /**
     * Qué pasaría con ese archivo, sin cambiar nada.
     *
     * @return RevisionSinStock
     *
     * @throws ReglaNegocioException
     */
    public static function revisar(string $ruta, Bodega $bodega): array
    {
        // Revisa que sea de esta bodega y lee lo contado, como al subir el conteo.
        $filas = ConteoDeInventario::leerTodo($ruta, $bodega)['filas'];
        $enArchivo = self::productosDeLaHoja($ruta);

        $contadas = array_column(array_filter($filas, fn (array $fila): bool => $fila['contado'] > 0), 'presentacionId');
        $conStock = $contadas === [] ? [] : array_map(intval(...), Presentacion::query()->whereKey($contadas)->pluck('producto_id')->all());
        $sinStock = array_values(array_diff($enArchivo, $conStock));
        $yaNo = PreciosDeBodega::noSeVenden($bodega->id, $sinStock);
        $quedan = array_values(array_diff($sinStock, $yaNo));

        $conExistencia = $quedan === [] ? [] : array_values(array_map(intval(...), Existencia::query()
            ->where('bodega_id', $bodega->id)
            ->whereIn('producto_id', $quedan)
            ->where('cantidad', '>', 0)
            ->distinct()
            ->pluck('producto_id')
            ->all()));
        $productos = Producto::query()->whereKey(array_values(array_diff($quedan, $conExistencia)))->orderBy('descripcion')->get();
        $sinLimite = ModoInventario::sinLimite($productos, $bodega->id);
        $dejan = $productos->reject(fn (Producto $p): bool => in_array($p->id, $sinLimite, true))->values();

        return [
            'archivo'       => count($enArchivo),
            'conStock'      => count(array_unique($conStock)),
            'sinStock'      => count($sinStock),
            'yaNoSeVendian' => count($yaNo),
            'conExistencia' => self::nombres($conExistencia),
            'sinLimite'     => self::nombres($sinLimite),
            'dejan'         => array_values(array_map(fn (Producto $p): int => $p->id, $dejan->all())),
            'nombres'       => array_values(array_map(fn (Producto $p): string => $p->descripcion, $dejan->all())),
        ];
    }

    /**
     * Deja esos productos como que no se venden en la bodega. Devuelve cuántos cambiaron.
     *
     * @param list<int> $productoIds
     */
    public static function aplicar(Bodega $bodega, array $productoIds): int
    {
        return DB::transaction(fn (): int => PreciosDeBodega::marcar($bodega->id, $productoIds, false));
    }

    /**
     * Los productos del archivo: por ID (y su código tiene que ser el de
     * aquí) o, si el renglón no trae ID, por código. Un archivo de otro
     * sistema (alianza y hosana tienen otros ID) no pasa.
     *
     * @return list<int>
     *
     * @throws ReglaNegocioException
     */
    private static function productosDeLaHoja(string $ruta): array
    {
        try {
            $hoja = array_values(array_map(array_values(...), IOFactory::load($ruta)->getActiveSheet()->toArray(null, true, false, false)));
        } catch (Throwable) {
            throw new ReglaNegocioException('No se pudo leer el archivo: tiene que ser el Excel (.xlsx) del conteo.');
        }

        $colId = null;
        $colCodigo = null;
        $desde = null;

        foreach ($hoja as $i => $fila) {
            $titulos = array_map(self::texto(...), $fila);
            $codigo = array_search('codigo', $titulos, true);

            if ($codigo !== false) {
                $id = array_search('id', $titulos, true);
                $colId = $id === false ? null : (int) $id;
                $colCodigo = (int) $codigo;
                $desde = $i + 1;

                break;
            }
        }

        if ($desde === null || $colCodigo === null) {
            throw new ReglaNegocioException('El archivo no trae la columna «Código».');
        }

        /** @var list<array{id: int, codigo: string, fila: int}> $porId */
        $porId = [];
        /** @var list<array{codigo: string, fila: int}> $porCodigo */
        $porCodigo = [];
        $errores = [];

        foreach (array_slice($hoja, $desde) as $n => $fila) {
            $numero = $desde + $n + 1;
            $id = $colId === null ? null : ($fila[$colId] ?? null);
            $codigo = self::codigo($fila[$colCodigo] ?? null);

            if ($id === null || $id === '') {
                if ($codigo !== '') {
                    $porCodigo[] = ['codigo' => $codigo, 'fila' => $numero];
                }

                continue;
            }

            if (! is_numeric($id)) {
                $errores[] = "Fila {$numero}: el ID no es un número.";

                continue;
            }

            $porId[] = ['id' => (int) $id, 'codigo' => $codigo, 'fila' => $numero];
        }

        $aqui = Producto::query()->whereKey(array_column($porId, 'id'))->pluck('codigo', 'id')->all();

        foreach ($porId as $renglon) {
            $codigoAqui = $aqui[$renglon['id']] ?? null;

            if (! is_string($codigoAqui)) {
                $errores[] = "Fila {$renglon['fila']}: el ID {$renglon['id']} no existe aquí.";
            } elseif ($renglon['codigo'] !== '' && $codigoAqui !== $renglon['codigo']) {
                $errores[] = "Fila {$renglon['fila']}: el ID {$renglon['id']} aquí es el código {$codigoAqui}, no {$renglon['codigo']}.";
            }
        }

        $codigos = array_values(array_unique(array_column($porCodigo, 'codigo')));
        /** @var array<string, int> $deCodigo */
        $deCodigo = [];

        foreach (Producto::query()->whereIn('codigo', $codigos)->get(['id', 'codigo']) as $producto) {
            $deCodigo[(string) $producto->codigo] = $producto->id;
        }

        foreach ($porCodigo as $renglon) {
            if (! isset($deCodigo[$renglon['codigo']])) {
                $errores[] = "Fila {$renglon['fila']}: el código {$renglon['codigo']} no existe aquí.";
            }
        }

        if ($errores !== []) {
            throw new ReglaNegocioException('El archivo no es de este sistema o trae productos que no están aquí. '.implode(' ', array_slice($errores, 0, 5)).(count($errores) > 5 ? ' Y '.(count($errores) - 5).' más.' : ''));
        }

        return array_values(array_unique([...array_column($porId, 'id'), ...array_values($deCodigo)]));
    }

    /**
     * Las descripciones de esos productos, por nombre.
     *
     * @param list<int> $ids
     *
     * @return list<string>
     */
    private static function nombres(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(array_map(strval(...), Producto::query()->whereKey($ids)->orderBy('descripcion')->pluck('descripcion')->all()));
    }

    /**
     * Un título para comparar: sin acentos, en minúsculas.
     */
    private static function texto(mixed $celda): string
    {
        return is_scalar($celda) ? Str::lower(Str::ascii(trim((string) $celda))) : '';
    }

    /**
     * El código como texto (si Excel lo guardó como número, sin decimales).
     */
    private static function codigo(mixed $celda): string
    {
        return match (true) {
            is_int($celda)                               => (string) $celda,
            is_float($celda) && floor($celda) === $celda => number_format($celda, 0, '', ''),
            is_scalar($celda)                            => trim((string) $celda),
            default                                      => '',
        };
    }
}
