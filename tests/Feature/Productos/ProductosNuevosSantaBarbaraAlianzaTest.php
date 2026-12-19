<?php

declare(strict_types=1);

use App\Domain\Inventario\StockInfinitoEnBodega;
use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\CambioPrecio;
use App\Models\Categoria;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use Database\Seeders\BodegaSeeder;
use Database\Seeders\Productos4ASantaBarbaraAlianzaSeeder;
use Database\Seeders\ProductosNuevosSantaBarbaraAlianzaSeeder;
use Database\Seeders\ProductosRosaValleOcotepequeHosanaSeeder;

/**
 * El precio con ISV de la presentación que trae $contenido, a centavos.
 */
function conIsvDe(string $codigo, int $contenido): float
{
    $producto = Producto::query()->where('codigo', $codigo)->sole();
    $presentacion = Presentacion::query()->where('producto_id', $producto->id)->where('contenido', $contenido)->sole();

    return round(CalculadoraPrecio::conIsv((float) $presentacion->precio, $producto->gravado), 2);
}

test('los productos nuevos de Santa Bárbara (alianza) se crean con sus precios, solo para SB y con stock infinito; correrlo otra vez no repite', function (): void {
    $this->seed(BodegaSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $antes = Producto::query()->count();

    $this->seed(ProductosNuevosSantaBarbaraAlianzaSeeder::class);
    $this->seed(ProductosNuevosSantaBarbaraAlianzaSeeder::class);

    $sb = (int) Bodega::query()->where('codigo', 'SB')->value('id');
    $cop = (int) Bodega::query()->where('codigo', 'COP')->value('id');
    $galleta = Producto::query()->where('codigo', 'SB-0040')->with(['proveedor', 'presentaciones'])->sole();
    $alimiau = Producto::query()->where('codigo', 'SB-0043')->with(['proveedor', 'presentaciones'])->sole();

    expect(Producto::query()->count())->toBe($antes + 5)
        // Galleta Artesana: CJ18 a 612 y UN a 34, de INVERSIONES 4A, gravada.
        ->and(conIsvDe('SB-0040', 18))->toBe(612.0)
        ->and(conIsvDe('SB-0040', 1))->toBe(34.0)
        ->and($galleta->proveedor->nombre)->toBe('INVERSIONES 4A')
        ->and($galleta->gravado)->toBeTrue()
        // Jugo Marinero: CJ24 a 365 y la UN, la caja entre 24.
        ->and(conIsvDe('SB-0041', 24))->toBe(365.0)
        ->and(conIsvDe('SB-0041', 1))->toBe(15.21)
        // Harina Masasuave: fardo de 20 a 215.
        ->and(conIsvDe('SB-0044', 20))->toBe(215.0)
        // Alimiau: solo por unidad (el saco) a 430, de DIA.
        ->and($alimiau->presentaciones)->toHaveCount(1)
        ->and(conIsvDe('SB-0043', 1))->toBe(430.0)
        ->and($alimiau->proveedor->nombre)->toBe('DIA')
        ->and(PreciosDeBodega::seVende($galleta->id, $sb))->toBeTrue()
        ->and(PreciosDeBodega::seVende($galleta->id, $cop))->toBeFalse()
        ->and(StockInfinitoEnBodega::de($sb, [$galleta->id, $alimiau->id]))->toHaveCount(2);
});

test('escoba, Volt y Alka Ice entran sin precio (en 0, sin fijo ni historial), de INVERSIONES 4A, con su tipo, solo para SB y con stock infinito', function (): void {
    $this->seed(BodegaSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $antes = Producto::query()->count();

    $this->seed(Productos4ASantaBarbaraAlianzaSeeder::class);
    $this->seed(Productos4ASantaBarbaraAlianzaSeeder::class);

    $sb = (int) Bodega::query()->where('codigo', 'SB')->value('id');
    $cop = (int) Bodega::query()->where('codigo', 'COP')->value('id');
    $escoba = Producto::query()->where('codigo', 'SB-0045')->with(['proveedor', 'presentaciones', 'tipo'])->sole();
    $alka = Producto::query()->where('codigo', 'SB-0048')->with(['presentaciones', 'tipo'])->sole();

    expect(Producto::query()->count())->toBe($antes + 4)
        ->and($escoba->descripcion)->toBe('ESCOBA')
        ->and($escoba->proveedor->nombre)->toBe('INVERSIONES 4A')
        ->and($escoba->gravado)->toBeTrue()
        ->and($escoba->tipo?->nombre)->toBe('LIMPIEZA Y HOGAR')
        ->and($alka->tipo?->nombre)->toBe('REFRESCOS, TÉ Y AGUA')
        // La UN y la caja (CJ12 la escoba, CJ20 el Alka Ice), en 0 y sin fijo.
        ->and($escoba->presentaciones->pluck('contenido')->sort()->values()->all())->toBe([1, 12])
        ->and($alka->presentaciones->pluck('contenido')->sort()->values()->all())->toBe([1, 20])
        ->and($escoba->presentaciones->every(fn (Presentacion $p): bool => (float) $p->precio === 0.0 && ! $p->precio_fijo))->toBeTrue()
        ->and(CambioPrecio::query()->where('producto_id', $escoba->id)->exists())->toBeFalse()
        ->and(PreciosDeBodega::seVende($escoba->id, $sb))->toBeTrue()
        ->and(PreciosDeBodega::seVende($escoba->id, $cop))->toBeFalse()
        ->and(StockInfinitoEnBodega::de($sb, [$escoba->id, $alka->id]))->toHaveCount(2);
});

test('los de Rosa Valle para Ocotepeque (hosana) entran con su proveedor por código, sin precio y sin stock infinito, solo para OCO; sin ese proveedor no se crea nada', function (): void {
    $this->seed(BodegaSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $antes = Producto::query()->count();

    // Sin el proveedor 500015 (es otro sistema): no crea nada, ni otro ROSA VALLE.
    $this->seed(ProductosRosaValleOcotepequeHosanaSeeder::class);

    expect(Producto::query()->count())->toBe($antes)
        ->and(Proveedor::query()->where('nombre', 'ROSA VALLE')->exists())->toBeFalse();

    $rosaValle = Proveedor::factory()->create(['codigo' => '500015', 'nombre' => 'ROSA VALLE']);
    Categoria::query()->create(['proveedor_id' => $rosaValle->id, 'nombre' => 'TOALLAS', 'margen' => 0.18]);

    $this->seed(ProductosRosaValleOcotepequeHosanaSeeder::class);
    $this->seed(ProductosRosaValleOcotepequeHosanaSeeder::class);

    $oco = (int) Bodega::query()->where('codigo', 'OCO')->value('id');
    $cop = (int) Bodega::query()->where('codigo', 'COP')->value('id');
    $silueta = Producto::query()->where('codigo', 'VR02390')->with(['categoria', 'presentaciones', 'tipo'])->sole();
    $menta = Producto::query()->where('codigo', 'VR02012')->with(['categoria', 'presentaciones', 'tipo'])->sole();
    $xedex = Producto::query()->where('codigo', 'VR02399')->with(['categoria', 'presentaciones', 'tipo'])->sole();

    expect(Producto::query()->count())->toBe($antes + 7)
        ->and(Proveedor::query()->where('nombre', 'ROSA VALLE')->count())->toBe(1)
        ->and([$silueta->proveedor_id, $menta->proveedor_id, $xedex->proveedor_id])->toBe([$rosaValle->id, $rosaValle->id, $rosaValle->id])
        // La categoría que ya tenía (TOALLAS 18 %); las que no, con 16 %.
        ->and([$silueta->categoria->nombre, (float) $silueta->categoria->margen])->toBe(['TOALLAS', 0.18])
        ->and([$menta->categoria->nombre, (float) $menta->categoria->margen])->toBe(['DULCES', 0.16])
        ->and([$xedex->categoria->nombre, (float) $xedex->categoria->margen])->toBe(['DETERGENTES', 0.16])
        ->and([$silueta->tipo?->nombre, $menta->tipo?->nombre, $xedex->tipo?->nombre])->toBe(['TOALLAS SANITARIAS', 'DULCES Y CONFITES', 'DETERGENTES'])
        // La UN y la caja (24 y 3), en 0 y sin fijo: el precio sale con la compra.
        ->and($silueta->presentaciones->pluck('contenido')->sort()->values()->all())->toBe([1, 24])
        ->and($xedex->presentaciones->pluck('contenido')->sort()->values()->all())->toBe([1, 3])
        ->and($xedex->presentaciones->every(fn (Presentacion $p): bool => (float) $p->precio === 0.0 && ! $p->precio_fijo))->toBeTrue()
        ->and(PreciosDeBodega::seVende($silueta->id, $oco))->toBeTrue()
        ->and(PreciosDeBodega::seVende($silueta->id, $cop))->toBeFalse()
        ->and(StockInfinitoEnBodega::de($oco, [$silueta->id, $menta->id, $xedex->id]))->toBe([]);
});
