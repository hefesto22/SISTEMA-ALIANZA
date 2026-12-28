<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Inventario\StockInfinitoEnBodega;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\MotivoCambioPrecio;
use App\Models\Bodega;
use App\Models\CambioPrecio;
use App\Models\Categoria;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\TipoProducto;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Support\Texto;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Productos nuevos de una bodega que manda el cliente con su precio, sin
 * tocar los demás (database/seeders/data/alianza/santa-barbara-nuevos-2026-12-18.json;
 * 18/12/2026: los que pidió Ana Ivett para Santa Bárbara).
 *
 *  - Se crean con su código, su proveedor (por nombre; si no existe, se
 *    crea) y su categoría (si no existe en ese proveedor, con 16 %),
 *    gravados, su UN y su caja o fardo, a los precios que dio (con ISV),
 *    fijos y sin costo: el costo entra con la primera compra. La UN, la que
 *    dio o, si no, la caja entre lo que trae.
 *  - Se venden solo en esa bodega, con stock infinito; en las demás quedan
 *    como "no se vende". Los demás productos de la bodega no se tocan.
 *  - Sin precio (los pone el cliente en el panel): la UN y la caja quedan
 *    en 0, sin "fijo" y sin historial; no salen en la preventa hasta que
 *    les pongan precio (19/12/2026, data/alianza/santa-barbara-nuevos-2026-12-19.json).
 *  - Con "tipo", ese tipo de producto (para la sublista).
 *  - Con "proveedor_codigo", el proveedor es el que tiene ese código (el
 *    del catálogo; no se crea): si no está, no se crea nada (es otro
 *    sistema). Sin él, por nombre.
 *  - Con "stock_infinito": false (arriba), sin stock infinito: entran con
 *    la compra, que les pone el costo y el precio con el % de su categoría
 *    (19/12/2026, data/hosana/ocotepeque-rosa-valle-2026-12-19.json).
 *  - Con "bodega": "TODAS", se venden en todas las bodegas activas (y con
 *    stock infinito en todas, si lo lleva); con "gravado": false, exento
 *    (28/12/2026, data/alianza/raptor-torn-2026-12-28.json: la Raptor Torn
 *    473, como sus hermanas de lata 473).
 *
 * Se puede volver a correr: el que ya existe (por código) no se repite.
 *
 * Uso: php artisan db:seed --class=ProductosNuevosSantaBarbaraAlianzaSeeder --force
 */
class ProductosNuevosSantaBarbaraAlianzaSeeder extends Seeder
{
    protected string $archivo = 'seeders/data/alianza/santa-barbara-nuevos-2026-12-18.json';

    public function run(StockInfinitoEnBodega $stock): void
    {
        /** @var array{bodega: string, historial: string, stock_infinito?: bool, productos: list<array{codigo: string, descripcion: string, proveedor: string, proveedor_codigo?: string, categoria: string, unidad: string|null, contenido: int|null, precio: float|int|null, precio_un: float|int|null, tipo?: string, gravado?: bool}>} $datos */
        $datos = json_decode(File::get(database_path($this->archivo)), true, flags: JSON_THROW_ON_ERROR);

        $bodegas = $datos['bodega'] === 'TODAS'
            ? Bodega::query()->where('activa', true)->orderBy('id')->get()
            : Bodega::query()->where('codigo', $datos['bodega'])->get();
        $usuario = User::query()->where('is_active', true)->orderBy('id')->get()->first(fn (User $u): bool => $u->veTodasLasBodegas());

        if ($bodegas->isEmpty() || ! $usuario instanceof User) {
            $this->command?->error('Hace falta la bodega '.$datos['bodega'].' y un usuario activo de administración.');

            return;
        }

        // El proveedor por código tiene que estar: si no, es otro sistema (no se crea uno con el mismo nombre).
        $faltan = [];

        foreach ($datos['productos'] as $p) {
            if (isset($p['proveedor_codigo']) && ! Proveedor::query()->where('codigo', $p['proveedor_codigo'])->exists()) {
                $faltan[$p['proveedor_codigo']] = "{$p['proveedor_codigo']} ({$p['proveedor']})";
            }
        }

        if ($faltan !== []) {
            $this->command?->error('No está el proveedor '.implode(', ', $faltan).': no se creó nada. ¿Es el sistema correcto?');

            return;
        }

        DB::transaction(function () use ($datos, $bodegas, $usuario, $stock): void {
            $nuevos = [];
            $yaEstaban = 0;

            foreach ($datos['productos'] as $p) {
                if (Producto::query()->where('codigo', $p['codigo'])->exists()) {
                    $yaEstaban++;

                    continue;
                }

                $proveedor = isset($p['proveedor_codigo'])
                    ? Proveedor::query()->where('codigo', $p['proveedor_codigo'])->firstOrFail()
                    : Proveedor::query()->firstOrCreate(['nombre' => Texto::mayusculas($p['proveedor'])], ['activo' => true]);
                $nuevos[] = $this->crear($proveedor, $p, $datos['historial'])->id;
            }

            $conStock = $datos['stock_infinito'] ?? true;

            foreach ($bodegas as $bodega) {
                PreciosDeBodega::copiarBase($bodega->id, $nuevos);
                PreciosDeBodega::marcar($bodega->id, $nuevos, true);

                if ($conStock) {
                    $stock->poner($bodega->id, $nuevos, $datos['historial'].': se vende con stock infinito', $usuario);
                }
            }

            foreach (array_map(intval(...), Bodega::query()->whereKeyNot($bodegas->modelKeys())->pluck('id')->all()) as $otra) {
                PreciosDeBodega::marcar($otra, $nuevos, false);
            }

            $nombres = $bodegas->map(fn (Bodega $b): string => $b->nombre)->implode(', ');
            $donde = ($bodegas->count() === 1 ? 'Se venden solo en ' : 'Se venden en ').$nombres;

            $this->command?->info('✓ '.count($nuevos).' productos nuevos, '.$yaEstaban.' que ya estaban. '.$donde.', '
                .($conStock ? 'con stock infinito.' : 'sin stock infinito: entran con la compra.'));
        });
    }

