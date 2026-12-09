<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AccionBitacora;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Bitácora de un manifiesto: cada cosa que se hizo en él y quién la hizo
 * (se abrió, preventas, validar, corregir, imprimir y copias, anular,
 * devoluciones, órdenes de cambio, liquidación). Se anota sola desde cada
 * acción (anotar()); no se cambia ni se borra (se va con el manifiesto).
 * La ven solo administración y super admin: Hojas del manifiesto →
 * Bitácora (App\Domain\Reportes\BitacoraDelManifiesto).
 *
 * Desde el 2026-12-08, al cambiar la preventa, al validar y al corregir
 * anota también qué cambió de cada producto ($cambios, de
 * App\Domain\Pedidos\CambiosDeLineas): de cuánto a cuánto. Lo de antes
 * queda en null; una anotación sin cambios, en [].
 *
 * Lo de antes del 2026-11-30 lo rehízo la migración con lo que había
 * guardado (quién levantó, validó, corrigió, imprimió, anuló, registró la
 * devolución y liquidó); las copias de antes no tienen quién ni cuándo.
 *
 * @property int $id
 * @property int $manifiesto_id
 * @property int|null $user_id
 * @property int|null $pedido_id
 * @property AccionBitacora $accion
 * @property string $detalle
 * @property list<array{presentacion_id: int, producto: string, sigla: string, antes: int, despues: int, unitario: float}>|null $cambios
 * @property Carbon|null $created_at
 * @property-read Manifiesto $manifiesto
 * @property-read User|null $usuario
 * @property-read Pedido|null $pedido
 */
class Bitacora extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'bitacoras';

    /** @var list<string> */
    protected $fillable = ['manifiesto_id', 'user_id', 'pedido_id', 'accion', 'detalle', 'cambios'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'accion'     => AccionBitacora::class,
            'cambios'    => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Anota lo que se hizo. Sin manifiesto (una carga de antes) no anota;
     * sin usuario, es el que está en el sistema. $cambios: lo que cambió de
     * cada producto (CambiosDeLineas::entre), al cambiar la preventa, validar
     * o corregir.
     *
     * @param list<array{presentacion_id: int, producto: string, sigla: string, antes: int, despues: int, unitario: float}>|null $cambios
     */
    public static function anotar(?int $manifiestoId, AccionBitacora $accion, string $detalle, ?User $usuario = null, ?int $pedidoId = null, ?array $cambios = null): void
    {
        if ($manifiestoId === null) {
            return;
        }

        if ($usuario === null) {
            $actual = Auth::user();
            $usuario = $actual instanceof User ? $actual : null;
        }

        self::query()->create([
            'manifiesto_id' => $manifiestoId,
            'user_id'       => $usuario?->id,
            'pedido_id'     => $pedidoId,
            'accion'        => $accion,
            'detalle'       => mb_substr(trim($detalle), 0, 500),
            'cambios'       => $cambios,
        ]);
    }

    /**
     * "COP-004208 · TIENDA EL AMIGO".
     */
    public static function delPedido(Pedido $pedido): string
    {
        $cliente = $pedido->relationLoaded('cliente')
            ? $pedido->cliente->nombre
            : (string) Cliente::query()->whereKey($pedido->cliente_id)->value('nombre');

        return $pedido->numero.' · '.$cliente;
    }

    /**
     * @return BelongsTo<Manifiesto, $this>
     */
    public function manifiesto(): BelongsTo
    {
        return $this->belongsTo(Manifiesto::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Pedido, $this>
     */
    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }
}
