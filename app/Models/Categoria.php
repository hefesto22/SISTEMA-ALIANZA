<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\GuardaEnMayusculas;
use Database\Factories\CategoriaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Categoría de un proveedor con su % de utilidad (margen sobre venta).
 *
 * Ej.: MERHONSA → ACEITES 13%, SUAVIZANTES 18%. Unilever → GENERAL 16%.
 * El margen se guarda como fracción: 0.13 = 13%.
 *
 * Los grupos de comisión ya no van por categoría: cada bodega escoge sus
 * productos (ComisionGrupoProducto, desde el 2026-12-10).
 *
 * @property int $id
 * @property int $proveedor_id
 * @property string $nombre
 * @property float $margen
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Proveedor $proveedor
 */
class Categoria extends Model
{
    use GuardaEnMayusculas;

    /** @use HasFactory<CategoriaFactory> */
    use HasFactory;

    protected $table = 'categorias';

    /** @var list<string> */
    protected $fillable = [
        'proveedor_id',
        'nombre',
        'margen',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'margen' => 'float',
        ];
    }

    /**
     * @return BelongsTo<Proveedor, $this>
     */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    /**
     * "MERHONSA · DETERGENTES": la categoría con su proveedor (hay nombres repetidos entre proveedores).
     */
    public function etiqueta(): string
    {
        return $this->proveedor->etiqueta().' · '.$this->nombre;
    }

    /**
     * @return HasMany<Producto, $this>
     */
    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class);
    }

    /**
     * @return list<string>
     */
    protected function camposEnMayusculas(): array
    {
        return ['nombre'];
    }
}