    /**
     * El producto con su UN y su caja a los precios que dio (con ISV),
     * fijos, sin costo y con su historial (carga inicial). Sin precio, en 0,
     * sin "fijo" ni historial.
     *
     * @param array{codigo: string, descripcion: string, proveedor: string, proveedor_codigo?: string, categoria: string, unidad: string|null, contenido: int|null, precio: float|int|null, precio_un: float|int|null, tipo?: string, gravado?: bool} $p
     */
    private function crear(Proveedor $proveedor, array $p, string $nota): Producto
    {
        $categoria = Categoria::query()->firstOrCreate(
            ['proveedor_id' => $proveedor->id, 'nombre' => Texto::mayusculas($p['categoria'])],
            ['margen' => ListaDeBodegaSeeder::MARGEN],
        );

        $producto = new Producto([
            'proveedor_id'     => $proveedor->id,
            'categoria_id'     => $categoria->id,
            'tipo_producto_id' => isset($p['tipo']) ? TipoProducto::llamado($p['tipo'])->id : null,
            'codigo'           => $p['codigo'],
            'descripcion'      => $p['descripcion'],
            'gravado'          => $p['gravado'] ?? true,
            'activo'           => true,
        ]);
        $producto->forceFill(['precio_actualizado_at' => now()])->save();

        $sinPrecio = $p['precio'] === null && $p['precio_un'] === null;
        $caja = $p['contenido'] !== null && $p['contenido'] > 1 && ($p['precio'] !== null || $sinPrecio) ? (float) ($p['precio'] ?? 0) : null;
        $unidad = $p['precio_un'] !== null ? (float) $p['precio_un'] : ($caja !== null && $p['contenido'] !== null ? round($caja / $p['contenido'], 2) : 0.0);

        // La UN nace con el producto.
        $presentaciones = [Presentacion::query()->where('producto_id', $producto->id)->where('es_base', true)->firstOrFail()];
        $presentaciones[0]->forceFill(['precio' => ListaDeBodegaSeeder::sinIsv($unidad, $producto->gravado), 'precio_fijo' => ! $sinPrecio])->save();

        if ($caja !== null) {
            $presentaciones[] = Presentacion::query()->create([
                'producto_id'      => $producto->id,
                'unidad_medida_id' => (int) UnidadMedida::query()->where('codigo', $p['unidad'] ?? 'CJ')->valueOrFail('id'),
                'contenido'        => $p['contenido'],
                'precio'           => ListaDeBodegaSeeder::sinIsv($caja, $producto->gravado),
                'precio_fijo'      => ! $sinPrecio,
            ]);
        }

        // Sin precio no hay nada que anotar en el historial: lo anota quien se lo ponga.
        if ($sinPrecio) {
            return $producto;
        }

        foreach ($presentaciones as $presentacion) {
            CambioPrecio::query()->create([
                'producto_id'     => $producto->id,
                'presentacion_id' => $presentacion->id,
                'user_id'         => null,
                'bodega_id'       => null,
                'motivo'          => MotivoCambioPrecio::CargaInicial,
                'costo_anterior'  => null,
                'costo_nuevo'     => 0,
                'precio_anterior' => null,
                'precio_nuevo'    => $presentacion->precio,
                'margen'          => $categoria->margen,
                'nota'            => $nota,
            ]);
        }

        return $producto;
    }
}
