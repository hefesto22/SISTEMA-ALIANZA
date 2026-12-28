<?php

declare(strict_types=1);

use App\Domain\Cargas\CuentaCarga;
use App\Domain\Cargas\LiquidacionDelManifiesto;
use App\Domain\Cargas\LiquidarCarga;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Facturacion\DiaDeFacturacion;
use App\Domain\Facturacion\DiasDeFacturacion;
use App\Domain\Facturacion\FacturaMatricial;
use App\Domain\Facturacion\RenglonFactura;
use App\Domain\Pedidos\CorregirPedido;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Domain\Precios\ActualizarPrecioProducto;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Enums\FormatoFactura;
use App\Enums\ModoImpresion;
use App\Enums\MotivoCambioPrecio;
use App\Enums\Rol;
use App\Filament\Resources\Pedidos\Actions\ImprimirPedidoAction;
use App\Filament\Resources\Pedidos\Actions\ReimprimirAction;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Filament\Resources\Pedidos\Pages\ViewPedido;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Http\Controllers\ImprimirPedidoController;
use App\Models\Bodega;
use App\Models\Cai;
use App\Models\Cliente;
use App\Models\DatosFiscales;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/**
 * Imprimir: la acción (en el servidor) emite la factura y cuenta la
 * impresión; la hoja (GET) solo muestra. Con enlace firmado sale sin sello
 * (el original y la copia salen iguales); sin firma, COPIA · SIN VALOR
 * FISCAL. "No salió" repite la hoja sin
 * contarla como copia. Corregir un impreso anula su factura y al
 * reimprimir sale una nueva que la sustituye.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);

    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);

    // Gravado: L 100 la UN. Exento: L 50 la UN, CJ10 = L 500.
    $this->gravado = Producto::factory()->precio(80.0, 100.0)->create();
    $this->exento = Producto::factory()->exento()->precio(40.0, 50.0)->conCaja(10)->create();

    facturacionLista();
});

/**
 * Pedido de 2 unidades del gravado + 1 caja del exento (L 730 con ISV).
 */
function pedidoParaImprimir(Bodega $bodega, User $vendedor, Producto $gravado, Producto $exento): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $bodega->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $bodega->id])->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now(),
    ]);

    $pedido->items()->create(['producto_id' => $gravado->id, 'presentacion_id' => presentacion($gravado)->id, 'cantidad' => 2]);
    $pedido->items()->create(['producto_id' => $exento->id, 'presentacion_id' => caja($exento)->id, 'cantidad' => 1]);

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

test('el botón Imprimir emite y cuenta; la hoja firmada sale original y sin firma sale copia sin valor fiscal', function (): void {
    $pedido = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);

    expect($pedido->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($pedido->impresiones)->toBe(0);

    $this->actingAs($this->encargado);

    $url = null;

    Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
        ->assertActionVisible('imprimir')
        ->callAction('imprimir')
        ->assertDispatched(ImprimirPedidoAction::EVENTO, function (string $nombre, array $datos) use (&$url): bool {
            $url = $datos['url'] ?? null;

            return is_string($url) && str_contains($url, 'signature=');
        });

    $factura = Factura::query()->where('pedido_id', $pedido->id)->sole();

    expect($pedido->fresh()?->estado)->toBe(EstadoPedido::Impreso)
        ->and($pedido->fresh()?->impresiones)->toBe(1)
        ->and($pedido->fresh()?->impreso_por)->toBe($this->encargado->id)
        ->and($factura->impresiones)->toBe(1);

    // La hoja firmada: original, sin sello.
    $this->get((string) $url)
        ->assertOk()
        ->assertSee($factura->numero)
        ->assertDontSee('REIMPRESIÓN')
        ->assertDontSee('SIN VALOR FISCAL');

    // Abrir la hoja no cambia nada; sin firma (o con la firma alterada) sale como copia.
    $this->get(route('pedidos.imprimir', $pedido))->assertOk()->assertSeeText('COPIA - SIN VALOR FISCAL');
    $this->get(route('pedidos.imprimir-lote', ['ids' => $pedido->id, 'originales' => $pedido->id]))
        ->assertOk()
        ->assertSeeText('COPIA - SIN VALOR FISCAL');
    $this->get(str_replace('originales='.$pedido->id, 'originales=0', (string) $url))->assertOk()->assertSeeText('COPIA - SIN VALOR FISCAL');

    expect($pedido->fresh()?->impresiones)->toBe(1)
        ->and($factura->fresh()?->impresiones)->toBe(1)
        ->and(Factura::query()->count())->toBe(1);
});

