<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Actions;

use App\Domain\Facturacion\ImprimirFacturas;
use App\Enums\EstadoPedido;
use App\Enums\FormatoFactura;
use App\Enums\ModoImpresion;
use App\Filament\Support\Acceso;
use App\Models\Pedido;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Component as Livewire;

/**
 * Reimprimir facturas ya impresas, escogiendo cuáles y viendo cómo salen:
 *  - "Reimprimir" de un cuadro de Impreso o de Liquidado: las facturas de
 *    ese manifiesto (ListPedidos::reimprimirManifiestoAction).
 *  - "Reimprimir" arriba en "Uno por uno" de Impreso o de Liquidado: las que
 *    se ven, con los filtros y la búsqueda (ListPedidos, reimprimirTodos).
 *
 * El modal trae a la izquierda la lista de las facturas (número, cuántas
 * copias lleva, cliente, pedido, vendedor y total), ninguna marcada de
 * entrada, con buscador y Marcar todas / Quitar, y la impresora (Epson
 * LX-350 media carta o impresora normal carta); a la derecha, la vista
 * previa de las marcadas, una por hoja. El botón dice "Reimprimir 3
 * facturas" y sin ninguna marcada no se puede. Salen como copia
 * (ModoImpresion::Copia: iguales al original, cuentan una copia más y
 * quedan en la bitácora) y el aviso trae "No salió" por si la impresora
 * falla. Lo dibuja filament/pedidos/reimprimir-lista.
 */
final class ReimprimirAction
{
    /** Las facturas marcadas (los ids de sus pedidos). */
    public const MARCADOS = 'marcados';

    /** La impresora: un FormatoFactura. */
    public const PAPEL = 'papel';

    /**
     * Lo de los dos modales; quien lo usa pone el título y la descripción.
     * $impresos dice de qué pedidos se escoge (con los argumentos de la
     * acción): se vuelve a preguntar al reimprimir, así solo sale lo que
     * sigue impreso.
     *
     * @param Closure(array<string, mixed>): list<int> $impresos
     */
    public static function modal(Action $action, Closure $impresos): Action
    {
        return $action
            ->label('Reimprimir')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->modalIcon(Heroicon::OutlinedDocumentDuplicate)
            ->modalWidth(Width::SevenExtraLarge)
            ->modalSubmitActionLabel('Reimprimir')
            ->modalSubmitAction(fn (Action $action): Action => $action
                ->label(new HtmlString('<span x-data x-text="$store.reimprimirFacturas?.boton ?? \'Reimprimir\'">Reimprimir</span>'))
                ->icon(Heroicon::OutlinedPrinter)
                ->extraAttributes(['x-bind:disabled' => "(typeof isProcessing !== 'undefined' && isProcessing) || (\$store.reimprimirFacturas?.vacio ?? true)"]))
            ->fillForm(fn (array $arguments): array => [
                self::MARCADOS => [],
                self::PAPEL    => self::papelDe($impresos($arguments))->value,
            ])
            ->schema(fn (array $arguments): array => self::schema($impresos($arguments)))
            ->action(function (array $data, array $arguments, Livewire $livewire) use ($impresos): void {
                self::ejecutar($livewire, $impresos($arguments), $data);
            });
    }

    /**
     * La lista con la vista previa (campoFacturas()) y la impresora escogida.
     *
     * @param list<int> $ids
     *
     * @return array<int, Component>
     */
    public static function schema(array $ids): array
    {
        return [
            self::campoFacturas($ids),
            Hidden::make(self::PAPEL),
        ];
    }

