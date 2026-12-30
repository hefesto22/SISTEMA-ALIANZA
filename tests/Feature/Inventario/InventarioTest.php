<?php

declare(strict_types=1);

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\AjustarExistencia;
use App\Domain\Inventario\AnularCompra;
use App\Domain\Inventario\Disponible;
use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Inventario\StockInfinitoEnBodega;
use App\Domain\Pedidos\CorregirPedido;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Domain\Precios\ActualizarPrecioProducto;
use App\Domain\Precios\PreciosDeBodega;
use App\Domain\Productos\GuardarPresentaciones;
use App\Enums\EstadoPedido;
use App\Enums\MetodoCosto;
use App\Enums\MotivoCambioPrecio;
use App\Enums\PrecioAlDespachar;
use App\Enums\Rol;
use App\Enums\TipoMovimiento;
use App\Filament\Pages\BrandingSettingsPage;
use App\Filament\Resources\Compras\CompraResource;
use App\Filament\Resources\Compras\Pages\CreateCompra;
use App\Filament\Resources\Compras\Pages\EditCompra;
use App\Filament\Resources\Compras\Pages\ListCompras;
use App\Filament\Resources\Compras\Pages\ViewCompra;
use App\Filament\Resources\Pedidos\Actions\LineasPedido;
use App\Filament\Resources\Pedidos\Pages\CreatePedido;
use App\Filament\Resources\Productos\Pages\ListProductos;
use App\Filament\Schemas\Components\LineasCompra;
use App\Models\Bodega;
use App\Models\CambioPrecio;
use App\Models\Cliente;
use App\Models\Compra;
use App\Models\Configuracion;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Pedido;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Proveedor;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/**
 * Inventario por bodega y compras: el costo es uno por unidad (promedio o
 * último) y cada presentación cuesta ese × lo que trae, con su precio; los
 * mismos para todas las bodegas. Cada presentación tiene su existencia en
 * cada bodega y el despacho la saca de la suya.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);
    $this->otra = Bodega::factory()->create(['codigo' => 'OCO']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);

    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);

    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    // UN: costo L 80 sin ISV, 20 % de margen → L 100. CJ12: costo L 960 → L 1,200. Gravado.
    $this->producto = Producto::factory()->precio(80.0, 100.0)->create(['margen' => 0.20, 'gravado' => true]);
    $this->proveedor = $this->producto->proveedor;
    $this->base = presentacion($this->producto);
    $this->caja = presentacion($this->producto, 12);
});

/**
 * Conteo de una presentación en una bodega (inventario inicial).
 */
function contar(Bodega $bodega, Presentacion $presentacion, int $cantidad, User $usuario): void
{
    app(AjustarExistencia::class)->ejecutar($bodega->id, $presentacion, $cantidad, $usuario, 'conteo inicial');
}

/**
 * Pedido pendiente en la bodega con las líneas dadas: [[producto, lo que
 * trae la presentación (1 = UN, 12 = CJ12), cantidad], …].
 *
 * @param list<array{0: Producto, 1: int, 2: int}> $lineas
 */
function pedidoDeInventario(Bodega $bodega, User $vendedor, array $lineas): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $bodega->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $bodega->id])->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now(),
    ]);

    foreach ($lineas as [$producto, $contenido, $cantidad]) {
        $pedido->items()->create(['producto_id' => $producto->id, 'presentacion_id' => presentacion($producto, $contenido)->id, 'cantidad' => $cantidad]);
    }

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

/**
 * Lo que trae el buscador de la preventa (con la bodega que despacha, si se da).
 *
 * @return list<array<string, mixed>>
 */
function buscarEnPreventa(string $texto, ?int $bodegaId = null): array
{
    /** @var list<array<string, mixed>> $resultados */
    $resultados = Livewire::test(CreatePedido::class)
        ->fillForm($bodegaId === null ? [] : ['bodega_id' => $bodegaId])
        ->instance()
        ->callSchemaComponentMethod('form.items', 'buscarProductos', ['buscar' => $texto]);

    return $resultados;
}

test('la existencia se muestra por presentación; las unidades sueltas también en cajas', function (): void {
    expect($this->producto->existenciaPorPresentacion([$this->caja->id => 2, $this->base->id => 5]))->toBe('2 CJ12 · 5 UN')
        ->and($this->producto->existenciaPorPresentacion([$this->caja->id => 0, $this->base->id => -3]))->toBe('-3 UN')
        ->and($this->producto->existenciaPorPresentacion([]))->toBe('0');

    expect(Existencia::enCajas(29, 12))->toBe('2 CJ + 5 UN')
        ->and(Existencia::enCajas(24, 12))->toBe('2 CJ')
        ->and(Existencia::enCajas(5, 12))->toBe('5 UN')
        ->and(Existencia::enCajas(7, 1))->toBe('7 UN')
        ->and(Existencia::enCajas(-15, 12))->toBe('-1 CJ + 3 UN')
        ->and(Existencia::enCajas(0, 12))->toBe('0')
        ->and(Existencia::enCajas(29, 6, 'FD6', 'UN'))->toBe('4 FD6 + 5 UN')
        ->and($this->producto->existenciaEnTexto(29))->toBe('2 CJ12 + 5 UN');
});

test('costo promedio por unidad en la bodega: la compra de CJ12 se promedia con lo que hay del producto en ESA bodega y la UN la sigue; las otras bodegas y los de base no cambian', function (): void {
    // Ya hay 2 CJ12 a L 960 en Santa Rosa (y 5 en Ocotepeque, que no cuentan); entran 2 CJ12 a L 1,200 en Santa Rosa.
    contar($this->bodega, $this->caja, 2, $this->admin);
    contar($this->otra, $this->caja, 5, $this->admin);

    // 2 CJ12 a L 1,380 c/u con ISV = L 1,200 la caja sin ISV (L 100 la unidad).
    $compra = app(RegistrarCompra::class)->ejecutar($this->bodega, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 2, 'costo' => 1380.0],
    ], $this->admin, 'A-0001');

    $item = $compra->items()->sole();

    // (24 unidades × 80 + 24 × 100) ÷ 48 = 90 la unidad → CJ12: 1,080 ÷ 0.8 = 1,350; UN: 90 → 112.50.
    expect(enBodega($this->caja, $this->bodega)->costo)->toBe(1080.0)
        ->and(enBodega($this->caja, $this->bodega)->precio)->toBe(1350.0)
        ->and(enBodega($this->base, $this->bodega)->costo)->toBe(90.0)
        ->and(enBodega($this->base, $this->bodega)->precio)->toBe(112.5)
        // Ocotepeque (sin los suyos) y los de base se quedan.
        ->and(enBodega($this->caja, $this->otra)->costo)->toBe(960.0)
        ->and(enBodega($this->base, $this->otra)->precio)->toBe(100.0)
        ->and($this->caja->fresh()?->costo)->toBe(960.0)
        ->and($this->base->fresh()?->precio)->toBe(100.0)
        ->and(Existencia::de($this->bodega->id, $this->caja->id))->toBe(4)
        ->and(Existencia::de($this->otra->id, $this->caja->id))->toBe(5)
        ->and(Existencia::en($this->bodega->id, $this->producto->id))->toBe(48)
        ->and($compra->numero)->toBe('COM-'.str_pad((string) $compra->id, 6, '0', STR_PAD_LEFT))
        ->and($compra->total)->toBe(2760.0)
        ->and($compra->subtotal)->toBe(2400.0)
        ->and($compra->isv)->toBe(360.0)
        ->and($item->presentacion_id)->toBe($this->caja->id)
        ->and($item->cantidad)->toBe(2)
        ->and($item->unidades)->toBe(24)
        ->and($item->costo_unidad)->toBe(100.0)
        ->and($item->costo_anterior)->toBe(960.0)
        ->and($item->costo_nuevo)->toBe(1080.0)
        ->and($item->precio_nuevo)->toBe(1350.0);

    // En el historial, una por cada presentación que cambió, de esa bodega.
    expect(CambioPrecio::query()->orderBy('presentacion_id')->pluck('presentacion_id')->all())->toBe([$this->base->id, $this->caja->id])
        ->and(CambioPrecio::query()->pluck('bodega_id')->unique()->all())->toBe([$this->bodega->id]);

    $cambio = CambioPrecio::query()->where('presentacion_id', $this->caja->id)->sole();
    $entrada = MovimientoInventario::query()->where('compra_id', $compra->id)->sole();

    expect($cambio->motivo)->toBe(MotivoCambioPrecio::Compra)
        ->and($cambio->presentacion_id)->toBe($this->caja->id)
        ->and($cambio->nota)->toContain((string) $compra->numero)
        ->and($entrada->tipo)->toBe(TipoMovimiento::Compra)
        ->and($entrada->bodega_id)->toBe($this->bodega->id)
        ->and($entrada->presentacion_id)->toBe($this->caja->id)
        ->and($entrada->cantidad)->toBe(2)
        ->and($entrada->existencia)->toBe(4)
        ->and($entrada->costo_unidad)->toBe(1200.0);

    // La siguiente compra en Ocotepeque parte de su existencia (5 CJ12) a su costo (el de base, 960).
    app(RegistrarCompra::class)->ejecutar($this->otra, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 5, 'costo' => 1380.0],
    ], $this->admin);

    // (60 × 80 + 60 × 100) ÷ 120 = 90 también; Santa Rosa no se mueve.
    expect(enBodega($this->caja, $this->otra)->costo)->toBe(1080.0)
        ->and(enBodega($this->caja, $this->bodega)->costo)->toBe(1080.0)
        ->and($this->caja->fresh()?->costo)->toBe(960.0);
});

