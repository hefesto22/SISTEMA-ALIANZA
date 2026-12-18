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
use App\Models\UnidadMedida;
use App\Models\User;
use App\Support\Texto;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Los productos que escribieron a mano al final del conteo de Ocotepeque de
 * hosana y no están en el sistema (pedido del cliente, 18/12/2026: "debían
 * de registrarse… precio y costo en 0, el margen de ganancia según a qué
 * pertenezca"): database/seeders/data/hosana/conteo-oco-nuevos.json.
 *
 *  - Se crean con el código que escribieron (el que no traía uno, OCO-0001),
 *    su proveedor y su categoría (si no existe en ese proveedor, se crea con
 *    16 %), gravados (los exentos se marcan en el panel), su UN y su caja,
 *    con costo y precio en 0 y sin precio fijo: el precio sale solo con el %
 *    de su categoría cuando entre el costo con una compra.
 *  - Se venden solo en la bodega del conteo, con stock infinito (como los
 *    demás que se venden ahí); en las otras quedan como "no se vende".
 *  - "ya_existen": renglones que son un producto que ya está con otro
 *    código; solo se prende en la bodega.
 *
 * Se puede volver a correr: el producto que ya existe (por código) no se
 * vuelve a crear.
 *
 * Uso: php artisan db:seed --class=ConteoOcotepequeHosanaSeeder --force
 */
class ConteoOcotepequeHosanaSeeder extends Seeder
{
    protected string $archivo = 'seeders/data/hosana/conteo-oco-nuevos.json';

    public function run(StockInfinitoEnBodega $stock): void
    {
        /** @var array{bodega: string, conteo: string, ya_existen: array<string, string>, productos: list<array{fila: int, codigo: string, descripcion: string, proveedor: string, categoria: string, contenido: int}>} $datos */
        $datos = json_decode(File::get(database_path($this->archivo)), true, flags: JSON_THROW_ON_ERROR);

        $bodega = Bodega::query()->where('codigo', $datos['bodega'])->first();
        $usuario = User::query()->where('is_active', true)->orderBy('id')->get()->first(fn (User $u): bool => $u->veTodasLasBodegas());

        if (! $bodega instanceof Bodega || ! $usuario instanceof User) {
            $this->command?->error('Hace falta la bodega '.$datos['bodega'].' y un usuario activo de administración.');

            return;
        }

        $nota = "Conteo de {$bodega->nombre} ({$datos['conteo']})";

        DB::transaction(function () use ($datos, $bodega, $usuario, $nota, $stock): void {
            $nuevos = [];
            $yaEstaban = [];

            foreach ($datos['productos'] as $p) {
                $id = Producto::query()->where('codigo', $p['codigo'])->value('id');

                if ($id !== null) {
                    $yaEstaban[] = (int) $id;

                    continue;
                }

                $proveedor = Proveedor::query()->where('codigo', $p['proveedor'])->first();

                if (! $proveedor instanceof Proveedor) {
                    $this->command?->warn("  Fila {$p['fila']} ({$p['descripcion']}): no está el proveedor {$p['proveedor']}. No se creó.");

                    continue;
                }

                $nuevos[] = $this->crear($proveedor, $p, $nota)->id;
            }

            foreach ($datos['ya_existen'] as $escrito => $delSistema) {
                $id = Producto::query()->where('codigo', $delSistema)->value('id');

                if ($id === null) {
                    $this->command?->warn("  {$escrito}: no está {$delSistema} en el sistema.");

                    continue;
                }

                $yaEstaban[] = (int) $id;
            }

            $todos = array_values(array_unique([...$nuevos, ...$yaEstaban]));

            PreciosDeBodega::copiarBase($bodega->id, $todos);
            PreciosDeBodega::marcar($bodega->id, $todos, true);

            foreach (array_map(intval(...), Bodega::query()->whereKeyNot($bodega->id)->pluck('id')->all()) as $otra) {
                PreciosDeBodega::marcar($otra, $nuevos, false);
            }

            $conStock = $stock->poner($bodega->id, $todos, $nota.': se vende con stock infinito', $usuario);

            $this->command?->info("✓ {$bodega->nombre}: ".count($nuevos).' productos nuevos (costo y precio en 0), '.count($yaEstaban).' que ya estaban; '.count($todos).' se venden ahí ('.$conStock.' con stock infinito nuevo).');
        });
    }

    /**
     * El producto nuevo con su UN y su caja, costo y precio en 0, y su
     * historial (carga inicial).
     *
     * @param array{fila: int, codigo: string, descripcion: string, proveedor: string, categoria: string, contenido: int} $p
     */
    private function crear(Proveedor $proveedor, array $p, string $nota): Producto
    {
        $categoria = Categoria::query()->firstOrCreate(
            ['proveedor_id' => $proveedor->id, 'nombre' => Texto::mayusculas($p['categoria'])],
            ['margen' => ListaDeBodegaSeeder::MARGEN],
        );

        $producto = new Producto([
            'proveedor_id' => $proveedor->id,
            'categoria_id' => $categoria->id,
            'codigo'       => $p['codigo'],
            'descripcion'  => $p['descripcion'],
            'gravado'      => true,
            'activo'       => true,
        ]);
        $producto->forceFill(['precio_actualizado_at' => now()])->save();

        // La UN nace con el producto.
        $base = Presentacion::query()->where('producto_id', $producto->id)->where('es_base', true)->firstOrFail();
        $base->forceFill(['costo' => 0, 'precio' => 0, 'precio_fijo' => false])->save();
        $presentaciones = [$base];

        if ($p['contenido'] > 1) {
            $presentaciones[] = Presentacion::query()->create([
                'producto_id'      => $producto->id,
                'unidad_medida_id' => (int) UnidadMedida::query()->where('codigo', 'CJ')->valueOrFail('id'),
                'contenido'        => $p['contenido'],
                'costo'            => 0,
                'precio'           => 0,
            ]);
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
                'precio_nuevo'    => 0,
                'margen'          => $categoria->margen,
                'nota'            => $nota,
            ]);
        }

        return $producto;
    }
}
