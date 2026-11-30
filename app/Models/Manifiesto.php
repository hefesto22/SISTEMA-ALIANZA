<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Manifiesto: las facturas de un día de una bodega, con un número
 * consecutivo propio de la bodega (MAN-COP-00012). Lo abre solo la primera
 * factura que se imprime ese día en esa bodega (delDia, desde EmitirFactura)
 * y no se escoge ni se edita: es para el orden y el control de lo que sale
 * cada día. Las sublistas (de productos y de facturas), el resumen y los
 * cuadros de Pedidos > Impreso y Cargado van por manifiesto.
 *
 * El código queda guardado tal como se abrió (si después cambia el código de
 * la bodega, los viejos no cambian).
 *
 * @property int $id
 * @property int $bodega_id
 * @property Carbon $fecha
 * @property int $numero consecutivo de la bodega: 1, 2, 3…
 * @property string $codigo MAN-COP-00012
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Bodega $bodega
 * @property-read Collection<int, Factura> $facturas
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
            'fecha'  => 'date',
            'numero' => 'integer',
        ];
    }

    /**
     * El manifiesto de la bodega para ese día (hoy si no se dice); si todavía
     * no tiene, lo abre con el siguiente número de la bodega.
     *
     * Se llama dentro de la transacción de la impresión: para abrir uno se
     * toma la bodega (sin trabar los pedidos ni los clientes que la usan), así
     * dos impresiones al mismo tiempo no abren dos ni sacan el mismo número.
     */
    public static function delDia(int $bodegaId, ?CarbonInterface $cuando = null): self
    {
        $fecha = ($cuando ?? now())->toDateString();
        $ya = self::query()->where('bodega_id', $bodegaId)->whereDate('fecha', $fecha)->first();

        if ($ya !== null) {
            return $ya;
        }

        $codigoBodega = Bodega::query()->whereKey($bodegaId)->lock('for no key update')->value('codigo');

        // Otra impresión pudo abrirlo mientras se esperaba la bodega.
        $ya = self::query()->where('bodega_id', $bodegaId)->whereDate('fecha', $fecha)->first();

        if ($ya !== null) {
            return $ya;
        }

        $numero = (int) self::query()->where('bodega_id', $bodegaId)->max('numero') + 1;

        return self::query()->create([
            'bodega_id' => $bodegaId,
            'fecha'     => $fecha,
            'numero'    => $numero,
            'codigo'    => self::codigoPara((string) ($codigoBodega ?? $bodegaId), $numero),
        ]);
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
}
