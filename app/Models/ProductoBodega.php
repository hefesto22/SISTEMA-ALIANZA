<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Si un producto se vende en una bodega (sin renglón: sí se vende). Lo
 * marca el inventario completo de la bodega (lo que no viene no se vende
 * ahí), Productos y precios o una compra (lo que se compra se vende).
 *
 * @property int $id
 * @property int $bodega_id
 * @property int $producto_id
 * @property bool $se_vende
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Bodega $bodega
 * @property-read Producto $producto
 */
class ProductoBodega extends Model
{
    protected $table = 'producto_bodega';

    /** @var list<string> */
    protected $fillable = [
        'bodega_id',
        'producto_id',
        'se_vende',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bodega_id'   => 'integer',
            'producto_id' => 'integer',
            'se_vende'    => 'boolean',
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
     * @return BelongsTo<Producto, $this>
     */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
