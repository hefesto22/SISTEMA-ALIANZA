<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FormaDePago;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lo que un cliente paga de su cuenta a crédito (ABO-000001). Se aplica a
 * sus facturas a crédito de la más vieja a la más nueva
 * (App\Domain\Creditos\CuentaDelCliente). Se registra en Cuentas por cobrar
 * (App\Domain\Creditos\RegistrarAbono); el mal anotado no se borra: se anula
 * con el motivo (App\Domain\Creditos\AnularAbono) y deja de contar.
 *
 * @property int $id
 * @property string|null $numero ABO-000001
 * @property int $cliente_id
 * @property int|null $bodega_id la del cliente al registrarlo
 * @property Carbon $fecha
 * @property float $monto
 * @property FormaDePago $forma
 * @property string|null $banco
 * @property string|null $referencia
 * @property string|null $nota
 * @property int|null $user_id quien lo registró
 * @property Carbon|null $anulado_at
 * @property int|null $anulado_por
 * @property string|null $motivo_anulacion
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Cliente $cliente
 * @property-read Bodega|null $bodega
 * @property-read User|null $usuario
 * @property-read User|null $anulador
 */
class Abono extends Model
{
    protected $table = 'abonos';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha'      => 'date',
            'monto'      => 'float',
            'forma'      => FormaDePago::class,
            'anulado_at' => 'datetime',
        ];
    }

    /**
     * Número legible: ABO-000001.
     */
    protected static function booted(): void
    {
        static::created(function (Abono $abono): void {
            $abono->forceFill(['numero' => 'ABO-'.str_pad((string) $abono->id, 6, '0', STR_PAD_LEFT)])->saveQuietly();
        });
    }

    public function estaAnulado(): bool
    {
        return $this->anulado_at !== null;
    }

    /**
     * Los que cuentan (no anulados).
     *
     * @param Builder<Abono> $query
     *
     * @return Builder<Abono>
     */
    public function scopeVigentes(Builder $query): Builder
    {
        return $query->whereNull('abonos.anulado_at');
    }

    /**
     * @return BelongsTo<Cliente, $this>
     */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /**
     * @return BelongsTo<Bodega, $this>
     */
    public function bodega(): BelongsTo
    {
        return $this->belongsTo(Bodega::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function anulador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulado_por')->withTrashed();
    }
}
