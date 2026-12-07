<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Actions;

use App\Domain\Cargas\HojaDeCarga;
use App\Domain\Devoluciones\RegistrarDevolucion;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Precios\CalculadoraPrecio;
use App\Enums\EstadoPedido;
use App\Enums\FormatoFactura;
use App\Enums\TipoDevolucion;
use App\Filament\Resources\Devoluciones\Actions\ImprimirDevolucionAction;
use App\Filament\Support\Acceso;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\Devolucion;
use App\Models\MotivoDevolucion;
use App\Models\Pedido;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\HtmlString;
use Livewire\Component;

/**
 * "Devolución" en un pedido ya entregado (impreso). Desde el 2026-12-07
 * (pedido del cliente) siempre se le devuelve el dinero en el acto: va a
 * crédito, con nota de crédito si está encendida (si no, crédito interno),
 * y la nota (o la constancia) se manda a imprimir al registrar. Ya no se
 * pregunta qué pasó ni qué se le da ("lo mismo en el próximo viaje" ya no
 * existe):
 *
 *  1. Qué regresó o no recibió, producto por producto: cuánto (cada casilla
 *     con su medida, como la factura: CJ24, FB6 + UN; SQ, BT…), el motivo de
 *     la lista con su código (MotivoDevolucion, uno por producto: en una
 *     devolución puede haber varios; la lista la amplía administración en
 *     Ventas → Motivos de devolución) y ¿A stock?: marcado regresa a la
 *     bodega (bueno); sin marcar es pérdida (dañado: reporte de pérdidas y
 *     acta de baja). Lo que no se anota no se toca.
 *  2. Nota (opcional): va con los motivos ("MD-102 VENCIDO · …").
 *
 * Abajo, lo que se le devuelve en efectivo y cuántos regresan a stock y
 * cuántos son pérdida (filament/devoluciones/resumen.blade.php); el botón
 * dice "Registrar y devolver L. …". El valor se calcula como lo cobra
 * RegistrarDevolucion, que es quien lo hace todo.
 *
 * Las órdenes de cambio y los faltantes registrados antes se siguen
 * mostrando y liquidando; este formulario ya no los crea.
 *
 * Sale en Ver pedido y, por cada factura, al liquidar el manifiesto y en
 * Ver liquidación (deLaCarga()). En la lista de liquidaciones ya no
 * (2026-12-03, pedido del cliente: la tabla queda solo con Liquidar).
 */
