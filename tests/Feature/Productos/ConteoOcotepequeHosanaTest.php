<?php

declare(strict_types=1);

use App\Domain\Inventario\StockInfinitoEnBodega;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\User;
use Database\Seeders\BodegaSeeder;
use Database\Seeders\CatalogoHosanaSeeder;
use Database\Seeders\ConteoOcotepequeHosanaSeeder;
use Database\Seeders\DivisionPoliticaSeeder;
use Database\Seeders\SantaBarbaraHosanaSeeder;

/**
 * Los productos escritos a mano al final del conteo de Ocotepeque de hosana
 * que no están en el sistema (ConteoOcotepequeHosanaSeeder).
 */
test('los del conteo de Ocotepeque que no están se crean con costo y precio en 0, el % de su categoría y solo para OCO; correrlo otra vez no repite', function (): void {
    $this->seed([DivisionPoliticaSeeder::class, BodegaSeeder::class, CatalogoHosanaSeeder::class, SantaBarbaraHosanaSeeder::class]);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $antes = Producto::query()->count();

    $this->seed(ConteoOcotepequeHosanaSeeder::class);
    $this->seed(ConteoOcotepequeHosanaSeeder::class);

    $oco = (int) Bodega::query()->where('codigo', 'OCO')->value('id');
    $cop = (int) Bodega::query()->where('codigo', 'COP')->value('id');
    $dove = Producto::query()->where('codigo', '64922492')->with(['presentaciones', 'categoria'])->sole();
    $sinCodigo = Producto::query()->where('codigo', 'OCO-0001')->with('categoria')->sole();
    $aluminio = (int) Producto::query()->where('codigo', 'SB-0037')->value('id');

    expect(Producto::query()->count())->toBe($antes + 39)
        // DOVE MEN AER: UN y CJ12, todo en 0, sin precio fijo, en GENERAL de Unilever.
        ->and($dove->presentaciones->pluck('contenido')->sort()->values()->all())->toBe([1, 12])
        ->and((float) $dove->presentaciones->sum('precio'))->toBe(0.0)
        ->and((float) $dove->presentaciones->sum('costo'))->toBe(0.0)
        ->and($dove->presentaciones->contains(fn (Presentacion $p): bool => $p->precio_fijo))->toBeFalse()
        ->and($dove->categoria->nombre)->toBe('GENERAL')
        // El Ultraklin que no traía código.
        ->and($sinCodigo->categoria->nombre)->toBe('DETERGENTES')
        ->and(PreciosDeBodega::seVende($dove->id, $oco))->toBeTrue()
        ->and(PreciosDeBodega::seVende($dove->id, $cop))->toBeFalse()
        // FAST PAPEL ALUMINIO es SB-0037: se prende en OCO.
        ->and(PreciosDeBodega::seVende($aluminio, $oco))->toBeTrue()
        ->and(StockInfinitoEnBodega::de($oco, [$dove->id, $aluminio]))->toHaveCount(2);
});
