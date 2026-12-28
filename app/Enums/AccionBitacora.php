<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Lo que se hizo en un manifiesto (App\Models\Bitacora): la etiqueta dice
 * qué hizo quien la anotó, y el tono pinta la marca en la hoja (anular en
 * rojo, liquidar en verde, imprimir en azul).
 */
enum AccionBitacora: string
{
    case Abrio = 'abrio';
    case Preventa = 'preventa';
    case Cambio = 'cambio';
    case Anulo = 'anulo';
    case Valido = 'valido';
    case Corrigio = 'corrigio';
    case Imprimio = 'imprimio';
    case Copia = 'copia';
    case NoSalio = 'no_salio';
    case AnuloFactura = 'anulo_factura';
    case Devolucion = 'devolucion';
    case Orden = 'orden';
    case CopiaOrden = 'copia_orden';
    case PasoOrden = 'paso_orden';
    case LlegoOrden = 'llego_orden';
    case AbrioLiquidacion = 'abrio_liquidacion';
    case Liquido = 'liquido';
    case SaleHoy = 'sale_hoy';
    case PasoPedido = 'paso_pedido';
    case LlegoPedido = 'llego_pedido';
    case Salio = 'salio';
    case QuitoDeSalida = 'quito_de_salida';
    case LiquidoSalida = 'liquido_salida';
    case RegresoAPendiente = 'regreso_pendiente';

    public function getLabel(): string
    {
        return match ($this) {
            self::Abrio             => 'Abrió el manifiesto',
            self::Preventa          => 'Levantó la preventa',
            self::Cambio            => 'Cambió la preventa',
            self::Anulo             => 'Anuló el pedido',
            self::Valido            => 'Validó',
            self::Corrigio          => 'Corrigió',
            self::Imprimio          => 'Imprimió la factura',
            self::Copia             => 'Imprimió una copia',
            self::NoSalio           => 'Volvió a imprimir (no salió)',
            self::AnuloFactura      => 'Anuló la factura',
            self::Devolucion        => 'Registró una devolución',
            self::Orden             => 'Imprimió la orden de cambio',
            self::CopiaOrden        => 'Reimprimió la orden de cambio',
            self::PasoOrden         => 'No se entregó la orden de cambio',
            self::LlegoOrden        => 'Le pasó una orden de cambio',
            self::AbrioLiquidacion  => 'Abrió la liquidación',
            self::Liquido           => 'Liquidó el manifiesto',
            self::SaleHoy           => 'Escogió que sale hoy',
            self::PasoPedido        => 'Pasó el pedido a otro manifiesto',
            self::LlegoPedido       => 'Le pasó un pedido',
            self::Salio             => 'Salió en el camión',
            self::QuitoDeSalida     => 'Lo quitó de la salida',
            self::LiquidoSalida     => 'Liquidó la salida',
            self::RegresoAPendiente => 'Regresó el pedido a pendiente',
        };
    }

    /**
     * 'alerta' (anular, no se entregó), 'bien' (liquidar), 'imprime'
     * (facturas y órdenes) o '' (lo demás).
     */
    public function tono(): string
    {
        return match ($this) {
            self::Anulo, self::AnuloFactura, self::PasoOrden                          => 'alerta',
            self::Liquido, self::LiquidoSalida                                        => 'bien',
            self::Imprimio, self::Copia, self::NoSalio, self::Orden, self::CopiaOrden => 'imprime',
            default                                                                   => '',
        };
    }
}
