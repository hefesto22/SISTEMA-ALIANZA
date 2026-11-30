<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lo que le toca a una bodega del tope de una línea del plan del proveedor
 * (de 500 autorizadas: 150 a Copán, 150 a Ocotepeque y 200 a Santa
 * Bárbara). Lo arma administración en el plan (GuardarPlanPromocion); cada
 * bodega regala hasta lo suyo (UsoDePromociones).
 *
 * Se borran y se vuelven a crear al guardar el plan (no se cambian sueltas).
 *
 * @property int $promocion_id
 * @property int $bodega_id
 * @property int $unidades
 * @property-read Promocion $promocion
 * @property-read Bodega $bodega
 */
class PromocionTope extends Model
{
    protected $table = 'promocion_topes';

    protected $primaryKey = 'promocion_id';

    public $incrementing = false;

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'promocion_id',
        'bodega_id',
        'unidades',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'promocion_id' => 'integer',
            'bodega_id'    => 'integer',
            'unidades'     => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Promocion, $this>
     */
    public function promocion(): BelongsTo
    {
        return $this->belongsTo(Promocion::class);
    }

    /**
     * @return BelongsTo<Bodega, $this>
     */
    public function bodega(): BelongsTo
    {
        return $this->belongsTo(Bodega::class);
    }
}