test('Imprimir abre la vista previa con la impresora de la bodega; la factura sale en el papel que se escoja', function (): void {
    $pedido = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);
    $this->bodega->update(['formato_factura' => FormatoFactura::Carta]);
    $siguiente = Cai::query()->sole()->siguiente;

    $this->actingAs($this->encargado);

    // El modal abre con la impresora de la bodega.
    Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
        ->mountAction('imprimir')
        ->assertSchemaStateSet(['papel' => FormatoFactura::Carta->value]);

    // La vista previa muestra la factura que se va a emitir, sin emitirla ni gastar el número.
    $this->get(route('pedidos.vista-previa', ['pedido' => $pedido->id, 'modo' => 'original', 'hoja' => 'continuo']))
        ->assertOk()
        ->assertSee('size: 8.5in 5.5in', false)
        ->assertSee('FACTURA')
        ->assertSee('VISTA PREVIA')
        ->assertSee('(se confirma al imprimir)')
        ->assertDontSee('class="barra"', false);

    expect(Factura::query()->count())->toBe(0)
        ->and(Cai::query()->sole()->siguiente)->toBe($siguiente);

    // Se escoge la LX-350: sale en media carta, como original.
    $url = null;

    Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
        ->callAction('imprimir', data: ['papel' => FormatoFactura::Continuo->value])
        ->assertDispatched(ImprimirPedidoAction::EVENTO, function (string $nombre, array $datos) use (&$url): bool {
            $url = $datos['url'] ?? null;

            return is_string($url) && str_contains($url, 'hoja=continuo');
        });

    $factura = Factura::query()->where('pedido_id', $pedido->id)->sole();

    $this->get((string) $url)
        ->assertOk()
        ->assertSee('size: 8.5in 5.5in', false)
        ->assertSee($factura->numero)
        ->assertDontSee('VISTA PREVIA')
        ->assertDontSee('REIMPRESIÓN');

    // La vista previa de la copia: la misma factura, sin sello, en el papel de la bodega.
    $this->get(route('pedidos.vista-previa', ['pedido' => $pedido->id, 'modo' => 'copia']))
        ->assertOk()
        ->assertSee($factura->numero)
        ->assertSee('size: 8.5in 11in', false)
        ->assertDontSee('REIMPRESIÓN')
        ->assertDontSee('SIN VALOR FISCAL');

    // El vendedor no imprime: tampoco ve la vista previa.
    $this->actingAs($this->vendedor);

    expect($this->get(route('pedidos.vista-previa', ['pedido' => $pedido->id]))->status())->toBeIn([403, 404]);
});

test('la copia sale igual que el original, sin sello; "No salió" repite la hoja sin contarla como copia', function (): void {
    $pedido = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);

    $this->actingAs($this->encargado);

    imprimir($pedido, $this->encargado, ModoImpresion::Originales);

    // La impresora se atascó: sale otra vez el original.
    $otraVez = imprimir($pedido, $this->encargado, ModoImpresion::NoSalio);
    $this->get($otraVez->url())->assertOk()->assertDontSee('REIMPRESIÓN');

    $factura = Factura::query()->where('pedido_id', $pedido->id)->sole();

    expect($otraVez->originales)->toBe([$pedido->id])
        ->and($factura->impresiones)->toBe(1)
        ->and($factura->reintentos)->toBe(1)
        ->and($factura->reintento_por)->toBe($this->encargado->id);

    $copia = imprimir($pedido, $this->encargado, ModoImpresion::Copia);
    $this->get($copia->url())->assertOk()->assertDontSee('REIMPRESIÓN')->assertDontSee('SIN VALOR FISCAL');

    // Si la copia no salió, sale otra copia (no un original).
    $copiaOtraVez = imprimir($pedido, $this->encargado, ModoImpresion::NoSalio);
    $this->get($copiaOtraVez->url())->assertOk()->assertDontSee('REIMPRESIÓN')->assertDontSee('SIN VALOR FISCAL');

    expect($factura->fresh()?->impresiones)->toBe(2)
        ->and($factura->fresh()?->reintentos)->toBe(2)
        ->and($pedido->fresh()?->impresiones)->toBe(2)
        ->and(Factura::query()->count())->toBe(1);
});

test('nunca salen dos originales: si otra persona ya lo imprimió, se salta', function (): void {
    $pedido = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);

    $otro = User::factory()->create(['bodega_id' => $this->bodega->id, 'name' => 'ANA']);
    $otro->assignRole(Rol::Bodega->value);

    imprimir($pedido, $otro, ModoImpresion::Originales);
    $segundo = imprimir($pedido, $this->encargado, ModoImpresion::Originales);

    expect($segundo->hayQueImprimir())->toBeFalse()
        ->and($segundo->saltados[0] ?? '')->toContain('ya lo imprimió ANA')
        ->and(Factura::query()->count())->toBe(1)
        ->and(Factura::query()->sole()->impresiones)->toBe(1);
});

test('si otra persona está imprimiendo el mismo pedido, avisa y no imprime nada', function (): void {
    $pedido = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);

    // Alguien (en esta u otra bodega) lo tiene tomado en este momento.
    $candado = Cache::lock("imprimir:pedido:{$pedido->id}", 120);
    expect($candado->get())->toBeTrue();

    expect(fn () => imprimir($pedido, $this->encargado, ModoImpresion::Originales))
        ->toThrow(ReglaNegocioException::class, 'Otra persona está imprimiendo');

    expect(Factura::query()->count())->toBe(0)
        ->and($pedido->fresh()?->estado)->toBe(EstadoPedido::PorImprimir);

    $candado->release();

    expect(imprimir($pedido, $this->encargado, ModoImpresion::Originales)->hayQueImprimir())->toBeTrue()
        ->and(Factura::query()->count())->toBe(1);
});