test('último costo: toma el costo de la compra para todas las presentaciones', function (): void {
    Configuracion::actual()->update(['metodo_costo' => MetodoCosto::Ultimo]);
    contar($this->bodega, $this->caja, 2, $this->admin);

    app(RegistrarCompra::class)->ejecutar($this->bodega, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 1, 'costo' => 1380.0],
    ], $this->admin);

    expect(enBodega($this->caja, $this->bodega)->costo)->toBe(1200.0)
        ->and(enBodega($this->caja, $this->bodega)->precio)->toBe(1500.0)
        ->and(enBodega($this->base, $this->bodega)->costo)->toBe(100.0)
        ->and(enBodega($this->base, $this->bodega)->precio)->toBe(125.0)
        ->and(Existencia::de($this->bodega->id, $this->caja->id))->toBe(3)
        ->and(Existencia::en($this->bodega->id, $this->producto->id))->toBe(36);
});

test('con promedio y sin existencia, el costo es el de la compra; lo exento entra sin ISV', function (): void {
    $exento = Producto::factory()->precio(40.0, 50.0)->conCaja(1)->create([
        'categoria_id' => $this->producto->categoria_id,
        'margen'       => 0.20,
        'gravado'      => false,
    ]);

    $compra = app(RegistrarCompra::class)->ejecutar($this->bodega, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => presentacion($this->producto)->id, 'cantidad' => 10, 'costo' => 115.0],
        ['producto_id' => $exento->id, 'presentacion_id' => presentacion($exento)->id, 'cantidad' => 10, 'costo' => 48.0],
    ], $this->admin);

    // 115 con ISV = 100 sin ISV (la UN: 125) y la CJ12 la sigue (1,200); el exento queda en 48 (60).
    expect(enBodega($this->base, $this->bodega)->costo)->toBe(100.0)
        ->and(enBodega($this->base, $this->bodega)->precio)->toBe(125.0)
        ->and(enBodega($this->caja, $this->bodega)->costo)->toBe(1200.0)
        ->and(enBodega(presentacion($exento), $this->bodega)->costo)->toBe(48.0)
        ->and(enBodega(presentacion($exento), $this->bodega)->precio)->toBe(60.0)
        ->and($compra->subtotal)->toBe(1480.0)
        ->and($compra->isv)->toBe(150.0)
        ->and($compra->total)->toBe(1630.0);
});

test('un mismo producto puede venir en varias presentaciones en la misma compra: queda un costo por unidad para todas y cada una con su precio', function (): void {
    // El mismo jabón (mismo código) también viene en caja de 8 (sin costo todavía).
    $caja8 = Presentacion::query()->create(['producto_id' => $this->producto->id, 'unidad_medida_id' => $this->caja->unidad_medida_id, 'contenido' => 8, 'precio' => 800.0]);

    // CJ12 a L 1,380 con ISV = 1,200; CJ8 a L 828 = 720; 5 UN a L 103.50 = 90.
    $compra = app(RegistrarCompra::class)->ejecutar($this->bodega, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 1, 'costo' => 1380.0],
        ['producto_id' => $this->producto->id, 'presentacion_id' => $caja8->id, 'cantidad' => 1, 'costo' => 828.0],
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->base->id, 'cantidad' => 5, 'costo' => 103.5],
    ], $this->admin);

    // Las 25 unidades costaron 1,200 + 720 + 450 = 2,370: 94.80 cada una. Con 20 %: CJ12 1,422, CJ8 948, UN 118.50.
    expect(enBodega($this->caja, $this->bodega)->costo)->toBe(1137.6)
        ->and(enBodega($this->caja, $this->bodega)->precio)->toBe(1422.0)
        ->and(enBodega($caja8, $this->bodega)->costo)->toBe(758.4)
        ->and(enBodega($caja8, $this->bodega)->precio)->toBe(948.0)
        ->and(enBodega($this->base, $this->bodega)->costo)->toBe(94.8)
        ->and(enBodega($this->base, $this->bodega)->precio)->toBe(118.5)
        ->and(Existencia::de($this->bodega->id, $this->base->id))->toBe(5)
        ->and(Existencia::de($this->bodega->id, $this->caja->id))->toBe(1)
        ->and(Existencia::de($this->bodega->id, $caja8->id))->toBe(1)
        ->and(Existencia::en($this->bodega->id, $this->producto->id))->toBe(25)
        ->and($compra->items()->orderBy('id')->pluck('unidades')->all())->toBe([5, 12, 8])
        ->and($compra->items()->orderBy('id')->pluck('costo_unidad')->all())->toBe([90.0, 100.0, 90.0])
        ->and($compra->total)->toBe(2725.5);
});

test('no se compra en una presentación desactivada ni en la de otro producto', function (): void {
    $otro = Producto::factory()->create(['proveedor_id' => $this->proveedor->id, 'categoria_id' => $this->producto->categoria_id]);
    caja($this->producto)->forceFill(['activo' => false])->save();

    foreach ([caja($this->producto)->id, caja($otro)->id] as $presentacionId) {
        expect(fn () => app(RegistrarCompra::class)->ejecutar($this->bodega, $this->proveedor, [
            ['producto_id' => $this->producto->id, 'presentacion_id' => $presentacionId, 'cantidad' => 1, 'costo' => 1380.0],
        ], $this->admin))->toThrow(ReglaNegocioException::class, 'Escoja en qué presentación viene');
    }

    expect(Compra::query()->count())->toBe(0);
});

test('el buscador de compras trae las presentaciones que se compran, con el costo y el precio de hoy de cada una', function (): void {
    Presentacion::query()->create(['producto_id' => $this->producto->id, 'unidad_medida_id' => $this->caja->unidad_medida_id, 'contenido' => 6, 'activo' => false]);
    contar($this->bodega, $this->caja, 2, $this->admin);
    contar($this->bodega, $this->base, 6, $this->admin);
    // Lo de otra bodega no cuenta: la compra es de Santa Rosa.
    contar($this->otra, $this->caja, 9, $this->admin);

    $this->actingAs($this->admin);

    /** @var list<array<string, mixed>> $resultados */
    $resultados = Livewire::test(CreateCompra::class)
        ->fillForm(['bodega_id' => $this->bodega->id, 'proveedor_id' => $this->proveedor->id])
        ->instance()
        ->callSchemaComponentMethod('form.lineas', 'buscarProductos', ['buscar' => $this->producto->codigo]);

    // CJ12: costo 960 + ISV = 1,104; precio 1,200 + ISV = 1,380. La CJ6 desactivada no sale. Cada una con su costo y lo que hay de ella en la bodega de la compra.
    $presentaciones = $resultados[0]['presentaciones'];

    expect(array_column($presentaciones, 'sigla'))->toBe(['CJ12', 'UN'])
        ->and(array_column($presentaciones, 'costoHoy'))->toBe([1104.0, 92.0])
        ->and(array_column($presentaciones, 'precioHoy'))->toBe([1380.0, 115.0])
        ->and(array_column($presentaciones, 'costo'))->toBe([960.0, 80.0])
        ->and(array_column($presentaciones, 'existencia'))->toBe([2, 6]);
});

test('si una línea no se puede, no se guarda nada (tampoco que otro proveedor vende el producto)', function (): void {
    // De otro proveedor sí entra (queda anotado que este también lo vende), pero sin costo no.
    $ajeno = Producto::factory()->create();

    expect(fn () => app(RegistrarCompra::class)->ejecutar($this->bodega, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => presentacion($this->producto, 12)->id, 'cantidad' => 1, 'costo' => 1380.0],
        ['producto_id' => $ajeno->id, 'presentacion_id' => presentacion($ajeno, 12)->id, 'cantidad' => 1, 'costo' => 0.0],
    ], $this->admin))->toThrow(ReglaNegocioException::class, 'debe ser mayor que cero');

    expect(Compra::query()->count())->toBe(0)
        ->and(Existencia::en($this->bodega->id, $this->producto->id))->toBe(0)
        ->and($this->caja->fresh()?->costo)->toBe(960.0)
        ->and($ajeno->otrosProveedores()->count())->toBe(0);
});

test('el despacho saca cada presentación de la suya en la bodega del pedido; sin controlar la existencia puede quedar en negativo', function (): void {
    $pedido = pedidoDeInventario($this->bodega, $this->vendedor, [
        [$this->producto, 12, 1],
        [$this->producto, 1, 3],
    ]);

    app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);

    $salidas = MovimientoInventario::query()->where('pedido_id', $pedido->id)->orderBy('presentacion_id')->get();

    expect(Existencia::de($this->bodega->id, $this->caja->id))->toBe(-1)
        ->and(Existencia::de($this->bodega->id, $this->base->id))->toBe(-3)
        ->and(Existencia::en($this->bodega->id, $this->producto->id))->toBe(-15)
        ->and(Existencia::en($this->otra->id, $this->producto->id))->toBe(0)
        ->and($salidas->pluck('tipo')->unique()->all())->toBe([TipoMovimiento::Despacho])
        ->and($salidas->pluck('cantidad', 'presentacion_id')->all())->toBe([$this->base->id => -3, $this->caja->id => -1])
        ->and($salidas->pluck('costo_unidad', 'presentacion_id')->all())->toBe([$this->base->id => 80.0, $this->caja->id => 960.0]);
});

