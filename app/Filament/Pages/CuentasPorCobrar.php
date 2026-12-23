<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Creditos\AnularAbono;
use App\Domain\Creditos\CuentaDelCliente;
use App\Domain\Creditos\RegistrarAbono;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\FormaDePago;
use App\Filament\Support\Acceso;
use App\Models\Abono;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Factura;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Cuentas por cobrar: los clientes que compraron a crédito (30 días), lo
 * que se les dio, lo que han abonado, lo que deben y cuándo vence la factura
 * más vieja que deben (App\Domain\Creditos\CuentaDelCliente). De entrada
 * salen los que deben, del que vence primero al último.
 *
 *  - Abonar: lo que paga (efectivo, cheque o transferencia), hasta lo que
 *    debe (RegistrarAbono). Cuando termina de pagar se le puede volver a
 *    vender.
 *  - Estado de cuenta: sus facturas a crédito con lo abonado a cada una y
 *    sus abonos; administración puede anular un abono mal anotado
 *    (AnularAbono), con el motivo.
 *
 * La ven administración (todas las bodegas) y el encargado (su bodega).
 */
class CuentasPorCobrar extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.creditos.cuentas-por-cobrar';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 3;

    public function getTitle(): string
    {
        return 'Cuentas por cobrar';
    }

    public static function getNavigationLabel(): string
    {
        return 'Cuentas por cobrar';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Ventas';
    }

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', Factura::class);
    }

    public function getSubheading(): string
    {
        return 'Las ventas a crédito tienen '.CuentaDelCliente::PLAZO.' días para pagarse. Al cliente que debe solo se le vende al contado; a crédito otra vez, cuando termine de pagar.';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->consulta())
            ->columns([
                TextColumn::make('nombre')
                    ->label('Cliente')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Cliente $record): ?string => $record->codigo)
                    ->searchable(['nombre', 'codigo']),
                TextColumn::make('bodega_id')
                    ->label('Bodega')
                    ->formatStateUsing(fn (mixed $state): string => $this->bodegas()[(int) $state] ?? '—')
                    ->color('gray')
                    ->visible(fn (): bool => Acceso::veTodo())
                    ->visibleFrom('lg'),
                TextColumn::make('credito')
                    ->label('Vendido a crédito')
                    ->formatStateUsing(fn (mixed $state): string => lempiras((float) $state))
                    ->alignEnd()
                    ->color('gray')
                    ->visibleFrom('md'),
                TextColumn::make('abonado')
                    ->label('Abonado')
                    ->formatStateUsing(fn (mixed $state, Cliente $record): string => lempiras((float) $state + (float) $record->getAttribute('devuelto')))
                    ->description(fn (Cliente $record): ?string => (float) $record->getAttribute('devuelto') > 0 ? 'con '.lempiras((float) $record->getAttribute('devuelto')).' devuelto' : null)
                    ->alignEnd()
                    ->color('gray')
                    ->visibleFrom('md'),
                TextColumn::make('saldo')
                    ->label('Debe')
                    ->formatStateUsing(fn (mixed $state): string => (float) $state > 0.005 ? lempiras((float) $state) : 'Pagado')
                    ->weight(FontWeight::Bold)
                    ->color(fn (Cliente $record): string => match (true) {
                        (float) $record->getAttribute('saldo') <= 0.005 => 'success',
                        self::diasVencida($record) > 0                  => 'danger',
                        default                                         => 'warning',
                    })
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('vence')
                    ->label('Vence')
                    ->state(fn (Cliente $record): ?string => self::textoVence($record))
                    ->badge()
                    ->color(fn (Cliente $record): string => self::diasVencida($record) > 0 ? 'danger' : 'gray')
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByRaw('vence ASC NULLS LAST')->orderByDesc('saldo'))
            ->filters([
                TernaryFilter::make('debe')
                    ->label('Cuentas')
                    ->placeholder('Todas (con o sin saldo)')
                    ->trueLabel('Las que deben')
                    ->falseLabel('Las pagadas')
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query): Builder => $query->where('saldo', '>', 0.005),
                        false: fn (Builder $query): Builder => $query->where('saldo', '<=', 0.005),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                Filter::make('vencidas')
                    ->label('Solo las vencidas')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('saldo', '>', 0.005)->whereNotNull('vence')->where('vence', '<', today()->toDateString())),
                SelectFilter::make('bodega_id')
                    ->label('Bodega')
                    ->options(fn (): array => $this->bodegas())
                    ->visible(fn (): bool => Acceso::veTodo()),
            ])
            ->recordActions([
                $this->abonarAction(),
                Action::make('estado')
                    ->label('Estado de cuenta')
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->color('gray')
                    ->button()
                    ->outlined()
                    ->modalHeading(fn (Cliente $record): string => 'Estado de cuenta · '.$record->nombre)
                    ->modalWidth(Width::FourExtraLarge)
                    ->modalContent(fn (Cliente $record): View => view('filament.creditos.estado-de-cuenta', [
                        'cliente'     => $record,
                        'e'           => CuentaDelCliente::estado($record),
                        'puedeAnular' => Acceso::veTodo(),
                    ]))
                    // "Anular" de cada abono, dentro del estado de cuenta.
                    ->registerModalActions([$this->anularAbonoAction()])
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar'),
            ])
            ->emptyStateHeading('Nadie debe')
            ->emptyStateDescription('Aquí salen los clientes que compraron a crédito y todavía deben.')
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle)
            ->paginated([25, 50, 100])
            ->striped();
    }

    /**
     * "Abonar": lo que paga el cliente, hasta lo que debe.
     */
    public function abonarAction(): Action
    {
        return Action::make('abonar')
            ->label('Abonar')
            ->icon(Heroicon::OutlinedBanknotes)
            ->button()
            ->visible(fn (Cliente $record): bool => (float) $record->getAttribute('saldo') > 0.005)
            ->modalHeading(fn (Cliente $record): string => 'Abono de '.$record->nombre)
            ->modalDescription(fn (Cliente $record): string => 'Debe '.lempiras(CuentaDelCliente::saldo($record->id)).'. El abono se aplica a sus facturas a crédito de la más vieja a la más nueva.')
            ->modalWidth(Width::Large)
            ->fillForm(['fecha' => today()->toDateString(), 'forma' => FormaDePago::Efectivo->value])
            ->schema([
                Grid::make(['default' => 1, 'sm' => 2])->schema([
                    TextInput::make('monto')
                        ->label('Monto')
                        ->prefix('L')
                        ->numeric()
                        ->minValue(0.01)
                        ->maxValue(fn (Cliente $record): float => CuentaDelCliente::saldo($record->id))
                        ->required()
                        ->autofocus(),
                    DatePicker::make('fecha')
                        ->label('Fecha')
                        ->maxDate(today())
                        ->required(),
                ]),
                ToggleButtons::make('forma')
                    ->label('Cómo pagó')
                    ->options(FormaDePago::class)
                    ->inline()
                    ->live()
                    ->required(),
                Grid::make(['default' => 1, 'sm' => 2])
                    ->visible(fn (Get $get): bool => self::forma($get('forma'))?->llevaReferencia() ?? false)
                    ->schema([
                        TextInput::make('banco')
                            ->label('Banco')
                            ->maxLength(80),
                        TextInput::make('referencia')
                            ->label('Número o referencia')
                            ->maxLength(80)
                            ->required(),
                    ]),
                TextInput::make('nota')
                    ->label('Nota (opcional)')
                    ->maxLength(255),
            ])
            ->modalSubmitActionLabel('Anotar abono')
            ->action(function (array $data, Cliente $record, Action $action): void {
                $usuario = Acceso::usuario() ?? abort(403);

                try {
                    $abono = app(RegistrarAbono::class)->ejecutar($record, [
                        'fecha'      => is_string($data['fecha'] ?? null) ? $data['fecha'] : null,
                        'monto'      => is_numeric($data['monto'] ?? null) ? (float) $data['monto'] : 0.0,
                        'forma'      => self::forma($data['forma'] ?? null) ?? '',
                        'banco'      => is_string($data['banco'] ?? null) ? $data['banco'] : null,
                        'referencia' => is_string($data['referencia'] ?? null) ? $data['referencia'] : null,
                        'nota'       => is_string($data['nota'] ?? null) ? $data['nota'] : null,
                    ], $usuario);
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title('No se anotó')->body($e->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                $saldo = CuentaDelCliente::saldo($record->id);

                Notification::make()
                    ->title("Abono {$abono->numero} de ".lempiras($abono->monto).' anotado')
                    ->body($saldo > 0.005 ? 'Ahora debe '.lempiras($saldo).'.' : 'Terminó de pagar: ya se le puede vender otra vez.')
                    ->success()
                    ->send();
            });
    }

    /**
     * "Anular" de un abono, en el estado de cuenta (va registrada en esa
     * ventana; argumento abono): solo administración, con el motivo. Al
     * anular se cierra también el estado de cuenta y la lista queda con lo
     * que debe ahora.
     */
    public function anularAbonoAction(): Action
    {
        return Action::make('anularAbono')
            ->visible(fn (): bool => Acceso::veTodo())
            ->color('danger')
            ->modalHeading(fn (array $arguments): string => '¿Anular el abono '.(Abono::query()->whereKey((int) ($arguments['abono'] ?? 0))->value('numero') ?? '').'?')
            ->modalDescription('No se borra: queda anulado, con el motivo, y deja de contar. Lo que el cliente debe sube otra vez.')
            ->schema([
                Textarea::make('motivo')
                    ->label('Por qué se anula')
                    ->required()
                    ->maxLength(255),
            ])
            ->modalSubmitActionLabel('Anular abono')
            ->cancelParentActions()
            ->action(function (array $data, array $arguments, Action $action): void {
                $usuario = Acceso::usuario();
                $abono = Abono::query()->find((int) ($arguments['abono'] ?? 0));

                if ($usuario === null || ! $usuario->veTodasLasBodegas() || $abono === null) {
                    abort(403);
                }

                try {
                    app(AnularAbono::class)->ejecutar($abono, (string) ($data['motivo'] ?? ''), $usuario);
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title("Abono {$abono->numero} anulado")
                    ->body('Ahora debe '.lempiras(CuentaDelCliente::saldo($abono->cliente_id)).'.')
                    ->success()
                    ->send();
            });
    }

    /**
     * Lo que se debe en total, lo vencido y cuántos clientes deben (con los
     * filtros que tenga puestos, menos el de las cuentas).
     *
     * @return array{debe: float, vencido: float, clientes: int}
     */
    public function totales(): array
    {
        $query = $this->consulta()->where('saldo', '>', 0.005);
        $bodega = $this->tableFilters['bodega_id']['value'] ?? null;

        if (Acceso::veTodo() && is_numeric($bodega)) {
            $query->where('bodega_id', (int) $bodega);
        }

        $hoy = today()->toDateString();

        return [
            'debe'     => round((float) (clone $query)->sum('saldo'), 2),
            'vencido'  => round((float) (clone $query)->whereNotNull('vence')->where('vence', '<', $hoy)->sum('saldo'), 2),
            'clientes' => (clone $query)->count(),
        ];
    }

    /**
     * Los clientes que el usuario ve que alguna vez compraron a crédito, con su cuenta.
     *
     * @return Builder<Cliente>
     */
    private function consulta(): Builder
    {
        $usuario = Acceso::usuario();
        $clientes = Cliente::query();

        if ($usuario === null) {
            return $clientes->whereRaw('1 = 0');
        }

        return Cliente::query()
            ->fromSub(CuentaDelCliente::conSaldos($clientes->visiblePara($usuario)), 'clientes')
            ->where('credito', '>', 0);
    }

    /**
     * @return array<int, string>
     */
    private function bodegas(): array
    {
        /** @var array<int, string> $bodegas */
        $bodegas = once(fn (): array => Bodega::query()->orderBy('nombre')->pluck('nombre', 'id')->all());

        return $bodegas;
    }

    /**
     * La forma de pago escogida (el formulario la puede traer como texto o ya como enum).
     */
    private static function forma(mixed $valor): ?FormaDePago
    {
        return $valor instanceof FormaDePago ? $valor : (is_string($valor) ? FormaDePago::tryFrom($valor) : null);
    }

    /**
     * Días que lleva vencida la factura más vieja que debe (0 si no está vencida).
     */
    private static function diasVencida(Cliente $record): int
    {
        $vence = $record->getAttribute('vence');

        if ((float) $record->getAttribute('saldo') <= 0.005 || ! is_string($vence) || $vence === '') {
            return 0;
        }

        $fecha = CarbonImmutable::parse($vence);

        return $fecha->lt(today()) ? (int) $fecha->diffInDays(today()) : 0;
    }

    /**
     * "Vencida hace 5 días", "Vence hoy", "Vence en 12 días · 28/12/2026" o null.
     */
    private static function textoVence(Cliente $record): ?string
    {
        $vence = $record->getAttribute('vence');

        if ((float) $record->getAttribute('saldo') <= 0.005 || ! is_string($vence) || $vence === '') {
            return null;
        }

        $fecha = CarbonImmutable::parse($vence);
        $dias = (int) today()->toImmutable()->diffInDays($fecha, false);

        return match (true) {
            $dias < 0   => 'Vencida hace '.abs($dias).(abs($dias) === 1 ? ' día' : ' días'),
            $dias === 0 => 'Vence hoy',
            default     => 'Vence en '.$dias.($dias === 1 ? ' día' : ' días').' · '.$fecha->format('d/m/Y'),
        };
    }
}
