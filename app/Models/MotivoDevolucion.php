<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\GuardaEnMayusculas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Motivo de devolución, con su código (MD-101 VENÍA DAÑADO, MD-102
 * VENCIDO…). Al registrar una devolución se escoge uno (2026-12-07, pedido
 * del cliente); administración agrega los que falten en Ventas → Motivos de
 * devolución. Los códigos van por grupos: MD-1xx producto (se le reclama al
 * proveedor), MD-2xx ruta o camión, MD-3xx cliente.
 *
 * El sistema trae los primeros (migración 2026_12_16_100000). No se borran:
 * se desactivan y ya no salen para escoger (las devoluciones los conservan).
 *
 * @property int $id
 * @property string $codigo MD-101
 * @property string $nombre
 * @property bool $activo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class MotivoDevolucion extends Model
{
    use GuardaEnMayusculas;

    /** Todos los códigos empiezan así; en el formulario se escriben los tres números. */
    public const PREFIJO = 'MD-';

    protected $table = 'motivos_devolucion';

    /** @var list<string> */
    protected $fillable = [
        'codigo',
        'nombre',
        'activo',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'activo' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Devolucion, $this>
     */
    public function devoluciones(): HasMany
    {
        return $this->hasMany(Devolucion::class);
    }

    /**
     * "MD-102 · VENCIDO".
     */
    public function etiqueta(): string
    {
        return "{$this->codigo} · {$this->nombre}";
    }

    /**
     * Para selects: [id => "MD-102 · VENCIDO"] de los activos (y el que ya
     * tenga escogido), por código.
     *
     * @return array<int, string>
     */
    public static function opciones(?int $incluir = null): array
    {
        /** @var array<int, string> $opciones */
        $opciones = self::query()
            ->where(fn (Builder $query): Builder => $query->where('activo', true)->when($incluir !== null, fn (Builder $q): Builder => $q->orWhere('id', $incluir)))
            ->orderBy('codigo')
            ->get()
            ->mapWithKeys(fn (MotivoDevolucion $motivo): array => [$motivo->id => $motivo->etiqueta()])
            ->all();

        return $opciones;
    }

    /**
     * Para los filtros: [id => "MD-102 · VENCIDO"] de todos, activos o no.
     *
     * @return array<int, string>
     */
    public static function todos(): array
    {
        /** @var array<int, string> $todos */
        $todos = self::query()
            ->orderBy('codigo')
            ->get()
            ->mapWithKeys(fn (MotivoDevolucion $motivo): array => [$motivo->id => $motivo->etiqueta()])
            ->all();

        return $todos;
    }

    /**
     * El motivo de un id que llega de un filtro o de la dirección (o null).
     */
    public static function deId(mixed $id): ?self
    {
        return is_numeric($id) ? self::query()->find((int) $id) : null;
    }

    /**
     * El código completo a partir de lo que se escribió: "103", "MD-103" o
     * "md103" son "MD-103". Sin números, vacío (para que no pase).
     */
    public static function codigo(mixed $escrito): string
    {
        $numeros = preg_replace('/\D/', '', is_scalar($escrito) ? (string) $escrito : '') ?? '';

        return $numeros === '' ? '' : self::PREFIJO.str_pad($numeros, 3, '0', STR_PAD_LEFT);
    }

    /**
     * @param Builder<MotivoDevolucion> $query
     *
     * @return Builder<MotivoDevolucion>
     */
    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true);
    }

    /**
     * @return list<string>
     */
    protected function camposEnMayusculas(): array
    {
        return ['codigo', 'nombre'];
    }
}
