<?php

declare(strict_types=1);

use App\Domain\Inventario\StockInfinitoEnBodega;
use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\Rol;
use App\Filament\Schemas\Components\LineasPedido;
use App\Models\Bodega;
use App\Models\CambioPrecio;
use App\Models\Categoria;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use Database\Seeders\BodegaSeeder;
use Database\Seeders\ProductoRaptorTornAlianzaSeeder;
use Database\Seeders\Productos4ASantaBarbaraAlianzaSeeder;
use Database\Seeders\ProductosAlfaOmegaOcotepequeHosanaSeeder;
use Database\Seeders\ProductosNuevosSantaBarbaraAlianzaSeeder;
use Database\Seeders\ProductosRosaValleOcotepequeHosanaSeeder;
use Database\Seeders\ProductosUnileverOcotepequeHosanaSeeder;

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

test('los de Alfa y Omega para Ocotepeque (hosana): chícharos 230, Colgate triple acción y Palmolive sandía, con su categoría y tipo, sin precio y sin stock infinito, solo para OCO', function (): void {
    $this->seed(BodegaSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $alfa = Proveedor::factory()->create(['codigo' => '500007', 'nombre' => 'ALFA Y OMEGA']);
    Categoria::query()->create(['proveedor_id' => $alfa->id, 'nombre' => 'CUIDADO HOGAR', 'margen' => 0.2]);
    $antes = Producto::query()->count();

    $this->seed(ProductosAlfaOmegaOcotepequeHosanaSeeder::class);
    $this->seed(ProductosAlfaOmegaOcotepequeHosanaSeeder::class);

    $oco = (int) Bodega::query()->where('codigo', 'OCO')->value('id');
    $cop = (int) Bodega::query()->where('codigo', 'COP')->value('id');
    $nuevos = Producto::query()->whereIn('codigo', ['6938638295410', '7509546000985', '7509546684819'])->with(['categoria', 'presentaciones', 'tipo'])->orderBy('codigo')->get();

    expect(Producto::query()->count())->toBe($antes + 3)
        ->and($nuevos->pluck('descripcion')->all())->toBe(['FAST CHICHAROS 230 GR', 'COLGATE PASTA DENTAL TRIPLE ACCION 75ML', 'PALMOLIVE JABON SANDIA Y LYCHEE 72X150GR'])
        ->and($nuevos->every(fn (Producto $p): bool => $p->proveedor_id === $alfa->id))->toBeTrue()
        // La categoría que ya tenía (CUIDADO HOGAR 20 %); GENERAL, que no estaba, con 16 %.
        ->and($nuevos->map(fn (Producto $p): array => [$p->categoria->nombre, (float) $p->categoria->margen, $p->tipo?->nombre, $p->presentaciones->max('contenido')])->all())->toBe([
            ['GENERAL', 0.16, 'ENLATADOS Y CONSERVAS', 24],
            ['GENERAL', 0.16, 'CUIDADO ORAL', 72],
            ['CUIDADO HOGAR', 0.2, 'JABONES DE TOCADOR', 72],
        ])
        ->and($nuevos->every(fn (Producto $p): bool => PreciosDeBodega::seVende($p->id, $oco) && ! PreciosDeBodega::seVende($p->id, $cop)))->toBeTrue()
        ->and(StockInfinitoEnBodega::de($oco, array_values(array_map(intval(...), $nuevos->pluck('id')->all()))))->toBe([]);
});

test('la Raptor Torn 473 (alianza) entra de EDT, en la categoría Raptor, exenta, CJ24, sin precio ni costo, y se vende en todas las bodegas con stock infinito', function (): void {
    $this->seed(BodegaSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $edt = Proveedor::factory()->create(['codigo' => '500016', 'nombre' => 'EDT HONDURAS']);
    $raptor = Categoria::query()->create(['proveedor_id' => $edt->id, 'nombre' => 'RAPTOR', 'margen' => 0.18]);
    $antes = Producto::query()->count();

    $this->seed(ProductoRaptorTornAlianzaSeeder::class);
    $this->seed(ProductoRaptorTornAlianzaSeeder::class);

    $torn = Producto::query()->where('codigo', '28002958')->with(['presentaciones', 'tipo'])->sole();
    $bodegas = array_values(array_map(intval(...), Bodega::query()->where('activa', true)->pluck('id')->all()));

    expect(Producto::query()->count())->toBe($antes + 1)
        ->and($torn->descripcion)->toBe('ENERGETICOS RAPTOR TORN 473')
        ->and($torn->proveedor_id)->toBe($edt->id)
        ->and($torn->categoria_id)->toBe($raptor->id)
        ->and($torn->gravado)->toBeFalse()
        ->and($torn->tipo?->nombre)->toBe('ENERGIZANTES E HIDRATANTES')
        // La UN y la caja de 24, en 0 y sin fijo; sin historial de precio.
        ->and($torn->presentaciones->pluck('contenido')->sort()->values()->all())->toBe([1, 24])
        ->and($torn->presentaciones->every(fn (Presentacion $p): bool => (float) $p->precio === 0.0 && ! $p->precio_fijo))->toBeTrue()
        ->and(CambioPrecio::query()->where('producto_id', $torn->id)->exists())->toBeFalse()
        ->and(count($bodegas))->toBeGreaterThan(1)
        ->and(collect($bodegas)->every(fn (int $b): bool => PreciosDeBodega::seVende($torn->id, $b) && StockInfinitoEnBodega::de($b, [$torn->id]) !== []))->toBeTrue();
});

test('la Raptor Torn no se crea si no está el proveedor EDT (500016): no es alianza', function (): void {
    $this->seed(BodegaSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);

    $this->seed(ProductoRaptorTornAlianzaSeeder::class);

    expect(Producto::query()->where('codigo', '28002958')->exists())->toBeFalse();
});

test('los de Unilever para Ocotepeque (hosana): nueve nuevos sin precio ni costo, con stock infinito, solo para OCO y sin poderse vender hasta tener precio; el que ya estaba no se toca', function (): void {
    $this->seed(BodegaSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $unilever = Proveedor::factory()->create(['codigo' => '1', 'nombre' => 'UNILEVER HONDURAS']);
    $general = Categoria::query()->create(['proveedor_id' => $unilever->id, 'nombre' => 'GENERAL', 'margen' => 0.16]);
    $hellmanns = Producto::factory()->create(['codigo' => '68667244', 'descripcion' => 'HELLMANNS SANDWICH SPREAD DP 12X190G', 'proveedor_id' => $unilever->id, 'categoria_id' => $general->id]);
    Presentacion::query()->where('producto_id', $hellmanns->id)->where('es_base', true)->sole()->forceFill(['precio' => 29.3452, 'precio_fijo' => true])->save();
    $antes = Producto::query()->count();

    $this->seed(ProductosUnileverOcotepequeHosanaSeeder::class);
    $this->seed(ProductosUnileverOcotepequeHosanaSeeder::class);

    $oco = (int) Bodega::query()->where('codigo', 'OCO')->value('id');
    $otras = array_values(array_map(intval(...), Bodega::query()->where('codigo', '!=', 'OCO')->pluck('id')->all()));
    $cajas = [
        '64403747'  => ['CUIDADO DEL CABELLO', 12],
        '64838696'  => ['DESODORANTES', 12],
        '64838698'  => ['DESODORANTES', 12],
        '64844952'  => ['DESODORANTES', 12],
        '64913244'  => ['DESODORANTES', 12],
        '64913248'  => ['DESODORANTES', 12],
        '64913256'  => ['DESODORANTES', 12],
        '675757783' => ['JABONES DE TOCADOR', 8],
        '69639436'  => ['JABONES DE TOCADOR', 16],
    ];

    expect(Producto::query()->count())->toBe($antes + 9)
        ->and($otras)->not->toBe([]);

    foreach ($cajas as $codigo => [$tipo, $contenido]) {
        $producto = Producto::query()->where('codigo', (string) $codigo)->with(['presentaciones', 'tipo'])->sole();

        expect([$producto->proveedor_id, $producto->categoria_id, $producto->tipo?->nombre, $producto->gravado])->toBe([$unilever->id, $general->id, $tipo, true])
            ->and($producto->presentaciones->pluck('contenido')->sort()->values()->all())->toBe([1, $contenido])
            // En 0 y sin fijo: el vendedor no la puede agregar hasta que tenga precio.
            ->and($producto->presentaciones->every(fn (Presentacion $p): bool => (float) $p->precio === 0.0 && (float) $p->costo === 0.0 && ! $p->precio_fijo && ! LineasPedido::seVende($p)))->toBeTrue()
            ->and(PreciosDeBodega::seVende($producto->id, $oco))->toBeTrue()
            ->and(StockInfinitoEnBodega::de($oco, [$producto->id]))->toHaveCount(1)
            ->and(collect($otras)->contains(fn (int $b): bool => PreciosDeBodega::seVende($producto->id, $b)))->toBeFalse();
    }

    // La HELLMANNS que ya estaba sigue con su precio, y no se le pone stock infinito.
    expect(round((float) Presentacion::query()->where('producto_id', $hellmanns->id)->where('es_base', true)->sole()->precio, 4))->toBe(29.3452)
        ->and(StockInfinitoEnBodega::de($oco, [$hellmanns->id]))->toBe([]);
});
