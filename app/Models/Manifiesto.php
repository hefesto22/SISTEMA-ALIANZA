<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AccionBitacora;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Manifiesto: los pedidos de un día de una bodega (de todos sus vendedores)
 * y sus facturas, con un número consecutivo propio de la bodega
 * (MAN-COP-00012). Lo abre sola la primera preventa del día en esa bodega
 * (delDia, al crear el pedido) y no se escoge ni se edita: la factura de cada
 * pedido va en el manifiesto de su pedido. Las pestañas de Pedidos
 * (Pendiente, Validado, Impreso y Liquidado), las sublistas y el resumen van
 * por manifiesto.
 *
 * Se liquida completo, con un solo cuadre (App\Domain\Cargas\
 * LiquidacionDelManifiesto y LiquidarCarga): lo entregado, lo que no se
 * entregó y el dinero. Liquidado ($liquidado_at), ya no recibe pedidos: si
 * llega otra preventa ese mismo día, abre otro.
 *
 * El código queda guardado tal como se abrió (si después cambia el código de
 * la bodega, los viejos no cambian).
 *
 * @property int $id
 * @property int $bodega_id
 * @property Carbon $fecha el día de sus pedidos
 * @property int $numero consecutivo de la bodega: 1, 2, 3…
 * @property string $codigo MAN-COP-00012
 * @property Carbon|null $liquidado_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Bodega $bodega
 * @property-read Collection<int, Factura> $facturas
 * @property-read Collection<int, Pedido> $pedidos
 * @property-read Collection<int, Reposicion> $reposiciones
 * @property-read Carga|null $liquidacion
 * @property-read Collection<int, Bitacora> $bitacora
 */