test('controlando la existencia no se despacha más de lo que hay; con lo que alcanza sí', function (): void {
    Configuracion::actual()->update(['controlar_existencias' => true]);
    contar($this->bodega, $this->caja, 1, $this->admin);
    contar($this->bodega, $this->base, 3, $this->admin);

    $pedido = pedidoDeInventario($this->bodega, $this->vendedor, [
        [$this->producto, 12, 2],
        [$this->producto, 1, 5],
    ]);
    [$caja, $sueltas] = $pedido->items()->orderBy('id')->get()->all();

    try {
        app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);
        $aviso = null;
    } catch (ReglaNegocioException $e) {
        $aviso = $e->getMessage();
    }

    expect($aviso)->toContain('No alcanza')
        ->and($pedido->fresh()?->estado)->toBe(EstadoPedido::Pendiente)
        ->and(Existencia::en($this->bodega->id, $this->producto->id))->toBe(15);

    // El modal ya trae lo que alcanza: 1 caja (12) y 3 sueltas.
    $filas = LineasPedido::datos($pedido, segunExistencia: true)['items'];

    expect($filas[0]['sale'])->toBe(1)
        ->and($filas[0]['hay'])->toBe('1 CJ12 · 3 UN')
        ->and($filas[0]['hay_pres'])->toBe(1)
        ->and($filas[0]['sigla'])->toBe('CJ12')
        ->and($filas[1]['sale'])->toBe(3)
        ->and($filas[1]['hay_pres'])->toBe(3);

    app(ValidarDespacho::class)->ejecutar($pedido, [$caja->id => 1, $sueltas->id => 3], $this->encargado);

    expect(Existencia::en($this->bodega->id, $this->producto->id))->toBe(0)
        ->and($pedido->fresh()?->estado)->toBe(EstadoPedido::PorImprimir);
});

test('controlando la existencia, si las sueltas no alcanzan se abre sola una caja de las que quedan', function (): void {
    Configuracion::actual()->update(['controlar_existencias' => true]);
    contar($this->bodega, $this->caja, 2, $this->admin);
    contar($this->bodega, $this->base, 3, $this->admin);

    $pedido = pedidoDeInventario($this->bodega, $this->vendedor, [
        [$this->producto, 12, 1],
        [$this->producto, 1, 5],
    ]);

    // El modal deja salir todo: las 2 sueltas que faltan salen de la caja que queda.
    $filas = LineasPedido::datos($pedido, segunExistencia: true)['items'];

    expect(array_column($filas, 'sale'))->toBe([1, 5])
        ->and(LineasPedido::aperturas(['items' => [['abrir_de' => $this->caja->id, 'abrir_cajas' => 1], ['abrir_de' => null, 'abrir_cajas' => 0]]]))->toBe([$this->caja->id => 1]);

    // Hay 3 sueltas y salen 5: nadie dice qué caja se abre; se abre sola la CJ12 que no sale.
    app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);

    $abiertas = MovimientoInventario::query()->where('pedido_id', $pedido->id)->where('tipo', TipoMovimiento::Apertura)->orderBy('id')->get();

    // CJ12: 2 − 1 abierta − 1 que sale = 0. UN: 3 + 12 − 5 = 10.
    expect(Existencia::de($this->bodega->id, $this->caja->id))->toBe(0)
        ->and(Existencia::de($this->bodega->id, $this->base->id))->toBe(10)
        ->and($pedido->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($abiertas->pluck('cantidad', 'presentacion_id')->all())->toBe([$this->caja->id => -1, $this->base->id => 12]);
});

test('al corregir un pedido despachado regresa a la bodega lo que ya no sale, a su presentación', function (): void {
    contar($this->bodega, $this->caja, 8, $this->admin);

    $pedido = pedidoDeInventario($this->bodega, $this->vendedor, [[$this->producto, 12, 2]]);
    $linea = $pedido->items()->sole();

    app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);
    expect(Existencia::de($this->bodega->id, $this->caja->id))->toBe(6);

    app(CorregirPedido::class)->ejecutar($pedido, [$linea->id => 1], $this->encargado, 'devolvió una caja');

    $regreso = MovimientoInventario::query()->where('pedido_id', $pedido->id)->where('tipo', TipoMovimiento::Correccion)->sole();

    expect(Existencia::de($this->bodega->id, $this->caja->id))->toBe(7)
        ->and($regreso->presentacion_id)->toBe($this->caja->id)
        ->and($regreso->cantidad)->toBe(1);
});

test('al corregir, lo que salió de regalo no cuenta en la fila: si no se cambia nada, no dice que regresa', function (): void {
    contar($this->bodega, $this->base, 20, $this->admin);
    // 6 + 1: por cada 6 unidades, 1 más gratis del mismo.
    Promocion::factory()->para($this->producto, $this->producto)->state(['compra_unidades' => 6])->create();

    $pedido = pedidoDeInventario($this->bodega, $this->vendedor, [[$this->producto, 1, 6]]);
    $pedido = app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);

    $fila = LineasPedido::datos($pedido)['items'][0];

    // Salieron 7 (6 + 1 de regalo); la fila es de lo que se cobra: sale 6 y ya salieron 6.
    expect(Existencia::de($this->bodega->id, $this->base->id))->toBe(13)
        ->and([$fila['sale'], $fila['salio_pres']])->toBe([6, 6]);
});

test('precio del pedido: se respeta lo que se le dijo al cliente, salvo que quede bajo el costo', function (): void {
    $cambiar = fn (float $costo) => app(ActualizarPrecioProducto::class)->ejecutar($this->producto->fresh() ?? $this->producto, MotivoCambioPrecio::Manual, costos: [$this->base->id => $costo]);

    // Por defecto se cobra el precio del día que se despacha.
    $hoy = pedidoDeInventario($this->bodega, $this->vendedor, [[$this->producto, 1, 1]]);
    $cambiar(90.0); // precio 112.50
    app(ValidarDespacho::class)->ejecutar($hoy, [], $this->encargado);
    expect($hoy->items()->sole()->precio)->toBe(112.5);

    Configuracion::actual()->update(['precio_al_despachar' => PrecioAlDespachar::Pedido]);

    // Pedido a L 112.50; el costo sube a 100 (precio 125): se respeta 112.50.
    $respetado = pedidoDeInventario($this->bodega, $this->vendedor, [[$this->producto, 1, 1]]);
    $cambiar(100.0);
    app(ValidarDespacho::class)->ejecutar($respetado, [], $this->encargado);
    expect($respetado->items()->sole()->precio)->toBe(112.5);

    // Pedido a L 125; el costo sube a 130 (precio 162.50): 125 ya es pérdida, se cobra 162.50.
    $subio = pedidoDeInventario($this->bodega, $this->vendedor, [[$this->producto, 1, 1]]);
    $cambiar(130.0);
    app(ValidarDespacho::class)->ejecutar($subio, [], $this->encargado);
    expect($subio->items()->sole()->precio)->toBe(162.5);
});

