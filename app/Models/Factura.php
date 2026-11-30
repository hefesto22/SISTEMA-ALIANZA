<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EntregaFactura;
use App\Enums\EstadoFactura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Factura de un pedido, con número del CAI de su bodega.
 *
 * Se emite la primera vez que bodega imprime el pedido; las copias usan el
 * mismo número. Si el pedido se corrige después de impreso, esta factura
 * queda Anulada (hay que retirar la hoja y marcarla ANULADA) y al imprimir
 * de nuevo se emite otra que la sustituye (reemplaza_a_id).
 *
 * Los datos del CAI, del cliente y los montos son una copia del momento en
 * que se emitió: el historial no cambia aunque después cambie el pedido.
 *
 * @property int $id
 * @property int $pedido_id
 * @property int $bodega_id
 * @property int|null $manifiesto_id el de su pedido (el del día del pedido en su bodega)
 * @property int $cai_id
 * @property string $numero
 * @property int $correlativo
 * @property string $cai
 * @property string $rango_desde
 * @property string $rango_hasta
 * @property Carbon $fecha_limite
 * @property Carbon $fecha_emision
 * @property string $cliente_nombre el negocio (con RTN, la razón social)
 * @property string|null $cliente_rtn
 * @property string|null $cliente_propietario el nombre del cliente (la persona) cuando se emitió
 * @property string|null $cliente_identidad su DNI cuando se emitió
 * @property bool $consumidor_final salió a CONSUMIDOR FINAL (sin RTN y de hasta L 10,000)
 * @property float $subtotal
 * @property float $descuento
 * @property float $importe_exento
 * @property float $importe_gravado
 * @property float $isv
 * @property float $total
 * @property bool $a_credito se emitió a crédito
 * @property Carbon|null $vence_el a crédito: cuándo vence (30 días después de emitida)
 * @property int $impresiones
 * @property int $reintentos
 * @property Carbon|null $reintento_at
 * @property int|null $reintento_por
 * @property EstadoFactura $estado
 * @property int|null $reemplaza_a_id
 * @property int|null $emitida_por
 * @property Carbon|null $anulada_at
 * @property int|null $anulada_por
 * @property string|null $motivo_anulacion
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Pedido $pedido
 * @property-read Bodega $bodega
 * @property-read Manifiesto|null $manifiesto
 * @property-read Cai $autorizacion
 * @property-read Factura|null $reemplazaA
 * @property-read Factura|null $reemplazo
 * @property-read Collection<int, CargaFactura> $renglonesDeCarga
 * @property-read User|null $emisor
 * @property-read User|null $anulador
 */
class Factura extends Model
{
    protected $table = 'facturas';

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'estado'      => 'vigente',
        'impresiones' => 0,
        'reintentos'  => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'correlativo'      => 'integer',
            'fecha_limite'     => 'date',
            'fecha_emision'    => 'datetime',
            'subtotal'         => 'float',
            'descuento'        => 'float',
            'importe_exento'   => 'float',
            'importe_gravado'  => 'float',
            'isv'              => 'float',
            'total'            => 'float',
            'a_credito'        => 'boolean',
            'consumidor_final' => 'boolean',
            'vence_el'         => 'date',
            'impresiones'      => 'integer',
            'reintentos'       => 'integer',
            'reintento_at'     => 'datetime',
            'estado'           => EstadoFactura::class,
            'anulada_at'       => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Pedido, $this>
     */
    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }

    /**
     * @return BelongsTo<Bodega, $this>
     */
    public function bodega(): BelongsTo
    {
        return $this->belongsTo(Bodega::class);
    }

    /**
     * El manifiesto de su pedido (MAN-COP-00012).
     *
     * @return BelongsTo<Manifiesto, $this>
     */
    public function manifiesto(): BelongsTo
    {
        return $this->belongsTo(Manifiesto::class);
    }

    /**
     * El CAI con el que se emitió.
     *
     * @return BelongsTo<Cai, $this>
     */
    public function autorizacion(): BelongsTo
    {
        return $this->belongsTo(Cai::class, 'cai_id');
    }

    /**
     * La factura anulada que esta sustituye.
     *
     * @return BelongsTo<Factura, $this>
     */
    public function reemplazaA(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reemplaza_a_id');
    }

    /**
     * La factura que se emitió en lugar de esta (si se anuló).
     *
     * @return HasOne<Factura, $this>
     */
    public function reemplazo(): HasOne
    {
        return $this->hasOne(self::class, 'reemplaza_a_id');
    }

    /**
     * En qué cargas del camión ha ido (carga_factura), la más reciente al final.
     *
     * @return HasMany<CargaFactura, $this>
     */
    public function renglonesDeCarga(): HasMany
    {
        return $this->hasMany(CargaFactura::class)->orderBy('id');
    }

    /**
     * Ya se liquidó como entregada (en la liquidación de su manifiesto o en
     * una carga de antes).
     */
    public function seEntrego(): bool
    {
        return $this->renglonesDeCarga()->where('estado', EntregaFactura::Entregada->value)->exists();
    }

    /**
     * La carga en que va o en que se entregó (null si no ha ido en una, o si
     * la liquidación la mandó a otra carga y todavía no sale).
     */
    public function cargaActual(): ?CargaFactura
    {
        return $this->renglonesDeCarga
            ->filter(fn (CargaFactura $renglon): bool => in_array($renglon->estado, [EntregaFactura::EnRuta, EntregaFactura::Entregada], true))
            ->last();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function emisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'emitida_por')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function anulador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulada_por')->withTrashed();
    }

    /**
     * Las facturas de los pedidos que esta persona puede ver. Administración
     * todas y el encargado las de su bodega (la factura guarda la bodega de su
     * pedido: va directo al índice, sin pasar por pedidos).
     *
     * @param Builder<Factura> $query
     *
     * @return Builder<Factura>
     */
    public function scopeVisiblesPara(Builder $query, User $user): Builder
    {
        if ($user->veTodasLasBodegas()) {
            return $query;
        }

        if (! $user->esVendedor() && $user->bodega_id !== null) {
            return $query->where('facturas.bodega_id', $user->bodega_id);
        }

        return $query->whereIn('pedido_id', Pedido::query()->visiblePara($user)->select('id'));
    }

    public function estaAnulada(): bool
    {
        return $this->estado === EstadoFactura::Anulada;
    }

    /**
     * Rango autorizado como va impreso: "000-001-01-00000001 al 000-001-01-00005000".
     */
    public function rangoAutorizado(): string
    {
        return "{$this->rango_desde} al {$this->rango_hasta}";
    }
}
