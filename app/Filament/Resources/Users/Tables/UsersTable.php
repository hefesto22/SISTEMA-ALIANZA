<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Tables;

use App\Enums\Rol;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\Acceso;
use App\Models\User;
use Exception;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('avatar_url')
                    ->label('')
                    ->circular()
                    ->defaultImageUrl(fn ($record) => 'https://ui-avatars.com/api/?name='.urlencode($record->name).'&color=FFFFFF&background=F59E0B'),

                // El correo va debajo del nombre (y se busca por los dos).
                TextColumn::make('name')
                    ->label('Nombre')
                    ->searchable(['name', 'email'])
                    ->sortable()
                    ->weight('bold')
                    ->description(fn (User $record): string => $record->email),
                TextColumn::make('phone')
                    ->label('Teléfono')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('codigo')
                    ->label('Código')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—'),
                TextColumn::make('bodega.nombre')
                    ->label('Bodega')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('roles.name')
                    ->label('Rol')
                    ->formatStateUsing(fn (string $state): string => UserResource::etiquetaDeRol($state))
                    ->badge()
                    ->color('primary')
                    ->separator(',')
                    ->placeholder('Sin rol'),
                // Los nombres de las rutas son largos: cortos aquí y completos al pasar el mouse.
                TextColumn::make('rutas.nombre')
                    ->label('Rutas')
                    ->badge()
                    ->color('gray')
                    ->limit(22)
                    ->tooltip(fn (User $record): ?string => $record->rutas->pluck('nombre')->implode(' | ') ?: null)
                    ->limitList(3)
                    ->expandableLimitedList()
                    ->placeholder('—')
                    ->toggleable(),
                // El tope de descuento se escribe aquí mismo (0 a 100). Solo lo dan
                // los de bodega que no son vendedores de ruta: a los demás no se les
                // pone (la casilla sale vacía y apagada).
                TextInputColumn::make('descuento_maximo')
                    ->label('Descuento máx.')
                    ->state(fn (User $record): ?float => self::daDescuento($record) ? $record->descuento_maximo : null)
                    ->type('number')
                    ->step(0.5)
                    ->suffix('%')
                    ->rules(['required', 'numeric', 'min:0', 'max:100'])
                    ->validationAttribute('descuento máximo')
                    ->disabled(fn (User $record): bool => ! self::daDescuento($record) || ! UserResource::canEdit($record))
                    ->tooltip(fn (User $record): string => self::daDescuento($record)
                        ? 'Venta en bodega (mayoreo): hasta cuánto le rebaja a un pedido. 0 = no da descuento.'
                        : 'Solo los usuarios de bodega dan descuento; los vendedores de ruta no.')
                    ->afterStateUpdated(function (User $record): void {
                        Notification::make()
                            ->title('Descuento máximo de '.$record->name.': '.self::porcentaje($record->descuento_maximo))
                            ->success()
                            ->send();
                    })
                    ->width('9rem')
                    ->toggleable(),
                ToggleColumn::make('is_active')
                    ->label('Activo')
                    ->onColor('success')
                    ->offColor('danger')
                    // Solo si lo puede editar, y nunca a uno mismo ni al único super admin activo.
                    ->disabled(fn (User $record): bool => ! UserResource::canEdit($record)
                        || $record->is(Acceso::usuario())
                        || $record->esUltimoSuperAdminActivo())
                    ->beforeStateUpdated(function (Model $record) {
                        if ($record->hasRole('super_admin')) {
                            throw new Exception('No se puede desactivar al super administrador.');
                        }
                    }),
                TextColumn::make('last_login_at')
                    ->label('Último acceso')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->placeholder('Nunca')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('createdBy.name')
                    ->label('Creado por')
                    ->placeholder('Sistema')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Creado')
                    ->dateTime('d/m/Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Actualizado')
                    ->dateTime('d/m/Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('bodega_id')
                    ->label('Bodega')
                    ->relationship('bodega', 'nombre'),
                SelectFilter::make('roles')
                    ->label('Filtrar por rol')
                    ->relationship('roles', 'name')
                    ->multiple()
                    ->preload(),
                TernaryFilter::make('is_active')
                    ->label('Estado')
                    ->placeholder('Todos')
                    ->trueLabel('Activos')
                    ->falseLabel('Inactivos'),
                TrashedFilter::make()
                    ->label('Eliminados'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make()
                    ->before(function (Model $record) {
                        if ($record->hasRole('super_admin')) {
                            throw new Exception('No se puede eliminar al super administrador.');
                        }
                    }),
                RestoreAction::make(),
                ForceDeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    // Cada uno pasa por UserPolicy: los que no se pueden eliminar se saltan.
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete')
                        ->before(function ($records) {
                            $records->each(function (Model $record) {
                                if ($record->hasRole('super_admin')) {
                                    throw new Exception('No se puede eliminar al super administrador.');
                                }
                            });
                        }),
                    RestoreBulkAction::make(),
                    ForceDeleteBulkAction::make()
                        ->authorizeIndividualRecords('forceDelete'),
                ]),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]));
    }

    /**
     * Da descuento (venta en bodega): tiene el rol de bodega y no el de vendedor,
     * igual que en el formulario.
     */
    private static function daDescuento(User $usuario): bool
    {
        return $usuario->hasRole(Rol::Bodega->value) && ! $usuario->hasRole(Rol::Vendedor->value);
    }

    /**
     * 12.5 → "12.5 %", 10 → "10 %".
     */
    private static function porcentaje(float $valor): string
    {
        return rtrim(rtrim(number_format($valor, 2), '0'), '.').' %';
    }
}
