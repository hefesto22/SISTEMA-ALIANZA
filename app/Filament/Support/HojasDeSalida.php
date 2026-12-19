<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Reportes\Sublista;
use App\Http\Controllers\ImprimirCargaController;
use App\Models\Carga;
use Closure;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;

/**
 * Las hojas de una salida (App\Domain\Cargas\Salidas) en un modal: el
 * tabulado (sublista de productos) y la sublista de facturas de lo que va,
 * la hoja de cobro y, ya liquidada, la liquidación. Las de la tarjeta de la
 * salida en Pedidos → Impreso y las de Ver liquidación.
 */
final class HojasDeSalida
{
    /**
     * @return list<array{clave: string, nombre: string, url: string, filtra: bool}>
     */
    public static function de(Carga $salida): array
    {
        $hojas = [];

        foreach (['productos', 'facturas', 'cobro', 'liquidacion'] as $clave) {
            if ($clave === 'liquidacion' && $salida->enRuta()) {
                continue;
            }

            $hojas[] = [
                'clave'  => $clave,
                'nombre' => ImprimirCargaController::HOJAS[$clave],
                'url'    => route('cargas.imprimir', ['carga' => $salida->id, 'hoja' => $clave, 'embebido' => 1]),
                'filtra' => in_array($clave, ['productos', 'facturas'], true),
            ];
        }

        return $hojas;
    }

    /**
     * El modal con las hojas de la salida (se pueden sacar de una ruta o un vendedor).
     *
     * @param Closure(array<string, mixed>): ?Carga $salida la salida de los argumentos de la acción
     */
    public static function accion(string $nombre, Closure $salida): Action
    {
        return Action::make($nombre)
            ->label('Hojas')
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('gray')
            ->modalHeading(fn (array $arguments): string => 'Hojas · '.($salida($arguments)?->nombre() ?? ''))
            ->modalDescription('El tabulado y la sublista de facturas de lo que va en la salida, y la hoja de cobro. Escoja la hoja y de qué sacarla: todo, una ruta o un vendedor. Para el PDF, en la ventana de imprimir escoja «Guardar como PDF».')
            ->modalIcon(Heroicon::OutlinedDocumentText)
            ->modalWidth(Width::SevenExtraLarge)
            ->modalContent(function (array $arguments) use ($salida): View {
                $deEsa = $salida($arguments) ?? abort(404);

                return view('filament.reportes.hojas', [
                    'hojas'    => self::de($deEsa),
                    'hoja'     => 'productos',
                    'filtro'   => '',
                    'opciones' => Sublista::opcionesDeSalida($deEsa),
                    'marco'    => VistaImpresion::MARCO,
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar')
            ->extraModalFooterActions([HojasDelManifiesto::imprimir()]);
    }
}
