<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Inventario\StockInfinitoActivos;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * En cada bodega, los productos activos que se venden ahí quedan con stock
 * infinito en esa bodega (2026-12-17, para arrancar). Enseña qué va a hacer
 * en cada una y pregunta. Lo pone a nombre del primer super admin o
 * administrador activo.
 *
 *   sudo -u app_x php artisan inventario:stock-infinito-activos
 */
class StockInfinitoActivosCommand extends Command
{
    protected $signature = 'inventario:stock-infinito-activos {--force : No pregunta}';

    protected $description = 'En cada bodega, los productos activos que se venden ahí quedan con stock infinito en esa bodega.';

    public function handle(): int
    {
        $usuario = User::query()->where('is_active', true)->orderBy('id')->get()->first(fn (User $u): bool => $u->veTodasLasBodegas());

        if (! $usuario instanceof User) {
            $this->error('Hace falta un usuario activo de administración o super admin: queda a su nombre.');

            return self::FAILURE;
        }

        $plan = StockInfinitoActivos::revisar();
        $cambia = false;

        foreach ($plan as ['bodega' => $bodega, 'activos' => $activos, 'yaTienen' => $yaTienen, 'ponen' => $ponen]) {
            $cambia = $cambia || $ponen > 0 || $bodega->stock_infinito;

            $this->line("{$bodega->nombre}: ".number_format($activos).' productos activos que se venden ahí; se les pone a '.number_format($ponen)
                .($yaTienen > 0 ? ' ('.number_format($yaTienen).' ya lo tenían)' : '')
                .($bodega->stock_infinito ? '. La bodega entera ya tenía stock infinito: desde ahora es de cada producto.' : '.'));
        }

        if (! $cambia) {
            $this->info('No hay nada que cambiar.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('¿Poner el stock infinito a los productos activos de cada bodega?', false)) {
            $this->info('No se cambió nada.');

            return self::SUCCESS;
        }

        $puestos = StockInfinitoActivos::aplicar($plan, $usuario);

        $this->info('Listo: '.number_format($puestos).' productos con stock infinito entre todas las bodegas. Se vende sin límite y las ventas no mueven la existencia; el encargado se lo quita a cada uno en Productos y existencias al cargar su inventario.');

        return self::SUCCESS;
    }
}
