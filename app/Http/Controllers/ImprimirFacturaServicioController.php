<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\FormatoFactura;
use App\Models\DatosFiscales;
use App\Models\FacturaServicio;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;

/**
 * Hoja de una factura a Jaremar, en la LX-350 como las demás
 * (pedidos/imprimir-matricial). Solo muestra: la emiten y la cuentan las
 * acciones de Facturas a Jaremar, que mandan aquí con un enlace firmado. Sin
 * la firma sale COPIA - SIN VALOR FISCAL.
 */
class ImprimirFacturaServicioController extends Controller
{
    /** Minutos que sirve el enlace firmado. */
    private const MINUTOS = 10;

    public function __invoke(Request $request, FacturaServicio $factura): Response
    {
        Gate::authorize('view', $factura);

        return response()->view(FormatoFactura::Continuo->vista(), self::datos($factura, $request->hasValidSignature()));
    }

    /**
     * El enlace para imprimirla: con la firma sale como original.
     */
    public static function url(FacturaServicio $factura): string
    {
        return URL::temporarySignedRoute('facturas-jaremar.imprimir', now()->addMinutes(self::MINUTOS), ['factura' => $factura->id]);
    }

    /**
     * La misma hoja para verla en un cuadro del panel, sin imprimirla.
     */
    public static function vistaPrevia(FacturaServicio $factura): string
    {
        return (string) response()->view(FormatoFactura::Continuo->vista(), self::datos($factura, true) + ['previa' => true])->getContent();
    }

    /**
     * @return array{pedidos: Collection<int, FacturaServicio>, titulo: string, fiscales: DatosFiscales, firmado: bool}
     */
    private static function datos(FacturaServicio $factura, bool $firmado): array
    {
        return [
            'pedidos'  => collect([$factura]),
            'titulo'   => "Factura {$factura->numero}",
            'fiscales' => DatosFiscales::actual(),
            'firmado'  => $firmado,
        ];
    }
}
