<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Precios\ActualizarPrecioProducto;
use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\MotivoCambioPrecio;
use App\Models\Bodega;
use App\Models\CambioPrecio;
use App\Models\Categoria;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\UnidadMedida;
use App\Support\Texto;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Lo que se vende en una bodega, de la lista que mandó el cliente en su
 * plantilla de conteo, ya armada en un JSON (SantaBarbaraHosanaSeeder,
 * SantaBarbaraAlianzaSeeder):
 *
 *  - Los que ya existen (por código y proveedor) quedan en la bodega con el
 *    precio de la lista en su caja del catálogo y en su UN (el de la lista
 *    o, si no trae, la caja entre lo que trae). Conservan su costo.
 *  - Los que no existen se crean con su código (SB-0001…), su proveedor y
 *    su categoría (si no existen, se crean; la categoría con 16 %),
 *    gravados (los exentos se marcan en el panel), su UN y su caja, sin
 *    costo y con precio fijo. Solo se venden en esta bodega.
 *  - En la bodega se venden solo los de la lista, con precio fijo (una
 *    compra no los mueve), y queda con stock infinito. Lo contado no se
 *    carga.
 *
 * Los precios de la lista traen ISV en los gravados.
 *
 * Se puede correr otra vez: no repite productos ni vuelve a poner el
 * precio de la lista donde ya lo puso. Sí deja otra vez en la bodega solo
 * los de la lista.
 *
 * @phpstan-type Renglon array{fila: int, lista: string, codigo: string, proveedor_codigo?: string, descripcion?: string, proveedor?: string, categoria?: string, gravado?: bool, unidad: string|null, contenido: int|null, precio: float|null, precio_un: float|null}
 */
abstract class ListaDeBodegaSeeder extends Seeder
{
    /** El % de las categorías que se crean (el más común del catálogo). */
    public const MARGEN = 0.16;

    /** La lista, dentro de database/ (la pone cada sistema). */
    protected string $archivo = '';

    /** @var array<string, int> */
    private array $unidades = [];

    public function run(): void
    {
        /** @var array{bodega: string, proveedores: array<string, array{codigo: string|null, nombre: string}>, productos: list<Renglon>} $lista */
        $lista = json_decode(File::get(database_path($this->archivo)), true, flags: JSON_THROW_ON_ERROR);

        $bodega = Bodega::query()->where('codigo', $lista['bodega'])->firstOrFail();
        $nota = "Lista de precios de {$bodega->nombre}";

        DB::transaction(function () use ($lista, $bodega, $nota): void {
            $proveedores = [];
            $proveedoresNuevos = 0;

            foreach ($lista['proveedores'] as $clave => $p) {
                $proveedor = $p['codigo'] !== null
                    ? Proveedor::query()->firstOrCreate(['codigo' => $p['codigo']], ['nombre' => $p['nombre'], 'activo' => true])
                    : Proveedor::query()->firstOrCreate(['nombre' => Texto::mayusculas($p['nombre'])], ['activo' => true]);

                if (blank($proveedor->nombre_corto)) {
                    $proveedor->forceFill(['nombre_corto' => $clave])->save();
                }

                $proveedoresNuevos += $proveedor->wasRecentlyCreated ? 1 : 0;
                $proveedores[$clave] = $proveedor;
            }

            $enLista = [];
            $nuevos = [];
            $faltan = [];
            $conPrecio = 0;

            foreach ($lista['productos'] as $p) {
                if (isset($p['proveedor_codigo'])) {
                    $producto = Producto::query()
                        ->where('codigo', $p['codigo'])
                        ->whereRelation('proveedor', 'codigo', $p['proveedor_codigo'])
                        ->first();

                    if ($producto === null) {
                        $faltan[] = "fila {$p['fila']}: {$p['codigo']} ({$p['lista']})";

                        continue;
                    }

                    $conPrecio += $this->ponerPrecios($producto, $p, $bodega->id, $nota) ? 1 : 0;
                } else {
                    $proveedor = $proveedores[(string) ($p['proveedor'] ?? '')] ?? null;

                    if ($proveedor === null) {
                        $faltan[] = "fila {$p['fila']}: sin proveedor ({$p['lista']})";

                        continue;
                    }

                    $producto = Producto::query()->where('proveedor_id', $proveedor->id)->where('codigo', $p['codigo'])->first();

                    if ($producto === null) {
                        $producto = $this->crear($proveedor, $p, $nota);
                        $nuevos[] = $producto->id;
                    }
                }

                $enLista[] = $producto->id;
            }

            $enLista = array_values(array_unique($enLista));

            // Sus propios precios (los nuevos, los de la lista) y solo los de la lista se venden ahí.
            PreciosDeBodega::copiarBase($bodega->id, $nuevos);
            PreciosDeBodega::marcar($bodega->id, $enLista, true);
            $otros = array_values(array_map('intval', Producto::query()->whereNotIn('id', $enLista)->pluck('id')->all()));
            $apagados = PreciosDeBodega::marcar($bodega->id, $otros, false);

            // Los nuevos son de esta bodega: en las demás no se venden (se prenden en el panel).
            foreach (array_map('intval', Bodega::query()->whereKeyNot($bodega->id)->pluck('id')->all()) as $otra) {
                PreciosDeBodega::marcar($otra, $nuevos, false);
            }

            $bodega->forceFill(['stock_infinito' => true])->save();

            $this->command?->info("✓ {$bodega->nombre}: ".count($enLista).' productos de la lista ('.count($nuevos).' nuevos, '.$conPrecio.' que ya existían con el precio de la lista), '.$proveedoresNuevos.' proveedores nuevos, '.$apagados.' que ya no se venden ahí. Stock infinito.');

            foreach ($faltan as $falta) {
                $this->command?->warn("  No se encontró {$falta}");
            }
        });
    }

