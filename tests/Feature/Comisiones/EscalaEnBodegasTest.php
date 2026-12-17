<?php

declare(strict_types=1);

use App\Domain\Comisiones\Escala;
use App\Domain\Comisiones\GuardarGrupoComision;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\Rol;
use App\Filament\Resources\ComisionGrupos\ComisionGrupoResource;
use App\Filament\Resources\ComisionGrupos\Pages\ManageComisionGrupos;
use App\Models\Bodega;
use App\Models\ComisionEscalaBodega;
use App\Models\ComisionGrupo;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

/**
 * Al editar un grupo de comisión, administración marca en qué bodegas se
 * aplica la escala (2026-12-17: "desde ahí, no hacer una por una"). Las
 * marcadas usan la del grupo; las demás se quedan como estaban.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->cop = Bodega::factory()->create(['codigo' => 'COP', 'nombre' => 'COPAN']);
    $this->oco = Bodega::factory()->create(['codigo' => 'OCO', 'nombre' => 'OCOTEPEQUE']);
    $this->sb = Bodega::factory()->create(['codigo' => 'SB', 'nombre' => 'SANTA BARBARA']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);

    // El grupo con 0.5 %; Santa Bárbara ya puso sus montos (1 %).
    $this->grupo = ComisionGrupo::query()->create([
        'nombre'    => 'COMISIÓN DE INICIO DEL SISTEMA',
        'escalones' => Escala::de([['desde' => 0.0, 'porcentaje' => 0.5]])->paraGuardar(),
        'activo'    => true,
    ]);
    ComisionEscalaBodega::query()->create([
        'comision_grupo_id' => $this->grupo->id,
        'bodega_id'         => $this->sb->id,
        'escalones'         => Escala::de([['desde' => 0.0, 'porcentaje' => 1.0]])->paraGuardar(),
    ]);
});

test('al editar, la escala nueva queda solo en las bodegas marcadas; las demás se quedan como estaban', function (): void {
    $this->actingAs($this->admin);

    // Salen marcadas las que usan la del grupo.
    expect(ComisionGrupoResource::bodegasConLaEscala($this->grupo))->toBe([$this->cop->id, $this->oco->id]);

    $undoRepeaterFake = Repeater::fake();

    // 2 % y 3 % desde 100,000, solo en Copán.
    Livewire::test(ManageComisionGrupos::class)
        ->callAction(TestAction::make('edit')->table($this->grupo), data: [
            'nombre'    => 'COMISIÓN DE INICIO DEL SISTEMA',
            'activo'    => true,
            'escalones' => [['desde' => '0', 'porcentaje' => 2], ['desde' => '100,000', 'porcentaje' => 3]],
            'bodegas'   => [$this->cop->id],
        ])
        ->assertHasNoActionErrors();

    $grupo = ComisionGrupo::query()->with('escalasBodega')->whereKey($this->grupo->id)->firstOrFail();

    expect($grupo->escalaEn($this->cop->id)->texto())->toBe('2% · 3% desde L. 100,000')
        // Ocotepeque usaba la del grupo y no se marcó: se queda con la de antes.
        ->and($grupo->escalaEn($this->oco->id)->texto())->toBe('0.5%')
        // Santa Bárbara conserva sus montos.
        ->and($grupo->escalaEn($this->sb->id)->texto())->toBe('1%')
        ->and(ComisionGrupoResource::bodegasConLaEscala($grupo))->toBe([$this->cop->id]);

    // Ahora en las tres: todas usan la del grupo.
    Livewire::test(ManageComisionGrupos::class)
        ->callAction(TestAction::make('edit')->table($grupo), data: [
            'nombre'    => 'COMISIÓN DE INICIO DEL SISTEMA',
            'activo'    => true,
            'escalones' => [['desde' => '0', 'porcentaje' => 2], ['desde' => '100,000', 'porcentaje' => 3]],
            'bodegas'   => [$this->cop->id, $this->oco->id, $this->sb->id],
        ])
        ->assertHasNoActionErrors();

    // Sin ninguna marcada no guarda.
    Livewire::test(ManageComisionGrupos::class)
        ->callAction(TestAction::make('edit')->table($grupo), data: [
            'nombre'    => 'COMISIÓN DE INICIO DEL SISTEMA',
            'activo'    => true,
            'escalones' => [['desde' => '0', 'porcentaje' => 5]],
            'bodegas'   => [],
        ])
        ->assertHasActionErrors(['bodegas']);

    $undoRepeaterFake();

    expect(ComisionEscalaBodega::query()->count())->toBe(0)
        ->and($grupo->fresh()?->escala()->texto())->toBe('2% · 3% desde L. 100,000');
});

test('solo administración escoge las bodegas, y al menos una', function (): void {
    $encargado = User::factory()->create(['bodega_id' => $this->cop->id]);
    $encargado->assignRole(Rol::Bodega->value);
    $datos = ['nombre' => 'X', 'activo' => true, 'escalones' => [['desde' => 0, 'porcentaje' => 1]]];
    $guardar = app(GuardarGrupoComision::class);

    expect(fn () => $guardar->ejecutar($this->grupo, [...$datos, 'bodegas' => [$this->cop->id]], $encargado))
        ->toThrow(ReglaNegocioException::class, 'Solo administración')
        ->and(fn () => $guardar->ejecutar($this->grupo, [...$datos, 'bodegas' => []], $this->admin))
        ->toThrow(ReglaNegocioException::class, 'al menos una bodega');
});
