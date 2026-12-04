<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * El costo, el precio y el % de utilidad de una presentación en una bodega
 * (los de la presentación son la base del catálogo). Se cambian solo por
 * App\Domain\Precios\ActualizarPrecioProducto; se leen con
 * App\Domain\Precios\PreciosDeBodega.
 *
 * @property int $id
 * @property int $bodega_id
 * @property int $presentacion_id
 * @property float $costo costo de la presentación completa, sin ISV
 * @property float $precio precio de la presentación completa, sin ISV
 * @property float $margen % de utilidad (0.10 = 10 %)
 * @property bool $precio_fijo
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Bodega $bodega
 * @property-read Presentacion $presentacion
 */
class PrecioBodega extends Model
{
    protected $table = 'precios_bodega';

    /** @var list<string> */
    protected $fillable = [
        'bodega_id',
        'presentacion_id',
        'costo',
        'precio',
        'margen',
        'precio_fijo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bodega_id'       => 'integer',
            'presentacion_id' => 'integer',
            'costo'           => 'float',
            'precio'          => 'float',
            'margen'          => 'float',
            'precio_fijo'     => 'boolean',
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
     * @return BelongsTo<Presentacion, $this>
     */
    public function presentacion(): BelongsTo
    {
        return $this->belongsTo(Presentacion::class);
    }
}
