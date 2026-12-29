<?php

declare(strict_types=1);

namespace App\Filament\Resources\Compras;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\AnularCompra;
use App\Domain\Inventario\RegistrarCompra;
use App\Filament\Resources\Compras\Pages\CreateCompra;
use App\Filament\Resources\Compras\Pages\EditCompra;
use App\Filament\Resources\Compras\Pages\ListCompras;
use App\Filament\Resources\Compras\Pages\ViewCompra;
use App\Filament\Resources\Compras\Schemas\CompraForm;
use App\Filament\Resources\Compras\Schemas\CompraInfolist;
use App\Filament\Resources\Compras\Tables\ComprasTable;
use App\Filament\Support\Acceso;
use App\Models\Compra;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Compras a proveedores: lo que entra a cada bodega. Se registran por
 * validar y se pueden editar; al darle «Validar compra» sube la existencia
 * de esa bodega y se actualizan costo y precio de venta (RegistrarCompra,
 * 2026-12-21). La validada ya no se edita; cualquiera se anula
 * (AnularCompra) y se registra otra.
 *
 * @extends \Filament\Resources\Resource<Compra>
 */
class CompraResource extends Resource
{
    protected static ?string $model = Compra::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?string $recordTitleAttribute = 'numero';

    protected static ?string $modelLabel = 'Compra';

    protected static ?string $pluralModelLabel = 'Compras';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return 'Inventario';
    }

    public static function form(Schema $schema): Schema
    {
        return CompraForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CompraInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ComprasTable::configure($table);
    }

    /**
     * Administración ve todas; el encargado, las de su bodega.
     */
    public static function getEloquentQuery(): Builder
    {
        $usuario = Acceso::usuario();
        $query = Compra::query()->with(['bodega', 'proveedor', 'usuario']);

        return $usuario === null ? $query->whereRaw('1 = 0') : $query->visiblePara($usuario);
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListCompras::route('/'),
            'create' => CreateCompra::route('/create'),
            'view'   => ViewCompra::route('/{record}'),
            'edit'   => EditCompra::route('/{record}/edit'),
        ];
    }

    /**
     * «Validar compra»: la que está por validar entra a la bodega y ya no
     * se edita. La ve quien puede editarla (CompraPolicy::update).
     */
    public static function accionValidar(): Action
    {
        return Action::make('validar')
            ->label('Validar compra')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->visible(fn (Compra $record): bool => Acceso::usuario()?->can('update', $record) ?? false)
            ->requiresConfirmation()
            ->modalHeading(fn (Compra $record): string => "Validar la compra {$record->numero}")
            ->modalDescription(fn (Compra $record): string => ($record->cuadraConFactura() === false ? "OJO, no cuadra: {$record->textoDelCuadre()}. Revísela antes de validar. " : '').($record->noLlego() > 0 ? 'No llegó '.lempiras($record->noLlego()).' de lo facturado: eso no entra. ' : '')."Entra a {$record->bodega->nombre}: sube la existencia, se actualizan los costos, y los precios de venta se dejan o se ajustan como se escogió en cada producto; a los de stock infinito se les quita con lo que había. Después ya no se puede editar.")
            ->modalSubmitActionLabel('Sí, validar')
            ->action(function (Compra $record): void {
                $usuario = Acceso::usuario() ?? abort(403);

                try {
                    app(RegistrarCompra::class)->validar($record, $usuario);
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                $record->refresh();

                Notification::make()
                    ->title("Compra {$record->numero} validada: subió la existencia y se actualizaron costos y precios")
                    ->success()
                    ->send();
            });
    }

    /**
     * «Anular»: con el motivo. La validada saca de la bodega lo que entró
     * (AnularCompra). La ve quien registra compras en esa bodega
     * (CompraPolicy::anular).
     */
    public static function accionAnular(): Action
    {
        return Action::make('anular')
            ->label('Anular')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->visible(fn (Compra $record): bool => Acceso::usuario()?->can('anular', $record) ?? false)
            ->requiresConfirmation()
            ->modalHeading(fn (Compra $record): string => "Anular la compra {$record->numero}")
            ->modalDescription(fn (Compra $record): string => $record->estaValidada()
                ? "Ya entró a {$record->bodega->nombre}: se saca de la bodega lo que entró y el costo vuelve al de antes (si después no hubo otra compra del producto). No se puede deshacer."
                : 'Todavía no entra a la bodega: solo queda anulada. No se puede deshacer.')
            ->schema([
                Textarea::make('motivo')
                    ->label('¿Por qué se anula?')
                    ->placeholder('Ej. Se escribieron mal las cantidades; se registra de nuevo.')
                    ->required()
                    ->maxLength(500)
                    ->rows(2),
            ])
            ->modalSubmitActionLabel('Sí, anular')
            ->action(function (Compra $record, array $data): void {
                $usuario = Acceso::usuario() ?? abort(403);

                try {
                    app(AnularCompra::class)->ejecutar($record, $usuario, is_string($data['motivo'] ?? null) ? $data['motivo'] : '');
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                $record->refresh();

                Notification::make()->title("Compra {$record->numero} anulada")->success()->send();
            });
    }
}
