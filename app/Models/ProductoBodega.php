<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lo de un producto en una bodega (sin renglón: se vende y sin stock
 * infinito):
 *
 *  - Si se vende ahí. Lo marca el inventario completo de la bodega (lo que
 *    no viene no se vende ahí), Productos y precios o una compra (lo que se
 *    compra se vende).
 *  - Si tiene stock infinito solo en esa bodega (Inventario → Productos y
 *    existencias; App\Domain\Inventario\StockInfinitoEnBodega), desde
 *    cuándo, quién y por qué.
 *
 * @property int $id
 * @property int $bodega_id
 * @property int $producto_id
 * @property bool $se_vende
 * @property bool $stock_infinito
 * @property Carbon|null $stock_infinito_desde
 * @property int|null $stock_infinito_por
 * @property string|null $stock_infinito_motivo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Bodega $bodega
 * @property-read Producto $producto
 * @property-read User|null $puestoPor
 */
class ProductoBodega extends Model
{
    protected $table = 'producto_bodega';

    /** @var list<string> */
    protected $fillable = [
        'bodega_id',
        'producto_id',
        'se_vende',
        'stock_infinito',
        'stock_infinito_desde',
        'stock_infinito_por',
        'stock_infinito_motivo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bodega_id'            => 'integer',
            'producto_id'          => 'integer',
            'se_vende'             => 'boolean',
            'stock_infinito'       => 'boolean',
            'stock_infinito_desde' => 'datetime',
            'stock_infinito_por'   => 'integer',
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

    /**
     * Quién le puso el stock infinito en la bodega.
     *
     * @return BelongsTo<User, $this>
     */
    public function puestoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stock_infinito_por');
    }
}
