<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Precios\CostoCero;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Para arrancar (2026-12-18): todos los productos con costo 0 y solo su
 * precio de venta, fijo (CostoCero), en los de base y en los de cada
 * bodega. Enseña cuánto falta y pregunta. Queda en el historial de precios
 * a nombre del primer super admin o administrador activo.
 *
 *   sudo -u app_x php artisan precios:costo-cero
 */
class CostoCeroCommand extends Command
{
    protected $signature = 'precios:costo-cero {--force : No pregunta}';

    protected $description = 'Todos los productos con costo 0 y solo su precio de venta, fijo (para arrancar).';

    public function handle(CostoCero $costoCero): int
    {
        $usuario = User::query()->where('is_active', true)->orderBy('id')->get()->first(fn (User $u): bool => $u->veTodasLasBodegas());

        if (! $usuario instanceof User) {
            $this->error('Hace falta un usuario activo de administración o super admin: queda a su nombre.');

            return self::FAILURE;
        }

        ['productos' => $productos, 'base' => $base, 'bodegas' => $bodegas] = CostoCero::revisar();

        if ($productos === 0) {
            $this->info('No hay nada que cambiar: todos ya tienen costo 0 y precio fijo.');

            return self::SUCCESS;
        }

        $this->line(number_format($productos).' productos con costo o sin precio fijo: '.number_format($base).' presentaciones en los precios de base y '.number_format($bodegas).' en los de las bodegas.');
        $this->line('Quedan con costo 0 y su precio de venta de hoy, fijo. El precio no cambia; queda en el historial de precios.');

        if (! $this->option('force') && ! $this->confirm('¿Dejar todos con costo 0 y solo el precio de venta fijo?', false)) {
            $this->info('No se cambió nada.');

            return self::SUCCESS;
        }

        ['cambiados' => $cambiados, 'errores' => $errores] = $costoCero->aplicar($usuario);

        foreach ($errores as $codigo => $error) {
            $this->warn("{$codigo}: {$error}");
        }

        $this->info('Listo: '.number_format($cambiados).' productos con costo 0 y precio fijo.'.($errores === [] ? '' : ' '.count($errores).' no se pudieron (arriba dice por qué).'));

        return self::SUCCESS;
    }
}
