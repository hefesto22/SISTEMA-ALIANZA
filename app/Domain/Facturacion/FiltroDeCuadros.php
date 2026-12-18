<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Models\Factura;
use App\Models\Pedido;
use App\Models\Ruta;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lo que se escogió arriba de los cuadros de Pedidos (vista por
 * manifiesto): una bodega (administración) y una o varias rutas o
 * vendedores, en todas las pestañas. Los cuadros cuentan solo esas facturas o pedidos, y
 * Ver, Hojas, Imprimir y Validar salen ya con eso (Liquidar es de todo el
 * manifiesto).
 *
 * La ruta de un pedido queda fija al facturar; en Pendiente y Validado
 * cuenta la que va a llevar (Ruta::delPedidoEnSql, la misma regla).
 */
final readonly class FiltroDeCuadros
{
    /** @var list<int> Las rutas escogidas (ninguna = todas). */
    public array $rutas;

    /** @var list<int> Los vendedores escogidos (ninguno = todos). */
    public array $vendedores;

    /**
     * @param int|list<int>|null $ruta una ruta o varias
     * @param int|list<int>|null $vendedor un vendedor o varios
     */
    public function __construct(
        public ?int $bodega = null,
        int|array|null $ruta = null,
        int|array|null $vendedor = null,
    ) {
        $this->rutas = self::lista($ruta);
        $this->vendedores = self::lista($vendedor);
    }

    public function vacio(): bool
    {
        return $this->bodega === null && $this->rutas === [] && $this->vendedores === [];
    }

    /**
     * Las facturas que pasan.
     *
     * @param Builder<Factura> $query
     *
     * @return Builder<Factura>
     */
    public function facturas(Builder $query): Builder
    {
        return $query
            ->when($this->bodega !== null, fn (Builder $q): Builder => $q->where('facturas.bodega_id', $this->bodega))
            ->when($this->rutas !== [] || $this->vendedores !== [], fn (Builder $q): Builder => $q->whereHas('pedido', fn (Builder $pedido): Builder => $pedido
                ->when($this->rutas !== [], fn (Builder $p): Builder => $p->whereIn('ruta_id', $this->rutas))
                ->when($this->vendedores !== [], fn (Builder $p): Builder => $p->whereIn('vendedor_id', $this->vendedores))));
    }

    /**
     * Los pedidos que pasan (Pendiente y Validado).
     *
     * @param Builder<Pedido> $query
     *
     * @return Builder<Pedido>
     */
    public function pedidos(Builder $query): Builder
    {
        return $query
            ->when($this->bodega !== null, fn (Builder $q): Builder => $q->where('pedidos.bodega_id', $this->bodega))
            ->when($this->rutas !== [], fn (Builder $q): Builder => $q->whereRaw(Ruta::delPedidoEnSql().' IN ('.implode(', ', array_fill(0, count($this->rutas), '?')).')', $this->rutas))
            ->when($this->vendedores !== [], fn (Builder $q): Builder => $q->whereIn('pedidos.vendedor_id', $this->vendedores));
    }

    /**
     * Con qué abren las hojas de un manifiesto: "ruta:3", "vendedor:7" o ''
     * (todo). Las hojas filtran por una sola: con varias abren con todo.
     */
    public function deHojas(): string
    {
        return match (true) {
            count($this->rutas) === 1      => 'ruta:'.$this->rutas[0],
            count($this->vendedores) === 1 => 'vendedor:'.$this->vendedores[0],
            default                        => '',
        };
    }

    /**
     * El vendedor cuyas facturas se liquidan aparte ("Liquidar" del cuadro
     * con un solo vendedor escogido y sin ruta); null: se liquida todo el
     * manifiesto.
     */
    public function vendedorParaLiquidar(): ?int
    {
        return count($this->vendedores) === 1 && $this->rutas === [] ? $this->vendedores[0] : null;
    }

    /**
     * @param int|list<int>|null $valor
     *
     * @return list<int>
     */
    private static function lista(int|array|null $valor): array
    {
        $ids = [];

        foreach (is_array($valor) ? $valor : [$valor] as $id) {
            if ($id !== null && $id > 0 && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
