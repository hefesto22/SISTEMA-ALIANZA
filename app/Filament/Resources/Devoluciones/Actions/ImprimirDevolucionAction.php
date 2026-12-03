<?php

declare(strict_types=1);

namespace App\Filament\Resources\Devoluciones\Actions;

use App\Enums\FormatoFactura;
use App\Filament\Resources\Pedidos\Actions\ImprimirPedidoAction;
use App\Models\Devolucion;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Livewire\Component;

/**
 * Imprimir la nota de crédito (o la constancia) de una devolución sin salir
 * de la página (2026-12-03, pedido del cliente: antes se abría en otra
 * pestaña). Como el Imprimir de la factura: un modal con la impresora
 * (LX-350 media carta o carta) y la hoja tal como va a salir; "Imprimir"
 * la manda ahí mismo con la ventana de imprimir del navegador
 * (filament/imprimir-hoja, evento ImprimirPedidoAction::EVENTO).
 */
final class ImprimirDevolucionAction
{
    /**
     * El botón de la fila (Devoluciones y Notas de crédito): esas listas ya
     * traen solo las que la persona ve; la hoja revisa el permiso otra vez.
     */
    public static function make(): Action
    {
        return Action::make('imprimirDevolucion')
            ->label(fn (Devolucion $record): string => $record->conNota() ? 'Imprimir nota de crédito' : 'Imprimir constancia')
            ->tooltip(fn (Devolucion $record): string => $record->conNota() ? 'Imprimir nota de crédito' : 'Imprimir constancia')
            ->icon(Heroicon::OutlinedPrinter)
            ->iconButton()
            ->color('gray')
            ->modalHeading(fn (Devolucion $record): string => $record->conNota()
                ? "Nota de crédito {$record->nota_numero}"
                : ($record->falto ? 'Constancia de faltante ' : 'Constancia de devolución ').$record->numero)
            ->modalIcon(Heroicon::OutlinedPrinter)
            ->modalDescription('Así va a salir. Escoja la impresora: la vista previa cambia al papel de cada una.')
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitActionLabel('Imprimir')
            ->modalCancelActionLabel('Cerrar')
            ->fillForm(fn (Devolucion $record): array => [
                'devolucion' => $record->id,
                'papel'      => FormatoFactura::para(null, $record->bodega)->value,
            ])
            ->schema([
                Hidden::make('devolucion'),
                ImprimirPedidoAction::campoPapel()->live(),
                View::make('filament.vista-previa-factura')
                    ->viewData(fn (Get $get): array => self::previa($get('devolucion'), $get('papel'))),
            ])
            ->action(function (Devolucion $record, array $data, Component $livewire): void {
                $livewire->dispatch(ImprimirPedidoAction::EVENTO, url: self::url($record->id, ImprimirPedidoAction::papel($data['papel'] ?? null)));
            });
    }

    /**
     * El botón del aviso al registrar la devolución: la imprime ahí mismo,
     * en el papel de la bodega.
     */
    public static function enNotificacion(Devolucion $devolucion): Action
    {
        return Action::make('imprimirDevolucion')
            ->label($devolucion->conNota() ? 'Imprimir nota de crédito' : 'Imprimir constancia')
            ->dispatch(ImprimirPedidoAction::EVENTO, ['url' => self::url($devolucion->id, FormatoFactura::para(null, $devolucion->bodega))]);
    }

    /**
     * La hoja en ese papel (?previa=1: la del modal).
     */
    public static function url(int $devolucion, FormatoFactura $papel, bool $previa = false): string
    {
        return route('devoluciones.imprimir', ['devolucion' => $devolucion, 'hoja' => $papel->value] + ($previa ? ['previa' => 1] : []));
    }

    /**
     * Para la vista del modal: el enlace a la hoja en el papel escogido y
     * cómo sale en esa impresora.
     *
     * @return array{url: string|null, formato: FormatoFactura, aviso: string}
     */
    private static function previa(mixed $devolucion, mixed $papel): array
    {
        $formato = ImprimirPedidoAction::papel($papel);
        $aviso = $formato === FormatoFactura::Continuo
            ? 'En la LX-350 sale por la ventana de imprimir del navegador: escoja la LX-350, papel Media carta y márgenes Ninguno.'
            : $formato->getDescription();

        return [
            'url'     => is_numeric($devolucion) ? self::url((int) $devolucion, $formato, previa: true) : null,
            'formato' => $formato,
            'aviso'   => $aviso,
        ];
    }
}
