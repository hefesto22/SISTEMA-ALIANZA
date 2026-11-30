<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Tables;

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
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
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
                TextColumn::make('rutas.nombre')
                    ->label('Rutas')
                    ->badge()
                    ->color('gray')
                    ->limitList(3)
                    ->expandableLimitedList()
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('descuento_maximo')
                    ->label('Descuento máx.')
                    ->formatStateUsing(fn (mixed $state): string => is_numeric($state) && (float) $state > 0 ? rtrim(rtrim(number_format((float) $state, 2), '0'), '.').' %' : '—')
                    ->tooltip('Hasta cuánto puede rebajar a un pedido cuando vende en la bodega (mayoreo).')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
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
}
