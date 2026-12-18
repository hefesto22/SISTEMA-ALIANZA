<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Le cambia el código a un usuario (2026-12-17: para que cada quien tenga el
 * mismo código en alianza y en hosana; en alianza Mayra pasa de HO56 a HO55
 * y el Facturador Copán de HO55 a HO66). El correo interno (hoNN@…) sigue al
 * código; uno escrito a mano no se toca. Conserva la contraseña, sus pedidos
 * y sus rutas: solo entra con el código nuevo.
 *
 *   sudo -u app_x php artisan usuarios:cambiar-codigo HO55 HO66
 */
class CambiarCodigoUsuarioCommand extends Command
{
    protected $signature = 'usuarios:cambiar-codigo
                            {de : El código que tiene ahora}
                            {a : El código nuevo}
                            {--force : No pregunta}';

    protected $description = 'Le cambia el código (y el correo interno) a un usuario: entra con el código nuevo y la misma contraseña.';

    public function handle(): int
    {
        $de = $this->argument('de');
        $a = $this->argument('a');
        $de = mb_strtoupper(trim(is_string($de) ? $de : ''));
        $a = mb_strtoupper(trim(is_string($a) ? $a : ''));

        if (preg_match('/^[A-Z0-9]+$/', $de) !== 1 || preg_match('/^[A-Z0-9]+$/', $a) !== 1) {
            $this->error('Los códigos van en letras y números, sin espacios (ej. HO55).');

            return self::FAILURE;
        }

        if ($de === $a) {
            $this->error('El código nuevo es el mismo que el de ahora.');

            return self::FAILURE;
        }

        $usuario = User::withTrashed()->where('codigo', $de)->first();

        if ($usuario === null) {
            $this->error("No hay ningún usuario con el código {$de}.");

            return self::FAILURE;
        }

        $correoNuevo = mb_strtolower($a).'@'.User::DOMINIO_INTERNO;
        $ocupado = User::withTrashed()->where('codigo', $a)->first()
            ?? User::withTrashed()->where('email', $correoNuevo)->first();

        if ($ocupado !== null) {
            $this->error("El código {$a} ya es de {$ocupado->name}".($ocupado->trashed() ? ' (borrado)' : '').': escoja otro.');

            return self::FAILURE;
        }

        $cambiaCorreo = $usuario->email === mb_strtolower($de).'@'.User::DOMINIO_INTERNO;
        $this->line("{$de} {$usuario->name} pasa a {$a}".($cambiaCorreo ? " (correo {$correoNuevo})" : '').'. Conserva su contraseña, sus pedidos y sus rutas.');

        if (! $this->option('force') && ! $this->confirm("¿Cambiarle el código a {$a}?", false)) {
            $this->info('No se cambió nada.');

            return self::SUCCESS;
        }

        $usuario->forceFill(['codigo' => $a]);

        if ($cambiaCorreo) {
            $usuario->forceFill(['email' => $correoNuevo]);
        }

        $usuario->save();

        $this->info("Listo: {$usuario->name} entra con {$a}.");

        return self::SUCCESS;
    }
}
