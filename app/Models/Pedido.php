<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AccionBitacora;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Models\Concerns\GuardaEnMayusculas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Pedido de preventa levantado por un vendedor en ruta.
 *
 * Mientras está Pendiente los precios son informativos (los del día en que
 * se levantó). Al validar, bodega confirma qué sale y el pedido se recalcula
 * con el precio VIGENTE en ese momento; queda Por imprimir. Al imprimirlo
 * pasa a Impreso y se emite su factura (con CAI). Si se corrige después de
 * impreso, la factura se anula y el pedido vuelve a Por imprimir: al
 * reimprimirlo sale una factura nueva que sustituye a la anulada.
 *
 * subtotal = bruto (sin ISV), descuento = promociones y descuento de venta
 * en bodega (`descuento_mayoreo`, la parte que no es promoción), ISV sobre
 * lo neto, total = subtotal − descuento + ISV.
 *
 * Venta en bodega (`en_bodega`): la hace un usuario de bodega al cliente que
 * llega; puede llevar un descuento a todo el pedido
 * (`descuento_mayoreo_porcentaje`, hasta el tope del usuario y sin bajar del
 * costo), se valida al guardar y no cuenta para comisiones. Si el cliente se
 * lo lleva (`se_lo_lleva`), no va en camión.
 *
 * Fuera de ruta: el vendedor le vendió a un cliente que no es de sus rutas;
 * se permite, pero queda marcado con el motivo.
 *
 * Ruta (ruta_id): la ruta en que se vendió; queda fija al emitir la primera
 * factura (EmitirFactura) y sale en la factura y en las sublistas.
 *
 * Manifiesto (manifiesto_id): el del día del pedido en su bodega; lo abre
 * sola la primera preventa del día (Manifiesto::delDia, al crearlo) y su
 * factura va en el mismo.
 *
 * @property int $id
 * @property string|null $numero
 * @property int $bodega_id
 * @property int|null $manifiesto_id
 * @property int $cliente_id
 * @property int $vendedor_id
 * @property int|null $ruta_id
 * @property EstadoPedido $estado
 * @property Carbon $fecha
 * @property string|null $notas
 * @property bool $fuera_de_ruta
 * @property string|null $motivo_fuera_ruta
 * @property bool $en_bodega
 * @property bool $se_lo_lleva
 * @property bool $a_credito venta a crédito (30 días); sin marcar, al contado
 * @property bool $bonificacion_extra «Bonificación extra»: todo sale en L 0.00 (RecalcularPedido)
 * @property bool $promocion_aparte «La promoción se valida aparte»: sale sin promociones (se registran a mano; RecalcularPedido)
 * @property float $descuento_mayoreo_porcentaje
 * @property int|null $descuento_proveedor_id el descuento va solo a los productos de este proveedor (vacío: a todos)
 * @property float $descuento_mayoreo
 * @property float $subtotal
 * @property float $descuento
 * @property float $isv
 * @property float $total
 * @property int|null $validado_por
 * @property Carbon|null $validado_at
 * @property int $impresiones
 * @property Carbon|null $impreso_at
 * @property int|null $impreso_por
 * @property Carbon|null $corregido_at
 * @property int|null $corregido_por
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Bodega $bodega
 * @property-read Manifiesto|null $manifiesto
 * @property-read Cliente $cliente
 * @property-read User $vendedor
 * @property-read Ruta|null $ruta
 * @property-read User|null $validador
 * @property-read User|null $impresor
 * @property-read User|null $corrector
 * @property-read Factura|null $factura
 */
class Pedido extends Model
{
    use GuardaEnMayusculas;

    protected $table = 'pedidos';