    /**
     * El producto nuevo, con su UN y su caja a los precios de la lista, sin
     * costo, con precio fijo y su historial (carga inicial).
     *
     * @param Renglon $p
     */
    private function crear(Proveedor $proveedor, array $p, string $nota): Producto
    {
        $gravado = $p['gravado'] ?? true;
        $categoria = Categoria::query()->firstOrCreate(
            ['proveedor_id' => $proveedor->id, 'nombre' => Texto::mayusculas($p['categoria'] ?? 'GENERAL')],
            ['margen' => self::MARGEN],
        );

        $producto = new Producto([
            'proveedor_id' => $proveedor->id,
            'categoria_id' => $categoria->id,
            'codigo'       => $p['codigo'],
            'descripcion'  => $p['descripcion'] ?? $p['lista'],
            'gravado'      => $gravado,
            'activo'       => true,
        ]);
        $producto->forceFill(['precio_actualizado_at' => now()])->save();

        $caja = $p['contenido'] !== null && $p['contenido'] > 1 && $p['precio'] !== null ? $p['precio'] : null;
        $unidad = $p['precio_un'] ?? ($caja !== null && $p['contenido'] !== null ? round($caja / $p['contenido'], 2) : 0.0);

        // La UN nace con el producto; aquí toma su precio.
        $presentaciones = [Presentacion::query()->where('producto_id', $producto->id)->where('es_base', true)->firstOrFail()];
        $presentaciones[0]->forceFill(['precio' => self::sinIsv($unidad, $gravado), 'precio_fijo' => true])->save();

        if ($caja !== null) {
            $presentaciones[] = Presentacion::query()->create([
                'producto_id'      => $producto->id,
                'unidad_medida_id' => $this->unidad($p['unidad'] ?? 'CJ'),
                'contenido'        => $p['contenido'],
                'precio'           => self::sinIsv($caja, $gravado),
                'precio_fijo'      => true,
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
                'precio_nuevo'    => $presentacion->precio,
                'margen'          => $categoria->margen,
                'nota'            => $nota,
            ]);
        }

        return $producto;
    }

    /**
     * Los precios de la lista en la bodega, fijos, para un producto que ya
     * existía: en su caja con lo que dice la lista (si no la tiene, se le
     * agrega) y en su UN. Si ya se pusieron (su historial en la bodega con
     * esta nota), no hace nada. Devuelve si los puso.
     *
     * @param Renglon $p
     */
    private function ponerPrecios(Producto $producto, array $p, int $bodegaId, string $nota): bool
    {
        $yaPuestos = CambioPrecio::query()
            ->where('producto_id', $producto->id)
            ->where('bodega_id', $bodegaId)
            ->where('nota', $nota)
            ->exists();

        if ($yaPuestos) {
            return false;
        }

        $base = Presentacion::query()->where('producto_id', $producto->id)->where('es_base', true)->firstOrFail();
        $precios = [];

        if ($p['contenido'] !== null && $p['contenido'] > 1 && $p['precio'] !== null) {
            $caja = Presentacion::query()
                ->where('producto_id', $producto->id)
                ->where('es_base', false)
                ->where('contenido', $p['contenido'])
                ->orderByDesc('activo')
                ->first();

            $caja ??= Presentacion::query()->create([
                'producto_id'      => $producto->id,
                'unidad_medida_id' => $this->unidad($p['unidad'] ?? 'CJ'),
                'contenido'        => $p['contenido'],
                'precio'           => self::sinIsv($p['precio'], $producto->gravado),
                'costo'            => round((float) $base->costo * $p['contenido'], 4),
            ]);

            $precios[$caja->id] = ['precio' => self::sinIsv($p['precio'], $producto->gravado), 'fijo' => true];
        }

        if ($p['precio_un'] !== null) {
            $precios[$base->id] = ['precio' => self::sinIsv($p['precio_un'], $producto->gravado), 'fijo' => true];
        }

        if ($precios === []) {
            return false;
        }

        PreciosDeBodega::copiarBase($bodegaId, [$producto->id]);
        app(ActualizarPrecioProducto::class)->ejecutar($producto, MotivoCambioPrecio::CargaInicial, null, $precios, $nota, [], $bodegaId);

        return true;
    }

    /**
     * El precio sin ISV (con 4 decimales) de uno que lo trae, si es gravado.
     */
    public static function sinIsv(float $conIsv, bool $gravado): float
    {
        return round($gravado ? $conIsv / (1 + CalculadoraPrecio::tasaIsv()) : $conIsv, 4);
    }

    private function unidad(string $codigo): int
    {
        return $this->unidades[$codigo] ??= (int) UnidadMedida::query()->where('codigo', $codigo)->valueOrFail('id');
    }
}