test('en un lote, el que otra persona está imprimiendo se salta y los demás salen', function (): void {
    $tomado = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);
    $libre = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);

    $candado = Cache::lock("imprimir:pedido:{$tomado->id}", 120);
    expect($candado->get())->toBeTrue();

    $resultado = imprimir([$tomado, $libre], $this->encargado, ModoImpresion::Originales);

    $candado->release();

    expect($resultado->pedidos)->toBe([$libre->id])
        ->and($resultado->saltados)->toBe(["{$tomado->numero}: lo está imprimiendo otra persona en este momento"])
        ->and($tomado->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($libre->fresh()?->estado)->toBe(EstadoPedido::Impreso)
        ->and(Factura::query()->count())->toBe(1);
});

test('ya validado, el vendedor no ve el pedido ni su hoja y no lo imprime; la hoja de un pendiente es vista previa', function (): void {
    $pendiente = pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento);
    $validado = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);

    $this->actingAs($this->vendedor);

    expect($this->get(PedidoResource::getUrl('view', ['record' => $validado]))->status())->toBeIn([403, 404])
        ->and($this->get(route('pedidos.imprimir', $validado))->status())->toBeIn([403, 404]);

    $intento = imprimir($validado, $this->vendedor, ModoImpresion::Seleccionados);

    expect($intento->hayQueImprimir())->toBeFalse()
        ->and(Factura::query()->count())->toBe(0)
        ->and($validado->fresh()?->estado)->toBe(EstadoPedido::PorImprimir);

    // Ya impreso por bodega, tampoco.
    imprimir($validado, $this->encargado, ModoImpresion::Originales);
    expect($this->get(route('pedidos.imprimir', $validado))->status())->toBeIn([403, 404]);

    // Su pendiente sí: la hoja sale como vista previa.
    $this->get(PedidoResource::getUrl('view', ['record' => $pendiente]))->assertOk();
    $this->get(route('pedidos.imprimir', $pendiente))
        ->assertOk()
        ->assertSee('vista previa');

    expect($pendiente->fresh()?->estado)->toBe(EstadoPedido::Pendiente);
});

test('imprimir todos: solo los Por imprimir de su bodega, uno por página', function (): void {
    $validar = fn (Pedido $pedido): Pedido => app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);

    $primero = $validar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento));
    $segundo = $validar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento));
    $pendiente = pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento);

    $otraBodega = Bodega::factory()->create(['codigo' => 'OCO']);
    $otroVendedor = User::factory()->create(['bodega_id' => $otraBodega->id]);
    $otroVendedor->assignRole(Rol::Vendedor->value);
    $deOtra = pedidoParaImprimir($otraBodega, $otroVendedor, $this->gravado, $this->exento);
    $deOtra->forceFill(['estado' => EstadoPedido::PorImprimir, 'validado_at' => now()])->save();

    $resultado = imprimir([$primero, $segundo, $pendiente, $deOtra], $this->encargado, ModoImpresion::Originales);

    expect($resultado->pedidos)->toBe([$primero->id, $segundo->id])
        ->and($resultado->saltados)->toHaveCount(2);

    $this->actingAs($this->encargado)
        ->get($resultado->url())
        ->assertOk()
        ->assertSee((string) $primero->numero)
        ->assertSee((string) $segundo->numero)
        ->assertDontSee((string) $pendiente->numero)
        ->assertDontSee((string) $deOtra->numero);

    expect($primero->fresh()?->estado)->toBe(EstadoPedido::Impreso)
        ->and($segundo->fresh()?->estado)->toBe(EstadoPedido::Impreso)
        ->and($pendiente->fresh()?->estado)->toBe(EstadoPedido::Pendiente)
        ->and($deOtra->fresh()?->estado)->toBe(EstadoPedido::PorImprimir);

    $this->get(route('pedidos.imprimir-lote', ['ids' => (string) $deOtra->id]))->assertNotFound();
});

test('el botón Imprimir todos pide confirmación e imprime los que se ven', function (): void {
    $primero = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);
    $segundo = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);

    $this->actingAs($this->encargado);

    Livewire::test(ListPedidos::class)
        ->assertActionHidden('imprimirTodos')
        ->set('activeTab', EstadoPedido::PorImprimir->value)
        ->set('vista', 'lista')
        ->assertCanSeeTableRecords([$primero, $segundo])
        ->assertActionVisible('imprimirTodos')
        ->assertActionHasLabel('imprimirTodos', 'Imprimir todos (2)')
        ->callAction('imprimirTodos')
        ->assertDispatched(ImprimirPedidoAction::EVENTO);

    expect($primero->fresh()?->estado)->toBe(EstadoPedido::Impreso)
        ->and($segundo->fresh()?->estado)->toBe(EstadoPedido::Impreso)
        ->and(Factura::query()->count())->toBe(2);

    // El vendedor no imprime: no le sale.
    $this->actingAs($this->vendedor);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::PorImprimir->value)
        ->assertActionHidden('imprimirTodos');
});

