<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una sede de la factura a Jaremar: lo que vendió (la "Venta para pago" de
 * su hoja), la tarifa y lo que se le cobra.
 *
 * @property int $id
 * @property int $factura_servicio_id
 * @property string $codigo
 * @property string $sede
 * @property string $descripcion
 * @property float $venta
 * @property float $tarifa por ciento
 * @property float $subtotal
 * @property float $isv
 * @property float $total
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read FacturaServicio $factura
 */
class FacturaServicioItem extends Model
{
    protected $table = 'factura_servicio_items';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'venta'    => 'float',
            'tarifa'   => 'float',
            'subtotal' => 'float',
            'isv'      => 'float',
            'total'    => 'float',
        ];
    }

    /**
     * @return BelongsTo<FacturaServicio, $this>
     */
    public function factura(): BelongsTo
    {
        return $this->belongsTo(FacturaServicio::class, 'factura_servicio_id');
    }
}
