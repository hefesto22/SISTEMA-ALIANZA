<?php

declare(strict_types=1);

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Facturacion\Receptor;
use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Enums\EstadoPedido;
use App\Enums\FormatoFactura;
use App\Enums\ModoImpresion;
use App\Enums\Rol;
use App\Filament\Resources\Clientes\ClienteResource;
use App\Filament\Resources\Clientes\Pages\ManageClientes;
use App\Filament\Resources\Pedidos\Pages\CreatePedido;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Factura;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\User;
use App\Support\Busqueda;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * A quién va la factura (Acuerdo 481-2017, art. 11; Receptor): con RTN al
 * negocio; sin RTN, a consumidor final hasta L 10,000 y arriba a nombre del
 * cliente con su DNI. Siempre con "Entregar a". Al cliente que no tiene RTN
 * ni DNI con su nombre, el pedido se los pide y quedan guardados; si no da
 * ninguno, sale a consumidor final y se entrega al negocio.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);
    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);
    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    // L 100 la UN, exento: 101 UN pasan de L 10,000.
    $this->jabon = Producto::factory()->exento()->precio(80.0, 100.0)->create(['margen' => 0.20]);
    $this->un = presentacion($this->jabon);
    app(RegistrarCompra::class)->ejecutar($this->bodega, $this->jabon->proveedor, [
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 500, 'costo' => 80.0],
    ], $this->admin);

    facturacionLista();
});

function pedidoParaFacturar(object $prueba, Cliente $cliente, int $cantidad): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $prueba->bodega->id,
        'cliente_id'  => $cliente->id,
        'vendedor_id' => $prueba->vendedor->id,
        'fecha'       => now(),
    ]);
    $pedido->items()->create(['producto_id' => $prueba->jabon->id, 'presentacion_id' => $prueba->un->id, 'cantidad' => $cantidad]);

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

test('sin RTN: hasta L 10,000 sale a consumidor final y arriba a nombre del cliente con su DNI, con Entregar a; con RTN, al negocio y sin Entregar a', function (): void {
    $pulperia = Cliente::factory()->create(['bodega_id' => $this->bodega->id, 'nombre' => 'PULPERIA LA FE', 'propietario' => 'MARÍA ELENA LÓPEZ', 'identidad' => '0401198501234']);
    $super = Cliente::factory()->create(['bodega_id' => $this->bodega->id, 'nombre' => 'SUPER EL REY', 'rtn' => '04011985012345', 'identidad' => null, 'propietario' => 'JOSÉ PAZ']);

    $chico = pedidoParaFacturar($this, $pulperia, 100);
    $grande = pedidoParaFacturar($this, $pulperia, 101);
    $conRtn = pedidoParaFacturar($this, $super, 2);

    foreach ([$chico, $grande, $conRtn] as $pedido) {
        app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);
    }

    $resultado = imprimir([$chico->fresh(), $grande->fresh(), $conRtn->fresh()], $this->encargado);
    $factura = fn (Pedido $pedido): Factura => Factura::query()->where('pedido_id', $pedido->id)->sole();

    expect([$factura($chico)->total, $factura($chico)->consumidor_final])->toBe([10000.0, true])
        ->and([$factura($grande)->total, $factura($grande)->consumidor_final, $factura($grande)->cliente_identidad, $factura($grande)->cliente_propietario])
        ->toBe([10100.0, false, '0401198501234', 'MARÍA ELENA LÓPEZ'])
        ->and([$factura($conRtn)->consumidor_final, $factura($conRtn)->cliente_rtn])->toBe([false, '04011985012345'])
        ->and(Receptor::deFactura($factura($chico))->nombre)->toBe('CONSUMIDOR FINAL')
        ->and(Receptor::deFactura($factura($grande))->documento)->toBe('DNI 0401-1985-01234');

    $this->actingAs($this->encargado)
        ->get($resultado->url(FormatoFactura::Carta))
        ->assertOk()
        ->assertSeeInOrder(['Cliente:', 'CONSUMIDOR FINAL', 'Entregar a:', 'PULPERIA LA FE · MARÍA ELENA LÓPEZ'])
        ->assertSeeInOrder(['Cliente:', 'MARÍA ELENA LÓPEZ', 'Entregar a:', 'R.T.N.:', 'DNI 0401-1985-01234'])
        ->assertSeeInOrder(['Cliente:', 'SUPER EL REY', 'R.T.N.:', '04011985012345'])
        ->assertDontSee($pulperia->codigo)
        ->assertDontSee($super->codigo);

    // Con RTN no lleva "Entregar a": la factura ya dice a quién.
    expect(Receptor::deFactura($factura($conRtn))->entregarA)->toBeNull();

    $this->get(imprimir($conRtn->fresh(), $this->encargado, ModoImpresion::Copia)->url(FormatoFactura::Carta))
        ->assertSee('SUPER EL REY')
        ->assertDontSee('Entregar a:')
        ->assertDontSee('JOSÉ PAZ');

    // La copia sale igual aunque después le cambien los datos al cliente.
    $pulperia->update(['propietario' => 'OTRA PERSONA', 'identidad' => '0501199900111']);

    $this->get(imprimir($grande->fresh(), $this->encargado, ModoImpresion::Copia)->url(FormatoFactura::Carta))
        ->assertSee('DNI 0401-1985-01234')
        ->assertDontSee('OTRA PERSONA');
});

