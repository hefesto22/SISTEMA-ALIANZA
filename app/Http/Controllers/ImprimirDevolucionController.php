<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Devoluciones\RenglonNota;
use App\Enums\FormatoFactura;
use App\Models\DatosFiscales;
use App\Models\Devolucion;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Hoja de una devolución: la nota de crédito (si se emitió) o la constancia
 * de devolución, sin valor fiscal, para que firme quien recibe. Con el
 * diseño de la factura, en el papel de la bodega (?hoja=continuo|carta
 * para escoger otro). Con previa=1 es la vista previa del modal de
 * Imprimir (sin la barra de arriba y a lo ancho del cuadro).
 */
class ImprimirDevolucionController extends Controller
{
    public function __invoke(Request $request, Devolucion $devolucion): Response
    {
        Gate::authorize('view', $devolucion);

        $devolucion->load([
            'items.producto',
            'items.presentacion.unidadMedida',
            'items.pedidoItem',
            'pedido.vendedor',
            'pedido.ruta.bodega',
            'factura',
            'cliente.municipio.departamento',
            'bodega.municipio',
            'usuario',
        ]);

        $formato = FormatoFactura::para($request->query('hoja'), $devolucion->bodega);

        return response()->view('devoluciones.imprimir', [
            'devolucion' => $devolucion,
            'fiscales'   => DatosFiscales::actual(),
            'renglones'  => RenglonNota::deLaDevolucion($devolucion),
            'formato'    => $formato,
            'previa'     => $request->boolean('previa'),
            'enlaces'    => collect(FormatoFactura::cases())
                ->mapWithKeys(fn (FormatoFactura $papel): array => [$papel->value => route('devoluciones.imprimir', ['devolucion' => $devolucion->id, 'hoja' => $papel->value])])
                ->all(),
        ]);
    }
}
