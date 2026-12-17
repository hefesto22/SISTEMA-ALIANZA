<?php

declare(strict_types=1);

use App\Domain\Precios\PreciosDeBodega;
use App\Enums\Rol;
use App\Filament\Pages\Kardex;
use App\Models\Bodega;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\User;
use Filament\Facades\Filament;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * inventario:sin-stock-no-se-venden (2026-12-10, pedido del cliente con
 * los conteos de Santa Rosa de Copán): con el conteo de la bodega, los que
 * no traen stock dejan de venderse en ella. No toca cantidades; tampoco los
 * que hoy tienen existencia ni los que se venden sin límite.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->cop = Bodega::factory()->create(['codigo' => 'COP']);
    $this->oco = Bodega::factory()->create(['codigo' => 'OCO']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);

    $this->jabon = Producto::factory()->create(['descripcion' => 'JABON CONTADO']);
    $this->arroz = Producto::factory()->create(['descripcion' => 'ARROZ VACIO']);
    $this->aceite = Producto::factory()->create(['descripcion' => 'ACEITE EN CERO']);
    $this->galleta = Producto::factory()->create(['descripcion' => 'GALLETA QUE ENTRO DESPUES']);
    $this->refresco = Producto::factory()->create(['descripcion' => 'REFRESCO SIN LIMITE', 'stock_infinito' => true]);
    $this->dulce = Producto::factory()->create(['descripcion' => 'DULCE QUE YA NO SE VENDIA']);
    PreciosDeBodega::marcar($this->cop->id, [$this->dulce->id], false);
});

/**
 * La plantilla de conteo de la bodega, como se descarga, con [ID del
 * producto => unidades] escritas en «Unidades» y [ID => cajas] en «Cajas».
 * $fuera: un renglón al final sin ID ni código, con ese nombre y 4
 * unidades (un producto que no está en el sistema). Devuelve dónde quedó.
 *
 * @param array<int, int> $unidades
 * @param array<int, int> $cajas
 */
function conteoSinStock(Bodega $bodega, User $usuario, array $unidades, array $cajas = [], ?string $fuera = null): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'sinstock').'.xlsx';
    file_put_contents($ruta, Excel::raw(Kardex::hojaDePlantilla($bodega, $usuario), 'Xlsx'));

    $libro = IOFactory::load($ruta);
    $hoja = $libro->getActiveSheet();
    $celdas = $hoja->toArray(null, true, false, true);
    // Título => letra de la columna (los títulos van en la fila 6).
    $columna = array_flip(array_map(fn (mixed $titulo): string => is_scalar($titulo) ? (string) $titulo : '', $celdas[6]));

    foreach (['Unidades' => $unidades, 'Cajas' => $cajas] as $titulo => $valores) {
        foreach ($valores as $productoId => $valor) {
            foreach ($celdas as $fila => $celda) {
                if ($fila > 6 && is_numeric($celda['A']) && (int) $celda['A'] === $productoId) {
                    $hoja->setCellValue($columna[$titulo].$fila, $valor);

                    break;
                }
            }
        }
    }

    if ($fuera !== null) {
        $fila = $hoja->getHighestRow() + 1;
        $hoja->setCellValue($columna['Producto'].$fila, $fuera);
        $hoja->setCellValue($columna['Unidades'].$fila, 4);
    }

    IOFactory::createWriter($libro, 'Xlsx')->save($ruta);

    return $ruta;
}

test('con el conteo de la bodega, los que no traen stock dejan de venderse ahí; lo demás no se toca', function (): void {
    // El jabón no viene en caja y lo contaron en «Cajas» (como los sacos de 8.5 KG de hosana): igual trae stock.
    // Al final, uno que no está en el sistema (como el Raptor Tornado de alianza).
    $ruta = conteoSinStock($this->cop, $this->admin, [$this->aceite->id => 0], [$this->jabon->id => 3], 'RAPTOR TORNADO');
    // El jabón trae stock pero estaba como que no se vende en Copán: vuelve a venderse.
    PreciosDeBodega::marcar($this->cop->id, [$this->jabon->id], false);
    // Después del conteo entró galleta a Copán.
    Existencia::query()->create(['bodega_id' => $this->cop->id, 'producto_id' => $this->galleta->id, 'presentacion_id' => presentacion($this->galleta)->id, 'cantidad' => 5]);

    $this->artisan('inventario:sin-stock-no-se-venden', ['bodega' => 'cop', 'archivo' => $ruta])
        ->expectsOutputToContain('El archivo trae 6 productos: 1 con stock (se siguen vendiendo) y 5 sin stock.')
        ->expectsOutputToContain('1 de los que no traen stock ya no se vendían aquí.')
        ->expectsOutputToContain('No están en el sistema, no se tocan (1): RAPTOR TORNADO (fila')
        ->expectsOutputToContain('hoy tienen existencia en COP: GALLETA QUE ENTRO DESPUES.')
        ->expectsOutputToContain('(stock infinito) en COP: REFRESCO SIN LIMITE.')
        ->expectsOutputToContain('Dejan de venderse en COP 2 productos:')
        ->expectsOutputToContain('Vuelven a venderse en COP (traen stock) 1 productos:')
        ->expectsConfirmation('¿Dejar así lo que se vende en COP?', 'yes')
        ->expectsOutputToContain('Listo en COP: 2 productos ya no se venden y 1 vuelven a venderse.')
        ->assertSuccessful();

    expect(PreciosDeBodega::noSeVendenEn($this->cop->id))->toEqualCanonicalizing([$this->arroz->id, $this->aceite->id, $this->dulce->id])
        // Las otras bodegas y las cantidades no cambian.
        ->and(PreciosDeBodega::noSeVendenEn($this->oco->id))->toBe([])
        ->and(Existencia::query()->where('bodega_id', $this->cop->id)->pluck('cantidad', 'producto_id')->all())->toBe([$this->galleta->id => 5]);

    // Otra vez: ya no hay nada que cambiar.
    $this->artisan('inventario:sin-stock-no-se-venden', ['bodega' => 'COP', 'archivo' => $ruta])
        ->expectsOutputToContain('No hay nada que cambiar.')
        ->assertSuccessful();
});

