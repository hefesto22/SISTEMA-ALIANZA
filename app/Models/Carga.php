<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Cargas\CuentaCarga;
use App\Enums\EntregaFactura;
use App\Enums\EstadoCarga;
use App\Enums\MotivoDiferencia;
use Database\Factories\CargaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * La liquidación de un manifiesto (App\Domain\Cargas\LiquidacionDelManifiesto):
 * sus facturas (cada una entregada o no), las órdenes de cambio que iban con
 * él y el dinero que regresó, con un solo cuadre. Desde el 2026-11-30 ya no
 * se carga el camión en el sistema; las cargas de antes (sin manifiesto,
 * con quién salió) se siguen viendo y se liquidan igual.
 *
 * El total es lo que debe regresar en dinero, menos lo que no se entregó, lo
 * que se entregó a crédito y lo devuelto.
 *
 * Al liquidar (App\Domain\Cargas\LiquidarCarga) se guardan las cifras:
 *   debe traer = entregado − a crédito − devuelto
 *   trajo      = efectivo + cheques + transferencias
 *   diferencia = trajo − debe traer (negativa = falta, positiva = sobra)
 *
 * @property int $id
 * @property int $bodega_id
 * @property int|null $manifiesto_id el que se liquida (las cargas de antes no tienen)
 * @property int|null $vendedor_id solo las facturas de este vendedor del manifiesto (vacío: la general, la que cierra el manifiesto)
 * @property int|null $salida número de la salida en su bodega (SAL-COP-0003): las facturas que se escogieron para el camión, de uno o varios manifiestos (App\Domain\Cargas\Salidas); sin manifiesto
 * @property Carbon $fecha
 * @property int|null $repartidor_id quién salió (solo las cargas de antes)
 * @property string|null $camion
 * @property EstadoCarga $estado
 * @property Carbon|null $empezada_at cuándo alguien empezó a liquidarla (la que se abrió sola al imprimir va vacía)
 * @property float $total_carga
 * @property float|null $entregado
 * @property float|null $no_entregado
 * @property float|null $credito lo entregado a crédito (no se cobra en la ruta)
 * @property float|null $devuelto
 * @property float|null $debe_traer
 * @property float|null $efectivo
 * @property float|null $cheques
 * @property float|null $transferencias
 * @property float|null $trajo
 * @property float|null $diferencia
 * @property MotivoDiferencia|null $motivo_diferencia por qué faltó o sobró (L 1.00 o más; en la nota, la explicación)
 * @property string|null $nota
 * @property Carbon|null $liquidada_at
 * @property int|null $liquidada_por
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Bodega $bodega
 * @property-read Manifiesto|null $manifiesto
 * @property-read User|null $vendedor
 * @property-read User|null $repartidor
 * @property-read User|null $liquidador
 * @property-read Collection<int, CargaFactura> $renglones
 * @property-read Collection<int, Factura> $facturas
 * @property-read Collection<int, CargaPago> $pagos
 * @property-read Collection<int, CargaReposicion> $cambios
 * @property-read Collection<int, Devolucion> $devoluciones
 */
class Carga extends Model
{
    /** @use HasFactory<CargaFactory> */
    use HasFactory;

    protected $table = 'cargas';