test('se marcan varias y se imprimen de un solo: las por imprimir salen original, las impresas copia', function (): void {
    $validar = fn (): Pedido => app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);

    $impreso = $validar();
    imprimir($impreso, $this->encargado, ModoImpresion::Originales);
    $porImprimir = $validar();
    $pendiente = pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento);

    $this->actingAs($this->encargado);

    $url = null;

    Livewire::test(ListPedidos::class)
        ->assertTableBulkActionHidden('imprimirSeleccionados')
        ->set('activeTab', 'todos')
        ->assertTableBulkActionVisible('imprimirSeleccionados')
        ->callTableBulkAction('imprimirSeleccionados', [$impreso, $porImprimir, $pendiente])
        ->assertDispatched(ImprimirPedidoAction::EVENTO, function (string $nombre, array $datos) use (&$url): bool {
            $url = $datos['url'] ?? null;

            return is_string($url);
        });

    $this->get((string) $url)->assertOk()->assertSee('FACTURA')->assertDontSee('SIN VALOR FISCAL');

    expect(Factura::query()->where('pedido_id', $impreso->id)->sole()->impresiones)->toBe(2)
        ->and(Factura::query()->where('pedido_id', $porImprimir->id)->sole()->impresiones)->toBe(1)
        ->and($pendiente->fresh()?->estado)->toBe(EstadoPedido::Pendiente);

    // El vendedor no imprime: no puede marcar.
    $this->actingAs($this->vendedor);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', 'todos')
        ->assertTableBulkActionHidden('imprimirSeleccionados');
});

test('corregir un pedido impreso: anula la factura, vuelve a por imprimir y al reimprimir sale una nueva, con los precios de cuando se validó', function (): void {
    $pedido = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);

    imprimir($pedido, $this->encargado, ModoImpresion::Originales);

    // Sube el precio después de validado: la corrección no lo cambia.
    app(ActualizarPrecioProducto::class)->ejecutar($this->gravado, MotivoCambioPrecio::Manual, precios: [presentacion($this->gravado)->id => ['precio' => 110.0]]);

    $this->actingAs($this->encargado);
    $undoRepeaterFake = Repeater::fake();

    // Avisan que del gravado solo salió 1.
    Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
        ->assertActionVisible('corregir')
        ->callAction('corregir', data: ['items' => [['sale' => 1], ['sale' => 1]], 'motivo' => 'el cliente devolvió uno'])
        ->assertHasNoActionErrors();

    $undoRepeaterFake();

    $pedido = $pedido->fresh();
    $lineas = $pedido?->items()->orderBy('id')->get();

    // 1 × 100 (+15 ISV) + 1 caja × 500 (exento)
    expect($pedido?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($pedido?->esReimpresion())->toBeTrue()
        ->and($pedido?->corregido_por)->toBe($this->encargado->id)
        ->and($lineas?->first()?->cantidad_despachada)->toBe(1)
        ->and($lineas?->last()?->cantidad_despachada)->toBe(1)
        ->and($pedido?->subtotal)->toBe(600.0)
        ->and($pedido?->isv)->toBe(15.0)
        ->and($pedido?->total)->toBe(615.0);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::PorImprimir->value)
        ->set('vista', 'lista')
        ->assertSee('Por reimprimir');

    $anulada = Factura::query()->where('pedido_id', $pedido?->id)->sole();

    /** @var Pedido $pedido */
    $nueva = imprimir($pedido, $this->encargado, ModoImpresion::Originales);

    $this->get($nueva->url())
        ->assertOk()
        ->assertSee('Sustituye a la factura No. '.$anulada->numero)
        ->assertDontSee('REIMPRESIÓN');

    $facturas = $pedido->facturas()->get();

    expect($pedido->fresh()?->estado)->toBe(EstadoPedido::Impreso)
        ->and($pedido->fresh()?->impresiones)->toBe(2)
        ->and($facturas)->toHaveCount(2)
        ->and($facturas->first()?->estado)->toBe(EstadoFactura::Anulada)
        ->and($facturas->first()?->motivo_anulacion)->toBe('PEDIDO CORREGIDO: EL CLIENTE DEVOLVIÓ UNO')
        ->and($facturas->last()?->estado)->toBe(EstadoFactura::Vigente)
        ->and($facturas->last()?->reemplaza_a_id)->toBe($anulada->id)
        ->and($facturas->last()?->total)->toBe(615.0);
});

