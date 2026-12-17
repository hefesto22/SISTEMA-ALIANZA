<?php

declare(strict_types=1);

use App\Domain\Comisiones\Escala;
use App\Domain\Comisiones\GrupoDeInicio;
use App\Domain\Comisiones\GuardarProductosDelGrupo;
use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\ComisionEscalaBodega;
use App\Models\ComisionGrupo;
use App\Models\ComisionGrupoProducto;
use App\Models\ComisionMeta;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * comisiones:grupo-de-inicio (2026-12-17, alianza y hosana): un solo grupo
 * para arrancar, COMISIÓN DE INICIO DEL SISTEMA, con todos los productos en
 * todas las bodegas. Los demás se borran; el que ya se pagó se apaga.
 */
beforeEach(function (): void {
    $this->cop = Bodega::factory()->create(['codigo' => 'COP']);
    $this->oco = Bodega::factory()->create(['codigo' => 'OCO']);
    $this->productos = Producto::factory()->count(3)->create();

    $this->vendedor = User::factory()->create(['bodega_id' => $this->cop->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    $escala = Escala::de([['desde' => 0.0, 'porcentaje' => 2.0]])->paraGuardar();

    // LIMPIEZA: con un producto en Copán, montos de Copán y la meta de un vendedor.
    $this->limpieza = ComisionGrupo::query()->create(['nombre' => 'LIMPIEZA', 'escalones' => $escala, 'activo' => true]);
    GuardarProductosDelGrupo::agregarLibres($this->limpieza, $this->cop->id, [$this->productos[0]->id]);
    ComisionEscalaBodega::query()->create(['comision_grupo_id' => $this->limpieza->id, 'bodega_id' => $this->cop->id, 'escalones' => $escala]);
    ComisionMeta::query()->create(['comision_grupo_id' => $this->limpieza->id, 'vendedor_id' => $this->vendedor->id, 'escalones' => $escala]);

    // BEBIDAS: ya se pagó en el cierre de noviembre.
    $this->bebidas = ComisionGrupo::query()->create(['nombre' => 'BEBIDAS', 'escalones' => $escala, 'activo' => true]);
    GuardarProductosDelGrupo::agregarLibres($this->bebidas, $this->oco->id, [$this->productos[1]->id]);
    $periodo = DB::table('comision_periodos')->insertGetId([
        'desde' => '2026-11-01', 'hasta' => '2026-11-30', 'frecuencia' => 'mensual', 'cerrado_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('comision_liquidaciones')->insert([
        'comision_periodo_id' => $periodo, 'vendedor_id' => $this->vendedor->id, 'comision_grupo_id' => $this->bebidas->id, 'grupo' => 'BEBIDAS',
        'venta'               => 100, 'base' => 100, 'porcentaje' => 2, 'comision' => 2, 'escalones' => '[]', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

test('deja un solo grupo con todos los productos en todas las bodegas; los demás se borran o, si ya se pagaron, se apagan', function (): void {
    $productos = Producto::query()->count();
    $bodegas = Bodega::query()->count();

    $this->artisan('comisiones:grupo-de-inicio')
        ->expectsOutputToContain('COMISIÓN DE INICIO DEL SISTEMA: '.Escala::de(GrupoDeInicio::ESCALONES)->texto().' (se crea).')
        ->expectsOutputToContain("Entran todos los productos ({$productos}) en las {$bodegas} bodegas")
        ->expectsOutputToContain('Se borran, con sus productos y sus montos por bodega (y 1 metas por vendedor): LIMPIEZA.')
        ->expectsOutputToContain('se apagan y se quedan sin productos: BEBIDAS.')
        ->expectsConfirmation('¿Dejar solo este grupo de comisión?', 'yes')
        ->expectsOutputToContain("Listo: COMISIÓN DE INICIO DEL SISTEMA con {$productos} productos en todas las bodegas; 1 grupos borrados y 1 apagados.")
        ->assertSuccessful();

    $inicio = ComisionGrupo::query()->where('nombre', GrupoDeInicio::NOMBRE)->sole();

    expect($inicio->activo)->toBeTrue()
        ->and($inicio->escala()->texto())->toBe(Escala::de(GrupoDeInicio::ESCALONES)->texto())
        // Cada producto, en cada bodega, en el grupo de inicio.
        ->and(ComisionGrupoProducto::query()->count())->toBe($productos * $bodegas)
        ->and(ComisionGrupoProducto::query()->where('comision_grupo_id', $inicio->id)->count())->toBe($productos * $bodegas)
        ->and(ComisionGrupo::query()->find($this->limpieza->id))->toBeNull()
        ->and(ComisionMeta::query()->count())->toBe(0)
        ->and(ComisionEscalaBodega::query()->count())->toBe(0)
        ->and($this->bebidas->fresh()?->activo)->toBeFalse();

    // Otra vez: ya existe, no hay nada que borrar ni productos repetidos.
    $this->artisan('comisiones:grupo-de-inicio', ['--force' => true])
        ->expectsOutputToContain('(ya existe: conserva su escala).')
        ->assertSuccessful();

    expect(ComisionGrupoProducto::query()->count())->toBe($productos * $bodegas);
});

test('si dice que no, no cambia nada', function (): void {
    $this->artisan('comisiones:grupo-de-inicio')
        ->expectsConfirmation('¿Dejar solo este grupo de comisión?', 'no')
        ->expectsOutputToContain('No se cambió nada.')
        ->assertSuccessful();

    expect(ComisionGrupo::query()->count())->toBe(2)
        ->and(ComisionGrupoProducto::query()->count())->toBe(2);
});
