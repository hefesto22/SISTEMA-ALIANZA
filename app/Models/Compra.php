<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\GuardaEnMayusculas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Compra a un proveedor que entra a UNA bodega. Número propio: COM-000001.
 * Se registra y se valida aparte (2026-12-21, pedido del cliente):
 * registrada queda por validar (RegistrarCompra::guardar): se puede editar,
 * lo que trae va en $borrador y no toca la bodega. Al validarla
 * (RegistrarCompra::validar) suma a la existencia de esa bodega, actualiza
 * costo y precio de cada producto y ya no se cambia. Se anula con
 * AnularCompra.
 *
 * @property int $id
 * @property string|null $numero
 * @property int $bodega_id
 * @property int $proveedor_id
 * @property string|null $factura_proveedor
 * @property Carbon $fecha
 * @property float $subtotal
 * @property float $isv
 * @property float $total lo que entra a la bodega (con ISV)
 * @property float|null $facturado lo que suman los productos como los trae la factura, aunque algo no haya llegado (null en las de antes: igual al total)
 * @property float|null $total_factura el que viene impreso en la factura (opcional), para ver si cuadra
 * @property string|null $notas
 * @property array<string, mixed>|null $borrador lo que trae mientras está por validar: lineas, habia y sin_isv, como los recibe RegistrarCompra
 * @property Carbon|null $validada_at
 * @property int|null $validada_por
 * @property Carbon|null $anulada_at
 * @property int|null $anulada_por
 * @property string|null $motivo_anulacion
 * @property int|null $user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Bodega $bodega
 * @property-read Proveedor $proveedor
 * @property-read User|null $usuario
 * @property-read User|null $validador
 * @property-read User|null $anulador
 */
class Compra extends Model
{
    use GuardaEnMayusculas;

    /** Lo que puede bailar por redondeo y todavía cuadra (en lempiras). */
    public const CUADRA_HASTA = 1.0;

    protected $table = 'compras';

    /** @var list<string> */
    protected $fillable = [
        'numero',
        'bodega_id',
        'proveedor_id',
        'factura_proveedor',
        'fecha',
        'subtotal',
        'isv',
        'total',
        'facturado',
        'total_factura',
        'notas',
        'borrador',
        'user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha'         => 'date',
            'subtotal'      => 'float',
            'isv'           => 'float',
            'total'         => 'float',
            'facturado'     => 'float',
            'total_factura' => 'float',
            'borrador'      => 'array',
            'validada_at'   => 'datetime',
            'anulada_at'    => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (Compra $compra): void {
            if ($compra->numero !== null) {
                return;
            }

            $compra->numero = 'COM-'.str_pad((string) $compra->id, 6, '0', STR_PAD_LEFT);
            $compra->saveQuietly();
        });
    }

    /**
     * @return BelongsTo<Bodega, $this>
     */
    public function bodega(): BelongsTo
    {
        return $this->belongsTo(Bodega::class);
    }

    /**
     * @return BelongsTo<Proveedor, $this>
     */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function validador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validada_por');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function anulador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulada_por');
    }

    /**
     * Ya entró a la bodega: no se edita.
     */
    public function estaValidada(): bool
    {
        return $this->validada_at !== null;
    }

    public function estaAnulada(): bool
    {
        return $this->anulada_at !== null;
    }

    /**
     * «Por validar», «Validada» o «Anulada».
     */
    public function estado(): string
    {
        return $this->estaAnulada() ? 'Anulada' : ($this->estaValidada() ? 'Validada' : 'Por validar');
    }

    public function colorDelEstado(): string
    {
        return $this->estaAnulada() ? 'danger' : ($this->estaValidada() ? 'success' : 'warning');
    }

    /**
     * Lo que suman los productos como los trae la factura (también lo que no
     * llegó) menos el total impreso: positivo si sobra, negativo si falta.
     * Null si no se escribió el impreso.
     */
    public function diferenciaConFactura(): ?float
    {
        return $this->total_factura === null ? null : round(($this->facturado ?? $this->total) - $this->total_factura, 2);
    }

    /**
     * Cuánto vale lo facturado que no llegó, para reclamarlo (0 si llegó todo).
     */
    public function noLlego(): float
    {
        return max(0.0, round(($this->facturado ?? $this->total) - $this->total, 2));
    }

    /**
     * Null si no se escribió el total de la factura.
     */
    public function cuadraConFactura(): ?bool
    {
        $diferencia = $this->diferenciaConFactura();

        return $diferencia === null ? null : abs($diferencia) <= self::CUADRA_HASTA;
    }

    /**
     * «Cuadra con la factura», «Faltan L. 120.00 para llegar a la factura» o
     * «Sobran L. 120.00: pasa de la factura».
     */
    public function textoDelCuadre(): ?string
    {
        $diferencia = $this->diferenciaConFactura();

        return match (true) {
            $diferencia === null      => null,
            $this->cuadraConFactura() => 'Cuadra con la factura',
            $diferencia < 0           => 'Faltan '.lempiras(abs($diferencia)).' para llegar a la factura',
            default                   => 'Sobran '.lempiras($diferencia).': pasa de la factura',
        };
    }

    /**
     * @return HasMany<CompraItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(CompraItem::class);
    }

    /**
     * Administración ve todas; los demás, las de su bodega.
     *
     * @param Builder<Compra> $query
     *
     * @return Builder<Compra>
     */
    public function scopeVisiblePara(Builder $query, User $user): Builder
    {
        if ($user->veTodasLasBodegas()) {
            return $query;
        }

        return $query->where('bodega_id', $user->bodega_id);
    }

    /**
     * @return list<string>
     */
    protected function camposEnMayusculas(): array
    {
        return ['factura_proveedor', 'notas', 'motivo_anulacion'];
    }
}
