<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Reportes\Sublista;
use App\Enums\EstadoPedido;
use App\Http\Controllers\ManifiestoController;
use App\Models\Manifiesto;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;

/**
 * Las hojas de un manifiesto en un modal (sublista de productos, de
 * facturas, resumen y, para administración, la bitácora): las de los
 * cuadros de Pedidos (ListPedidos::hojasManifiestoAction) y el botón
 * «Hojas del manifiesto» de Ver liquidación, para revisar lo que se subió
 * al camión.
 */
final class HojasDelManifiesto
{
    /**
     * Las hojas, en orden: las sublistas y el resumen (de las facturas o,
     * con un estado, de esos pedidos todavía sin factura) y, para
     * administración y super admin, la bitácora.
     *
     * @return list<array{clave: string, nombre: string, url: string, filtra: bool}>
     */
    public static function de(User $usuario, Manifiesto $manifiesto, ?EstadoPedido $de = null): array
    {
        $hojas = [];

        foreach (ManifiestoController::HOJAS as $clave => $nombre) {
            if ($clave === 'bitacora' && ! ManifiestoController::veLaBitacora($usuario)) {
                continue;
            }

            $hojas[] = [
                'clave'  => $clave,
                'nombre' => $nombre,
                'url'    => route('manifiestos.hoja', ['manifiesto' => $manifiesto->id, 'hoja' => $clave, 'embebido' => 1] + ($de === null || $clave === 'bitacora' ? [] : ['de' => $de->value])),
                'filtra' => in_array($clave, ['productos', 'facturas'], true),
            ];
        }

        return $hojas;
    }

    /**
     * El modal con las hojas de un manifiesto ya facturado, de todo el
     * manifiesto (se puede sacar de una ruta o un vendedor).
     *
     * @param Closure(): ?Manifiesto $manifiesto
     */
    public static function accion(string $nombre, Closure $manifiesto): Action
    {
        return Action::make($nombre)
            ->label('Hojas del manifiesto')
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('gray')
            ->modalHeading(fn (): string => 'Manifiesto '.($manifiesto()->codigo ?? ''))
            ->modalDescription('Para revisar lo que se subió al camión: la sublista de productos y la de facturas. Escoja la hoja y de qué sacarla: todo el manifiesto, una ruta o un vendedor. Para el PDF, en la ventana de imprimir escoja «Guardar como PDF».')
            ->modalIcon(Heroicon::OutlinedDocumentText)
            ->modalWidth(Width::SevenExtraLarge)
            ->modalContent(function () use ($manifiesto): View {
                $deEse = $manifiesto() ?? abort(404);
                $usuario = Acceso::usuario() ?? abort(403);

                return view('filament.reportes.hojas', [
                    'hojas'    => self::de($usuario, $deEse),
                    'hoja'     => 'productos',
                    'filtro'   => '',
                    'opciones' => Sublista::opcionesDelManifiesto($usuario, $deEse),
                    'marco'    => VistaImpresion::MARCO,
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar')
            ->extraModalFooterActions([self::imprimir()]);
    }

    /**
     * "Imprimir o guardar PDF" del modal: imprime la hoja que se está viendo.
     */
    public static function imprimir(): Action
    {
        return Action::make('imprimirHojas')
            ->label('Imprimir o guardar PDF')
            ->icon(Heroicon::OutlinedPrinter)
            ->alpineClickHandler("document.getElementById('".VistaImpresion::MARCO."')?.contentWindow?.print()");
    }
}