test('de más de L 10,000 sin RTN ni DNI con su nombre no se valida ni se imprime', function (): void {
    $cliente = Cliente::factory()->sinDatosParaFacturar()->create(['bodega_id' => $this->bodega->id, 'nombre' => 'BODEGUITA X']);
    $grande = pedidoParaFacturar($this, $cliente, 101);
    $chico = pedidoParaFacturar($this, $cliente, 5);

    expect(fn () => app(ValidarDespacho::class)->ejecutar($grande, [], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'pasa de '.lempiras(10000).' y el cliente BODEGUITA X no tiene RTN ni DNI')
        ->and($grande->fresh()->estado)->toBe(EstadoPedido::Pendiente);

    // El chico sí: sale a consumidor final.
    app(ValidarDespacho::class)->ejecutar($chico, [], $this->encargado);
    imprimir($chico->fresh(), $this->encargado);

    expect(Factura::query()->where('pedido_id', $chico->id)->sole()->consumidor_final)->toBeTrue();

    // Con los datos se valida; si se los quitan antes de imprimir, imprimir lo salta y dice por qué.
    $cliente->update(['identidad' => '0401198501234', 'propietario' => 'PEDRO PAZ']);
    app(ValidarDespacho::class)->ejecutar($grande->fresh(), [], $this->encargado);
    $cliente->update(['identidad' => null]);

    $resultado = imprimir($grande->fresh(), $this->encargado);

    expect($resultado->saltados)->toHaveCount(1)
        ->and($resultado->saltados[0])->toContain('no tiene RTN ni DNI')
        ->and($grande->fresh()->estado)->toBe(EstadoPedido::PorImprimir);
});

test('al tomar el pedido a un cliente sin RTN ni DNI se los pide y quedan guardados en el cliente', function (): void {
    $cliente = Cliente::factory()->sinDatosParaFacturar()->create(['bodega_id' => $this->bodega->id, 'nombre' => 'SURTIDORA DOÑA JUANA']);
    $lineas = [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 1]];

    $this->actingAs($this->encargado);

    Livewire::test(CreatePedido::class)
        ->fillForm(['cliente_id' => $cliente->id, 'vendedor_id' => $this->vendedor->id, 'items' => $lineas])
        ->assertSee('Registre los datos para facturar')
        ->assertSee('Si no tiene RTN:')
        ->fillForm(['facturacion' => ['identidad' => '0401198501234']])
        ->call('create')
        ->assertHasFormErrors(['facturacion.propietario' => 'required'])
        ->fillForm(['facturacion' => ['identidad' => '123', 'propietario' => 'juana']])
        ->call('create')
        ->assertHasFormErrors(['facturacion.identidad'])
        ->fillForm(['facturacion' => ['identidad' => '0401198501234', 'propietario' => 'juana maría pérez']])
        ->call('create')
        ->assertHasNoFormErrors();

    expect([$cliente->fresh()->identidad, $cliente->fresh()->propietario])->toBe(['0401198501234', 'JUANA MARÍA PÉREZ'])
        ->and(Pedido::query()->where('cliente_id', $cliente->id)->count())->toBe(1);

    // Ya no se le vuelven a pedir.
    Livewire::test(CreatePedido::class)
        ->fillForm(['cliente_id' => $cliente->id])
        ->assertDontSee('Registre los datos para facturar');

    // Con RTN basta el RTN: el DNI y el nombre del cliente ya no se piden.
    $otro = Cliente::factory()->sinDatosParaFacturar()->create(['bodega_id' => $this->bodega->id]);

    Livewire::test(CreatePedido::class)
        ->fillForm(['cliente_id' => $otro->id, 'vendedor_id' => $this->vendedor->id, 'items' => $lineas])
        ->fillForm(['facturacion' => ['rtn' => '04011985012345']])
        ->call('create')
        ->assertHasNoFormErrors();

    expect([$otro->fresh()->rtn, $otro->fresh()->identidad])->toBe(['04011985012345', null]);
});

