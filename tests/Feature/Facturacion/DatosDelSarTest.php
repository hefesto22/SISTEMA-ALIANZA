<?php

declare(strict_types=1);

use App\Models\Bodega;
use App\Models\Cai;
use App\Models\DatosFiscales;
use Database\Seeders\FacturacionPruebaSeeder;

/**
 * facturacion:datos-sar (2026-12-17, las solicitudes SAR-927): los datos
 * fiscales y el CAI del SAR. Un mismo CAI lleva la factura (01) y la nota de
 * crédito (06) de cada establecimiento. Lo pendiente no se carga y el CAI de
 * prueba sigue mientras alguna bodega no tenga el suyo.
 */
beforeEach(function (): void {
    $this->cop = Bodega::factory()->create(['codigo' => 'COP', 'nombre' => 'SANTA ROSA DE COPAN']);
    $this->oco = Bodega::factory()->create(['codigo' => 'OCO', 'nombre' => 'OCOTEPEQUE']);
    $this->seed(FacturacionPruebaSeeder::class);
});

/**
 * Como database/seeders/data/fiscal/*.json, con un establecimiento por bodega.
 *
 * @param array<string, mixed> $establecimientos establecimiento => bodegas ("todas", códigos o null)
 */
function datosDelSar(array $establecimientos): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'sar').'.json';
    $lista = [];
    $n = 0;

    foreach ($establecimientos as $establecimiento => $bodegas) {
        $lista[] = [
            'establecimiento' => (string) $establecimiento,
            'punto_emision'   => '001',
            'bodegas'         => $bodegas,
            'documentos'      => ['01' => [1555001 + $n, 1615000 + $n], '06' => [11001, 16000]],
        ];
        $n += 100000;
    }

    file_put_contents($ruta, json_encode([
        'datos_fiscales' => [
            'razon_social'     => 'Distribuidora Prueba S. de R.L.',
            'nombre_comercial' => 'Distribuidora Prueba',
            'rtn'              => '04019015749280',
            'direccion'        => 'Colonia Villa Belén, Santa Rosa de Copán',
            'telefono'         => '9540-7976',
            'correo'           => 'prueba@gmail.com',
        ],
        'cai'              => '61b0ef-ebc43a-f590e0-63be03-090958-cd',
        'fecha_limite'     => today()->addYear()->format('Y-m-d'),
        'establecimientos' => $lista,
    ], JSON_THROW_ON_ERROR));

    return $ruta;
}

test('carga los datos fiscales y el CAI de Copán; Ocotepeque, pendiente, sigue con el de prueba', function (): void {
    $ruta = datosDelSar(['001' => ['COP'], '000' => null]);

    $this->artisan('facturacion:datos-sar', ['archivo' => $ruta])
        ->expectsOutputToContain('Datos fiscales: Distribuidora Prueba S. de R.L. · RTN 04019015749280')
        ->expectsOutputToContain('Factura 001-001-01-01555001 al 001-001-01-01615000 (60,000) · SANTA ROSA DE COPAN')
        ->expectsOutputToContain('Nota de crédito 001-001-06-00011001 al 001-001-06-00016000 (5,000) · SANTA ROSA DE COPAN')
        ->expectsOutputToContain('Pendientes, no se cargan (falta decir qué bodega): establecimiento 000-001.')
        ->expectsOutputToContain('Sin CAI del SAR de factura: OCOTEPEQUE.')
        ->expectsConfirmation('¿Guardar los datos fiscales y los CAI del SAR?', 'yes')
        ->expectsOutputToContain('Listo: datos fiscales guardados, 2 rangos del CAI cargados y 0 CAI de prueba apagados.')
        ->assertSuccessful();

    $fiscales = DatosFiscales::actual();

    expect($fiscales->razon_social)->toBe('DISTRIBUIDORA PRUEBA S. DE R.L.')
        ->and($fiscales->rtn)->toBe('04019015749280')
        ->and($fiscales->correo)->toBe('prueba@gmail.com')
        // El mismo CAI, dos documentos.
        ->and(Cai::query()->where('cai', '61B0EF-EBC43A-F590E0-63BE03-090958-CD')->count())->toBe(2)
        ->and(Cai::paraBodega($this->cop->id)?->numero(1555001))->toBe('001-001-01-01555001')
        ->and(Cai::paraBodega($this->cop->id, tipo: Cai::NOTA_CREDITO)?->numero(11001))->toBe('001-001-06-00011001')
        // Ocotepeque sigue con el de prueba (global).
        ->and(Cai::paraBodega($this->oco->id)?->cai)->toBe(Cai::PRUEBA);

    // Otra vez: ya estaban, no se repiten.
    $this->artisan('facturacion:datos-sar', ['archivo' => $ruta, '--force' => true])
        ->expectsOutputToContain('Ya estaban (no se tocan):')
        ->assertSuccessful();

    expect(Cai::query()->where('cai', '61B0EF-EBC43A-F590E0-63BE03-090958-CD')->count())->toBe(2);
});

test('cuando todas las bodegas tienen su CAI del SAR, los de prueba se apagan', function (): void {
    $this->artisan('facturacion:datos-sar', ['archivo' => datosDelSar(['001' => ['COP'], '000' => ['OCO']]), '--force' => true])
        ->expectsOutputToContain('Se apagan los CAI de prueba:')
        ->assertSuccessful();

    expect(Cai::query()->whereIn('cai', Cai::DE_PRUEBA)->where('activo', true)->exists())->toBeFalse()
        ->and(Cai::paraBodega($this->oco->id)?->numero(1655001))->toBe('000-001-01-01655001');
});

test('lo que no cuadra no se carga', function (): void {
    $sinBodega = datosDelSar(['001' => ['XYZ']]);

    $this->artisan('facturacion:datos-sar', ['archivo' => $sinBodega])
        ->expectsOutputToContain('No existe la bodega XYZ')
        ->assertFailed();

    $this->artisan('facturacion:datos-sar', ['archivo' => datosDelSar(['000' => null])])
        ->expectsOutputToContain('no trae ningún rango')
        ->assertFailed();

    $this->artisan('facturacion:datos-sar', ['archivo' => '/no/existe.json'])
        ->expectsOutputToContain('No existe el archivo')
        ->assertFailed();

    expect(Cai::query()->whereNotIn('cai', Cai::DE_PRUEBA)->exists())->toBeFalse();
});
