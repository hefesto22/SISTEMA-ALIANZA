<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Comisiones\GrupoDeInicio;
use App\Models\ComisionGrupo;
use Illuminate\Console\Command;

/**
 * Deja un solo grupo de comisión para arrancar (2026-12-17, alianza y
 * hosana): COMISIÓN DE INICIO DEL SISTEMA con todos los productos en todas
 * las bodegas; los demás grupos se borran (o se apagan, si ya se pagaron).
 * Enseña qué va a hacer y pregunta.
 *
 *   sudo -u app_x php artisan comisiones:grupo-de-inicio
 */
class GrupoDeInicioCommand extends Command
{
    protected $signature = 'comisiones:grupo-de-inicio {--force : No pregunta}';

    protected $description = 'Deja un solo grupo de comisión (COMISIÓN DE INICIO DEL SISTEMA) con todos los productos en todas las bodegas y quita los demás.';

    public function handle(): int
    {
        $plan = GrupoDeInicio::revisar();

        $this->line(GrupoDeInicio::NOMBRE.': '.$plan['escala'].($plan['grupo'] === null ? ' (se crea).' : ' (ya existe: conserva su escala).'));
        $this->line('Entran todos los productos ('.number_format($plan['productos']).') en las '.$plan['bodegas'].' bodegas: todo lo que se vende paga con esta escala.');

        if ($plan['borrar'] !== []) {
            $this->warn('Se borran, con sus productos y sus montos por bodega'.($plan['metas'] > 0 ? " (y {$plan['metas']} metas por vendedor)" : '').': '.self::nombres($plan['borrar']).'.');
        }

        if ($plan['apagar'] !== []) {
            $this->warn('Ya se pagaron en un cierre y no se pueden borrar; se apagan y se quedan sin productos: '.self::nombres($plan['apagar']).'.');
        }

        if (! $this->option('force') && ! $this->confirm('¿Dejar solo este grupo de comisión?', false)) {
            $this->info('No se cambió nada.');

            return self::SUCCESS;
        }

        $hecho = GrupoDeInicio::aplicar($plan);

        $this->info("Listo: {$hecho['grupo']->nombre} con ".number_format($hecho['productos'])." productos en todas las bodegas; {$hecho['borrados']} grupos borrados y {$hecho['apagados']} apagados.");

        return self::SUCCESS;
    }

    /**
     * @param list<ComisionGrupo> $grupos
     */
    private static function nombres(array $grupos): string
    {
        return implode(', ', array_map(fn (ComisionGrupo $g): string => $g->nombre, $grupos));
    }
}
