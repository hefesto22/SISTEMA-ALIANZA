<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\GuardaEnMayusculas;
use App\Support\Texto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Tipo de producto, sin importar el proveedor: GALLETAS, MASCOTAS, JUGOS Y
 * NÉCTARES… La sublista de productos va por tipo (2026-12-19, pedido del
 * cliente; sin el proveedor); el producto sin tipo va al final, en "SIN
 * TIPO" (App\Domain\Reportes\Sublista::grupoDe). Se pone en Productos y precios
 * (al editar el producto o a varios a la vez con «Poner tipo»).
 *
 * @property int $id
 * @property string $nombre
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class TipoProducto extends Model
{
    use GuardaEnMayusculas;

    protected $table = 'tipos_producto';

    /** @var list<string> */
    protected $fillable = [
        'nombre',
    ];

    /**
     * El tipo con ese nombre (sin importar mayúsculas ni espacios de más) o,
     * si no existe, uno nuevo.
     */
    public static function llamado(string $nombre): self
    {
        return self::query()->firstOrCreate(['nombre' => Texto::mayusculas($nombre)]);
    }

    /**
     * Para escoger: [id => nombre], por nombre.
     *
     * @return array<int, string>
     */
    public static function opciones(): array
    {
        $opciones = [];

        foreach (self::query()->orderBy('nombre')->get(['id', 'nombre']) as $tipo) {
            $opciones[$tipo->id] = $tipo->nombre;
        }

        return $opciones;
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