test('solo se corrige lo impreso (lo validado se regresa a pendiente), y solo bodega', function (): void {
    $pendiente = pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento);
    $validado = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);

    $this->actingAs($this->encargado);

    Livewire::test(ViewPedido::class, ['record' => $pendiente->getRouteKey()])
        ->assertActionHidden('corregir')
        ->assertActionVisible('validarDespacho');

    // El vendedor ya ni lo ve.
    expect($this->vendedor->can('view', $validado))->toBeFalse()
        ->and($this->vendedor->can('corregir', $validado))->toBeFalse()
        ->and($this->vendedor->can('imprimir', $validado))->toBeFalse()
        ->and($this->vendedor->can('regresarAPendiente', $validado))->toBeFalse()
        // Validado y sin imprimir ya no se corrige: se regresa a pendiente (2026-12-28).
        ->and($this->encargado->can('corregir', $validado))->toBeFalse()
        ->and($this->encargado->can('regresarAPendiente', $validado))->toBeTrue();

    expect(fn () => app(CorregirPedido::class)->ejecutar($pendiente, [], $this->encargado))
        ->toThrow(ReglaNegocioException::class);
});

test('un impreso se corrige solo el día en que se imprimió; después lo que regrese va como devolución', function (): void {
    $this->travelTo(now()->subDay());
    $deAyer = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);
    imprimir($deAyer, $this->encargado, ModoImpresion::Originales);
    $this->travelBack();

    $deHoy = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);
    imprimir($deHoy, $this->encargado, ModoImpresion::Originales);
    $deAyer = $deAyer->fresh() ?? $deAyer;
    $deHoy = $deHoy->fresh() ?? $deHoy;

    expect($deAyer->seCorrigeTodavia())->toBeFalse()
        ->and($this->encargado->can('corregir', $deAyer))->toBeFalse()
        ->and($deHoy->seCorrigeTodavia())->toBeTrue()
        ->and($this->encargado->can('corregir', $deHoy))->toBeTrue();

    $this->actingAs($this->encargado);

    Livewire::test(ViewPedido::class, ['record' => $deAyer->getRouteKey()])
        ->assertActionHidden('corregir');

    $lineas = $deAyer->items()->orderBy('id')->pluck('id')->all();

    expect(fn () => app(CorregirPedido::class)->ejecutar($deAyer, [$lineas[0] => 1], $this->encargado, 'devolvió uno'))
        ->toThrow(ReglaNegocioException::class, 'se imprimió el '.today()->subDay()->format('d/m/Y').': ya no se corrige');

    expect($deAyer->fresh()?->estado)->toBe(EstadoPedido::Impreso)
        ->and(Factura::query()->where('pedido_id', $deAyer->id)->sole()->estado)->toBe(EstadoFactura::Vigente);
});

test('al corregir no se puede dejar sin nada: para eso se anula', function (): void {
    $pedido = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);
    $lineas = $pedido->items()->pluck('id')->all();

    expect(fn () => app(CorregirPedido::class)->ejecutar($pedido, array_fill_keys($lineas, 0), $this->encargado))
        ->toThrow(ReglaNegocioException::class);

    expect($pedido->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($pedido->fresh()?->total)->toBe(730.0);
});

test('ver pedido: resumen con el cliente y el total, cada producto con lo que sale y lo que no salió, y los totales', function (): void {
    $pedido = pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento);
    $pedido->cliente->update(['telefono' => '99887766']);
    $pedido->update(['notas' => 'Cobrar en efectivo']);
    $lineas = $pedido->items()->orderBy('id')->pluck('id')->all();

    $this->actingAs($this->encargado);

    Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
        ->assertSee('Pedido '.$pedido->numero)
        ->assertSee($pedido->cliente->nombre)
        ->assertSee('9988-7766')
        ->assertSee('Pendiente')
        ->assertSee('Sin validar')
        ->assertSee('COBRAR EN EFECTIVO')
        ->assertSee('2 UN')
        ->assertSee('1 CJ10')
        ->assertSee('L. 100.00 c/u + ISV')
        ->assertSee('L. 500.00 por caja de 10 · exento')
        ->assertSee('L. 730.00')
        ->assertDontSee('No va completo');

    // Del gravado solo sale 1.
    $validado = app(ValidarDespacho::class)->ejecutar($pedido, [$lineas[0] => 1], $this->encargado);

    Livewire::test(ViewPedido::class, ['record' => $validado->getRouteKey()])
        ->assertSee('Validado')
        ->assertSee($this->encargado->name)
        ->assertSee('Sin imprimir')
        ->assertSee('1 UN')
        ->assertSee('No va completo: falta 1 unidad (pidió 2)')
        ->assertSee('L. 615.00');
});

