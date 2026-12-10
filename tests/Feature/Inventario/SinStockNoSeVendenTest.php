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
 * producto => unidades] escritas en «Unidades». Devuelve dónde quedó.
 *
 * @param array<int, int> $unidades
 */
function conteoSinStock(Bodega $bodega, User $usuario, array $unidades): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'sinstock').'.xlsx';
    file_put_contents($ruta, Excel::raw(Kardex::hojaDePlantilla($bodega, $usuario), 'Xlsx'));

    $libro = IOFactory::load($ruta);
    $hoja = $libro->getActiveSheet();
    $celdas = $hoja->toArray(null, true, false, true);
    // Título => letra de la columna (los títulos van en la fila 6).
    $columna = array_flip(array_map(fn (mixed $titulo): string => is_scalar($titulo) ? (string) $titulo : '', $celdas[6]));

    foreach ($unidades as $productoId => $valor) {
        foreach ($celdas as $fila => $celda) {
            if ($fila > 6 && is_numeric($celda['A']) && (int) $celda['A'] === $productoId) {
                $hoja->setCellValue($columna['Unidades'].$fila, $valor);

                break;
            }
        }
    }

    IOFactory::createWriter($libro, 'Xlsx')->save($ruta);

    return $ruta;
}

test('con el conteo de la bodega, los que no traen stock dejan de venderse ahí; lo demás no se toca', function (): void {
    $ruta = conteoSinStock($this->cop, $this->admin, [$this->jabon->id => 30, $this->aceite->id => 0]);
    // Después del conteo entró galleta a Copán.
    Existencia::query()->create(['bodega_id' => $this->cop->id, 'producto_id' => $this->galleta->id, 'presentacion_id' => presentacion($this->galleta)->id, 'cantidad' => 5]);

    $this->artisan('inventario:sin-stock-no-se-venden', ['bodega' => 'cop', 'archivo' => $ruta])
        ->expectsOutputToContain('El archivo trae 6 productos: 1 con stock (se siguen vendiendo) y 5 sin stock.')
        ->expectsOutputToContain('1 de los que no traen stock ya no se vendían aquí.')
        ->expectsOutputToContain('hoy tienen existencia en COP: GALLETA QUE ENTRO DESPUES.')
        ->expectsOutputToContain('(stock infinito) en COP: REFRESCO SIN LIMITE.')
        ->expectsOutputToContain('Dejan de venderse en COP 2 productos:')
        ->expectsConfirmation('¿Dejarlos como que no se venden en COP?', 'yes')
        ->expectsOutputToContain('Listo: 2 productos ya no se venden en COP.')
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
        ->expectsConfirmation('¿Dejarlos como que no se venden en COP?', 'no')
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
