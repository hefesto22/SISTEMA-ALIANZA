<?php

declare(strict_types=1);

namespace App\Filament\Resources\FacturasJaremar;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Jaremar\FacturarServicio;
use App\Domain\Jaremar\ServicioJaremar;
use App\Filament\Resources\FacturasJaremar\Pages\CreateFacturaJaremar;
use App\Filament\Resources\FacturasJaremar\Pages\ListFacturasJaremar;
use App\Filament\Resources\Pedidos\Actions\ImprimirPedidoAction;
use App\Filament\Support\Acceso;
use App\Http\Controllers\ImprimirFacturaServicioController;
use App\Models\FacturaServicio;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;

/**
 * Facturas a Jaremar: la de servicios de operación logística de cada mes
 * (App\Domain\Jaremar\FacturarServicio). Aquí se ven, se vuelven a imprimir
 * y se anulan; se hacen en Nueva factura (CreateFacturaJaremar). Diseño
 * aprobado el 2026-12-30.
 *
 * Solo la ven Sophia (rol Facturas a Jaremar) y el super admin, en alianza
 * (FacturaServicioPolicy).
 *
 * @extends \Filament\Resources\Resource<FacturaServicio>
 */
class FacturaJaremarResource extends Resource
{
    protected static ?string $model = FacturaServicio::class;

    protected static ?string $slug = 'facturas-jaremar';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $recordTitleAttribute = 'numero';

    protected static ?string $modelLabel = 'Factura a Jaremar';

    protected static ?string $pluralModelLabel = 'Facturas a Jaremar';