    /** @var list<string> */
    protected $fillable = [
        'numero',
        'bodega_id',
        'cliente_id',
        'vendedor_id',
        'estado',
        'fecha',
        'notas',
        'fuera_de_ruta',
        'motivo_fuera_ruta',
        'en_bodega',
        'se_lo_lleva',
        'a_credito',
        'bonificacion_extra',
        'promocion_aparte',
        'descuento_mayoreo_porcentaje',
        'descuento_proveedor_id',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'estado'                       => 'pendiente',
        'fuera_de_ruta'                => false,
        'en_bodega'                    => false,
        'se_lo_lleva'                  => false,
        'a_credito'                    => false,
        'bonificacion_extra'           => false,
        'promocion_aparte'             => false,
        'descuento_mayoreo_porcentaje' => 0,
        'descuento_mayoreo'            => 0,
        'impresiones'                  => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'estado'                       => EstadoPedido::class,
            'fecha'                        => 'date',
            'fuera_de_ruta'                => 'boolean',
            'en_bodega'                    => 'boolean',
            'se_lo_lleva'                  => 'boolean',
            'a_credito'                    => 'boolean',
            'bonificacion_extra'           => 'boolean',
            'promocion_aparte'             => 'boolean',
            'descuento_mayoreo_porcentaje' => 'float',
            'descuento_proveedor_id'       => 'integer',
            'descuento_mayoreo'            => 'float',
            'subtotal'                     => 'float',
            'descuento'                    => 'float',
            'isv'                          => 'float',
            'total'                        => 'float',
            'validado_at'                  => 'datetime',
            'impresiones'                  => 'integer',
            'impreso_at'                   => 'datetime',
            'corregido_at'                 => 'datetime',
        ];
    }

    /**
     * Al crearse entra al manifiesto abierto del día de su bodega (la primera
     * preventa del día lo abre). Después, número legible por bodega:
     * COP-000123.
     */
    protected static function booted(): void
    {
        static::creating(function (Pedido $pedido): void {
            if ($pedido->manifiesto_id === null) {
                $pedido->manifiesto_id = Manifiesto::delDia($pedido->bodega_id, $pedido->fecha)->id;
            }
        });

        static::created(function (Pedido $pedido): void {
            if ($pedido->numero === null) {
                $prefijo = (string) (Bodega::query()->whereKey($pedido->bodega_id)->value('codigo') ?? 'PED');
                $pedido->numero = $prefijo.'-'.str_pad((string) $pedido->id, 6, '0', STR_PAD_LEFT);
                $pedido->saveQuietly();
            }

            // En la bitácora: quien la levantó (sin nadie en el sistema, su vendedor).
            $quien = Auth::user();
            $quien = $quien instanceof User ? $quien : User::query()->find($pedido->vendedor_id);
            Bitacora::anotar($pedido->manifiesto_id, AccionBitacora::Preventa, Bitacora::delPedido($pedido).($pedido->en_bodega ? ' · venta en bodega' : ''), $quien, $pedido->id);
        });
    }

    /**
     * Lo que se le quitó por promociones (sin el descuento de venta en bodega).
     */
    public function descuentoPromociones(): float
    {
        return round($this->descuento - $this->descuento_mayoreo, 2);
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
     * @return BelongsTo<Cliente, $this>
     */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function vendedor(): BelongsTo
    {
        // Aunque el usuario se haya eliminado, sus pedidos siguen siendo suyos.
        return $this->belongsTo(User::class, 'vendedor_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Ruta, $this>
     */
    public function ruta(): BelongsTo
    {
        return $this->belongsTo(Ruta::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function validador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validado_por')->withTrashed();
    }

    /**
     * Quién lo imprimió la última vez.
     *
     * @return BelongsTo<User, $this>
     */
    public function impresor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'impreso_por')->withTrashed();
    }

    /**
     * Quién lo corrigió después de validado (la última vez).
     *
     * @return BelongsTo<User, $this>
     */
    public function corrector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corregido_por')->withTrashed();
    }

    /**
     * @return HasMany<PedidoItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PedidoItem::class);
    }

    /**
     * Todas sus facturas, vigentes y anuladas, de la más vieja a la más nueva.
     *
     * @return HasMany<Factura, $this>
     */
    public function facturas(): HasMany
    {
        return $this->hasMany(Factura::class)->orderBy('id');
    }

    /**
     * La factura que vale (a lo más hay una vigente).
     *
     * @return HasOne<Factura, $this>
     */
    public function factura(): HasOne
    {
        return $this->hasOne(Factura::class)->where('estado', EstadoFactura::Vigente);
    }

    /**
     * La factura anulada que todavía no tiene otra que la sustituya: al
     * reimprimir, la nueva dice que reemplaza a esta y que hay que retirarla.
     */
    public function facturaPorSustituir(): ?Factura
    {
        return $this->facturas()
            ->reorder()
            ->where('estado', EstadoFactura::Anulada)
            ->whereDoesntHave('reemplazo')
            ->latest('id')
            ->first();
    }

    public function estaPendiente(): bool
    {
        return $this->estado === EstadoPedido::Pendiente;
    }

    /**
     * Ya pasó por bodega: por imprimir o impreso.
     */
    public function estaValidado(): bool
    {
        return $this->estado->estaValidado();
    }

    /**
     * Ya se había impreso y lo corrigieron: hay que volver a imprimirlo.
     */
    public function esReimpresion(): bool
    {
        return $this->estado === EstadoPedido::PorImprimir && $this->impresiones > 0;
    }

    /**
     * Un impreso se corrige solo el día en que se imprimió su factura (se
     * anula y sale otra con la misma fecha) y mientras no se haya liquidado
     * (entregado). Después, lo que el cliente devuelva va como devolución
     * (nota de crédito o cambio) y lo que pida de más, en un pedido nuevo.
     * Por imprimir se corrige siempre.
     */
    public function seCorrigeTodavia(): bool
    {
        if ($this->estado !== EstadoPedido::Impreso) {
            return true;
        }

        $factura = $this->factura;

        return $factura === null || ($factura->fecha_emision->isToday() && ! $factura->seEntrego());
    }

    /**
     * Quién ve qué (lista, ver, editar, hoja):
     *  - Super admin y administración: todos los pedidos, de todas las bodegas.
     *  - Vendedor: los que él levantó HOY, MIENTRAS están pendientes, para
     *    editarlos o anularlos. En cuanto bodega los valida dejan de salirle;
     *    de ahí en adelante solo bodega los corrige. Los que levantó otro
     *    día tampoco le salen (2026-12-17, pedido del cliente: "solo las
     *    preventas que hizo en el día, ya que las otras ya se estarán
     *    validando"). Cuenta el día en que lo levantó (created_at), no la
     *    fecha del pedido: si le pone otra fecha, igual le sigue saliendo hoy.
     *  - Encargado de bodega: los de su bodega (la del pedido, que es la del
     *    vendedor cuando lo levantó). Si después mueven al vendedor a otra
     *    bodega, su historial no se va con él. Las preventas pendientes con
     *    fecha de HOY (el manifiesto de hoy) no le salen hasta la hora de
     *    config pedidos.bodega_ve_las_del_dia_desde (11:59 pm), salvo las que
     *    él escogió en «Salen hoy» (App\Domain\Pedidos\SalenHoy; en la
     *    bitácora, AccionBitacora::SaleHoy) y las que levantó él mismo,
     *    aunque sean a nombre de otro. 2026-12-18, pedido del cliente: lo de
     *    hoy se imprime mañana; desde el 2026-12-19 el encargado escoge lo
     *    que sale el mismo día (antes era por vendedor: "Se factura el mismo
     *    día"). La que bodega levanta con fecha de ayer (se le olvidó al
     *    vendedor) va al manifiesto de ayer y se ve de una vez.
     *
     * @param Builder<Pedido> $query
     *
     * @return Builder<Pedido>
     */
    public function scopeVisiblePara(Builder $query, User $user): Builder
    {
        if (! $user->veTodasLasBodegas() && $user->esVendedor()) {
            return $query->where('pedidos.vendedor_id', $user->id)
                ->where('pedidos.estado', EstadoPedido::Pendiente)
                ->whereDate('pedidos.created_at', today());
        }

        $query = $this->scopeDelAlcanceDe($query, $user);

        if ($user->veTodasLasBodegas() || ! self::bodegaEsperaLasDeHoy()) {
            return $query;
        }

        // La misma regla que bodegaTodaviaNoLoVe, en SQL.
        return $query->where(fn (Builder $q): Builder => $q
            ->where('pedidos.estado', '!=', EstadoPedido::Pendiente)
            ->orWhere('pedidos.fecha', '<', today())
            ->orWhere('pedidos.vendedor_id', $user->id)
            ->orWhereIn('pedidos.id', self::yaLosVeBodega($user)));
    }

    /**
     * Los pedidos de hoy que bodega ya ve, según la bitácora: los que se
     * escogieron en «Salen hoy» y los que levantó este mismo usuario.
     *
     * @return Builder<Bitacora>
     */
    private static function yaLosVeBodega(User $user): Builder
    {
        return Bitacora::query()
            ->whereNotNull('pedido_id')
            ->where(fn (Builder $q): Builder => $q
                ->where('accion', AccionBitacora::SaleHoy)
                ->orWhere(fn (Builder $q): Builder => $q->where('accion', AccionBitacora::Preventa)->where('user_id', $user->id)))
            ->select('pedido_id');
    }

    /**
     * Lo que le toca a cada quien en CUALQUIER estado (el vendedor: todos los
     * suyos). No es para mostrarle pedidos al vendedor: solo para repetir el
     * último pedido de un cliente y para los números del escritorio.
     *
     * @param Builder<Pedido> $query
     *
     * @return Builder<Pedido>
     */
    public function scopeDelAlcanceDe(Builder $query, User $user): Builder
    {
        if ($user->veTodasLasBodegas()) {
            return $query;
        }

        if ($user->esVendedor()) {
            return $query->where('pedidos.vendedor_id', $user->id);
        }

        if ($user->bodega_id === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('pedidos.bodega_id', $user->bodega_id);
    }

    public function esVisiblePara(User $user): bool
    {
        if ($user->veTodasLasBodegas()) {
            return true;
        }

        if ($user->esVendedor()) {
            return $this->vendedor_id === $user->id && $this->estaPendiente() && $this->created_at?->isToday() === true;
        }

        return $user->bodega_id !== null && $this->bodega_id === $user->bodega_id && ! $this->bodegaTodaviaNoLoVe($user);
    }

    /**
     * Bodega todavía no ve este pedido: una preventa pendiente con fecha de
     * hoy, que no se escogió en «Salen hoy» y que no levantó este mismo
     * usuario, antes de la hora de config pedidos.bodega_ve_las_del_dia_desde.
     * Administración lo ve siempre.
     */
    public function bodegaTodaviaNoLoVe(User $user): bool
    {
        return ! $user->veTodasLasBodegas()
            && $this->estaPendiente()
            && ! $this->fecha->lt(today())
            && $this->vendedor_id !== $user->id
            && self::bodegaEsperaLasDeHoy()
            && ! self::yaLosVeBodega($user)->where('pedido_id', $this->id)->exists();
    }

    /**
     * Desde qué hora de hoy bodega ve las preventas del día (config
     * pedidos.bodega_ve_las_del_dia_desde, ej. "23:59"); null: desde que se guardan.
     */
    public static function horaEnQueBodegaVeLasDelDia(): ?Carbon
    {
        $desde = config('pedidos.bodega_ve_las_del_dia_desde');

        return is_string($desde) && $desde !== '' ? today()->setTimeFromTimeString($desde) : null;
    }

    /**
     * Si a esta hora bodega todavía no ve las preventas que se levantaron hoy.
     */
    public static function bodegaEsperaLasDeHoy(): bool
    {
        $desde = self::horaEnQueBodegaVeLasDelDia();

        return $desde !== null && now()->lt($desde);
    }

    /**
     * @return list<string>
     */
    protected function camposEnMayusculas(): array
    {
        return ['notas', 'motivo_fuera_ruta'];
    }
}
