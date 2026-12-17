<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Precios\PreciosDeBodega;
use App\Models\Bodega;
use App\Models\Existencia;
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
 * Para saber si trae stock basta cualquier número de más de 0 en «Cajas» o
 * «Unidades», aunque esté en la columna que no es (un saco de 8.5 KG que no
 * viene en caja, contado en «Cajas»): aquí no se sube lo contado.
 *
 * No se tocan, y se dice cuáles son:
 *  - los que hoy tienen existencia en la bodega (entró algo después del conteo);
 *  - los que se venden sin límite ahí (stock infinito del producto, o de él en esa bodega);
 *  - los renglones sin ID ni código, o sin ID y con un código que aquí no
 *    existe (un producto que no está en el sistema, escrito al final).
 * Los que no vienen en el archivo tampoco se tocan. Cada uno se vuelve a
 * vender en Productos y precios («Se vende», con la bodega escogida).
 *
 * Y al revés (2026-12-16, "los que tienen stock son los activos"): los que
 * traen stock y estaban como que no se venden ahí, vuelven a venderse.
 *
 * Lo corre `inventario:sin-stock-no-se-venden`.
 *
 * @phpstan-type RevisionSinStock array{archivo: int, conStock: int, sinStock: int, yaNoSeVendian: int, conExistencia: list<string>, sinLimite: list<string>, fuera: list<string>, dejan: list<int>, nombres: list<string>, vuelven: list<int>, nombresVuelven: list<string>}
 * @phpstan-type RenglonSinStock array{id: int|null, codigo: string, fila: int, stock: bool, nombre: string}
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
        ['productos' => $enArchivo, 'conStock' => $conStock, 'fuera' => $fuera] = self::leer($ruta, $bodega);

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
        $vuelven = PreciosDeBodega::noSeVenden($bodega->id, $conStock);

        return [
            'archivo'        => count($enArchivo),
            'conStock'       => count($conStock),
            'sinStock'       => count($sinStock),
            'yaNoSeVendian'  => count($yaNo),
            'conExistencia'  => self::nombres($conExistencia),
            'sinLimite'      => self::nombres($sinLimite),
            'fuera'          => $fuera,
            'dejan'          => array_values(array_map(fn (Producto $p): int => $p->id, $dejan->all())),
            'nombres'        => array_values(array_map(fn (Producto $p): string => $p->descripcion, $dejan->all())),
            'vuelven'        => $vuelven,
            'nombresVuelven' => self::nombres($vuelven),
        ];
    }

    /**
     * Deja $dejan como que no se venden en la bodega y $vuelven como que sí.
     * Devuelve cuántos cambiaron de cada lado.
     *
     * @param list<int> $dejan
     * @param list<int> $vuelven
     *
     * @return array{dejan: int, vuelven: int}
     */
    public static function aplicar(Bodega $bodega, array $dejan, array $vuelven = []): array
    {
        return DB::transaction(fn (): array => [
            'dejan'   => PreciosDeBodega::marcar($bodega->id, $dejan, false),
            'vuelven' => PreciosDeBodega::marcar($bodega->id, $vuelven, true),
        ]);
    }

    /**
     * Los productos del archivo y cuáles traen stock. Cada renglón es un
     * producto por su ID (y su código tiene que ser el de aquí) o, si no
     * trae ID, por su código: un archivo de otro sistema (alianza y hosana
     * tienen otros ID) no pasa. Los renglones sin ID ni código, y los que
     * sin ID traen un código que aquí no existe (2026-12-16, el conteo de
     * Ocotepeque de hosana: 40 productos escritos al final que no están en
     * el sistema), van en «fuera».
     *
     * @return array{productos: list<int>, conStock: list<int>, fuera: list<string>}
     *
     * @throws ReglaNegocioException
     */
    private static function leer(string $ruta, Bodega $bodega): array
    {
        try {
            $hoja = array_values(array_map(array_values(...), IOFactory::load($ruta)->getActiveSheet()->toArray(null, true, false, false)));
        } catch (Throwable) {
            throw new ReglaNegocioException('No se pudo leer el archivo: tiene que ser el Excel (.xlsx) del conteo.');
        }

        $colId = null;
        $colCodigo = null;
        $colNombre = null;
        $colCuenta = [];
        $desde = null;

        foreach ($hoja as $i => $fila) {
            $titulos = array_map(self::texto(...), $fila);

            foreach ($titulos as $titulo) {
                if (preg_match('/^bodega:\s*([^\s·]+)/u', $titulo, $deLaBodega) === 1 && mb_strtoupper($deLaBodega[1]) !== mb_strtoupper(self::texto($bodega->codigo))) {
                    throw new ReglaNegocioException('Este archivo es del conteo de la bodega '.mb_strtoupper($deLaBodega[1]).", no de {$bodega->codigo} · {$bodega->nombre}.");
                }
            }

            $codigo = array_search('codigo', $titulos, true);

            if ($codigo === false) {
                continue;
            }

            $id = array_search('id', $titulos, true);
            $nombre = array_search('producto', $titulos, true);
            $colId = $id === false ? null : (int) $id;
            $colCodigo = (int) $codigo;
            $colNombre = $nombre === false ? null : (int) $nombre;
            $colCuenta = array_keys(array_filter($titulos, fn (string $t): bool => $t === 'unidades' || $t === 'contado' || preg_match('/^cajas( \d+)?$/', $t) === 1));
            $desde = $i + 1;

            break;
        }

        if ($desde === null || $colCodigo === null || $colCuenta === []) {
            throw new ReglaNegocioException('El archivo no trae las columnas del conteo («Código», y «Cajas» o «Unidades»): use la plantilla.');
        }

        /** @var list<RenglonSinStock> $renglones */
        $renglones = [];
        $fuera = [];
        $errores = [];

        foreach (array_slice($hoja, $desde) as $n => $fila) {
            $numero = $desde + $n + 1;
            $id = $colId === null ? null : ($fila[$colId] ?? null);
            $codigo = self::codigo($fila[$colCodigo] ?? null);
            $stock = false;

            foreach ($colCuenta as $col) {
                $valor = $fila[$col] ?? null;

                if ($valor === null || (is_string($valor) && trim($valor) === '')) {
                    continue;
                }

                if (! is_numeric($valor)) {
                    $errores[] = "Fila {$numero}: «".(is_scalar($valor) ? (string) $valor : '?').'» no es un número.';

                    continue;
                }

                $stock = $stock || (float) $valor > 0;
            }

            $nombre = $colNombre === null ? null : ($fila[$colNombre] ?? null);
            $nombre = is_scalar($nombre) ? trim((string) $nombre) : '';

            if (($id === null || $id === '') && $codigo === '') {
                if ($nombre !== '') {
                    $fuera[] = "{$nombre} (fila {$numero})";
                }

                continue;
            }

            if ($id !== null && $id !== '' && ! is_numeric($id)) {
                $errores[] = "Fila {$numero}: el ID no es un número.";

                continue;
            }

            $renglones[] = ['id' => $id === null || $id === '' ? null : (int) $id, 'codigo' => $codigo, 'fila' => $numero, 'stock' => $stock, 'nombre' => $nombre];
        }

        $porId = array_values(array_filter($renglones, fn (array $r): bool => $r['id'] !== null));
        $aqui = Producto::query()->whereKey(array_column($porId, 'id'))->pluck('codigo', 'id')->all();

        foreach ($porId as $renglon) {
            $codigoAqui = $aqui[(int) $renglon['id']] ?? null;

            if (! is_string($codigoAqui)) {
                $errores[] = "Fila {$renglon['fila']}: el ID {$renglon['id']} no existe aquí.";
            } elseif ($renglon['codigo'] !== '' && $codigoAqui !== $renglon['codigo']) {
                $errores[] = "Fila {$renglon['fila']}: el ID {$renglon['id']} aquí es el código {$codigoAqui}, no {$renglon['codigo']}.";
            }
        }

        $porCodigo = array_values(array_filter($renglones, fn (array $r): bool => $r['id'] === null));
        /** @var array<string, int> $deCodigo */
        $deCodigo = [];

        foreach (Producto::query()->whereIn('codigo', array_values(array_unique(array_column($porCodigo, 'codigo'))))->get(['id', 'codigo']) as $producto) {
            $deCodigo[(string) $producto->codigo] = $producto->id;
        }

        foreach ($porCodigo as $renglon) {
            if (! isset($deCodigo[$renglon['codigo']])) {
                $fuera[] = ($renglon['nombre'] !== '' ? $renglon['nombre'] : 'Sin nombre')." (fila {$renglon['fila']}, código {$renglon['codigo']})";
            }
        }

        if ($errores !== []) {
            throw new ReglaNegocioException('El archivo no es de este sistema o trae algo que no se entiende. '.implode(' ', array_slice($errores, 0, 5)).(count($errores) > 5 ? ' Y '.(count($errores) - 5).' más.' : ''));
        }

        $productos = [];
        $conStock = [];

        foreach ($renglones as $renglon) {
            $id = $renglon['id'] ?? $deCodigo[$renglon['codigo']] ?? null;

            if ($id === null) {
                continue;
            }

            $productos[$id] = $id;

            if ($renglon['stock']) {
                $conStock[$id] = $id;
            }
        }

        return ['productos' => array_values($productos), 'conStock' => array_values($conStock), 'fuera' => $fuera];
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
