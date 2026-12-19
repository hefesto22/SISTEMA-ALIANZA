<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Reportes\Sublista;
use App\Models\Carga;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * La vista previa del tabulado (o de la sublista de facturas) de las
 * facturas que se están escogiendo en «Nueva salida» o «Cambiar facturas»
 * (Pedidos → Impreso), antes de guardar. Con el diseño de las hojas del
 * manifiesto; con embebido=1 va dentro del modal.
 *
 *   /salidas/vista-previa?facturas=12,13,20&hoja=productos&filtro=ruta:3
 */
class VistaPreviaSalidaController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $usuario = $request->user();
        abort_unless($usuario instanceof User && $usuario->can('create', Carga::class), 403);

        $hoja = $request->string('hoja', 'productos')->toString();
        abort_unless(in_array($hoja, ['productos', 'facturas'], true), 404);

        $ids = array_values(array_unique(array_filter(
            array_map(intval(...), explode(',', $request->string('facturas')->toString())),
            fn (int $id): bool => $id > 0,
        )));
        $filtro = $request->string('filtro')->toString();
        $d = Sublista::deFacturas($usuario, array_slice($ids, 0, 1000), $filtro === '' ? null : $filtro);

        return response()->view('reportes.sublista', ImprimirCargaController::sublista($d, $hoja, $usuario, ['etiqueta' => 'Salida', 'numero' => 'Vista previa'], ['Fecha', mb_ucfirst(now()->translatedFormat('l d/m/Y · g:i a'))]) + [
            'embebido' => $request->boolean('embebido'),
        ]);
    }
}