final class DevolucionAction
{
    public static function make(): Action
    {
        return Action::make('devolucion')
            ->label('Devolución')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->visible(fn (mixed $record): bool => $record instanceof Pedido && $record->estado === EstadoPedido::Impreso && (Acceso::usuario()?->can('create', Devolucion::class) ?? false))
            ->modalHeading('Devolución')
            // Con la factura, para que se sepa de cuál es (en una liquidación van muchas).
            ->modalDescription(fn (Pedido $record): string => implode(' · ', array_filter([
                $record->cliente->nombre,
                $record->factura === null ? null : 'factura '.HojaDeCarga::corto($record->factura->numero),
                'pedido '.$record->numero,
            ])))
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->modalWidth(Width::SixExtraLarge)
            ->modalSubmitActionLabel(fn (Action $action): string => self::textoDelBoton($action->getRawData()))
            // Estilo: etiquetas a la izquierda con su número, la tabla y el resumen.
            ->modalContentFooter(fn (): ViewContract => view('filament.devoluciones.formulario'))
            ->fillForm(fn (Pedido $record): array => [
                'lineas' => self::lineas($record),
            ])
            ->schema([
                // 1. Lo que regresó o no recibió, producto por producto: cuánto, el motivo, ¿A stock? y lo que vale.
                // Tabla propia (filament.devoluciones.productos), como el diseño aprobado.
                ViewField::make('lineas')
                    ->hiddenLabel()
                    ->view('filament.devoluciones.productos')
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        $anotado = self::anotado($value);

                        if ($anotado['productos'] === 0) {
                            $fail('Anote cuánto regresó de al menos un producto.');
                        } elseif ($anotado['sin_motivo'] > 0) {
                            $fail('Escoja el motivo de cada producto anotado.');
                        }
                    }),

                // 2. La nota (opcional): va con los motivos.
                TextInput::make('nota')
                    ->label(self::paso(2, 'Nota'))
                    ->inlineLabel()
                    ->placeholder('Opcional · ej. vencía el 30 de noviembre')
                    ->extraFieldWrapperAttributes(['class' => 'dev-campo'])
                    ->maxLength(200),

                // Abajo, lo que se le devuelve en efectivo.
                View::make('filament.devoluciones.resumen'),
            ])
            ->action(function (array $data, Pedido $record, Component $livewire): void {
                $usuario = Acceso::usuario();

                if ($usuario === null) {
                    return;
                }

                $lineas = [];
                $motivos = [];

                foreach ((array) ($data['lineas'] ?? []) as $fila) {
                    if (! is_array($fila) || ! is_numeric($fila['id'] ?? null)) {
                        continue;
                    }

                    // Cuánto: el empaque (CJ24, FB6…) y las sueltas, o lo de la línea si ya es por unidad.
                    $cajas = is_numeric($fila['cj'] ?? null) ? max(0, (int) $fila['cj']) : 0;
                    $unidades = is_numeric($fila['un'] ?? null) ? max(0, (int) $fila['un']) : 0;

                    if ($cajas + $unidades === 0) {
                        continue;
                    }

                    $motivo = is_numeric($fila['motivo'] ?? null) ? (int) $fila['motivo'] : null;

                    if ($motivo === null) {
                        Notification::make()->title('Escoja el motivo de cada producto anotado.')->danger()->send();

                        return;
                    }

                    // ¿A stock?: marcado, regresa a la bodega (bueno); sin marcar, es pérdida (dañado).
                    $lineas[(int) $fila['id']] = (self::aStock($fila)
                        ? ['buenas' => $cajas, 'buenas_un' => $unidades]
                        : ['danadas' => $cajas, 'danadas_un' => $unidades]) + ['motivo' => $motivo];
                    $motivos[$motivo] = true;
                }

                // Los motivos en palabras, en el orden de la lista ("MD-101 VENÍA DAÑADO; MD-301 NO LO QUISO").
                $deLaLista = MotivoDevolucion::query()->whereIn('id', array_keys($motivos))->orderBy('codigo')->get();
                $nota = trim(is_string($data['nota'] ?? null) ? $data['nota'] : '');
                $texto = $deLaLista->map(fn (MotivoDevolucion $motivo): string => $motivo->codigo.' '.$motivo->nombre)->implode('; ');

                try {
                    $devolucion = app(RegistrarDevolucion::class)->ejecutar(
                        $record,
                        TipoDevolucion::Credito,
                        $lineas,
                        $usuario,
                        $texto.($nota !== '' ? ' · '.$nota : ''),
                        // La devolución lleva el motivo solo si todos sus productos tienen el mismo.
                        motivoDevolucion: $deLaLista->count() === 1 ? $deLaLista->first() : null,
                    );
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                // El dinero se le devuelve en el acto: su nota de crédito (o la constancia) sale de una vez.
                $livewire->dispatch(ImprimirPedidoAction::EVENTO, url: ImprimirDevolucionAction::url($devolucion->id, FormatoFactura::para(null, $devolucion->bodega)));

                Notification::make()
                    ->title('Devolución '.$devolucion->numero.' registrada')
                    ->body(($devolucion->conNota() ? "Nota de crédito N° {$devolucion->nota_numero}" : 'Crédito interno').': entréguele '.lempiras($devolucion->total).' en efectivo. Enviada a imprimir.')
                    ->success()
                    ->actions([
                        // Se reimprime ahí mismo, sin abrir otra pestaña.
                        ImprimirDevolucionAction::enNotificacion($devolucion),
                    ])
                    ->persistent()
                    ->send();
            });
    }

    /**
     * La misma, para una factura de la carga (argumento "factura": su id):
     * en Ver carga y en Liquidar, al lado de cada factura. Solo de las
     * facturas que lleva esa carga.
     */
    public static function deLaCarga(Carga $carga): Action
    {
        return self::make()
            ->record(fn (array $arguments): ?Pedido => self::pedidoDe($carga, $arguments));
    }

    /**
     * El pedido de la factura (argumento "factura") que lleva la carga.
     *
     * @param array<string, mixed> $arguments
     */
    private static function pedidoDe(Carga $carga, array $arguments): ?Pedido
    {
        $renglon = is_numeric($arguments['factura'] ?? null)
            ? $carga->renglones()->where('factura_id', (int) $arguments['factura'])->with('factura.pedido')->first()
            : null;

        return $renglon instanceof CargaFactura ? $renglon->factura->pedido : null;
    }

    /**
     * La etiqueta de un paso, con su número: "② Nota".
     */
    private static function paso(int $numero, string $texto): HtmlString
    {
        return new HtmlString('<span class="dev-paso" aria-hidden="true">'.$numero.'</span>'.e($texto));
    }

    /**
     * Lo que vale lo anotado en una línea, como lo cobra RegistrarDevolucion:
     * el precio de la caja o de la unidad (con el descuento de la línea),
     * más el ISV si va gravado. Lo usa la tabla (columna Valor).
     *
     * @param array<string, mixed> $fila
     */
    public static function valor(array $fila): float
    {
        $tasa = CalculadoraPrecio::tasaIsv();
        $valor = 0.0;

        foreach (['cj' => 'neto_cj', 'un' => 'neto_un'] as $campo => $precio) {
            $cuantas = is_numeric($fila[$campo] ?? null) ? max(0, (int) $fila[$campo]) : 0;
            $subtotal = round((is_numeric($fila[$precio] ?? null) ? (float) $fila[$precio] : 0.0) * $cuantas, 2);
            $valor += $subtotal + (($fila['gravado'] ?? false) === true ? round($subtotal * $tasa, 2) : 0.0);
        }

        return round($valor, 2);
    }

    /**
     * Si lo de la línea regresa a stock (marcado en ¿A stock?); si no, es pérdida.
     *
     * @param array<string, mixed> $fila
     */
    public static function aStock(array $fila): bool
    {
        return filter_var($fila['stock'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Lo anotado en la tabla: cuántos productos y unidades, lo que vale (lo
     * que se le devuelve), de cuántos productos regresa a stock y de cuántos
     * es pérdida, y cuántos no tienen motivo todavía. Lo usan el resumen, el
     * botón y la validación.
     *
     * @return array{productos: int, unidades: int, valor: float, a_stock: int, perdida: int, sin_motivo: int}
     */
    public static function anotado(mixed $lineas): array
    {
        $anotado = ['productos' => 0, 'unidades' => 0, 'valor' => 0.0, 'a_stock' => 0, 'perdida' => 0, 'sin_motivo' => 0];

        foreach (is_array($lineas) ? $lineas : [] as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $cajas = is_numeric($fila['cj'] ?? null) ? max(0, (int) $fila['cj']) : 0;
            $sueltas = is_numeric($fila['un'] ?? null) ? max(0, (int) $fila['un']) : 0;
            $cuantas = $cajas * (is_numeric($fila['contenido'] ?? null) ? max(1, (int) $fila['contenido']) : 1) + $sueltas;

            if ($cuantas > 0) {
                $anotado['productos']++;
                $anotado['unidades'] += $cuantas;
                $anotado['valor'] += self::valor($fila);

                if (self::aStock($fila)) {
                    $anotado['a_stock']++;
                } else {
                    $anotado['perdida']++;
                }

                if (! is_numeric($fila['motivo'] ?? null)) {
                    $anotado['sin_motivo']++;
                }
            }
        }

        $anotado['valor'] = round($anotado['valor'], 2);

        return $anotado;
    }

    /**
     * "Registrar y devolver L. 374.47" (sin nada anotado, "Registrar").
     *
     * @param array<string, mixed> $data
     */
    private static function textoDelBoton(array $data): string
    {
        $anotado = self::anotado($data['lineas'] ?? []);

        return $anotado['productos'] === 0 ? 'Registrar' : 'Registrar y devolver '.lempiras($anotado['valor']);
    }

    /**
     * Las líneas que salieron y todavía se pueden devolver, para el
     * formulario: el producto, en qué salió ("1 CJ12"), cuánto queda por
     * devolver ("son 12 UN"; "ya devolvió 3 UN · quedan 9 UN") y en qué se
     * anota: CJ si la línea es una caja (en su presentación) y UN si es en
     * unidades o la caja se puede abrir en sueltas; y la medida de cada
     * casilla (en_cj, en_un: "FB6", "UN", "SQ"…), que sale a su lado.
     *
     * También lo que vale una caja y una unidad (neto_cj y neto_un, sin ISV,
     * con el descuento de la línea; como las cobra RegistrarDevolucion) y si
     * va gravado, para la columna Valor; ¿A stock? (sin marcar: pérdida) y
     * el motivo (sin escoger).
     *
     * @return list<array{id: int, producto: string, codigo: string, salio: string, puede: string, con_cj: bool, con_un: bool, en_cj: string|null, en_un: string|null, contenido: int, neto_cj: float, neto_un: float, gravado: bool, stock: bool, motivo: null, cj: null, un: null}>
     */
    public static function lineas(Pedido $pedido): array
    {
        $devueltas = RegistrarDevolucion::devueltas($pedido);
        $filas = [];

        foreach ($pedido->items()->with(['producto.presentaciones.unidadMedida', 'presentacion.unidadMedida'])->orderBy('id')->get() as $item) {
            $puede = RegistrarDevolucion::puede($item, $devueltas);

            if ($puede <= 0) {
                continue;
            }

            $sigla = $item->presentacion->sigla();
            $sueltas = RegistrarDevolucion::sueltas($item);
            $contenido = max(1, $item->presentacion->contenido);
            $devuelto = $devueltas[$item->id] ?? 0;
            $cobradas = $item->cantidadFacturable();
            // Sin base (o en unidades), lo que queda se cuenta en la presentación de la línea.
            [$cuantas, $ya, $en] = $sueltas === null && $contenido > 1
                ? [intdiv($puede, $contenido), intdiv($devuelto, $contenido), $sigla]
                : [$puede, $devuelto, ($sueltas ?? $item->presentacion)->sigla()];

            $filas[] = [
                'id'       => $item->id,
                'producto' => $item->producto->descripcion.($item->bonificacion ? ' (regalo)' : ''),
                'codigo'   => (string) $item->producto->codigo,
                'salio'    => number_format($cobradas).' '.$sigla,
                'puede'    => $ya > 0 ? "ya devolvió {$ya} {$en} · quedan {$cuantas} {$en}" : ($sueltas !== null ? "son {$cuantas} {$en}" : ''),
                'con_cj'   => $contenido > 1,
                'con_un'   => $contenido === 1 || $sueltas !== null,
                // La medida de cada casilla, como en la factura: "CJ24", "FB6"; "UN", "SQ", "BT".
                'en_cj'     => $contenido > 1 ? $sigla : null,
                'en_un'     => $contenido === 1 || $sueltas !== null ? ($sueltas ?? $item->presentacion)->sigla() : null,
                'contenido' => $contenido,
                'neto_cj'   => $cobradas > 0 ? round(($item->subtotal - $item->descuento) / $cobradas, 4) : 0.0,
                'neto_un'   => $cobradas > 0 ? round(($item->subtotal - $item->descuento) / $cobradas / ($sueltas !== null ? $contenido : 1), 4) : 0.0,
                'gravado'   => (bool) $item->gravado,
                'stock'     => false,
                'motivo'    => null,
                'cj'        => null,
                'un'        => null,
            ];
        }

        return $filas;
    }
}