class Manifiesto extends Model
{
    protected $table = 'manifiestos';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha'        => 'date',
            'numero'       => 'integer',
            'liquidado_at' => 'datetime',
        ];
    }

    /**
     * El manifiesto abierto (sin liquidar) de la bodega para ese día (hoy si
     * no se dice); si todavía no tiene, lo abre con el siguiente número de la
     * bodega. Lo pide cada preventa al crearse (Pedido) y la orden de cambio
     * al imprimirse (va con el de ese día).
     *
     * Para abrir uno se toma la bodega (sin trabar los pedidos ni los
     * clientes que la usan), así dos preventas al mismo tiempo no abren dos
     * ni sacan el mismo número (además, solo puede haber uno abierto por
     * bodega y día). Al abrirlo se anota en su bitácora ($porque).
     */
    public static function delDia(int $bodegaId, ?CarbonInterface $cuando = null, string $porque = 'Con la primera preventa del día'): self
    {
        $fecha = ($cuando ?? now())->toDateString();

        return DB::transaction(function () use ($bodegaId, $fecha, $porque): self {
            $ya = self::abiertoDe($bodegaId, $fecha);

            if ($ya !== null) {
                return $ya;
            }

            $codigoBodega = Bodega::query()->whereKey($bodegaId)->lock('for no key update')->value('codigo');

            // Otra preventa pudo abrirlo mientras se esperaba la bodega.
            $ya = self::abiertoDe($bodegaId, $fecha);

            if ($ya !== null) {
                return $ya;
            }

            $numero = (int) self::query()->where('bodega_id', $bodegaId)->max('numero') + 1;

            $nuevo = self::query()->create([
                'bodega_id' => $bodegaId,
                'fecha'     => $fecha,
                'numero'    => $numero,
                'codigo'    => self::codigoPara((string) ($codigoBodega ?? $bodegaId), $numero),
            ]);

            Bitacora::anotar($nuevo->id, AccionBitacora::Abrio, $porque);

            return $nuevo;
        });
    }

    /**
     * Con el que va lo que sale después (una orden de cambio que se
     * imprime, la que no se entregó, o los pedidos que no se imprimieron en
     * el que se liquida): el abierto de hoy, si todavía no se empieza a
     * liquidar; si ya se está liquidando, el del día siguiente. La
     * liquidación que se abrió sola al imprimir no cuenta hasta que alguien
     * la empieza (Carga::empezada()). Si lo abre, lo anota con $porque.
     */
    public static function paraLoQueSigue(int $bodegaId, string $porque = 'Con una orden de cambio que va en él'): self
    {
        $dia = now();
        $manifiesto = self::delDia($bodegaId, $dia, $porque);

        for ($intento = 1; $intento < 7 && $manifiesto->liquidacion()->whereNotNull('empezada_at')->exists(); $intento++) {
            $dia = $dia->copy()->addDay();
            $manifiesto = self::delDia($bodegaId, $dia, $porque);
        }

        return $manifiesto;
    }

    /**
     * El que sale hoy en el camión de la bodega (Pedidos → «Salen hoy»,
     * App\Domain\Pedidos\SalenHoy): el abierto más reciente de un día
     * anterior que tiene pedidos (lo levantado ayer sale hoy), si todavía no
     * se empieza a liquidar. Si no hay, o ya se está liquidando (regresó el
     * camión), el de hoy (paraLoQueSigue: si no existe, lo abre).
     */
    public static function queSaleHoy(int $bodegaId): self
    {
        return self::anteriorQueSaleHoy($bodegaId) ?? self::paraLoQueSigue($bodegaId, 'Con lo que sale hoy');
    }

    /**
     * El mismo de queSaleHoy() sin abrir ninguno: null si es el de hoy y
     * todavía no existe.
     */
    public static function queSaleHoySinAbrir(int $bodegaId): ?self
    {
        return self::anteriorQueSaleHoy($bodegaId) ?? self::abiertoDe($bodegaId, today()->toDateString());
    }

    private static function anteriorQueSaleHoy(int $bodegaId): ?self
    {
        // Uno que se quedó sin pedidos (se pasaron a otro) no cuenta.
        $anterior = self::query()
            ->where('bodega_id', $bodegaId)
            ->whereDate('fecha', '<', today())
            ->whereNull('liquidado_at')
            ->whereHas('pedidos')
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->first();

        return $anterior !== null && ! $anterior->liquidacion()->whereNotNull('empezada_at')->exists() ? $anterior : null;
    }

    private static function abiertoDe(int $bodegaId, string $fecha): ?self
    {
        return self::query()
            ->where('bodega_id', $bodegaId)
            ->whereDate('fecha', $fecha)
            ->whereNull('liquidado_at')
            ->first();
    }

    public function estaLiquidado(): bool
    {
        return $this->liquidado_at !== null;
    }

    /**
     * "MAN-COP-00012".
     */
    public static function codigoPara(string $codigoBodega, int $numero): string
    {
        return 'MAN-'.$codigoBodega.'-'.str_pad((string) $numero, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Los de las bodegas que el usuario ve: administración todos; los demás,
     * los de su bodega.
     *
     * @param Builder<Manifiesto> $query
     *
     * @return Builder<Manifiesto>
     */
    public function scopeVisiblesPara(Builder $query, User $user): Builder
    {
        if ($user->veTodasLasBodegas()) {
            return $query;
        }

        return $query->where('manifiestos.bodega_id', $user->bodega_id ?? 0);
    }

    /**
     * "MAN-COP-00012 · 18/11/2026", para escogerlo en una lista.
     */
    public function etiqueta(): string
    {
        return $this->codigo.' · '.$this->fecha->format('d/m/Y');
    }

    /**
     * Los manifiestos para escoger en un filtro (Facturas, Devoluciones), del
     * más nuevo al más viejo: los que ve el usuario. [id => etiqueta]
     *
     * @return array<int, string>
     */
    public static function opcionesPara(?User $usuario): array
    {
        if ($usuario === null) {
            return [];
        }

        return self::query()
            ->visiblesPara($usuario)
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->limit(400)
            ->get()
            ->mapWithKeys(fn (Manifiesto $manifiesto): array => [$manifiesto->id => $manifiesto->etiqueta()])
            ->all();
    }

    /**
     * @return BelongsTo<Bodega, $this>
     */
    public function bodega(): BelongsTo
    {
        return $this->belongsTo(Bodega::class);
    }

    /**
     * @return HasMany<Factura, $this>
     */
    public function facturas(): HasMany
    {
        return $this->hasMany(Factura::class);
    }

    /**
     * @return HasMany<Pedido, $this>
     */
    public function pedidos(): HasMany
    {
        return $this->hasMany(Pedido::class);
    }

    /**
     * Las órdenes de cambio que van (o fueron) con él.
     *
     * @return HasMany<Reposicion, $this>
     */
    public function reposiciones(): HasMany
    {
        return $this->hasMany(Reposicion::class);
    }

    /**
     * Su liquidación general (el cuadre que lo cierra): se abre sola al
     * imprimir sus facturas; null si todavía no tiene facturas impresas. Las
     * de solo un vendedor (vendedor_id) no son esta.
     *
     * @return HasOne<Carga, $this>
     */
    public function liquidacion(): HasOne
    {
        return $this->hasOne(Carga::class)->whereNull('vendedor_id');
    }

    /**
     * Lo que se hizo en él y quién (solo administración la ve).
     *
     * @return HasMany<Bitacora, $this>
     */
    public function bitacora(): HasMany
    {
        return $this->hasMany(Bitacora::class);
    }
}
