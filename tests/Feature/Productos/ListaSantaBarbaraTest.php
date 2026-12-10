<?php

declare(strict_types=1);

use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Models\Bodega;
use App\Models\CambioPrecio;
use App\Models\PrecioBodega;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Proveedor;
use Database\Seeders\BodegaSeeder;
use Database\Seeders\CatalogoAlianzaSeeder;
use Database\Seeders\CatalogoHosanaSeeder;
use Database\Seeders\DivisionPoliticaSeeder;
use Database\Seeders\SantaBarbaraAlianzaSeeder;
use Database\Seeders\SantaBarbaraHosanaSeeder;

/**
 * El precio con ISV (si es gravado) de la presentación que trae $contenido en la bodega, a centavos.
 */
function precioEnLaBodega(string $codigo, int $contenido, int $bodegaId): float
{
    $producto = Producto::query()->where('codigo', $codigo)->sole();
    $presentacion = Presentacion::query()->where('producto_id', $producto->id)->where('contenido', $contenido)->sole();
    $precio = PrecioBodega::query()->where('bodega_id', $bodegaId)->where('presentacion_id', $presentacion->id)->value('precio');

    return round(CalculadoraPrecio::conIsv((float) $precio, $producto->gravado), 2);
}

test('Santa Bárbara de hosana: solo se vende su lista, con sus precios; los nuevos se crean solo para ahí y correrlo otra vez no repite nada', function (): void {
    $this->seed([DivisionPoliticaSeeder::class, BodegaSeeder::class, CatalogoHosanaSeeder::class]);
    $antes = Producto::query()->count();

    $this->seed(SantaBarbaraHosanaSeeder::class);
    $historial = CambioPrecio::query()->count();
    $this->seed(SantaBarbaraHosanaSeeder::class);

    $sb = (int) Bodega::query()->where('codigo', 'SB')->value('id');
    $cop = (int) Bodega::query()->where('codigo', 'COP')->value('id');
    $nuevo = Producto::query()->where('codigo', 'SB-0001')->with('presentaciones')->sole();
    $zukoCaja = Presentacion::query()->whereRelation('producto', 'codigo', '7802800723782')->where('contenido', 8)->sole();

    expect(Producto::query()->count())->toBe($antes + 63)
        ->and(CambioPrecio::query()->count())->toBe($historial)
        ->and(Bodega::query()->findOrFail($sb)->stock_infinito)->toBeTrue()
        // En SB solo se venden los 159 de la lista; los nuevos, solo ahí.
        ->and(Producto::query()->count() - count(PreciosDeBodega::noSeVendenEn($sb)))->toBe(159)
        ->and(PreciosDeBodega::seVende($nuevo->id, $sb))->toBeTrue()
        ->and(PreciosDeBodega::seVende($nuevo->id, $cop))->toBeFalse()
        ->and(Proveedor::query()->where('nombre', 'CORPORACION WALLYS')->value('nombre_corto'))->toBe('WALLYS')
        // Nuevo: CONFITE CHICLIN UVA, CJ12 a 624 y UN a 52, gravado, sin costo y con precio fijo.
        ->and($nuevo->descripcion)->toBe('CONFITE CHICLIN UVA')
        ->and($nuevo->gravado)->toBeTrue()
        ->and(precioEnLaBodega('SB-0001', 12, $sb))->toBe(624.0)
        ->and(precioEnLaBodega('SB-0001', 1, $sb))->toBe(52.0)
        ->and($nuevo->presentaciones->sum('costo'))->toEqual(0)
        ->and($nuevo->presentaciones->every(fn (Presentacion $p): bool => $p->precio_fijo))->toBeTrue()
        // Ya existía: ZUKO MANZANA a 480 la CJ8 y 60 la UN en SB; en el catálogo sigue a 478.23.
        ->and(precioEnLaBodega('7802800723782', 8, $sb))->toBe(480.0)
        ->and(precioEnLaBodega('7802800723782', 1, $sb))->toBe(60.0)
        ->and(round(CalculadoraPrecio::conIsv($zukoCaja->precio, true), 2))->toBe(478.23)
        // KNORR: la lista dice CJ12, pero el precio es el de su caja de 144.
        ->and(precioEnLaBodega('576003', 144, $sb))->toBe(1534.6)
        // INTENSA 9KG solo se vende por unidad.
        ->and(precioEnLaBodega('7406171026932', 1, $sb))->toBe(350.0);
});

test('Santa Bárbara de alianza: los de EDT con el precio de la lista (los exentos sin quitarles ISV) y los nuevos con sus proveedores', function (): void {
    $this->seed([DivisionPoliticaSeeder::class, BodegaSeeder::class, CatalogoAlianzaSeeder::class, SantaBarbaraAlianzaSeeder::class]);

    $sb = (int) Bodega::query()->where('codigo', 'SB')->value('id');
    $rufo = Producto::query()->where('codigo', 'SB-0001')->sole();

    expect(Producto::query()->count() - count(PreciosDeBodega::noSeVendenEn($sb)))->toBe(60)
        ->and(Producto::query()->where('codigo', 'like', 'SB-%')->count())->toBe(39)
        ->and(Proveedor::query()->whereIn('nombre', ['DIA', 'INVERSIONES 4A'])->count())->toBe(2)
        ->and(Proveedor::query()->where('codigo', '500006')->exists())->toBeTrue()
        // RAPTOR EX 600ML es exento: 233 la CJ12 y 19.41 la UN.
        ->and(precioEnLaBodega('28000640', 12, $sb))->toBe(233.0)
        ->and(precioEnLaBodega('28000640', 1, $sb))->toBe(19.41)
        // RUFO ADULTO decía SQ1: solo por unidad, a 735.
        ->and($rufo->presentaciones()->count())->toBe(1)
        ->and(precioEnLaBodega('SB-0001', 1, $sb))->toBe(735.0);
});
