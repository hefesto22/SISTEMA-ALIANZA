<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Usuarios\UsuariosDeBodega;
use Illuminate\Console\Command;

/**
 * Deja los usuarios de una bodega como dice la lista del cliente
 * (2026-12-16, Santa Rosa de Copán de alianza y de hosana): crea o pone al
 * día a los de la lista y borra a los de esa bodega que no vienen.
 * Enseña qué va a hacer y pregunta. Los nuevos entran con la contraseña de
 * PERSONAL_PASSWORD (si no se da, una al azar: se pone en Usuarios).
 *
 *   sudo -u app_x env PERSONAL_PASSWORD='…' php artisan usuarios:de-bodega database/seeders/data/usuarios/alianza-cop.json
 */
class UsuariosDeBodegaCommand extends Command
{
    protected $signature = 'usuarios:de-bodega
                            {archivo : La lista en JSON (database/seeders/data/usuarios/…)}
                            {--force : No pregunta}';

    protected $description = 'Deja los usuarios de una bodega como dice la lista: crea o pone al día a los de la lista y borra a los que no vienen.';

    public function handle(): int
    {
        $archivo = $this->argument('archivo');

        try {
            $plan = UsuariosDeBodega::revisar(is_string($archivo) ? $archivo : '');
        } catch (ReglaNegocioException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $bodega = $plan['bodega'];
        $this->line("Bodega {$bodega->codigo} · {$bodega->nombre}.");

        foreach ($plan['avisos'] as $aviso) {
            $this->warn($aviso);
        }

        if ($plan['crear'] !== []) {
            $this->line('Se crean:');

            foreach ($plan['crear'] as $persona) {
                $this->line("  · {$persona['codigo']} ".mb_strtoupper($persona['nombre']).' — '.UsuariosDeBodega::cargo($persona));
            }
        }

        if ($plan['actualizar'] !== []) {
            $this->line('Ya existen (quedan activos, con su cargo y su bodega; conservan su contraseña):');

            foreach ($plan['actualizar'] as ['usuario' => $usuario, 'persona' => $persona]) {
                $this->line("  · {$usuario->codigo} ".mb_strtoupper($persona['nombre']).' — '.UsuariosDeBodega::cargo($persona).($usuario->trashed() ? ' (estaba borrado)' : ''));
            }
        }

        if ($plan['borrar'] !== []) {
            $this->warn("Se borran (son de {$bodega->codigo} y no vienen en la lista; salen de sus rutas):");

            foreach ($plan['borrar'] as $usuario) {
                $this->warn("  · {$usuario->codigo} {$usuario->name}");
            }
        }

        $clave = getenv('PERSONAL_PASSWORD');
        $clave = is_string($clave) ? $clave : '';

        if ($plan['crear'] !== [] && $clave === '') {
            $this->warn('Sin PERSONAL_PASSWORD: los nuevos quedan con una contraseña al azar; póngasela en Usuarios.');
        }

        if (! $this->option('force') && ! $this->confirm('¿Dejar así los usuarios de '.$bodega->codigo.'?', false)) {
            $this->info('No se cambió nada.');

            return self::SUCCESS;
        }

        $hecho = UsuariosDeBodega::aplicar($plan, $clave);

        $this->info('Listo: '.count($hecho['creados']).' creados, '.$hecho['actualizados'].' al día y '.$hecho['borrados'].' borrados. Entran con su código (ej. '.($hecho['creados'][0] ?? 'HO04').'); las rutas se ponen en Rutas.');

        return self::SUCCESS;
    }
}
