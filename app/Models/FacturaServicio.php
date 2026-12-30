<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstadoFactura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Factura de servicios a Jaremar, una por mes
 * (App\Domain\Jaremar\FacturarServicio): no sale de un pedido, pero toma su
 * número del mismo CAI que las demás y se imprime igual
 * (App\Domain\Facturacion\FacturaMatricial).
 *
 * Los datos del CAI, del cliente y los montos son una copia del momento en
 * que se emitió.
 *
 * @property int $id
 * @property Carbon $mes el primer día del mes del servicio
 * @property int $bodega_id
 * @property int $cai_id
 * @property string $numero
 * @property int $correlativo
 * @property string $cai
 * @property string $rango_desde
 * @property string $rango_hasta
 * @property Carbon $fecha_limite
 * @property Carbon $fecha_emision
 * @property string $cliente_nombre
 * @property string $cliente_rtn
 * @property string|null $cliente_telefono
 * @property string|null $cliente_direccion
 * @property string $vendedor
 * @property float $importe_gravado
 * @property float $isv
 * @property float $total
 * @property int $impresiones
 * @property EstadoFactura $estado
 * @property int|null $reemplaza_a_id
 * @property int|null $emitida_por
 * @property Carbon|null $anulada_at
 * @property int|null $anulada_por
 * @property string|null $motivo_anulacion
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, FacturaServicioItem> $items
 * @property-read Bodega $bodega
 * @property-read FacturaServicio|null $reemplazaA
 * @property-read FacturaServicio|null $reemplazo
 * @property-read User|null $emisor
 * @property-read User|null $anulador
 */
class FacturaServicio extends Model
{
    protected $table = 'facturas_servicio';

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'estado'      => 'vigente',
        'impresiones' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mes'             => 'date',
            'correlativo'     => 'integer',
            'fecha_limite'    => 'date',
            'fecha_emision'   => 'datetime',
            'importe_gravado' => 'float',
            'isv'             => 'float',
            'total'           => 'float',
            'impresiones'     => 'integer',
            'estado'          => EstadoFactura::class,
            'anulada_at'      => 'datetime',
        ];
    }

    /**
     * Una por sede.
     *
     * @return HasMany<FacturaServicioItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(FacturaServicioItem::class)->orderBy('codigo');
    }

    /**
     * @return BelongsTo<Bodega, $this>
     */
    public function bodega(): BelongsTo
    {
        return $this->belongsTo(Bodega::class);
    }

    /**
     * La anulada que esta sustituye.
     *
     * @return BelongsTo<FacturaServicio, $this>
     */
    public function reemplazaA(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reemplaza_a_id');
    }

    /**
     * La que se emitió en lugar de esta (si se anuló).
     *
     * @return HasOne<FacturaServicio, $this>
     */
    public function reemplazo(): HasOne
    {
        return $this->hasOne(self::class, 'reemplaza_a_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function emisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'emitida_por');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function anulador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulada_por');
    }

    /**
     * @param Builder<FacturaServicio> $query
     *
     * @return Builder<FacturaServicio>
     */
    public function scopeVigentes(Builder $query): Builder
    {
        return $query->where('estado', EstadoFactura::Vigente);
    }

    public function estaAnulada(): bool
    {
        return $this->estado === EstadoFactura::Anulada;
    }
}
