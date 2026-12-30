<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\Rol;
use App\Models\Concerns\GuardaEnMayusculas;
use App\Traits\HasAuditFields;
use BezhanSalleh\FilamentShield\Support\Utils as ShieldUtils;
use BezhanSalleh\FilamentShield\Traits\HasPanelShield;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;
use stdClass;

class User extends Authenticatable implements FilamentUser
{
    use GuardaEnMayusculas;
    use HasAuditFields;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasPanelShield;
    use HasRoles;
    use LogsActivity;
    use Notifiable;
    use SoftDeletes;

    /**
     * Dominio de los correos que salen del código (HO01 → ho01@alianzahozana.local):
     * no son correos de verdad, el personal entra con el código.
     */
    public const DOMINIO_INTERNO = 'alianzahozana.local';

    /** @var list<string> */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'bodega_id',
        'codigo',
        'avatar_url',
        'is_active',
        'descuento_maximo',
        'descuento_proveedor_id',
        'bonificaciones_extra',
        'last_login_at',
        'last_login_ip',
        'created_by',
        'updated_by',
        'deleted_by',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at'      => 'datetime',
            'password'               => 'hashed',
            'is_active'              => 'boolean',
            'last_login_at'          => 'datetime',
            'descuento_maximo'       => 'float',
            'descuento_proveedor_id' => 'integer',
            'bonificaciones_extra'   => 'boolean',
        ];
    }

    /**
     * Bloquea el acceso al panel para usuarios inactivos o sin rol.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return $this->hasAnyRole([
            ShieldUtils::getSuperAdminName(),
            ShieldUtils::getPanelUserRoleName(),
            Rol::Administrador->value,
            Rol::Bodega->value,
            Rol::Vendedor->value,
            Rol::Promociones->value,
            Rol::FacturasJaremar->value,
        ]);
    }

    /**
     * Configuración de Activity Log — solo cambios significativos.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email', 'phone', 'bodega_id', 'is_active'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->setDescriptionForEvent(fn (string $eventName): string => "Usuario {$eventName}");
    }

    /**
     * Registra el último login exitoso.
     */
    public function recordLogin(string $ip): void
    {
        $this->update([
            'last_login_at' => now(),
            'last_login_ip' => $ip,
        ]);
    }

    // ─── Super admin y bajas ───────────────────────────────────

    /**
     * Nunca se queda el sistema sin un super admin activo, y al desactivar a
     * alguien se le cierra el "Recordarme" (la cookie deja de servir). El
     * correo se guarda en minúsculas (al entrar se busca así).
     */
    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->isDirty('email')) {
                $user->email = mb_strtolower(trim($user->email));
            }
        });

        static::updating(function (User $user): void {
            if (! $user->isDirty('is_active') || $user->is_active) {
                return;
            }

            if ((bool) $user->getOriginal('is_active') && $user->esSuperAdmin() && ! $user->hayOtroSuperAdminActivo()) {
                throw new ReglaNegocioException('No se puede desactivar al único super administrador activo.');
            }

            $user->setRememberToken(Str::random(60));
        });

        static::deleting(function (User $user): void {
            if ($user->esSuperAdmin() && ! $user->hayOtroSuperAdminActivo()) {
                throw new ReglaNegocioException('No se puede eliminar al único super administrador activo.');
            }
        });
    }

    public function esSuperAdmin(): bool
    {
        return $this->hasRole(ShieldUtils::getSuperAdminName());
    }

    public function hayOtroSuperAdminActivo(): bool
    {
        return self::query()
            ->whereKeyNot($this->id)
            ->where('is_active', true)
            ->whereHas('roles', fn (Builder $q): Builder => $q->where('name', ShieldUtils::getSuperAdminName()))
            ->exists();
    }

    public function esUltimoSuperAdminActivo(): bool
    {
        return $this->is_active && $this->esSuperAdmin() && ! $this->hayOtroSuperAdminActivo();
    }

    /**
     * Tiene pedidos (como vendedor): no se elimina, se desactiva, para que
     * sus pedidos y facturas sigan con su nombre.
     */
    public function tienePedidos(): bool
    {
        return Pedido::query()->where('vendedor_id', $this->id)->exists();
    }

    // ─── Bodega y rol de trabajo ──────────────────────────────

    /**
     * @return BelongsTo<Bodega, $this>
     */
    public function bodega(): BelongsTo
    {
        return $this->belongsTo(Bodega::class);
    }

    /**
     * Si su descuento es solo en los productos de un proveedor (vacío: en todo).
     *
     * @return BelongsTo<Proveedor, $this>
     */
    public function descuentoProveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'descuento_proveedor_id');
    }

    /**
     * Rutas que trabaja el vendedor. Solo ve los clientes de sus municipios.
     *
     * @return BelongsToMany<Ruta, $this>
     */
    public function rutas(): BelongsToMany
    {
        return $this->belongsToMany(Ruta::class, 'ruta_vendedor');
    }

    /**
     * Municipios donde puede trabajar (los de sus rutas activas):
     * null = sin límite (no es vendedor); lista vacía = vendedor sin rutas.
     *
     * @return list<int>|null
     */
    public function municipiosDeRuta(): ?array
    {
        if (! $this->esVendedor()) {
            return null;
        }

        return array_values(Ruta::municipiosDe($this)
            ->distinct()
            ->pluck('ruta_municipio.municipio_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * Super admin y administración ven y validan pedidos de todas las bodegas.
     */
    public function veTodasLasBodegas(): bool
    {
        return $this->hasAnyRole([ShieldUtils::getSuperAdminName(), Rol::Administrador->value]);
    }

    /**
     * Pone las promociones y los planes del proveedor, de todas las bodegas:
     * super admin, administración y el rol Promociones (2026-12-16). El
     * encargado de bodega y el vendedor solo las ven.
     */
    public function poneLasPromociones(): bool
    {
        return $this->veTodasLasBodegas() || $this->hasRole(Rol::Promociones->value);
    }

    /**
     * Vendedor de ruta: solo ve y edita los pedidos que él levantó.
     */
    public function esVendedor(): bool
    {
        return $this->hasRole(Rol::Vendedor->value) && ! $this->veTodasLasBodegas();
    }

    /**
     * Vende en la bodega (mayoreo): usuario de bodega con bodega asignada que
     * no es vendedor de ruta. Puede dar descuento hasta `descuento_maximo`.
     */
    public function vendeEnBodega(): bool
    {
        return $this->bodega_id !== null
            && $this->hasRole(Rol::Bodega->value)
            && ! $this->hasRole(Rol::Vendedor->value);
    }

    /**
     * Puede marcar o quitar a un cliente como mayorista: administración, el
     * encargado de bodega y el vendedor de ruta que tiene descuento (se lo da
     * a los mayoristas: VentaEnBodega::topeDeDescuento).
     */
    public function marcaMayoristas(): bool
    {
        return $this->veTodasLasBodegas()
            || $this->hasRole(Rol::Bodega->value)
            || ($this->hasRole(Rol::Vendedor->value) && $this->descuento_maximo > 0);
    }

    // ─── Relaciones jerárquicas ───────────────────────────────

    /**
     * Usuarios creados directamente por este usuario.
     *
     * @return HasMany<User, $this>
     */
    public function createdUsers(): HasMany
    {
        return $this->hasMany(self::class, 'created_by');
    }

    /**
     * IDs de toda la rama descendente (hijos, nietos, bisnietos…).
     *
     * Implementado con CTE recursivo de PostgreSQL — UNA sola query
     * sin importar la profundidad del árbol. Reemplaza la versión
     * recursiva PHP que generaba N+1 (un query por cada usuario).
     *
     * Para árboles típicos de empresa (5-10 niveles, 100-1000 usuarios)
     * pasa de ~1000ms a ~5ms.
     *
     * @return array<int, int>
     */
    public function getDescendantIds(): array
    {
        $sql = <<<'SQL'
            WITH RECURSIVE descendientes AS (
                SELECT id
                FROM users
                WHERE created_by = ?
                  AND deleted_at IS NULL

                UNION ALL

                SELECT u.id
                FROM users u
                INNER JOIN descendientes d ON u.created_by = d.id
                WHERE u.deleted_at IS NULL
            )
            SELECT id FROM descendientes
        SQL;

        return array_map(
            static fn (stdClass $row): int => (int) $row->id, // @phpstan-ignore-line property.notFound
            DB::select($sql, [$this->id])
        );
    }

    /**
     * IDs visibles para este usuario: él mismo + descendientes.
     *
     * @return array<int, int>
     */
    public function getVisibleUserIds(): array
    {
        return array_merge([$this->id], $this->getDescendantIds());
    }

    // ─── Scopes ───────────────────────────────────────────────

    /**
     * @param Builder<User> $query
     *
     * @return Builder<User>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param Builder<User> $query
     *
     * @return Builder<User>
     */
    public function scopeInactive(Builder $query): Builder
    {
        return $query->where('is_active', false);
    }

    /**
     * Filtra usuarios visibles según jerarquía.
     * Super admin ve todos; el resto solo su rama descendente.
     *
     * @param Builder<User> $query
     *
     * @return Builder<User>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->hasRole(ShieldUtils::getSuperAdminName())) {
            return $query;
        }

        return $query->whereIn('id', $user->getVisibleUserIds());
    }

    /**
     * @return list<string>
     */
    protected function camposEnMayusculas(): array
    {
        return ['name'];
    }
}