test('el encargado registra una compra para su bodega desde el panel', function (): void {
    $this->actingAs($this->encargado);

    Livewire::test(CreateCompra::class)
        ->assertFormFieldHidden('bodega_id')
        ->fillForm([
            'proveedor_id'      => $this->proveedor->id,
            'factura_proveedor' => '000-001-01-00000077',
            'fecha'             => now()->toDateString(),
            'lineas'            => [
                ['producto_id' => $this->producto->id, 'presentacion_id' => presentacion($this->producto, 12)->id, 'cantidad' => 2, 'costo' => 1380],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    validarCompra($this->encargado);
    $compra = Compra::query()->sole();

    expect($compra->bodega_id)->toBe($this->bodega->id)
        ->and($compra->user_id)->toBe($this->encargado->id)
        ->and($compra->factura_proveedor)->toBe('000-001-01-00000077')
        ->and($compra->total)->toBe(2760.0)
        ->and(Existencia::de($this->bodega->id, $this->caja->id))->toBe(2)
        ->and(Existencia::en($this->bodega->id, $this->producto->id))->toBe(24);

    Livewire::test(ListCompras::class)->assertCanSeeTableRecords([$compra]);
    Livewire::test(ViewCompra::class, ['record' => $compra->getRouteKey()])->assertOk();
});

test('la compra queda por validar: no toca la bodega, se corrige y al validarla entra y ya no se edita', function (): void {
    $this->actingAs($this->encargado);

    Livewire::test(CreateCompra::class)
        ->fillForm([
            'proveedor_id' => $this->proveedor->id,
            'fecha'        => now()->toDateString(),
            'lineas'       => [['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 2, 'costo' => 1380]],
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified('Compra registrada, por validar: revísela y dele «Validar compra» para que entre a la bodega');

    $compra = Compra::query()->sole();

    // Registrada: por validar, con su total, sin tocar la bodega ni el kárdex.
    expect($compra->estaValidada())->toBeFalse()
        ->and($compra->total)->toBe(2760.0)
        ->and($compra->items()->count())->toBe(0)
        ->and(Existencia::de($this->bodega->id, $this->caja->id))->toBe(0)
        ->and(MovimientoInventario::query()->where('compra_id', $compra->id)->count())->toBe(0);

    Livewire::test(ViewCompra::class, ['record' => $compra->getRouteKey()])
        ->assertOk()
        ->assertSee('Productos por validar')
        ->assertActionVisible('edit')
        ->assertActionVisible('validar');

    // Se abre con lo que trae: guardar sin tocar los productos los deja igual.
    Livewire::test(EditCompra::class, ['record' => $compra->getRouteKey()])
        ->fillForm(['notas' => 'Revisada'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($compra->fresh()?->total)->toBe(2760.0)
        ->and($compra->fresh()?->notas)->toBe('REVISADA');

    // Se equivocaron: eran 3 cajas.
    Livewire::test(EditCompra::class, ['record' => $compra->getRouteKey()])
        ->fillForm(['lineas' => [['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 3, 'costo' => 1380]]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($compra->fresh()?->total)->toBe(4140.0)
        ->and(Existencia::de($this->bodega->id, $this->caja->id))->toBe(0);

    // Se valida desde la lista: entra a la bodega.
    Livewire::test(ListCompras::class)
        ->callAction(TestAction::make('validar')->table($compra))
        ->assertNotified("Compra {$compra->numero} validada: subió la existencia y se actualizaron costos y precios");

    $validada = $compra->fresh();

    expect($validada?->estaValidada())->toBeTrue()
        ->and($validada?->validada_por)->toBe($this->encargado->id)
        ->and(Existencia::de($this->bodega->id, $this->caja->id))->toBe(3)
        ->and($compra->items()->sole()->cantidad)->toBe(3);

    // Validada: ya no se edita ni se vuelve a validar.
    Livewire::test(ListCompras::class)
        ->assertActionHidden(TestAction::make('validar')->table($compra))
        ->assertActionHidden(TestAction::make('edit')->table($compra));
    $this->get(CompraResource::getUrl('edit', ['record' => $compra]))->assertForbidden();

    expect(fn () => app(RegistrarCompra::class)->validar($compra, $this->encargado))->toThrow(ReglaNegocioException::class, 'ya está validada');

    // Se anula la validada: sale de la bodega lo que entró y el costo vuelve al de antes.
    $item = $compra->items()->sole();

    Livewire::test(ListCompras::class)
        ->callAction(TestAction::make('anular')->table($compra), data: ['motivo' => 'Era de otra factura'])
        ->assertNotified("Compra {$compra->numero} anulada");

    $anulada = $compra->fresh();

    expect($anulada?->estado())->toBe('Anulada')
        ->and($anulada?->motivo_anulacion)->toBe('ERA DE OTRA FACTURA')
        ->and(Existencia::de($this->bodega->id, $this->caja->id))->toBe(0)
        ->and(enBodega($this->caja, $this->bodega)->costo)->toBe($item->costo_anterior ?? $item->costo_nuevo)
        ->and(MovimientoInventario::query()->where('compra_id', $compra->id)->orderBy('id')->pluck('cantidad')->all())->toBe([3, -3]);

    Livewire::test(ListCompras::class)->assertActionHidden(TestAction::make('anular')->table($compra));
});

test('la compra por validar se anula sin tocar la bodega', function (): void {
    $compra = app(RegistrarCompra::class)->guardar($this->bodega, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 2, 'costo' => 1380.0],
    ], $this->encargado);

    app(AnularCompra::class)->ejecutar($compra, $this->encargado, 'Repetida');

    expect($compra->fresh()?->estado())->toBe('Anulada')
        ->and(Existencia::de($this->bodega->id, $this->caja->id))->toBe(0)
        ->and(MovimientoInventario::query()->where('compra_id', $compra->id)->count())->toBe(0)
        ->and($this->encargado->can('update', $compra->fresh()))->toBeFalse()
        ->and(fn () => app(RegistrarCompra::class)->validar($compra, $this->encargado))->toThrow(ReglaNegocioException::class)
        ->and(fn () => app(AnularCompra::class)->ejecutar($compra, $this->encargado, 'Otra vez'))->toThrow(ReglaNegocioException::class, 'ya está anulada');
});

test('desde la compra se agrega el proveedor que no está y queda escogido; uno que ya existe no se repite', function (): void {
    $this->actingAs($this->encargado);

    $pagina = Livewire::test(CreateCompra::class)
        ->assertFormComponentActionVisible('proveedor_id', 'createOption')
        ->callFormComponentAction('proveedor_id', 'createOption', data: ['nombre' => 'distribuidora la ceiba', 'rtn' => '05011999001234', 'telefono' => '9999-9999'])
        ->assertHasNoFormComponentActionErrors();

    $nuevo = Proveedor::query()->where('nombre', 'DISTRIBUIDORA LA CEIBA')->sole();

    expect([$nuevo->rtn, $nuevo->telefono, $nuevo->activo])->toBe(['05011999001234', '9999-9999', true]);

    $pagina->assertSchemaStateSet(['proveedor_id' => $nuevo->id]);

    // Con otras mayúsculas es el mismo: no se crea otra vez.
    Livewire::test(CreateCompra::class)
        ->callFormComponentAction('proveedor_id', 'createOption', data: ['nombre' => 'Distribuidora La Ceiba '])
        ->assertHasFormComponentActionErrors(['nombre']);

    expect(Proveedor::query()->where('nombre', 'DISTRIBUIDORA LA CEIBA')->count())->toBe(1);
});

test('a un producto con stock infinito en la bodega la compra le pide cuánto había, se lo quita y le suma la compra', function (): void {
    // El sistema dice 3 CJ12 y 0 UN.
    contar($this->bodega, $this->caja, 3, $this->admin);
    app(StockInfinitoEnBodega::class)->poner($this->bodega->id, [$this->producto->id], null, $this->admin);
    $this->actingAs($this->encargado);

    /** @var list<array<string, mixed>> $resultados */
    $resultados = Livewire::test(CreateCompra::class)
        ->fillForm(['proveedor_id' => $this->proveedor->id])
        ->instance()
        ->callSchemaComponentMethod('form.lineas', 'buscarProductos', ['buscar' => $this->producto->codigo]);

    expect($resultados[0]['infinito'])->toBe('aqui');

    $datos = [
        'proveedor_id' => $this->proveedor->id,
        'fecha'        => now()->toDateString(),
        'lineas'       => [['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 2, 'costo' => 1380]],
    ];

    // Sin decir cuánto había de cada presentación, no se registra.
    Livewire::test(CreateCompra::class)
        ->fillForm([...$datos, 'conteos' => ['p'.$this->producto->id => ['r'.$this->caja->id => 5]]])
        ->call('create')
        ->assertNotified($this->producto->descripcion.' tiene stock infinito en esta bodega: escriba cuánto había antes de esta compra.');

    expect(Compra::query()->count())->toBe(0)
        ->and(StockInfinitoEnBodega::de($this->bodega->id, [$this->producto->id]))->toBe([$this->producto->id]);

    // Había 5 CJ12 y 4 UN: queda contado, se le quita el stock infinito y entran las 2 CJ12.
    Livewire::test(CreateCompra::class)
        ->fillForm([...$datos, 'conteos' => ['p'.$this->producto->id => ['r'.$this->caja->id => 5, 'r'.$this->base->id => 4]]])
        ->call('create')
        ->assertHasNoFormErrors();

    validarCompra($this->encargado);
    $compra = Compra::query()->sole();
    $conteo = MovimientoInventario::query()->where('tipo', TipoMovimiento::ConteoInterno)->orderBy('presentacion_id')->get();

    expect(StockInfinitoEnBodega::de($this->bodega->id, [$this->producto->id]))->toBe([])
        ->and([Existencia::de($this->bodega->id, $this->caja->id), Existencia::de($this->bodega->id, $this->base->id)])->toBe([7, 4])
        ->and($conteo)->toHaveCount(2)
        ->and($conteo->pluck('nota')->unique()->all())->toBe([mb_strtoupper('Conteo interno · '.StockInfinitoEnBodega::AL_QUITAR.' · compra '.$compra->numero)])
        ->and(MovimientoInventario::query()->where('compra_id', $compra->id)->pluck('cantidad')->all())->toBe([2]);
});

test('al de stock infinito en todas las bodegas la compra también le pide cuánto había: se le quita en esta y en las demás sigue', function (): void {
    // El sistema dice 3 CJ12. Se vende en las dos bodegas.
    contar($this->bodega, $this->caja, 3, $this->admin);
    $this->producto->forceFill(['stock_infinito' => true])->save();
    $this->actingAs($this->encargado);

    /** @var list<array<string, mixed>> $resultados */
    $resultados = Livewire::test(CreateCompra::class)
        ->fillForm(['proveedor_id' => $this->proveedor->id])
        ->instance()
        ->callSchemaComponentMethod('form.lineas', 'buscarProductos', ['buscar' => $this->producto->codigo]);

    expect($resultados[0]['infinito'])->toBe('todas');

    $datos = [
        'proveedor_id' => $this->proveedor->id,
        'fecha'        => now()->toDateString(),
        'lineas'       => [['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 2, 'costo' => 1380]],
    ];

    // Sin decir cuánto había, no se registra ni se le quita nada.
    Livewire::test(CreateCompra::class)
        ->fillForm($datos)
        ->call('create')
        ->assertNotified($this->producto->descripcion.' tiene stock infinito en esta bodega: escriba cuánto había antes de esta compra.');

    expect(Compra::query()->count())->toBe(0)
        ->and($this->producto->fresh()?->stock_infinito)->toBeTrue();

    // Había 5 CJ12 y 4 UN: aquí queda contado y sin stock infinito; en la otra bodega sigue sin límite.
    Livewire::test(CreateCompra::class)
        ->fillForm([...$datos, 'conteos' => ['p'.$this->producto->id => ['r'.$this->caja->id => 5, 'r'.$this->base->id => 4]]])
        ->call('create')
        ->assertHasNoFormErrors();

    validarCompra($this->encargado);

    expect($this->producto->fresh()?->stock_infinito)->toBeFalse()
        ->and(StockInfinitoEnBodega::de($this->bodega->id, [$this->producto->id]))->toBe([])
        ->and(StockInfinitoEnBodega::de($this->otra->id, [$this->producto->id]))->toBe([$this->producto->id])
        ->and([Existencia::de($this->bodega->id, $this->caja->id), Existencia::de($this->bodega->id, $this->base->id)])->toBe([7, 4]);
});

test('un producto lo puede vender más de un proveedor: la compra a otro lo anota y desde ahí le sale como suyo', function (): void {
    $rosaValle = Proveedor::factory()->create(['nombre' => 'ROSA VALLE']);
    $this->actingAs($this->encargado);

    $buscar = fn (string $texto): array => Livewire::test(CreateCompra::class)
        ->fillForm(['proveedor_id' => $rosaValle->id])
        ->instance()
        ->callSchemaComponentMethod('form.lineas', 'buscarProductos', ['buscar' => $texto]);

    // Sin escribir no sale (no es de ROSA VALLE); buscándolo sale, con su proveedor.
    $encontrado = $buscar($this->producto->codigo);

    expect($buscar(''))->toBe([])
        ->and([$encontrado[0]['id'], $encontrado[0]['deOtro'], $encontrado[0]['proveedorNombre']])->toBe([$this->producto->id, true, $this->proveedor->nombre]);

    // Se le compra a ROSA VALLE: entra igual y queda anotado que también lo vende. Su proveedor sigue siendo el mismo.
    Livewire::test(CreateCompra::class)
        ->fillForm([
            'proveedor_id' => $rosaValle->id,
            'fecha'        => now()->toDateString(),
            'lineas'       => [['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 2, 'costo' => 1380]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    validarCompra($this->encargado);
    $ahora = $buscar('');

    expect(Compra::query()->sole()->proveedor_id)->toBe($rosaValle->id)
        ->and($this->producto->otrosProveedores()->pluck('proveedores.id')->all())->toBe([$rosaValle->id])
        ->and($this->producto->fresh()?->proveedor_id)->toBe($this->proveedor->id)
        ->and(Producto::query()->deProveedor($rosaValle->id)->pluck('id')->all())->toBe([$this->producto->id])
        ->and([$ahora[0]['id'], $ahora[0]['deOtro']])->toBe([$this->producto->id, false]);
});

test('la compra pide al menos un producto y el costo de cada uno', function (): void {
    $this->actingAs($this->encargado);

    Livewire::test(CreateCompra::class)
        ->fillForm(['proveedor_id' => $this->proveedor->id, 'fecha' => now()->toDateString()])
        ->call('create')
        ->assertHasFormErrors(['lineas' => 'required']);

    Livewire::test(CreateCompra::class)
        ->fillForm([
            'proveedor_id' => $this->proveedor->id,
            'fecha'        => now()->toDateString(),
            'lineas'       => [
                ['producto_id' => $this->producto->id, 'presentacion_id' => presentacion($this->producto, 12)->id, 'cantidad' => 2, 'costo' => ''],
            ],
        ])
        ->call('create')
        ->assertHasFormErrors(['lineas']);

    expect(Compra::query()->count())->toBe(0)
        ->and(LineasCompra::sinCosto([['producto_id' => $this->producto->id, 'costo' => 0]]))->toBe([$this->producto->descripcion])
        ->and(LineasCompra::sinCosto([['producto_id' => $this->producto->id, 'costo' => 1380]]))->toBe([]);
});

test('se escribe el total de la línea de la factura: el costo de cada una sale de él y la compra suma ese total exacto', function (): void {
    // Como la factura: 5 cajas por L 1,600 con ISV = L 320 cada una (278.2609 sin ISV).
    $compra = app(RegistrarCompra::class)->ejecutar($this->bodega, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 5, 'costo' => 0.0, 'total' => 1600.0],
    ], $this->admin);
    $item = $compra->items()->sole();

    // La caja y la unidad quedan juntas: 278.2609 y 278.2609 ÷ 12, cada una con su 20 %.
    expect([$item->costo_ingresado, $item->total, $item->subtotal, $item->isv])->toBe([320.0, 1600.0, 1391.3, 208.7])
        ->and([$compra->total, $compra->subtotal, $compra->isv])->toBe([1600.0, 1391.3, 208.7])
        ->and([enBodega($this->caja, $this->bodega)->costo, enBodega($this->caja, $this->bodega)->precio])->toBe([278.2609, 347.8261])
        ->and([enBodega($this->base, $this->bodega)->costo, enBodega($this->base, $this->bodega)->precio])->toBe([23.1884, 28.9855]);

    // 3,000 unidades por L 1,000: 0.3333 cada una, pero la línea suma los 1,000 (no 999.90).
    $sueltas = app(RegistrarCompra::class)->ejecutar($this->otra, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->base->id, 'cantidad' => 3000, 'costo' => 0.0, 'total' => 1000.0],
    ], $this->admin);

    expect($sueltas->total)->toBe(1000.0)
        ->and($sueltas->items()->sole()->costo_ingresado)->toBe(0.3333);
});

test('el total de la línea se queda al editar la compra, y con el total de la factura dice si cuadra', function (): void {
    $this->actingAs($this->encargado);
    $linea = ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 3, 'costo' => 1166.6667, 'total' => 3500.0, 'confirmado' => false];

    Livewire::test(CreateCompra::class)
        ->fillForm([
            'proveedor_id'  => $this->proveedor->id,
            'fecha'         => now()->toDateString(),
            'lineas'        => [$linea],
            'total_factura' => 3500.4,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $compra = Compra::query()->sole();

    // Por centavos de redondeo todavía cuadra.
    expect([$compra->total, $compra->total_factura])->toBe([3500.0, 3500.4])
        ->and($compra->cuadraConFactura())->toBeTrue()
        ->and($compra->textoDelCuadre())->toBe('Cuadra con la factura')
        ->and(RegistrarCompra::delBorrador($compra)[0][0])->toMatchArray(['cantidad' => 3, 'costo' => 1166.6667, 'total' => 3500.0]);

    // Eran 4 cajas por el mismo total: el costo de cada una sale otra vez (aunque el teléfono mande el viejo). Y la factura dice L 4,000.
    Livewire::test(EditCompra::class, ['record' => $compra->getRouteKey()])
        ->fillForm(['lineas' => [[...$linea, 'cantidad' => 4]], 'total_factura' => 4000])
        ->call('save')
        ->assertHasNoFormErrors();

    $compra = $compra->fresh() ?? $compra;
    $faltan = 'Faltan '.lempiras(500.0).' para llegar a la factura';

    expect(RegistrarCompra::delBorrador($compra)[0][0])->toMatchArray(['cantidad' => 4, 'costo' => 875.0, 'total' => 3500.0])
        ->and($compra->total)->toBe(3500.0)
        ->and($compra->cuadraConFactura())->toBeFalse()
        ->and($compra->textoDelCuadre())->toBe($faltan);

    // Lo dice en la lista, en la compra y al validarla; no la detiene.
    Livewire::test(ListCompras::class)->assertSee($faltan);
    Livewire::test(ViewCompra::class, ['record' => $compra->getRouteKey()])
        ->assertSee($faltan)
        ->mountAction('validar')
        ->assertMountedActionModalSee('OJO, no cuadra')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($compra->fresh()?->estaValidada())->toBeTrue()
        ->and($compra->items()->sole()->total)->toBe(3500.0);

    // Sin el total de la factura no hay contra qué cuadrar.
    $sin = app(RegistrarCompra::class)->guardar($this->bodega, $this->proveedor, [['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 1, 'costo' => 1380.0]], $this->encargado);

    expect([$sin->total_factura, $sin->cuadraConFactura(), $sin->textoDelCuadre()])->toBe([null, null, null]);
});

test('si la factura trae los precios sin ISV, el sistema se lo suma a los gravados y con eso cuadra', function (): void {
    $this->actingAs($this->encargado);
    $exento = Producto::factory()->precio(50.0, 60.0)->create(['gravado' => false, 'proveedor_id' => $this->proveedor->id]);

    // La factura: 5 CJ12 en L 4,800 y 10 UN exentas a L 50; abajo suma L 720 de ISV: L 6,020.
    Livewire::test(CreateCompra::class)
        ->fillForm([
            'proveedor_id' => $this->proveedor->id,
            'fecha'        => now()->toDateString(),
            'lineas'       => [
                ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 5, 'costo' => 960, 'total' => 4800],
                ['producto_id' => $exento->id, 'presentacion_id' => presentacion($exento)->id, 'cantidad' => 10, 'costo' => 50],
            ],
            'sin_isv'       => true,
            'total_factura' => 6020,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $compra = Compra::query()->sole();

    expect([$compra->subtotal, $compra->isv, $compra->total, $compra->facturado])->toBe([5300.0, 720.0, 6020.0, 6020.0])
        ->and($compra->cuadraConFactura())->toBeTrue()
        ->and($compra->noLlego())->toBe(0.0);

    // Al editarla sale como se copió de la factura.
    [$lineas, , $sinIsv] = RegistrarCompra::delBorrador($compra);

    expect($lineas[0])->toMatchArray(['costo' => 960.0, 'total' => 4800.0])
        ->and($sinIsv)->toBeTrue();
    Livewire::test(EditCompra::class, ['record' => $compra->getRouteKey()])->assertSet('data.sin_isv', true);
    Livewire::test(ViewCompra::class, ['record' => $compra->getRouteKey()])->assertSee(lempiras(1104.0));

    validarCompra($this->encargado);
    $items = $compra->items()->orderBy('producto_id')->get()->keyBy('producto_id');

    $gravada = $items->get($this->producto->id);
    $exenta = $items->get($exento->id);

    expect([$gravada?->costo_ingresado, $gravada?->subtotal, $gravada?->total])->toBe([1104.0, 4800.0, 5520.0])
        ->and([$exenta?->costo_ingresado, $exenta?->isv, $exenta?->total])->toBe([50.0, 0.0, 500.0])
        ->and(enBodega($this->caja, $this->bodega)->costo)->toBe(960.0);

    // La próxima compra a ese proveedor ya sale marcada así; a los demás, no.
    $ultima = fn (int $proveedor): mixed => Livewire::test(CreateCompra::class)->instance()->callSchemaComponentMethod('form.lineas', 'ultimaSinIsv', ['proveedor' => $proveedor]);

    expect($ultima($this->proveedor->id))->toBeTrue()
        ->and($ultima(Proveedor::factory()->create()->id))->toBeNull();

    // L 1,391.30 sin ISV son L 1,600.00: el medio centavo sube.
    $redondeo = app(RegistrarCompra::class)->guardar($this->bodega, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 5, 'costo' => 0.0, 'total' => 1391.3],
    ], $this->encargado, sinIsv: true);

    expect([$redondeo->subtotal, $redondeo->isv, $redondeo->total])->toBe([1391.3, 208.7, 1600.0]);

    // El aviso de un costo que cambia mucho compara ya con el ISV: 1,440 son 1,656 (justo 50 %).
    $sinConfirmar = fn (float $costo): array => LineasCompra::sinConfirmar([['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 1, 'costo' => $costo]], $this->bodega->id, true);

    expect($sinConfirmar(1440.0))->toBe([])
        ->and($sinConfirmar(1441.0))->toBe([$this->producto->descripcion]);
});

test('lo que no llegó de la factura no entra a la bodega ni mueve el costo, y queda anotado para reclamarlo', function (): void {
    $exento = Producto::factory()->precio(50.0, 60.0)->create(['gravado' => false, 'proveedor_id' => $this->proveedor->id]);
    app(StockInfinitoEnBodega::class)->poner($this->bodega->id, [$exento->id], null, $this->admin);
    $this->actingAs($this->encargado);

    // La factura: 5 CJ12 en L 6,000 (llegaron 4) y 10 UN a L 50 (no llegó ninguna: tampoco pide cuánto había).
    Livewire::test(CreateCompra::class)
        ->fillForm([
            'proveedor_id' => $this->proveedor->id,
            'fecha'        => now()->toDateString(),
            'lineas'       => [
                ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 5, 'costo' => 1200, 'total' => 6000, 'llegaron' => 4],
                ['producto_id' => $exento->id, 'presentacion_id' => presentacion($exento)->id, 'cantidad' => 10, 'costo' => 50, 'llegaron' => 0],
            ],
            'total_factura' => 6500,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $compra = Compra::query()->sole();

    // Cuadra con lo facturado aunque no haya llegado todo.
    expect([$compra->total, $compra->facturado, $compra->noLlego()])->toBe([4800.0, 6500.0, 1700.0])
        ->and($compra->cuadraConFactura())->toBeTrue();

    $noLlego = 'No llegó '.lempiras(1700.0);
    Livewire::test(ListCompras::class)->assertSee($noLlego);
    Livewire::test(ViewCompra::class, ['record' => $compra->getRouteKey()])
        ->assertSee('1 CJ12 · '.$this->producto->descripcion.' · '.lempiras(1200.0))
        ->assertSee('4 CJ12 (de 5 facturadas)')
        ->mountAction('validar')
        ->assertMountedActionModalSee($noLlego)
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $item = $compra->items()->sole();
    $compra = $compra->fresh() ?? $compra;

    // Entran 4 a lo que costó cada una según lo facturado: L 1,200.
    expect([$item->producto_id, $item->cantidad, $item->costo_ingresado, $item->total])->toBe([$this->producto->id, 4, 1200.0, 4800.0])
        ->and(Existencia::de($this->bodega->id, $this->caja->id))->toBe(4)
        ->and([$compra->total, $compra->noLlego()])->toBe([4800.0, 1700.0])
        ->and(StockInfinitoEnBodega::de($this->bodega->id, [$exento->id]))->toBe([$exento->id])
        ->and(enBodega(presentacion($exento), $this->bodega)->costo)->toBe(50.0);

    // No pueden llegar más de las que trae la factura, ni registrarse una de la que no llegó nada.
    $guardar = fn (int $llegaron): Compra => app(RegistrarCompra::class)->guardar($this->bodega, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 5, 'costo' => 1200.0, 'llegaron' => $llegaron],
    ], $this->encargado);

    expect(fn () => $guardar(6))->toThrow(ReglaNegocioException::class, 'no pueden llegar más')
        ->and(fn () => $guardar(0))->toThrow(ReglaNegocioException::class, 'No llegó ningún producto')
        ->and($guardar(5)->noLlego())->toBe(0.0);
});

test('un costo que cambia más de 50 % no se registra hasta confirmar que está bien', function (): void {
    $this->actingAs($this->encargado);

    // La CJ12 está a L 1,104 con ISV; en el costo escribieron el total de las 5 (L 5,520).
    $registrar = fn (array $linea) => Livewire::test(CreateCompra::class)
        ->fillForm([
            'proveedor_id' => $this->proveedor->id,
            'fecha'        => now()->toDateString(),
            'lineas'       => [['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 5, ...$linea]],
        ])
        ->call('create');

    $registrar(['costo' => 5520, 'total' => null, 'confirmado' => false])->assertHasFormErrors(['lineas']);

    expect(Compra::query()->count())->toBe(0);

    // Como total de la línea son L 1,104 cada una: entra.
    $registrar(['costo' => 1104, 'total' => 5520, 'confirmado' => false])->assertHasNoFormErrors();
    // Y si de verdad subió, se confirma.
    $registrar(['costo' => 5520, 'total' => null, 'confirmado' => true])->assertHasNoFormErrors();

    expect(Compra::query()->orderBy('id')->pluck('total')->all())->toBe([5520.0, 27600.0]);

    $sinConfirmar = fn (float $costo): array => LineasCompra::sinConfirmar([['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 1, 'costo' => $costo]], $this->bodega->id);

    // Justo 50 % todavía pasa; también hacia abajo.
    expect($sinConfirmar(1656.0))->toBe([])
        ->and($sinConfirmar(1657.0))->toBe([$this->producto->descripcion])
        ->and($sinConfirmar(552.0))->toBe([])
        ->and($sinConfirmar(551.0))->toBe([$this->producto->descripcion]);

    // El que todavía no tiene costo no tiene contra qué compararse.
    $this->caja->forceFill(['costo' => 0])->save();

    expect($sinConfirmar(9999.0))->toBe([]);
});

test('un producto recién creado, todavía sin costo, llega a la compra con su % de utilidad: el suyo o el de su categoría', function (): void {
    $this->producto->categoria->forceFill(['margen' => 0.16])->save();
    $this->actingAs($this->admin);

    $crear = function (string $codigo, ?float $margen): void {
        $nuevo = Producto::query()->create([
            'proveedor_id'     => $this->proveedor->id,
            'categoria_id'     => $this->producto->categoria_id,
            'codigo'           => $codigo,
            'descripcion'      => "GALLETA NUEVA {$codigo}",
            'unidad_medida_id' => $this->producto->unidad_medida_id,
            'margen'           => $margen,
            'gravado'          => true,
            'activo'           => true,
        ]);
        app(GuardarPresentaciones::class)->ejecutar($nuevo, true, [
            ['id' => null, 'unidad_medida_id' => $this->caja->unidad_medida_id, 'contenido' => 12, 'activo' => true, 'costo' => null, 'precio' => null],
        ]);
    };
    $crear('NUEVA-22', 0.22);
    $crear('NUEVA-CAT', null);

    $buscar = function (string $codigo): array {
        /** @var list<array<string, mixed>> $resultados */
        $resultados = Livewire::test(CreateCompra::class)
            ->fillForm(['bodega_id' => $this->bodega->id, 'proveedor_id' => $this->proveedor->id])
            ->instance()
            ->callSchemaComponentMethod('form.lineas', 'buscarProductos', ['buscar' => $codigo]);

        return $resultados[0];
    };

    expect(array_column($buscar('NUEVA-22')['presentaciones'], 'margen'))->toBe([0.22, 0.22])
        ->and(array_column($buscar('NUEVA-22')['presentaciones'], 'costoHoy'))->toBe([0.0, 0.0])
        ->and(array_column($buscar('NUEVA-CAT')['presentaciones'], 'margen'))->toBe([0.16, 0.16]);

    // En la línea sale desde que entra, sin esperar el costo.
    expect((string) file_get_contents(resource_path('views/filament/compras/lineas-compra.blade.php')))
        ->toContain('x-show="! sigue(i)" x-text="\'Utilidad \' + utilidadDe(productos[linea.producto_id])"');
});

test('en la vista de las líneas de la compra no hay comillas dobles dentro de x-data: cierran el atributo y la lista sale como texto', function (): void {
    // Los comentarios de Blade no llegan a la página.
    $vista = (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents(resource_path('views/filament/compras/lineas-compra.blade.php')));
    $desde = (int) strpos($vista, 'x-data="{') + strlen('x-data="');
    $hasta = (int) strpos($vista, '<div class="lc-impuesto"', $desde);

    // Solo la que lo cierra.
    expect(substr_count(substr($vista, $desde, $hasta - $desde), '"'))->toBe(1);
});

test('cada bodega ve sus compras; el vendedor no entra a compras', function (): void {
    $deOtra = app(RegistrarCompra::class)->ejecutar($this->otra, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => presentacion($this->producto, 12)->id, 'cantidad' => 1, 'costo' => 1380.0],
    ], $this->admin);
    $mia = app(RegistrarCompra::class)->ejecutar($this->bodega, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => presentacion($this->producto, 12)->id, 'cantidad' => 1, 'costo' => 1380.0],
    ], $this->admin);

    expect($this->encargado->can('view', $mia))->toBeTrue()
        ->and($this->encargado->can('view', $deOtra))->toBeFalse()
        ->and($this->admin->can('view', $deOtra))->toBeTrue()
        ->and($this->vendedor->can('viewAny', Compra::class))->toBeFalse()
        ->and($this->encargado->can('update', $mia))->toBeFalse();

    $this->actingAs($this->encargado);

    Livewire::test(ListCompras::class)
        ->assertCanSeeTableRecords([$mia])
        ->assertCanNotSeeTableRecords([$deOtra]);
});

test('el encargado ajusta la existencia de su bodega por conteo; el vendedor no puede', function (): void {
    $this->actingAs($this->encargado);

    Livewire::test(ListProductos::class)
        ->callTableAction('ajustarExistencia', $this->producto, data: ['conteo' => [$this->caja->id => 2, $this->base->id => 5], 'nota' => 'conteo inicial'])
        ->assertHasNoTableActionErrors();

    $ajustes = MovimientoInventario::query()->orderBy('presentacion_id')->get();

    expect(Existencia::de($this->bodega->id, $this->caja->id))->toBe(2)
        ->and(Existencia::de($this->bodega->id, $this->base->id))->toBe(5)
        ->and(Existencia::en($this->bodega->id, $this->producto->id))->toBe(29)
        ->and($ajustes->pluck('tipo')->unique()->all())->toBe([TipoMovimiento::Ajuste])
        ->and($ajustes->pluck('cantidad', 'presentacion_id')->all())->toBe([$this->base->id => 5, $this->caja->id => 2])
        ->and($ajustes->pluck('nota')->unique()->all())->toBe(['CONTEO INICIAL'])
        ->and($this->caja->fresh()?->costo)->toBe(960.0);

    // El vendedor no entra a Productos y precios (2026-12-03).
    $this->actingAs($this->vendedor);

    Livewire::test(ListProductos::class)->assertForbidden();
});

test('el super admin escoge en Configuración el costo, el precio al despachar y el control de existencia', function (): void {
    Cache::flush();

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(Utils::getSuperAdminName());
    $this->actingAs($superAdmin);

    Livewire::test(BrandingSettingsPage::class)
        ->assertOk()
        ->fillForm([
            'metodo_costo'          => MetodoCosto::Ultimo->value,
            'precio_al_despachar'   => PrecioAlDespachar::Pedido->value,
            'controlar_existencias' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $configuracion = Configuracion::query()->sole();

    expect($configuracion->metodo_costo)->toBe(MetodoCosto::Ultimo)
        ->and($configuracion->precio_al_despachar)->toBe(PrecioAlDespachar::Pedido)
        ->and($configuracion->controlar_existencias)->toBeTrue();
});

test('el buscador de la preventa dice cuánto hay y pone primero lo que tiene; lo que no tiene sale al final, marcado', function (): void {
    Configuracion::actual()->update(['controlar_existencias' => true]);

    $this->producto->forceFill(['descripcion' => 'JABON A TOCADOR 12X100G'])->save();
    $sinExistencia = Producto::factory()->create(['descripcion' => 'JABON B SIN EXISTENCIA']);
    $enLaOtra = Producto::factory()->create(['descripcion' => 'JABON C EN LA OTRA BODEGA']);

    contar($this->bodega, $this->caja, 2, $this->admin);
    contar($this->bodega, $this->base, 5, $this->admin);
    contar($this->otra, presentacion($enLaOtra), 10, $this->admin);

    // El vendedor: su bodega. Los que no tienen salen al final (el teléfono no deja agregarlos).
    $this->actingAs($this->vendedor);
    $suyos = buscarEnPreventa('jabon');

    expect(array_column($suyos, 'id'))->toBe([$this->producto->id, $sinExistencia->id, $enLaOtra->id])
        ->and(array_column($suyos, 'hay'))->toBe([29, 0, 0])
        ->and($suyos[0]['hay_texto'])->toBe('2 CJ12 · 5 UN');

    // Administración: lo de la bodega que escogió; sin bodega, nada.
    $this->actingAs($this->admin);

    expect(buscarEnPreventa('jabon'))->toBe([])
        ->and(array_column(buscarEnPreventa('jabon', $this->otra->id), 'id'))->toBe([$enLaOtra->id, $this->producto->id, $sinExistencia->id]);

    // Sin controlar la existencia salen todos: primero los que tienen.
    Configuracion::actual()->update(['controlar_existencias' => false]);
    $this->actingAs($this->vendedor);
    $todos = buscarEnPreventa('jabon');

    expect(array_column($todos, 'id'))->toBe([$this->producto->id, $sinExistencia->id, $enLaOtra->id])
        ->and(array_column($todos, 'hay'))->toBe([29, 0, 0]);

    // Administración sin bodega escogida: lo de todas las bodegas.
    $this->actingAs($this->admin);
    $deTodas = buscarEnPreventa('jabon');

    expect(array_column($deTodas, 'id'))->toBe([$this->producto->id, $enLaOtra->id, $sinExistencia->id])
        ->and(array_column($deTodas, 'hay'))->toBe([29, 10, 0]);
});

test('el vendedor ve lo disponible (lo de la bodega menos lo apartado en pedidos pendientes); al validar se ve lo que queda y qué no va completo', function (): void {
    $this->producto->forceFill(['descripcion' => 'JABON A TOCADOR 12X100G'])->save();
    contar($this->bodega, $this->caja, 2, $this->admin);
    contar($this->bodega, $this->base, 5, $this->admin);

    // Un pedido pendiente ya aparta 2 cajas (24 unidades): quedan 5 disponibles (sueltas; ninguna caja).
    $apartado = pedidoDeInventario($this->bodega, $this->vendedor, [[$this->producto, 12, 2]]);

    expect(Disponible::en($this->bodega->id, [$this->producto->id]))->toBe([$this->producto->id => 5])
        ->and(Disponible::porPresentacion($this->bodega->id, [$this->producto->id]))->toBe([$this->producto->id => [$this->base->id => 5, $this->caja->id => 0]])
        ->and(Disponible::en($this->bodega->id, [$this->producto->id], sinPedido: $apartado->id))->toBe([$this->producto->id => 29])
        ->and(Disponible::en($this->otra->id, [$this->producto->id]))->toBe([$this->producto->id => 0]);

    $this->actingAs($this->vendedor);
    $resultados = buscarEnPreventa('jabon');

    expect($resultados[0]['hay'])->toBe(5)
        ->and($resultados[0]['en_bodega'])->toBe(29)
        ->and($resultados[0]['apartado'])->toBe(24);

    // Controlando la existencia no se guarda más de lo disponible (1 caja = 12 > 5).
    Configuracion::actual()->update(['controlar_existencias' => true]);
    $this->actingAs($this->encargado);

    Livewire::test(CreatePedido::class)
        ->fillForm([
            'cliente_id'  => Cliente::factory()->create(['bodega_id' => $this->bodega->id])->id,
            'vendedor_id' => $this->vendedor->id,
            'fecha'       => now()->toDateString(),
            'items'       => [['producto_id' => $this->producto->id, 'presentacion_id' => presentacion($this->producto, 12)->id, 'cantidad' => 1]],
        ])
        ->call('create')
        ->assertHasFormErrors(['items']);

    expect(Pedido::query()->count())->toBe(1);

    // Al validar el que apartó: hay 29 en la bodega y este pedido saca 2 cajas.
    $fila = LineasPedido::datos($apartado)['items'][0];

    expect($fila['hay_unidades'])->toBe(29)
        ->and($fila['hay_pres'])->toBe(2)
        ->and($fila['es_base'])->toBeFalse()
        ->and($fila['contenido'])->toBe(12)
        ->and($fila['sigla'])->toBe('CJ12')
        ->and($fila['mueve'])->toBeTrue()
        ->and($fila['salio_unidades'])->toBe(0);

    // Bodega manda 1 de las 2 cajas: queda dicho que fue la caja la que no va completa.
    $validado = app(ValidarDespacho::class)->ejecutar($apartado, [$apartado->items()->sole()->id => 1], $this->encargado);

    expect($validado->items()->sole()->faltaEnPalabras())->toBe('No va completo: falta 1 caja de 12 (pidió 2)')
        ->and(LineasPedido::incompletas($validado))->toBe('No va completo: JABON A TOCADOR 12X100G (falta 1 caja de 12, pidió 2).')
        ->and(Disponible::en($this->bodega->id, [$this->producto->id]))->toBe([$this->producto->id => 17]);

    // Al corregirlo, lo que ya salió (1 caja) es lo que regresaría.
    expect(LineasPedido::datos($validado)['items'][0]['salio_unidades'])->toBe(12)
        ->and(LineasPedido::datos($validado)['items'][0]['salio_pres'])->toBe(1);
});

test('la compra deja el precio fijo en su monto y ajusta el que va con %', function (): void {
    // La CJ12 fija a L 1,140; la UN sigue con el % de utilidad (20 %).
    $this->caja->forceFill(['precio_fijo' => true, 'precio' => 1140.0])->save();
    contar($this->bodega, $this->caja, 2, $this->admin);

    $this->actingAs($this->encargado);

    Livewire::test(CreateCompra::class)
        ->fillForm([
            'proveedor_id' => $this->proveedor->id,
            'fecha'        => now()->toDateString(),
            'lineas'       => [
                ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 2, 'costo' => 1380.0],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified('Compra registrada, por validar: revísela y dele «Validar compra» para que entre a la bodega');

    // Por validar ya dice qué va a pasar con el precio de venta: L 1,140 + ISV.
    Livewire::test(ViewCompra::class, ['record' => Compra::query()->sole()->getRouteKey()])->assertSee('Se deja en '.lempiras(1311.0));

    validarCompra($this->encargado);

    // 2 cajas a L 1,380 con ISV = L 1,200: (2 × 960 + 2 × 1,200) ÷ 4 = 1,080. La CJ12 sigue fija en L 1,140.
    // La UN (con %) sigue a su costo: 90 → 112.50.
    expect(enBodega($this->caja, $this->bodega)->costo)->toBe(1080.0)
        ->and(enBodega($this->caja, $this->bodega)->precio_fijo)->toBeTrue()
        ->and(enBodega($this->caja, $this->bodega)->precio)->toBe(1140.0)
        ->and(enBodega($this->base, $this->bodega)->precio_fijo)->toBeFalse()
        ->and(enBodega($this->base, $this->bodega)->precio)->toBe(112.5)
        ->and(Compra::query()->latest('id')->firstOrFail()->items()->sole()->precio_nuevo)->toBe(1140.0);
});

test('en la compra se escoge dejar el precio de venta actual o ajustarlo con el %; al anularla vuelven a como estaban', function (): void {
    $comprar = function (?string $precio): Compra {
        $this->actingAs($this->encargado);

        Livewire::test(CreateCompra::class)
            ->fillForm([
                'proveedor_id' => $this->proveedor->id,
                'fecha'        => now()->toDateString(),
                'lineas'       => [['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 2, 'costo' => 1380.0, 'precio_venta' => $precio]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        validarCompra($this->encargado);

        return Compra::query()->latest('id')->firstOrFail();
    };
    // [precio, fijo] de la CJ12 y de la UN en la bodega.
    $precios = fn (): array => array_map(fn (Presentacion $presentacion): array => [enBodega($presentacion, $this->bodega)->precio, enBodega($presentacion, $this->bodega)->precio_fijo], [$this->caja, $this->base]);

    // Van con 20 %: L 1,200 y L 100. Se dejan: el costo sube a 1,200 y los dos quedan fijos en lo de hoy.
    $dejar = $comprar('dejar');

    expect($precios())->toBe([[1200.0, true], [100.0, true]])
        ->and(enBodega($this->caja, $this->bodega)->costo)->toBe(1200.0)
        // El % se queda guardado para cuando se quiera ajustar.
        ->and(enBodega($this->caja, $this->bodega)->margen)->toBe(0.2);

    // La siguiente, ajustados: vuelven a salir del costo con su 20 %.
    $ajustar = $comprar('ajustar');

    expect($precios())->toBe([[1500.0, false], [125.0, false]]);

    // Se anula la de ajustar: otra vez fijos en su monto. Y la de dejar: con % como al principio.
    app(AnularCompra::class)->ejecutar($ajustar, $this->encargado, 'No se debía ajustar');
    expect($precios())->toBe([[1200.0, true], [100.0, true]]);

    app(AnularCompra::class)->ejecutar($dejar, $this->encargado, 'Era de otra factura');
    expect($precios())->toBe([[1200.0, false], [100.0, false]])
        ->and(enBodega($this->caja, $this->bodega)->costo)->toBe(960.0);

    // Si después de la compra cambiaron el precio a mano, al anularla se respeta ese.
    $otra = $comprar('ajustar');
    app(ActualizarPrecioProducto::class)->ejecutar($this->producto->fresh() ?? $this->producto, MotivoCambioPrecio::Manual, $this->encargado, [$this->caja->id => ['precio' => 1333.0, 'fijo' => true]], bodegaId: $this->bodega->id);
    app(AnularCompra::class)->ejecutar($otra, $this->encargado, 'Repetida');

    expect($precios()[0])->toBe([1333.0, true]);

    // Solo se acepta dejar o ajustar.
    Livewire::test(CreateCompra::class)
        ->fillForm([
            'proveedor_id' => $this->proveedor->id,
            'fecha'        => now()->toDateString(),
            'lineas'       => [['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 1, 'costo' => 1380.0, 'precio_venta' => 'regalar']],
        ])
        ->call('create')
        ->assertHasErrors();
});

test('al que todavía no tiene precio de venta la compra se lo saca del costo, aunque digan que se deje', function (): void {
    $this->caja->forceFill(['costo' => 0, 'precio' => 0, 'precio_fijo' => true])->save();
    $this->base->forceFill(['costo' => 0, 'precio' => 0, 'precio_fijo' => false])->save();

    app(RegistrarCompra::class)->ejecutar($this->bodega, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 1, 'costo' => 1380.0, 'precio_venta' => 'dejar'],
    ], $this->admin);

    expect([enBodega($this->caja, $this->bodega)->precio, enBodega($this->caja, $this->bodega)->precio_fijo])->toBe([1500.0, false])
        ->and([enBodega($this->base, $this->bodega)->precio, enBodega($this->base, $this->bodega)->precio_fijo])->toBe([125.0, false]);

    // En dos medidas: la CJ12 se deja en L 1,200 y la UN, sin precio, sale del costo con las dos líneas (12 a L 100 y 12 a L 80 = 90).
    $this->caja->forceFill(['precio' => 1200.0])->save();

    app(RegistrarCompra::class)->ejecutar($this->otra, $this->proveedor, [
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->base->id, 'cantidad' => 12, 'costo' => 92.0, 'precio_venta' => 'dejar'],
        ['producto_id' => $this->producto->id, 'presentacion_id' => $this->caja->id, 'cantidad' => 1, 'costo' => 1380.0, 'precio_venta' => 'dejar'],
    ], $this->admin);

    expect([enBodega($this->caja, $this->otra)->precio, enBodega($this->caja, $this->otra)->precio_fijo])->toBe([1200.0, true])
        ->and([enBodega($this->base, $this->otra)->costo, enBodega($this->base, $this->otra)->precio, enBodega($this->base, $this->otra)->precio_fijo])->toBe([90.0, 112.5, false]);
});

test('el buscador de compras solo trae lo que se vende en la bodega de la compra', function (): void {
    // Santa Bárbara solo maneja lo de su lista: lo que no se vende ahí no se compra ahí.
    PreciosDeBodega::marcar($this->bodega->id, [$this->producto->id], false);
    $this->actingAs($this->admin);

    /** @var list<array<string, mixed>> $enLaBodega */
    $enLaBodega = Livewire::test(CreateCompra::class)
        ->fillForm(['bodega_id' => $this->bodega->id, 'proveedor_id' => $this->proveedor->id])
        ->instance()
        ->callSchemaComponentMethod('form.lineas', 'buscarProductos', ['buscar' => $this->producto->codigo]);

    /** @var list<array<string, mixed>> $enLaOtra */
    $enLaOtra = Livewire::test(CreateCompra::class)
        ->fillForm(['bodega_id' => $this->otra->id, 'proveedor_id' => $this->proveedor->id])
        ->instance()
        ->callSchemaComponentMethod('form.lineas', 'buscarProductos', ['buscar' => $this->producto->codigo]);

    expect($enLaBodega)->toBe([])
        ->and(array_column($enLaOtra, 'id'))->toBe([$this->producto->id]);
});