    /**
     * Imprime como copia las marcadas que siguen en $ids, en la impresora
     * escogida (ImprimirPedidoAction::ejecutar avisa y deja "No salió").
     *
     * @param list<int> $ids
     * @param array<string, mixed> $data
     */
    public static function ejecutar(Livewire $livewire, array $ids, array $data): void
    {
        $marcados = self::marcados($data, $ids);

        if ($marcados === []) {
            Notification::make()->title('Marque las facturas que quiere reimprimir')->warning()->send();

            return;
        }

        ImprimirPedidoAction::ejecutar($livewire, $marcados, ModoImpresion::Copia, ImprimirPedidoAction::papel($data[self::PAPEL] ?? null));
    }

    /**
     * De $ids, los que se marcaron en el modal.
     *
     * @param array<string, mixed> $data
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public static function marcados(array $data, array $ids): array
    {
        $marcados = array_map(intval(...), array_filter((array) ($data[self::MARCADOS] ?? []), is_numeric(...)));

        return array_values(array_intersect($ids, $marcados));
    }

    /**
     * Las facturas vigentes de esos pedidos, por número: el número, cuántas
     * copias lleva, el cliente, el pedido, el vendedor y el total. La dibuja
     * y la cuenta filament/pedidos/reimprimir-lista, con la vista previa
     * (pedidos.vista-previa-lote) de las que se marquen.
     *
     * @param list<int> $ids
     */
    private static function campoFacturas(array $ids): ViewField
    {
        $pedidos = Pedido::query()
            ->whereKey($ids)
            ->where('estado', EstadoPedido::Impreso)
            ->with(['factura', 'vendedor'])
            ->get();
        $lista = [];

        foreach ($pedidos as $pedido) {
            $factura = $pedido->factura;

            if ($factura === null) {
                continue;
            }

            $numero = $pedido->numero ?? '#'.$pedido->id;
            $vendedor = $pedido->vendedor->name;

            $lista[] = [
                'id'       => $pedido->id,
                'factura'  => $factura->numero,
                'copias'   => max(0, $factura->impresiones - 1),
                'cliente'  => $factura->cliente_nombre,
                'pedido'   => $numero,
                'vendedor' => $vendedor,
                'total'    => round($factura->total, 2),
                'buscar'   => Str::lower(Str::ascii("{$factura->numero} {$factura->cliente_nombre} {$numero} {$vendedor}")),
            ];
        }

        usort($lista, fn (array $a, array $b): int => strcmp($a['factura'], $b['factura']));

        return ViewField::make(self::MARCADOS)
            ->view('filament.pedidos.reimprimir-lista')
            ->viewData([
                'facturas'  => $lista,
                'papelPath' => self::PAPEL,
                'papeles'   => self::papeles(),
                'previa'    => route('pedidos.vista-previa-lote'),
                'maximo'    => ImprimirFacturas::MAXIMO,
            ])
            ->hiddenLabel()
            ->required()
            ->validationMessages(['required' => 'Marque las facturas que quiere reimprimir.']);
    }

    /**
     * Los dos botones de la impresora: [papel => [impresora, nombre corto,
     * descripción, ícono]].
     *
     * @return array<string, array{impresora: string, corto: string, aviso: string, icono: string}>
     */
    private static function papeles(): array
    {
        $papeles = [];

        foreach (FormatoFactura::cases() as $formato) {
            $papeles[$formato->value] = [
                'impresora' => $formato->impresora(),
                'corto'     => $formato->corto(),
                'aviso'     => $formato->getDescription(),
                'icono'     => $formato === FormatoFactura::Carta ? 'heroicon-o-document-text' : 'heroicon-o-printer',
            ];
        }

        return $papeles;
    }

    /**
     * Con qué impresora abre: la de la bodega del primero o, sin ninguno, la
     * de la bodega del usuario.
     *
     * @param list<int> $ids
     */
    private static function papelDe(array $ids): FormatoFactura
    {
        $pedido = $ids === [] ? null : Pedido::query()->with('bodega')->find($ids[0]);

        return $pedido === null
            ? FormatoFactura::delUsuario(Acceso::usuario())
            : FormatoFactura::para(null, $pedido->bodega);
    }
}