    /** @var list<string> */
    protected $fillable = [
        'bodega_id',
        'manifiesto_id',
        'vendedor_id',
        'salida',
        'fecha',
        'repartidor_id',
        'estado',
        'total_carga',
        'created_by',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'estado'      => 'en_ruta',
        'total_carga' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bodega_id'         => 'integer',
            'manifiesto_id'     => 'integer',
            'vendedor_id'       => 'integer',
            'salida'            => 'integer',
            'repartidor_id'     => 'integer',
            'fecha'             => 'date',
            'estado'            => EstadoCarga::class,
            'total_carga'       => 'float',
            'entregado'         => 'float',
            'no_entregado'      => 'float',
            'credito'           => 'float',
            'devuelto'          => 'float',
            'debe_traer'        => 'float',
            'efectivo'          => 'float',
            'cheques'           => 'float',
            'transferencias'    => 'float',
            'trajo'             => 'float',
            'diferencia'        => 'float',
            'motivo_diferencia' => MotivoDiferencia::class,
            'liquidada_at'      => 'datetime',
            'empezada_at'       => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Bodega, $this>
     */
    public function bodega(): BelongsTo
    {
        return $this->belongsTo(Bodega::class);
    }

    /**
     * @return BelongsTo<Manifiesto, $this>
     */
    public function manifiesto(): BelongsTo
    {
        return $this->belongsTo(Manifiesto::class);
    }

    /**
     * El vendedor de las facturas que liquida (solo las de un vendedor).
     *
     * @return BelongsTo<User, $this>
     */
    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'vendedor_id')->withTrashed();
    }

    /**
     * Quién salió en el camión (solo las cargas de antes).
     *
     * @return BelongsTo<User, $this>
     */
    public function repartidor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'repartidor_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function liquidador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'liquidada_por')->withTrashed();
    }

    /**
     * Cada factura de la carga con cómo terminó.
     *
     * @return HasMany<CargaFactura, $this>
     */
    public function renglones(): HasMany
    {
        return $this->hasMany(CargaFactura::class)->orderBy('id');
    }

    /**
     * @return BelongsToMany<Factura, $this>
     */
    public function facturas(): BelongsToMany
    {
        return $this->belongsToMany(Factura::class, 'carga_factura')->withPivot('estado')->withTimestamps();
    }

    /**
     * Los cheques y las transferencias que trajo.
     *
     * @return HasMany<CargaPago, $this>
     */
    public function pagos(): HasMany
    {
        return $this->hasMany(CargaPago::class)->orderBy('id');
    }

    /**
     * Los cambios por entregar que lleva (a quién y cómo terminó cada uno).
     *
     * @return HasMany<CargaReposicion, $this>
     */
    public function cambios(): HasMany
    {
        return $this->hasMany(CargaReposicion::class)->orderBy('id');
    }

    /**
     * Las devoluciones que se registraron mientras sus facturas iban en el camión.
     *
     * @return HasMany<Devolucion, $this>
     */
    public function devoluciones(): HasMany
    {
        return $this->hasMany(Devolucion::class);
    }

    /**
     * Administración ve todas; los demás, las de su bodega.
     *
     * @param Builder<Carga> $query
     *
     * @return Builder<Carga>
     */
    public function scopeVisiblesPara(Builder $query, User $user): Builder
    {
        if ($user->veTodasLasBodegas()) {
            return $query;
        }

        return $user->bodega_id === null ? $query->whereRaw('1 = 0') : $query->where('bodega_id', $user->bodega_id);
    }

    /**
     * "CAR-000123".
     */
    public function numero(): string
    {
        return sprintf('CAR-%06d', $this->id);
    }

    /**
     * Cómo se nombra: el código del manifiesto que liquida ("MAN-COP-00067"),
     * con el vendedor si es solo lo suyo ("MAN-COP-00067 · HO48 · HUMBERTO"); una
     * salida, su número ("SAL-COP-0003"); o, si es una carga de antes, su
     * número ("CAR-000123").
     */
    public function nombre(): string
    {
        if ($this->salida !== null) {
            return sprintf('SAL-%s-%04d', $this->bodega->codigo, $this->salida);
        }

        $manifiesto = $this->manifiesto;

        if ($manifiesto === null) {
            return $this->numero();
        }

        return $this->vendedor_id === null ? $manifiesto->codigo : $manifiesto->codigo.' · '.$this->nombreDelVendedor();
    }

    /**
     * Una salida: las facturas que se escogieron para el camión, de uno o
     * varios manifiestos (App\Domain\Cargas\Salidas).
     */
    public function esSalida(): bool
    {
        return $this->salida !== null;
    }

    /**
     * Solo las facturas de un vendedor (no la general del manifiesto).
     */
    public function esDeUnVendedor(): bool
    {
        return $this->vendedor_id !== null;
    }

    /**
     * "HO48 · HUMBERTO MARTINEZ" (o solo el nombre, sin código).
     */
    public function nombreDelVendedor(): string
    {
        $vendedor = $this->vendedor;

        if ($vendedor === null) {
            return '';
        }

        return filled($vendedor->codigo) ? $vendedor->codigo.' · '.$vendedor->name : $vendedor->name;
    }

    public function enRuta(): bool
    {
        return $this->estado === EstadoCarga::EnRuta;
    }

    /**
     * Alguien ya empezó a liquidarla («Liquidar» o la pantalla de liquidar).
     * La que se abrió sola al imprimir las facturas todavía no.
     */
    public function empezada(): bool
    {
        return $this->empezada_at !== null;
    }

    /**
     * "Cuadra", "Cuadra (redondeo de 40 centavos)", "Falta L. 120.00" o
     * "Sobra L. 15.00" (vacío si no se ha liquidado).
     */
    public function diferenciaTexto(): string
    {
        return $this->diferencia === null ? '' : CuentaCarga::texto($this->diferencia);
    }

    /**
     * Verde si cuadra (también con redondeo de centavos), rojo si falta, amarillo si sobra.
     */
    public function colorDiferencia(): string
    {
        if ($this->diferencia === null) {
            return 'gray';
        }

        return match (CuentaCarga::tipo($this->diferencia)) {
            CuentaCarga::FALTA => 'danger',
            CuentaCarga::SOBRA => 'warning',
            default            => 'success',
        };
    }

    /**
     * La carga en ruta donde va la factura (null si no va en ninguna).
     */
    public static function enRutaDe(int $facturaId): ?self
    {
        $cargaId = CargaFactura::query()
            ->where('factura_id', $facturaId)
            ->where('estado', EntregaFactura::EnRuta->value)
            ->value('carga_id');

        return is_numeric($cargaId) ? self::query()->find((int) $cargaId) : null;
    }
}
