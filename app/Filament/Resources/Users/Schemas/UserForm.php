<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Schemas;

use App\Enums\Rol;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Schemas\Components\TelefonoHondurasField;
use App\Filament\Support\Acceso;
use App\Models\Pedido;
use App\Models\Ruta;
use App\Models\User;
use App\Support\Texto;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\GridDirection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

/**
 * El usuario en una sola vista: a la izquierda sus datos y su rol (con lo
 * que pide cada rol: las rutas del vendedor, el descuento del de bodega); a
 * la derecha la foto, si está activo y su último acceso.
 *
 * - Al escribir el código se llena solo el correo (HO47 →
 *   ho47@alianzahozana.local) si no se ha escrito otro: con el código basta
 *   para entrar.
 * - Los roles se marcan: se ven todos, con lo que hace cada uno.
 * - El navegador no llena el correo ni la contraseña con los de quien está
 *   creando el usuario.
 */
class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Group::make([
                    self::datos(),
                    self::rolYBodega(),
                ])->columnSpan(['lg' => 2]),

                Group::make([
                    self::cuenta(),
                ])->columnSpan(['lg' => 1]),
            ]);
    }

    private static function datos(): Section
    {
        return Section::make('Datos')
            ->icon('heroicon-o-user')
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                TextInput::make('name')
                    ->label('Nombre completo')
                    ->required()
                    ->maxLength(255)
                    ->placeholder('Ej: Juan Pérez')
                    ->columnSpanFull(),
                TextInput::make('codigo')
                    ->label('Código')
                    ->placeholder('Ej: HO01')
                    ->maxLength(20)
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state, ?string $old): void {
                        self::correoDelCodigo($get, $set, $state, $old);
                    })
                    ->mutateStateForValidationUsing(fn (?string $state): ?string => filled($state) ? Texto::mayusculas($state) : $state)
                    ->unique(ignoreRecord: true)
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? Texto::mayusculas($state) : null)
                    ->helperText('Con el código entra sin escribir el correo.'),
                TelefonoHondurasField::make('phone', 'Teléfono')
                    ->formatStateUsing(fn (?string $state): ?string => self::telefono($state))
                    ->helperText(null),
                TextInput::make('email')
                    ->label('Correo')
                    ->email()
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->maxLength(255)
                    ->autocomplete('off')
                    ->placeholder('Se llena con el código'),
                TextInput::make('password')
                    ->label('Contraseña')
                    ->password()
                    ->revealable()
                    ->autocomplete('new-password')
                    ->dehydrateStateUsing(fn (string $state): string => Hash::make($state))
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->rule(Password::default())
                    ->placeholder(fn (string $operation): string => $operation === 'edit' ? 'Vacía: se queda la que tiene' : 'Mínimo 8 caracteres'),
            ]);
    }

    private static function rolYBodega(): Section
    {
        return Section::make('Rol y bodega')
            ->icon('heroicon-o-shield-check')
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                CheckboxList::make('roles')
                    ->label('Rol')
                    // Solo un super admin puede dar el rol de super admin.
                    ->relationship('roles', 'name', fn (Builder $query): Builder => self::rolesQuePuedeDar($query))
                    // Las opciones van aparte, en orden (la consulta de la relación
                    // lleva DISTINCT y Postgres no la deja ordenar por otra cosa).
                    ->options(fn (): array => self::opcionesDeRoles())
                    ->descriptions(fn (): array => self::opcionesDeRoles(descripciones: true))
                    ->columns(['md' => 2, 'xl' => 3])
                    ->gridDirection(GridDirection::Row)
                    ->live()
                    // Nadie se cambia sus propios roles.
                    ->disabled(fn (?User $record): bool => self::esElMismo($record))
                    ->helperText(fn (?User $record): ?string => self::esElMismo($record) ? 'Sus propios roles los cambia otro administrador.' : null)
                    ->columnSpanFull(),
                Select::make('bodega_id')
                    ->label('Bodega')
                    ->relationship('bodega', 'nombre')
                    ->preload()
                    ->placeholder('Sin bodega (administración)'),
                TextInput::make('descuento_maximo')
                    ->label('Descuento máximo')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(100)
                    ->step(0.5)
                    ->suffix('%')
                    ->default(0)
                    ->required()
                    ->visible(fn (Get $get): bool => self::tieneRol($get('roles'), Rol::Bodega) || self::tieneRol($get('roles'), Rol::Vendedor))
                    ->helperText(fn (Get $get): string => self::tieneRol($get('roles'), Rol::Vendedor)
                        ? 'Hasta cuánto le puede rebajar a un pedido de un cliente mayorista. 0 = no da descuento. Nunca baja del costo.'
                        : 'Venta en bodega (mayoreo): hasta cuánto le rebaja a un pedido. 0 = no da descuento. Nunca baja del costo.'),
                Select::make('descuento_proveedor_id')
                    ->label('Descuento solo en productos de')
                    ->relationship('descuentoProveedor', 'nombre')
                    ->searchable()
                    ->preload()
                    ->placeholder('Todos los proveedores')
                    ->visible(fn (Get $get): bool => self::tieneRol($get('roles'), Rol::Bodega) || self::tieneRol($get('roles'), Rol::Vendedor))
                    ->helperText('Vacío: el descuento va a todos los productos. Con un proveedor (ej. EDT), solo a los de ese proveedor.'),
                Toggle::make('factura_el_mismo_dia')
                    ->label('Se factura el mismo día')
                    ->visible(fn (Get $get): bool => self::tieneRol($get('roles'), Rol::Vendedor))
                    ->helperText(fn (): string => self::ayudaDelMismoDia())
                    ->columnSpanFull(),
                Select::make('rutas')
                    ->label('Rutas')
                    ->relationship(
                        'rutas',
                        'nombre',
                        fn (Builder $query): Builder => $query->with('bodega')->orderBy('nombre'),
                    )
                    ->getOptionLabelFromRecordUsing(fn (Ruta $record): string => "{$record->nombre} · {$record->bodega->codigo}".($record->activa ? '' : ' (inactiva)'))
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->placeholder('Escoja sus rutas')
                    ->visible(fn (Get $get): bool => self::tieneRol($get('roles'), Rol::Vendedor))
                    ->helperText('Rutas que trabaja el vendedor: solo ve y crea clientes de sus municipios. Se arman en Administración → Rutas.')
                    ->columnSpanFull(),
            ]);
    }

    private static function cuenta(): Section
    {
        return Section::make('Cuenta')
            ->icon('heroicon-o-power')
            ->schema([
                FileUpload::make('avatar_url')
                    ->label('Foto')
                    ->image()
                    ->avatar()
                    ->directory('avatars')
                    ->maxSize(2048)
                    ->helperText('PNG o JPG, hasta 2 MB.'),
                Toggle::make('is_active')
                    ->label('Activo')
                    ->default(true)
                    ->onColor('success')
                    ->offColor('danger')
                    // Ni uno mismo ni el único super admin activo se pueden desactivar.
                    ->disabled(fn (?User $record): bool => self::esElMismo($record) || ($record?->esUltimoSuperAdminActivo() ?? false))
                    ->helperText('Si se apaga, no puede entrar y se le cierra la sesión.'),
                TextEntry::make('ultimo_acceso')
                    ->label('Último acceso')
                    ->state(fn (?User $record): mixed => $record?->last_login_at)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('Nunca')
                    ->visibleOn('edit'),
            ]);
    }

    /**
     * Lo que dice debajo de "Se factura el mismo día", con la hora de config.
     */
    private static function ayudaDelMismoDia(): string
    {
        $desde = Pedido::horaEnQueBodegaVeLasDelDia();

        return 'Bodega ve sus preventas desde que las guarda, para validarlas, imprimirlas y liquidarlas el mismo día.'
            .($desde !== null ? ' Las de los demás vendedores, bodega las ve a partir de las '.$desde->format('g:i a').' del día en que se levantan.' : '');
    }

    /**
     * Los roles para marcar, [id => nombre] o, con $descripciones, [id => lo
     * que hace]. Los mismos que deja dar rolesQuePuedeDar(): primero
     * administrador, bodega y vendedor; después los demás.
     *
     * @return array<int, string>
     */
    private static function opcionesDeRoles(bool $descripciones = false): array
    {
        $usuario = Acceso::usuario();
        $query = Role::query()->orderBy('name');

        if ($usuario === null || ! $usuario->esSuperAdmin()) {
            $query->where('name', '!=', Utils::getSuperAdminName());
        }

        $orden = array_flip([Rol::Administrador->value, Rol::Bodega->value, Rol::Vendedor->value, Rol::Promociones->value]);
        $roles = $query->get()->sortBy(fn (Role $rol): int => $orden[(string) $rol->getAttribute('name')] ?? 9);
        $opciones = [];

        foreach ($roles as $rol) {
            $nombre = (string) $rol->getAttribute('name');
            $texto = $descripciones ? UserResource::descripcionDeRol($nombre) : UserResource::etiquetaDeRol($nombre);

            if ($texto !== null) {
                $opciones[(int) $rol->getKey()] = $texto;
            }
        }

        return $opciones;
    }

    /**
     * Al escribir el código se pone el correo que le toca, si el correo está
     * vacío o es el que tocaba con el código de antes.
     */
    private static function correoDelCodigo(Get $get, Set $set, ?string $codigo, ?string $antes): void
    {
        $correo = $get('email');

        if (filled($correo) && $correo !== self::correoDe($antes)) {
            return;
        }

        $set('email', self::correoDe($codigo));
    }

    /**
     * HO47 → ho47@alianzahozana.local (null sin código).
     */
    private static function correoDe(?string $codigo): ?string
    {
        $codigo = (string) preg_replace('/\s+/', '', (string) $codigo);

        return $codigo === '' ? null : mb_strtolower($codigo).'@'.User::DOMINIO_INTERNO;
    }

    /**
     * Los teléfonos guardados con +504, espacios o guion quedan en sus 8
     * dígitos (así los pide el campo).
     */
    private static function telefono(?string $telefono): ?string
    {
        if ($telefono === null || $telefono === '') {
            return null;
        }

        $digitos = (string) preg_replace('/\D/', '', $telefono);

        return strlen($digitos) === 11 && str_starts_with($digitos, '504') ? substr($digitos, 3) : $digitos;
    }

    /**
     * Los roles que puede asignar quien edita: todos menos super admin,
     * salvo que él mismo sea super admin.
     *
     * @param Builder<Model> $query
     *
     * @return Builder<Model>
     */
    private static function rolesQuePuedeDar(Builder $query): Builder
    {
        $usuario = Acceso::usuario();

        return $usuario !== null && $usuario->esSuperAdmin()
            ? $query
            : $query->where('name', '!=', Utils::getSuperAdminName());
    }

    private static function esElMismo(?User $record): bool
    {
        $usuario = Acceso::usuario();

        return $record !== null && $usuario !== null && $record->is($usuario);
    }

    /**
     * Si entre los roles escogidos (ids) está $rol.
     */
    private static function tieneRol(mixed $roles, Rol $rol): bool
    {
        if (! is_array($roles) || $roles === []) {
            return false;
        }

        $id = Role::query()->where('name', $rol->value)->value('id');

        return $id !== null && in_array((string) $id, array_map(strval(...), $roles), true);
    }
}