test('Validado e Impreso se ven por manifiesto: Imprimir las N de un manifiesto, Ver los suyos y su resumen', function (): void {
    $validar = fn (): Pedido => app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);

    // Dos preventas de ayer (la primera abre el manifiesto de ayer) y una de hoy.
    $this->travelTo(now()->subDay());
    $ayerUno = $validar();
    $ayerDos = $validar();
    $this->travelBack();
    $hoy = $validar();
    $ayer = today()->subDay()->toDateString();
    $deAyer = Manifiesto::query()->whereDate('fecha', $ayer)->sole();
    $deHoy = Manifiesto::query()->whereDate('fecha', today())->sole();

    expect([$deAyer->codigo, $deHoy->codigo])->toBe(['MAN-COP-00001', 'MAN-COP-00002'])
        ->and([$ayerUno->manifiesto_id, $ayerDos->manifiesto_id, $hoy->manifiesto_id])->toBe([$deAyer->id, $deAyer->id, $deHoy->id]);

    $this->actingAs($this->encargado);

    // Un cuadro por manifiesto: hoy 1, ayer 2.
    expect(array_map(fn (DiaDeFacturacion $dia): array => [$dia->manifiesto, $dia->dia->toDateString(), $dia->cuantas], DiasDeFacturacion::porImprimir($this->encargado, 12)['dias']))
        ->toBe([['MAN-COP-00002', today()->toDateString(), 1], ['MAN-COP-00001', $ayer, 2]]);

    // Ver: las tarjetas de ese manifiesto.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::PorImprimir->value)
        ->assertSee(['Validado', 'Por manifiesto', 'MAN-COP-00001', 'Imprimir las 2'])
        ->call('verManifiesto', $deAyer->id)
        ->assertSet('vista', 'lista')
        ->assertCanSeeTableRecords([$ayerUno, $ayerDos])
        ->assertCanNotSeeTableRecords([$hoy]);

    // La vista previa de las 2: los números que les tocan, seguidos, sin emitir nada.
    $cai = Cai::query()->sole();

    $this->get(route('pedidos.vista-previa-lote', ['ids' => "{$ayerUno->id},{$ayerDos->id}", 'hoja' => 'continuo']))
        ->assertOk()
        ->assertSeeInOrder([$cai->numero($cai->siguiente), $cai->numero($cai->siguiente + 1)])
        ->assertSee('VISTA PREVIA');

    expect(Factura::query()->count())->toBe(0);

    // Imprimir las 2 de ayer en carta: salen como original; la de hoy sigue validada.
    $url = null;

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::PorImprimir->value)
        ->callAction('imprimirManifiesto', data: ['papel' => FormatoFactura::Carta->value], arguments: ['manifiesto' => $deAyer->id])
        ->assertDispatched(ImprimirPedidoAction::EVENTO, function (string $nombre, array $datos) use (&$url): bool {
            $url = $datos['url'] ?? null;

            return is_string($url) && str_contains($url, 'hoja=carta');
        });

    expect($ayerUno->fresh()?->estado)->toBe(EstadoPedido::Impreso)
        ->and($ayerDos->fresh()?->estado)->toBe(EstadoPedido::Impreso)
        ->and($hoy->fresh()?->estado)->toBe(EstadoPedido::PorImprimir);

    $this->get((string) $url)
        ->assertOk()
        ->assertSee('size: 8.5in 11in', false)
        ->assertDontSee('REIMPRESIÓN');

    // Impreso: en el manifiesto de su pedido (el de ayer), aunque se imprimieron hoy.
    /** @var list<string> $numeros */
    $numeros = Factura::query()->orderBy('numero')->pluck('numero')->all();
    $impresas = DiasDeFacturacion::impresas($this->encargado, 12)['dias'];

    expect($impresas)->toHaveCount(1)
        ->and($impresas[0]->cuantas)->toBe(2)
        ->and([$impresas[0]->desde, $impresas[0]->hasta])->toBe($numeros)
        ->and([$impresas[0]->manifiestoId, $impresas[0]->manifiesto, $impresas[0]->sinImprimir])->toBe([$deAyer->id, 'MAN-COP-00001', 0])
        ->and(Factura::query()->pluck('manifiesto_id')->unique()->values()->all())->toBe([$deAyer->id]);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertSee(['MAN-COP-00001', 'Hojas', 'Liquidar'])
        ->call('verManifiesto', $deAyer->id)
        ->assertCanSeeTableRecords([$ayerUno, $ayerDos]);

    // El resumen del manifiesto: las dos facturas y el total de las vigentes.
    $this->get(route('manifiestos.hoja', [$deAyer, 'resumen']))
        ->assertOk()
        ->assertSeeInOrder(['MAN-COP-00001', 'Resumen del manifiesto', ...$numeros])
        ->assertSee('Total de las 2 vigentes');

    // El vendedor no ve el resumen.
    $this->actingAs($this->vendedor)
        ->get(route('manifiestos.hoja', [$deAyer, 'resumen']))
        ->assertForbidden();
});

