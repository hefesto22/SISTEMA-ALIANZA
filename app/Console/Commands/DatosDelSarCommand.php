<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Facturacion\DatosDelSar;
use App\Models\Bodega;
use App\Models\Cai;
use App\Models\DatosFiscales;
use Illuminate\Console\Command;

/**
 * Carga los datos fiscales y el CAI del SAR (2026-12-17, las solicitudes
 * SAR-927 de alianza y de hosana). Enseña qué va a hacer y pregunta.
 *
 *   sudo -u app_x php artisan facturacion:datos-sar database/seeders/data/fiscal/hosana.json
 */
class DatosDelSarCommand extends Command
{
    protected $signature = 'facturacion:datos-sar
                            {archivo : Los datos en JSON (database/seeders/data/fiscal/…)}
                            {--force : No pregunta}';

    protected $description = 'Carga los datos fiscales y los rangos del CAI que autorizó el SAR (factura y nota de crédito).';

    public function handle(): int
    {
        $archivo = $this->argument('archivo');

        try {
            $plan = DatosDelSar::revisar(is_string($archivo) ? $archivo : '');
        } catch (ReglaNegocioException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $f = $plan['fiscales'];
        $antes = DatosFiscales::actual();

        $this->line("Datos fiscales: {$f['razon_social']} · RTN {$f['rtn']}");
        $this->line("  Nombre comercial: {$f['nombre_comercial']}");
        $this->line("  Domicilio: {$f['direccion']}");
        $this->line("  Teléfono: {$f['telefono']} · Correo: {$f['correo']}");

        if (filled($antes->razon_social) && ($antes->razon_social !== mb_strtoupper($f['razon_social']) || $antes->rtn !== $f['rtn'])) {
            $this->warn("  (antes: {$antes->razon_social} · RTN {$antes->rtn})");
        }

        $this->line("CAI {$plan['cai']} · fecha límite de emisión ".$plan['fecha_limite']->format('d/m/Y'));

        foreach (['crear' => 'Se cargan:', 'ya' => 'Ya estaban (no se tocan):'] as $clave => $titulo) {
            if ($plan[$clave] === []) {
                continue;
            }

            $this->line($titulo);

            foreach ($plan[$clave] as $d) {
                $bodegas = $d['bodegas'] === [] ? 'todas las bodegas' : implode(', ', array_map(fn (Bodega $b): string => $b->nombre, $d['bodegas']));
                $this->line('  · '.DatosDelSar::DOCUMENTOS[$d['tipo']].' '.DatosDelSar::rango($plan['cai'], $d).' ('.number_format($d['hasta'] - $d['desde'] + 1).') · '.$bodegas);
            }
        }

        if ($plan['pendientes'] !== []) {
            $this->warn('Pendientes, no se cargan (falta decir qué bodega): establecimiento '.implode(', ', $plan['pendientes']).'.');
        }

        foreach ($plan['sinCai'] as $tipo => $bodegas) {
            $this->warn('Sin CAI del SAR de '.mb_strtolower(DatosDelSar::DOCUMENTOS[$tipo]).': '.implode(', ', $bodegas).'. Siguen con el de prueba (sin valor fiscal) hasta que se cargue el suyo.');
        }

        if ($plan['apagar'] !== []) {
            $this->warn('Se apagan los CAI de prueba: '.implode(', ', array_map(fn (Cai $c): string => $c->numero($c->rango_desde), $plan['apagar'])).'.');
        }

        if ($plan['otros'] !== []) {
            $this->line('Otros CAI activos (no se tocan; revíselos en CAI y datos fiscales): '.implode(', ', array_map(fn (Cai $c): string => $c->cai.' '.$c->numero($c->rango_desde), $plan['otros'])).'.');
        }

        if (! $this->option('force') && ! $this->confirm('¿Guardar los datos fiscales y los CAI del SAR?', false)) {
            $this->info('No se cambió nada.');

            return self::SUCCESS;
        }

        $hecho = DatosDelSar::aplicar($plan);

        $this->info("Listo: datos fiscales guardados, {$hecho['creados']} rangos del CAI cargados y {$hecho['apagados']} CAI de prueba apagados. Revíselo en Administración → CAI y datos fiscales.");

        return self::SUCCESS;
    }
}
