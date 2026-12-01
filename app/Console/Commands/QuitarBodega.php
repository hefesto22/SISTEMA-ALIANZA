<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Existencia;
use App\Models\Ruta;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Quita una bodega que ya no se usa (2026-12-01, pedido del cliente: en
 * alianza y en hosana solo quedan Copán, Ocotepeque y Santa Bárbara; se
 * quita Lucerna). Solo si nunca tuvo operación (pedidos, facturas, compras,
 * manifiestos, cargas, devoluciones, órdenes de cambio, kárdex) ni
 * existencias; si tuvo, se desactiva en Administración → Bodegas.
 *
 * Borra sus rutas. Sus usuarios y sus clientes pasan a otra bodega
 * (--pasar-a=OCO) o, los usuarios, se desactivan (--desactivar-usuarios).
 * Enseña qué va a hacer y pregunta antes.
 *
 *   php artisan bodegas:quitar LUC --pasar-a=OCO
 *   php artisan bodegas:quitar LUC --desactivar-usuarios
 */
class QuitarBodega extends Command
{
    /** La operación que no deja quitarla: tabla => qué es. */
    private const OPERACION = [
        'pedidos'                => 'pedidos',
        'facturas'               => 'facturas',
        'compras'                => 'compras',
        'manifiestos'            => 'manifiestos',
        'cargas'                 => 'cargas',
        'devoluciones'           => 'devoluciones',
        'reposiciones'           => 'órdenes de cambio',
        'movimientos_inventario' => 'renglones del kárdex',
    ];

    protected $signature = 'bodegas:quitar
                            {codigo : El código de la bodega (LUC)}
                            {--pasar-a= : El código de la bodega a la que pasan sus usuarios y clientes}
                            {--desactivar-usuarios : Sus usuarios quedan desactivados y sin bodega}
                            {--force : No pregunta}';

    protected $description = 'Quita una bodega sin operación: borra sus rutas y pasa (o desactiva) sus usuarios y sus clientes.';

    public function handle(): int
    {
        $codigo = $this->argument('codigo');
        $bodega = is_string($codigo) ? Bodega::query()->where('codigo', mb_strtoupper(trim($codigo)))->first() : null;

        if ($bodega === null) {
            $this->error('No existe esa bodega.');

            return self::FAILURE;
        }

        $tuvo = [];

        foreach (self::OPERACION as $tabla => $que) {
            $cuantos = DB::table($tabla)->where('bodega_id', $bodega->id)->count();

            if ($cuantos > 0) {
                $tuvo[] = number_format($cuantos).' '.$que;
            }
        }

        $conExistencia = Existencia::query()->where('bodega_id', $bodega->id)->where('cantidad', '!=', 0)->count();

        if ($conExistencia > 0) {
            $tuvo[] = number_format($conExistencia).' existencias';
        }

        if ($tuvo !== []) {
            $this->error("{$bodega->codigo} tiene operación (".implode(', ', $tuvo).'): no se puede quitar. Desactívela en Administración → Bodegas.');

            return self::FAILURE;
        }

        $pasarA = $this->option('pasar-a');
        $destino = null;

        if (is_string($pasarA) && trim($pasarA) !== '') {
            $destino = Bodega::query()->where('codigo', mb_strtoupper(trim($pasarA)))->whereKeyNot($bodega->id)->first();

            if ($destino === null) {
                $this->error("No existe la bodega {$pasarA} (a la que pasan los usuarios y los clientes).");

                return self::FAILURE;
            }
        }

        $desactivar = (bool) $this->option('desactivar-usuarios');
        $usuarios = User::query()->where('bodega_id', $bodega->id)->orderBy('codigo')->get();
        $clientes = Cliente::query()->where('bodega_id', $bodega->id)->count();
        $rutas = Ruta::query()->where('bodega_id', $bodega->id)->orderBy('numero')->get();
        $nombres = $usuarios->map(fn (User $u): string => trim("{$u->codigo} {$u->name}"))->implode(', ');

        if ($usuarios->isNotEmpty() && $destino === null && ! $desactivar) {
            $this->error("{$bodega->codigo} tiene ".$usuarios->count().' usuario(s) ('.$nombres.'): diga a qué bodega pasan (--pasar-a=OCO) o desactívelos (--desactivar-usuarios).');

            return self::FAILURE;
        }

        if ($clientes > 0 && $destino === null) {
            $this->error("{$bodega->codigo} tiene ".number_format($clientes).' cliente(s): diga a qué bodega pasan (--pasar-a=OCO).');

            return self::FAILURE;
        }

        $this->line("Se quita {$bodega->codigo} · {$bodega->nombre}.");
        $this->line($rutas->isEmpty() ? 'No tiene rutas.' : 'Se borran sus rutas: '.$rutas->map(fn (Ruta $r): string => "{$r->codigo()} {$r->nombre}")->implode(', ').'.');

        if ($usuarios->isNotEmpty()) {
            $this->line('Usuarios: '.$nombres.($desactivar ? ' → desactivados, sin bodega.' : " → pasan a {$destino?->codigo}."));
        }

        if ($clientes > 0) {
            $this->line(number_format($clientes)." clientes → pasan a {$destino?->codigo}.");
        }

        if (! $this->option('force') && ! $this->confirm("¿Quitar la bodega {$bodega->codigo}? No se puede deshacer.", false)) {
            $this->info('No se quitó nada.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($bodega, $destino, $desactivar, $rutas): void {
            foreach ($rutas as $ruta) {
                $ruta->delete();
            }

            $usuarios = User::query()->where('bodega_id', $bodega->id);

            if ($desactivar) {
                $usuarios->update(['is_active' => false, 'bodega_id' => null]);
            } elseif ($destino !== null) {
                $usuarios->update(['bodega_id' => $destino->id]);
            }

            if ($destino !== null) {
                Cliente::query()->where('bodega_id', $bodega->id)->update(['bodega_id' => $destino->id]);
            }

            $bodega->delete();
        });

        $this->info("✓ Bodega {$bodega->codigo} quitada.");

        return self::SUCCESS;
    }
}