test('la factura que sustituye a una anulada va en el manifiesto de su pedido; la anulada se queda sin sumar', function (): void {
    // Ayer se levantó, se imprimió y esa tarde se corrigió (no había en bodega); hoy se reimprime.
    $this->travelTo(now()->subDay());
    $pedido = app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);
    imprimir($pedido, $this->encargado, ModoImpresion::Originales);
    $anulada = Factura::query()->where('pedido_id', $pedido->id)->sole();
    $lineas = $pedido->items()->orderBy('id')->pluck('id')->all();
    app(CorregirPedido::class)->ejecutar($pedido->fresh() ?? $pedido, [$lineas[0] => 1], $this->encargado, 'no había en bodega');
    $this->travelBack();

    imprimir($pedido, $this->encargado, ModoImpresion::Originales);
    $nueva = Factura::query()->where('pedido_id', $pedido->id)->where('estado', EstadoFactura::Vigente)->sole();
    $manifiesto = Manifiesto::query()->sole();

    expect(array_map(
        fn (DiaDeFacturacion $dia): array => [$dia->manifiesto, $dia->dia->toDateString(), $dia->cuantas, $dia->anuladas, $dia->sustituciones, $dia->total],
        DiasDeFacturacion::impresas($this->encargado, 12)['dias'],
    ))->toBe([
        ['MAN-COP-00001', today()->subDay()->toDateString(), 1, 1, 1, $nueva->total],
    ])
        ->and([$anulada->fresh()?->manifiesto_id, $nueva->manifiesto_id])->toBe([$manifiesto->id, $manifiesto->id]);

    $this->actingAs($this->encargado);

    // En su resumen: la anulada, cuándo se anuló, cuál la sustituye y por qué; la nueva dice a cuál sustituye.
    $this->get(route('manifiestos.hoja', [$manifiesto, 'resumen']))
        ->assertOk()
        ->assertSee('ANULADA')
        ->assertSee(' el '.today()->subDay()->format('d/m'))
        ->assertSee("La sustituye <span class=\"numero\">{$nueva->numero}</span>", false)
        ->assertSee("Sustituye a <span class=\"numero\">{$anulada->numero}</span>", false)
        ->assertSee('PEDIDO CORREGIDO: NO HABÍA EN BODEGA')
        ->assertSee('Total de la vigente');
});

test('Reimprimir: del cuadro de Impreso o de "Uno por uno" se escogen las facturas, con la vista previa, y salen como copia', function (): void {
    $validar = fn (): Pedido => app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);

    // Ayer una (en el manifiesto de ayer) y hoy tres, todas impresas.
    $this->travelTo(now()->subDay());
    $deAyer = $validar();
    imprimir($deAyer, $this->encargado, ModoImpresion::Originales);
    $this->travelBack();
    $uno = $validar();
    $dos = $validar();
    $tres = $validar();
    imprimir([$uno, $dos, $tres], $this->encargado, ModoImpresion::Originales);

    $deHoy = Manifiesto::query()->whereDate('fecha', today())->sole();
    $numero = fn (Pedido $pedido): string => Factura::query()->where('pedido_id', $pedido->id)->sole()->numero;
    $impresiones = fn (): array => array_map(fn (Pedido $pedido): int => Factura::query()->where('pedido_id', $pedido->id)->sole()->impresiones, [$deAyer, $uno, $dos, $tres]);

    expect(DiasDeFacturacion::idsImpresos($this->encargado, $deHoy->id))->toBe([$uno->id, $dos->id, $tres->id]);

    $this->actingAs($this->encargado);

    // La vista previa de las marcadas: sus facturas como están, sin emitir ni contar copia.
    $this->get(route('pedidos.vista-previa-lote', ['ids' => "{$uno->id},{$tres->id}", 'hoja' => FormatoFactura::Carta->value]))
        ->assertOk()
        ->assertSeeInOrder([$numero($uno), $numero($tres)])
        ->assertDontSee($numero($dos));

    expect(Factura::query()->count())->toBe(4)
        ->and($impresiones())->toBe([1, 1, 1, 1]);

    // El cuadro de hoy trae Reimprimir: sus tres facturas, sin copias y ninguna marcada; la de ayer no.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertSee('Reimprimir')
        ->mountAction('reimprimirManifiesto', ['manifiesto' => $deHoy->id])
        ->assertMountedActionModalSee(['Reimprimir facturas · '.$deHoy->codigo, '3 facturas impresas', 'Marque las facturas que quiere volver a imprimir', $numero($uno), $numero($dos), $numero($tres), 'Sin copias'])
        ->assertMountedActionModalDontSee($numero($deAyer))
        ->callMountedAction()
        ->assertHasActionErrors([ReimprimirAction::MARCADOS => ['required']])
        // La de ayer no es de este manifiesto: no sale aunque llegue marcada.
        ->setActionData([ReimprimirAction::MARCADOS => [$uno->id, $tres->id, $deAyer->id], ReimprimirAction::PAPEL => FormatoFactura::Carta->value])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertDispatched(ImprimirPedidoAction::EVENTO, function (string $nombre, array $datos): bool {
            $url = $datos['url'] ?? null;

            return is_string($url) && str_contains($url, 'hoja=carta');
        })
        ->assertNotified('2 facturas enviadas a imprimir');

    expect($impresiones())->toBe([1, 2, 1, 2])
        ->and([$uno->fresh()?->estado, $tres->fresh()?->estado])->toBe([EstadoPedido::Impreso, EstadoPedido::Impreso])
        ->and(Factura::query()->count())->toBe(4);

    // Ya dice cuántas copias lleva cada una.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->mountAction('reimprimirManifiesto', ['manifiesto' => $deHoy->id])
        ->assertMountedActionModalSee(['1 copia', 'Sin copias']);

    // En "Uno por uno" de Impreso, arriba: las que se ven (las de los dos manifiestos).
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::PorImprimir->value)
        ->assertActionHidden('reimprimirTodos')
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertActionHidden('reimprimirTodos')
        ->set('vista', 'lista')
        ->assertActionVisible('reimprimirTodos')
        ->mountAction('reimprimirTodos')
        ->assertMountedActionModalSee(['4 facturas impresas', $numero($deAyer), $numero($dos)])
        ->setActionData([ReimprimirAction::MARCADOS => [$dos->id, $deAyer->id], ReimprimirAction::PAPEL => FormatoFactura::Continuo->value])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('2 facturas enviadas a imprimir');

    expect($impresiones())->toBe([2, 2, 2, 2]);

    // El vendedor no reimprime.
    $this->actingAs($this->vendedor);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertActionHidden('reimprimirManifiesto')
        ->set('vista', 'lista')
        ->assertActionHidden('reimprimirTodos');
});

