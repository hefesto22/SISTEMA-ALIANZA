<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\SinStockNoSeVenden;
use App\Models\Bodega;
use Illuminate\Console\Command;

/**
 * Con el conteo de una bodega (la plantilla del Kárdex, llenada), deja como
 * que no se venden en ella los productos que no traen stock (2026-12-10,
 * pedido del cliente: los conteos de Santa Rosa de Copán de alianza y de
 * hosana). No toca cantidades ni precios. Enseña qué va a hacer y pregunta.
 *
 *   php artisan inventario:sin-stock-no-se-venden COP database/seeders/data/conteos/alianza-conteo-cop-2026-12-01.xlsx
 */
class SinStockNoSeVendenCommand extends Command
{
    /** Cuántos nombres se enseñan antes de "y N más". */
    private const MUESTRA = 25;

    protected $signature = 'inventario:sin-stock-no-se-venden
                            {bodega : El código de la bodega (COP)}
                            {archivo : El conteo de esa bodega en Excel (la plantilla del Kárdex, llenada)}
                            {--force : No pregunta}';

    protected $description = 'Con el conteo de una bodega, deja como que no se venden en ella los productos que no traen stock.';

    public function handle(): int
    {
        $codigo = $this->argument('bodega');
        $bodega = is_string($codigo) ? Bodega::query()->where('codigo', mb_strtoupper(trim($codigo)))->first() : null;
        $archivo = $this->argument('archivo');

        if ($bodega === null) {
            $this->error('No existe esa bodega.');

            return self::FAILURE;
        }

        if (! is_string($archivo) || ! is_file($archivo)) {
            $this->error('No existe el archivo '.(is_string($archivo) ? $archivo : '').'.');

            return self::FAILURE;
        }

        try {
            $r = SinStockNoSeVenden::revisar($archivo, $bodega);
        } catch (ReglaNegocioException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line("Bodega {$bodega->codigo} · {$bodega->nombre}. El archivo trae ".number_format($r['archivo']).' productos: '
            .number_format($r['conStock']).' con stock (se siguen vendiendo) y '.number_format($r['sinStock']).' sin stock.');

        if ($r['yaNoSeVendian'] > 0) {
            $this->line(number_format($r['yaNoSeVendian']).' de los que no traen stock ya no se vendían aquí.');
        }

        if ($r['conExistencia'] !== []) {
            $this->warn('No se tocan, porque hoy tienen existencia en '.$bodega->codigo.': '.implode(', ', $r['conExistencia']).'.');
        }

        if ($r['fuera'] !== []) {
            $this->warn('No están en el sistema (sin ID ni código), no se tocan: '.implode(', ', $r['fuera']).'.');
        }

        if ($r['sinLimite'] !== []) {
            $this->warn('No se tocan, porque se venden sin límite (stock infinito) en '.$bodega->codigo.': '.implode(', ', $r['sinLimite']).'.');
        }

        if ($bodega->stock_infinito) {
            $this->warn("Ojo: la bodega {$bodega->codigo} entera tiene stock infinito.");
        }

        if ($r['dejan'] === []) {
            $this->info('No hay nada que cambiar.');

            return self::SUCCESS;
        }

        $this->line('Dejan de venderse en '.$bodega->codigo.' '.number_format(count($r['dejan'])).' productos:');

        foreach (array_slice($r['nombres'], 0, self::MUESTRA) as $nombre) {
            $this->line('  · '.$nombre);
        }

        if (count($r['nombres']) > self::MUESTRA) {
            $this->line('  … y '.number_format(count($r['nombres']) - self::MUESTRA).' más.');
        }

        if (! $this->option('force') && ! $this->confirm('¿Dejarlos como que no se venden en '.$bodega->codigo.'?', false)) {
            $this->info('No se cambió nada.');

            return self::SUCCESS;
        }

        $cambiaron = SinStockNoSeVenden::aplicar($bodega, $r['dejan']);

        $this->info("Listo: {$cambiaron} productos ya no se venden en {$bodega->codigo}. Se vuelven a vender en Productos y precios («Se vende», con la bodega escogida).");

        return self::SUCCESS;
    }
}