test('si no da RTN ni DNI el pedido se guarda igual: la factura sale a consumidor final y se entrega al negocio', function (): void {
    $belen = Cliente::factory()->sinDatosParaFacturar()->create(['bodega_id' => $this->bodega->id, 'nombre' => 'ABARROTERÍA BELÉN']);

    $this->actingAs($this->encargado);

    Livewire::test(CreatePedido::class)
        ->fillForm([
            'cliente_id'  => $belen->id,
            'vendedor_id' => $this->vendedor->id,
            'items'       => [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 3]],
        ])
        ->assertSee('Registre los datos para facturar')
        ->assertSee('Si no da ninguno, sale a consumidor final y se entrega a ABARROTERÍA BELÉN.')
        ->call('create')
        ->assertHasNoFormErrors();

    $pedido = Pedido::query()->where('cliente_id', $belen->id)->sole();

    expect([$belen->fresh()->rtn, $belen->fresh()->identidad, $belen->fresh()->propietario])->toBe([null, null, null]);

    app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);
    $resultado = imprimir($pedido->fresh(), $this->encargado);

    expect(Factura::query()->where('pedido_id', $pedido->id)->sole()->consumidor_final)->toBeTrue();

    $this->get($resultado->url(FormatoFactura::Carta))
        ->assertOk()
        ->assertSeeInOrder(['Cliente:', 'CONSUMIDOR FINAL', 'Entregar a:', 'ABARROTERÍA BELÉN', 'R.T.N.:'])
        ->assertDontSee($belen->codigo);
});

test('el cliente nuevo puede venir sin RTN ni DNI; con el DNI va su nombre; el de antes se edita sin ellos', function (): void {
    $this->actingAs($this->admin);
    $datos = ['nombre' => 'pulpería nueva', 'municipio_id' => Cliente::factory()->create()->municipio_id, 'bodega_id' => $this->bodega->id];

    // Sin RTN ni DNI también se guarda: sus facturas salen a consumidor final.
    Livewire::test(ManageClientes::class)
        ->callAction('create', data: [...$datos, 'nombre' => 'pulpería sin datos'])
        ->assertHasNoActionErrors();

    // Con el RTN basta.
    Livewire::test(ManageClientes::class)
        ->callAction('create', data: [...$datos, 'nombre' => 'súper con rtn', 'rtn' => '04011985012345'])
        ->assertHasNoActionErrors();

    Livewire::test(ManageClientes::class)
        ->callAction('create', data: [...$datos, 'identidad' => '0401198501234'])
        ->assertHasActionErrors(['propietario' => 'required']);

    Livewire::test(ManageClientes::class)
        ->callAction('create', data: [...$datos, 'identidad' => '0401198501234', 'propietario' => 'ana paz'])
        ->assertHasNoActionErrors();

    $viejo = Cliente::factory()->sinDatosParaFacturar()->create(['bodega_id' => $this->bodega->id]);

    Livewire::test(ManageClientes::class)
        ->callTableAction('edit', $viejo, data: ['telefono' => '99887766'])
        ->assertHasNoTableActionErrors();

    expect(Cliente::query()->where('nombre', 'PULPERÍA NUEVA')->sole()->propietario)->toBe('ANA PAZ')
        ->and($viejo->fresh()->telefono)->toBe('99887766');

    // En la lista: el filtro de los que no tienen RTN ni DNI.
    Livewire::test(ManageClientes::class)
        ->filterTable('sin_datos')
        ->assertCanSeeTableRecords([$viejo, Cliente::query()->where('nombre', 'PULPERÍA SIN DATOS')->sole()])
        ->assertCanNotSeeTableRecords([Cliente::query()->where('nombre', 'PULPERÍA NUEVA')->sole()]);
});

test('las búsquedas no hacen caso de las tildes: clientes, productos y el buscador del pedido', function (): void {
    $belen = Cliente::factory()->create(['bodega_id' => $this->bodega->id, 'nombre' => 'ABARROTERÍA BELÉN', 'propietario' => 'JOSÉ PEÑA']);
    $otro = Cliente::factory()->create(['bodega_id' => $this->bodega->id, 'nombre' => 'PULPERÍA LA FE', 'propietario' => 'ANA LÓPEZ']);
    $jabon = Producto::factory()->create(['descripcion' => 'JABÓN DE BAÑO 3X100G']);

    $this->actingAs($this->admin);

    Livewire::test(ManageClientes::class)
        ->searchTable('belen')
        ->assertCanSeeTableRecords([$belen])
        ->assertCanNotSeeTableRecords([$otro])
        ->searchTable('pena')
        ->assertCanSeeTableRecords([$belen])
        ->assertCanNotSeeTableRecords([$otro]);

    expect(Busqueda::en(Cliente::query(), ['clientes.nombre'], 'belen abarroteria')->pluck('id')->all())->toBe([$belen->id])
        ->and(Producto::query()->buscar('jabon de bano')->pluck('id')->all())->toBe([$jabon->id])
        ->and(ClienteResource::getGlobalSearchResults('belen')->count())->toBe(1);
});
