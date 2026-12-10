<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Comisiones\Escala;
use App\Models\Concerns\GuardaEnMayusculas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Grupo de comisión ("LIMPIEZA") con la escala de comisión para todas las
 * bodegas (escalones con "desde" y %). Cada bodega escoge qué productos van
 * en él (ComisionGrupoProducto, desde el 2026-12-10; antes juntaba
 * categorías para todas) y puede poner sus montos (ComisionEscalaBodega); un
 * vendedor puede tener los suyos (ComisionMeta).
 *
 * Desactivado deja de pagar comisión (lo vendido de sus productos cuenta
 * como venta sin comisión). Si ya se pagó alguna vez no se borra.
 *
 * @property int $id
 * @property string $nombre
 * @property string|null $descripcion
 * @property list<array{desde: float, porcentaje: float}> $escalones
 * @property bool $activo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ComisionGrupo extends Model
{
    use GuardaEnMayusculas;

    protected $table = 'comision_grupos';

    /** @var list<string> */
    protected $fillable = [
        'nombre',
        'descripcion',
        'escalones',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'escalones' => 'array',
            'activo'    => 'boolean',
        ];
    }

    public function escala(): Escala
    {
        return Escala::de($this->escalones);
    }

    /**
     * Sus productos en cada bodega (un renglón por bodega y producto).
     *
     * @return HasMany<ComisionGrupoProducto, $this>
     */
    public function productos(): HasMany
    {
        return $this->hasMany(ComisionGrupoProducto::class);
    }

    /**
     * @return HasMany<ComisionMeta, $this>
     */
    public function metas(): HasMany
    {
        return $this->hasMany(ComisionMeta::class);
    }

    /**
     * @return HasMany<ComisionEscalaBodega, $this>
     */
    public function escalasBodega(): HasMany
    {
        return $this->hasMany(ComisionEscalaBodega::class);
    }

    /**
     * La escala en esa bodega: la suya si la puso, si no la del grupo.
     */
    public function escalaEn(?int $bodegaId): Escala
    {
        $propia = $bodegaId === null ? null : $this->escalasBodega->firstWhere('bodega_id', $bodegaId);

        return $propia instanceof ComisionEscalaBodega && ! $propia->escala()->vacia() ? $propia->escala() : $this->escala();
    }

    /**
     * Ya se pagó en algún cierre: no se borra, se desactiva.
     */
    public function seUso(): bool
    {
        return ComisionLiquidacion::query()->where('comision_grupo_id', $this->id)->exists()
            || ComisionFactura::query()->where('comision_grupo_id', $this->id)->exists();
    }

    /**
     * @param Builder<ComisionGrupo> $query
     *
     * @return Builder<ComisionGrupo>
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
        return ['nombre'];
    }
}