test('si dice que no, no cambia nada; un archivo de otra bodega o de otro sistema no pasa', function (): void {
    $ruta = conteoSinStock($this->cop, $this->admin, [$this->jabon->id => 30]);

    $this->artisan('inventario:sin-stock-no-se-venden', ['bodega' => 'COP', 'archivo' => $ruta])
        ->expectsConfirmation('¿Dejar así lo que se vende en COP?', 'no')
        ->expectsOutputToContain('No se cambió nada.')
        ->assertSuccessful();

    // El de Copán no sirve para Ocotepeque.
    $this->artisan('inventario:sin-stock-no-se-venden', ['bodega' => 'OCO', 'archivo' => $ruta, '--force' => true])->assertFailed();

    // De otro sistema: el mismo ID es otro producto.
    $libro = IOFactory::load($ruta);
    $libro->getActiveSheet()->setCellValue('B7', 'DE-OTRO-SISTEMA');
    IOFactory::createWriter($libro, 'Xlsx')->save($ruta);

    $this->artisan('inventario:sin-stock-no-se-venden', ['bodega' => 'COP', 'archivo' => $ruta, '--force' => true])
        ->expectsOutputToContain('El archivo no es de este sistema')
        ->assertFailed();

    $this->artisan('inventario:sin-stock-no-se-venden', ['bodega' => 'COP', 'archivo' => '/no/existe.xlsx'])
        ->expectsOutputToContain('No existe el archivo')
        ->assertFailed();

    expect(PreciosDeBodega::noSeVendenEn($this->cop->id))->toBe([$this->dulce->id]);
});

test('al final del conteo, sin ID: el código de un producto de aquí cuenta para él; uno que aquí no existe va en los que no están', function (): void {
    $ruta = conteoSinStock($this->cop, $this->admin, [$this->jabon->id => 2]);

    // Como en el conteo de Ocotepeque de hosana: abajo, sin ID, uno que sí está (el arroz, vacío en su renglón) y uno que no.
    $libro = IOFactory::load($ruta);
    $hoja = $libro->getActiveSheet();
    $columna = array_flip(array_map(fn (mixed $titulo): string => is_scalar($titulo) ? (string) $titulo : '', $hoja->toArray(null, true, false, true)[6]));
    $fila = $hoja->getHighestRow() + 1;
    $hoja->setCellValueExplicit($columna['Código'].$fila, (string) $this->arroz->codigo, DataType::TYPE_STRING);
    $hoja->setCellValue($columna['Producto'].$fila, 'ARROZ ESCRITO ABAJO');
    $hoja->setCellValue($columna['Cajas'].$fila, 3);
    $hoja->setCellValueExplicit($columna['Código'].($fila + 1), '7509546074658', DataType::TYPE_STRING);
    $hoja->setCellValue($columna['Producto'].($fila + 1), 'PALMOLIVE LAVANDA');
    $hoja->setCellValue($columna['Unidades'].($fila + 1), 30);
    IOFactory::createWriter($libro, 'Xlsx')->save($ruta);

    $this->artisan('inventario:sin-stock-no-se-venden', ['bodega' => 'COP', 'archivo' => $ruta])
        ->expectsOutputToContain('El archivo trae 6 productos: 2 con stock (se siguen vendiendo) y 4 sin stock.')
        ->expectsOutputToContain('No están en el sistema, no se tocan (1): PALMOLIVE LAVANDA (fila')
        ->expectsConfirmation('¿Dejar así lo que se vende en COP?', 'yes')
        ->assertSuccessful();

    // El arroz se sigue vendiendo; el refresco (sin límite) no se toca.
    expect(PreciosDeBodega::noSeVendenEn($this->cop->id))->toEqualCanonicalizing([$this->aceite->id, $this->galleta->id, $this->dulce->id]);
});
