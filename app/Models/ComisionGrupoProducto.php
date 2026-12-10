<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un producto en un grupo de comisión, en una bodega (2026-12-10: cada
 * bodega escoge los suyos). Un producto va en un solo grupo de la bodega
 * (único bodega + producto). Lo que no está en ningún grupo no paga
 * comisión. Se cambia con App\Domain\Comisiones\GuardarProductosDelGrupo.
 *
 * @property int $id
 * @property int $comision_grupo_id
 * @property int $bodega_id
 * @property int $producto_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ComisionGrupo $grupo
 * @property-read Bodega $bodega
 * @property-read Producto $producto
 */
class ComisionGrupoProducto extends Model
{
    protected $table = 'comision_grupo_productos';

    /** @var list<string> */
    protected $fillable = [
        'comision_grupo_id',
        'bodega_id',
        'producto_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'comision_grupo_id' => 'integer',
            'bodega_id'         => 'integer',
            'producto_id'       => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ComisionGrupo, $this>
     */
    public function grupo(): BelongsTo
    {
        return $this->belongsTo(ComisionGrupo::class, 'comision_grupo_id');
    }

    /**
     * @return BelongsTo<Bodega, $this>
     */
    public function bodega(): BelongsTo
    {
        return $this->belongsTo(Bodega::class);
    }

    /**
     * @return BelongsTo<Producto, $this>
     */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
