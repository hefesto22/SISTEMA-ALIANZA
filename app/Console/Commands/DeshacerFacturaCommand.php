<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Facturacion\DeshacerFactura;
use App\Models\Factura;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * php artisan facturas:deshacer 1555003: borra la factura como si no se
 * hubiera impreso, deja libre su número y el pedido vuelve a Pendiente
 * (DeshacerFactura). Solo la última del CAI y si el papel no se entregó.
 */
class DeshacerFacturaCommand extends Command
{
    protected $signature = 'facturas:deshacer {numero : El número completo o el correlativo (1555003)} {--force : No pregunta}';

    protected $description = 'Borra una factura que no debió imprimirse: su número queda libre y el pedido vuelve a Pendiente';

    public function handle(DeshacerFactura $deshacer): int
    {
        $argumento = $this->argument('numero');
        $numero = is_string($argumento) ? trim($argumento) : '';
        $facturas = Factura::query()
            ->where('numero', $numero)
            ->when(ctype_digit($numero), fn (Builder $q): Builder => $q->orWhere('correlativo', (int) $numero))
            ->with('pedido')
            ->get();

        if ($facturas->count() !== 1) {
            $this->error($facturas->isEmpty() ? "No hay ninguna factura {$numero}." : "Hay {$facturas->count()} facturas con {$numero}: use el número completo.");

            return self::FAILURE;
        }

        $factura = $facturas->sole();
        $this->line("Factura {$factura->numero} · {$factura->cliente_nombre} · L ".number_format((float) $factura->total, 2).' · pedido '.$factura->pedido->numero);

        if (! $this->option('force') && ! $this->confirm('¿Borrarla, dejar libre su número y regresar el pedido a Pendiente?', false)) {
            return self::SUCCESS;
        }

        try {
            $pedido = $deshacer->ejecutar($factura);
        } catch (ReglaNegocioException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Listo: la {$factura->numero} se borró, su número queda libre y el pedido {$pedido->numero} está Pendiente.");

        return self::SUCCESS;
    }
}