    /** Que no salga "Facturas A Jaremar". */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?int $navigationSort = 2;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): ?string
    {
        return 'Ventas';
    }

    /**
     * @return Builder<FacturaServicio>
     */
    public static function getEloquentQuery(): Builder
    {
        return FacturaServicio::query()->with(['reemplazaA:id,numero', 'reemplazo:id,reemplaza_a_id,numero', 'anulador:id,name']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('mes')
                    ->label('Mes')
                    ->formatStateUsing(fn (FacturaServicio $record): string => ServicioJaremar::nombreDelMes($record->mes))
                    ->weight(FontWeight::SemiBold)
                    ->color(fn (FacturaServicio $record): ?string => $record->estaAnulada() ? 'gray' : null),
                TextColumn::make('numero')
                    ->label('Factura')
                    ->fontFamily(FontFamily::Mono)
                    ->size(TextSize::Small)
                    ->color(fn (FacturaServicio $record): ?string => $record->estaAnulada() ? 'gray' : null)
                    ->searchable(),
                TextColumn::make('fecha_emision')
                    ->label('Emitida')
                    ->dateTime('d/m/Y H:i')
                    ->size(TextSize::Small)
                    ->color('gray')
                    ->visibleFrom('md'),
                TextColumn::make('total')
                    ->formatStateUsing(fn (float $state): string => lempiras($state))
                    ->weight(FontWeight::SemiBold)
                    ->color(fn (FacturaServicio $record): ?string => $record->estaAnulada() ? 'gray' : null)
                    ->alignEnd(),
                TextColumn::make('estado')
                    ->badge()
                    ->description(fn (FacturaServicio $record): ?string => self::quePaso($record))
                    ->wrap(),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('mes')->orderByDesc('id'))
            ->striped()
            ->paginated([25, 50, 100])
            ->recordActions([
                self::accionVer(),
                self::accionReimprimir(),
                self::accionAnular(),
            ])
            ->emptyStateIcon(Heroicon::OutlinedTruck)
            ->emptyStateHeading('Todavía no hay facturas a Jaremar')
            ->emptyStateDescription('Con la hoja que manda Jaremar, haga la del mes en Nueva factura.');
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListFacturasJaremar::route('/'),
            'create' => CreateFacturaJaremar::route('/nueva'),
        ];
    }

    /**
     * La hoja como sale en la LX-350, dentro de un cuadro.
     */
    public static function hoja(FacturaServicio $factura): View
    {
        return view('filament.vista-previa-factura', [
            'html'  => ImprimirFacturaServicioController::vistaPrevia($factura),
            'aviso' => 'Así sale en la Epson LX-350, como las demás facturas.',
        ]);
    }

    /**
     * La manda a la LX-350 (resources/views/filament/imprimir-hoja.blade.php).
     */
    public static function imprimir(Component $livewire, FacturaServicio $factura): void
    {
        $livewire->dispatch(ImprimirPedidoAction::EVENTO, url: ImprimirFacturaServicioController::url($factura));

        Notification::make()
            ->title("Factura {$factura->numero} enviada a imprimir")
            ->body('Si no salió, use Reimprimir en Facturas a Jaremar: sale con el mismo número.')
            ->success()
            ->send();
    }

    private static function accionVer(): Action
    {
        return Action::make('ver')
            ->label('Ver')
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->modalHeading(fn (FacturaServicio $record): string => 'Factura a Jaremar · '.ServicioJaremar::nombreDelMes($record->mes))
            ->modalWidth(Width::FiveExtraLarge)
            ->modalContent(fn (FacturaServicio $record): View => self::hoja($record))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar');
    }

    private static function accionReimprimir(): Action
    {
        return Action::make('reimprimir')
            ->label('Reimprimir')
            ->icon(Heroicon::OutlinedPrinter)
            ->color('gray')
            ->authorize('anular')
            ->modalIcon(Heroicon::OutlinedPrinter)
            ->modalHeading(fn (FacturaServicio $record): string => "Reimprimir la factura {$record->numero}")
            ->modalDescription('Sale igual, con el mismo número.')
            ->modalWidth(Width::FiveExtraLarge)
            ->modalContent(fn (FacturaServicio $record): View => self::hoja($record))
            ->modalSubmitActionLabel('Imprimir')
            ->action(function (FacturaServicio $record, Component $livewire): void {
                try {
                    self::imprimir($livewire, app(FacturarServicio::class)->reimprimir($record));
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title('No se imprimió')->body($e->getMessage())->danger()->send();
                }
            });
    }

    private static function accionAnular(): Action
    {
        return Action::make('anular')
            ->label('Anular')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->authorize('anular')
            ->requiresConfirmation()
            ->modalHeading(fn (FacturaServicio $record): string => "Anular la factura {$record->numero}")
            ->modalDescription(fn (FacturaServicio $record): string => ServicioJaremar::nombreDelMes($record->mes).' · '.lempiras($record->total).'. Retire la hoja y guarde el original y las copias marcados ANULADA. Después puede hacer otra del mismo mes, con otro número. No se puede deshacer.')
            ->schema([
                Textarea::make('motivo')
                    ->label('¿Por qué se anula?')
                    ->placeholder('Ej. La venta de Ocotepeque estaba mal.')
                    ->required()
                    ->maxLength(200)
                    ->rows(2),
            ])
            ->modalSubmitActionLabel('Sí, anular')
            ->action(function (array $data, FacturaServicio $record): void {
                $usuario = Acceso::usuario() ?? abort(403);

                try {
                    app(FacturarServicio::class)->anular($record, $usuario, is_string($data['motivo'] ?? null) ? $data['motivo'] : '');
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title("Factura {$record->numero} anulada")
                    ->body('Ya puede hacer otra de '.ServicioJaremar::nombreDelMes($record->mes).'.')
                    ->success()
                    ->send();
            });
    }

    /**
     * "Sustituye a … · Por la venta de Ocotepeque · Sustituida por …".
     */
    private static function quePaso(FacturaServicio $factura): ?string
    {
        $partes = [];

        if ($factura->reemplazaA !== null) {
            $partes[] = "Sustituye a {$factura->reemplazaA->numero}";
        }

        if ($factura->estaAnulada()) {
            $partes[] = trim($factura->anulada_at?->format('d/m/Y').' '.($factura->anulador->name ?? '')).": {$factura->motivo_anulacion}";
        }

        if ($factura->reemplazo !== null) {
            $partes[] = "Sustituida por {$factura->reemplazo->numero}";
        }

        return $partes === [] ? null : implode(' · ', $partes);
    }
}