test('la factura lleva solo lo que sale: sin «No va completo» ni lo que no salió (el pedido sí lo dice)', function (): void {
    $pedido = pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento);
    $lineas = $pedido->items()->orderBy('id')->pluck('id')->all();

    // Del gravado sale 1 de 2; del exento, nada.
    $validado = app(ValidarDespacho::class)->ejecutar($pedido, [$lineas[0] => 1, $lineas[1] => 0], $this->encargado);
    imprimir($validado, $this->encargado);
    $validado = $validado->fresh(ImprimirPedidoController::RELACIONES) ?? $validado;

    $renglones = RenglonFactura::delPedido($validado, validado: true);
    $texto = implode("\n", (new FacturaMatricial(DatosFiscales::actual()))->paginas($validado)[0]);

    expect(array_map(fn (RenglonFactura $renglon): array => [$renglon->producto()->id, $renglon->suelto(), $renglon->notas()], $renglones))
        ->toBe([[$this->gravado->id, '1 UN', []]])
        ->and($texto)->not->toContain('No va completo')
        ->and($texto)->not->toContain('No sale')
        ->and($texto)->toContain('1 UN');

    $this->actingAs($this->encargado)
        ->get(route('pedidos.imprimir', ['pedido' => $validado, 'hoja' => 'carta']))
        ->assertOk()
        ->assertDontSee('No va completo');

    // En el pedido sí se ve lo que no salió completo.
    expect($validado->items()->orderBy('id')->first()?->faltaEnPalabras())->toBe('No va completo: falta 1 unidad (pidió 2)');
});

test('en Liquidado también se reimprime: del cuadro del manifiesto o de "Uno por uno", escogiendo cuáles y con la vista previa', function (): void {
    $validar = fn (): Pedido => app(ValidarDespacho::class)->ejecutar(pedidoParaImprimir($this->bodega, $this->vendedor, $this->gravado, $this->exento), [], $this->encargado);
    $uno = $validar();
    $dos = $validar();
    imprimir([$uno, $dos], $this->encargado, ModoImpresion::Originales);

    $manifiesto = Manifiesto::query()->findOrFail($uno->manifiesto_id);
    $carga = app(LiquidacionDelManifiesto::class)->preparar($manifiesto, $this->encargado);
    app(LiquidarCarga::class)->ejecutar($carga, ['entregas' => [], 'efectivo' => CuentaCarga::de($carga, [], 0.0, [], [])['debe_traer'], 'cheques' => [], 'transferencias' => []], $this->encargado);

    $numero = fn (Pedido $pedido): string => Factura::query()->where('pedido_id', $pedido->id)->sole()->numero;
    $copias = fn (Pedido $pedido): int => Factura::query()->where('pedido_id', $pedido->id)->sole()->impresiones;

    $this->actingAs($this->encargado);

    // El cuadro del manifiesto liquidado trae Reimprimir: sus dos facturas, ninguna marcada.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', ListPedidos::LIQUIDADO)
        ->assertSeeHtml("mountAction('reimprimirManifiesto'")
        ->mountAction('reimprimirManifiesto', ['manifiesto' => $manifiesto->id])
        ->assertMountedActionModalSee(['Reimprimir facturas · '.$manifiesto->codigo, '2 facturas impresas', $numero($uno), $numero($dos)])
        ->setActionData([ReimprimirAction::MARCADOS => [$dos->id], ReimprimirAction::PAPEL => FormatoFactura::Carta->value])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Factura '.$numero($dos).' enviada a imprimir');

    expect([$copias($uno), $copias($dos)])->toBe([1, 2]);

    // En "Uno por uno" de Liquidado, arriba: las que se ven.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', ListPedidos::LIQUIDADO)
        ->assertActionHidden('reimprimirTodos')
        ->set('vista', 'lista')
        ->assertActionVisible('reimprimirTodos')
        ->mountAction('reimprimirTodos')
        ->assertMountedActionModalSee(['2 facturas impresas', $numero($uno), $numero($dos)]);
});
