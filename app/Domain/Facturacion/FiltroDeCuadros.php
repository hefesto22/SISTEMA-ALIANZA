<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Models\Factura;
use App\Models\Pedido;
use App\Models\Ruta;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lo que se escogió arriba de los cuadros de Pedidos (vista por
 * manifiesto): una bodega (administración), una ruta o un vendedor, en
 * todas las pestañas. Los cuadros cuentan solo esas facturas o pedidos, y
 * Ver, Hojas, Imprimir y Validar salen ya con eso (Liquidar es de todo el
 * manifiesto).
 *
 * La ruta de un pedido queda fija al facturar; en Pendiente y Validado
 * cuenta la que va a llevar (Ruta::delPedidoEnSql, la misma regla).
 */
final readonly class FiltroDeCuadros
{
    public function __construct(
        public ?int $bodega = null,
        public ?int $ruta = null,
        public ?int $vendedor = null,
    ) {}

    public function vacio(): bool
    {
        return $this->bodega === null && $this->ruta === null && $this->vendedor === null;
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
            ->when($this->ruta !== null || $this->vendedor !== null, fn (Builder $q): Builder => $q->whereHas('pedido', fn (Builder $pedido): Builder => $pedido
                ->when($this->ruta !== null, fn (Builder $p): Builder => $p->where('ruta_id', $this->ruta))
                ->when($this->vendedor !== null, fn (Builder $p): Builder => $p->where('vendedor_id', $this->vendedor))));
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
            ->when($this->ruta !== null, fn (Builder $q): Builder => $q->whereRaw(Ruta::delPedidoEnSql().' = ?', [$this->ruta]))
            ->when($this->vendedor !== null, fn (Builder $q): Builder => $q->where('pedidos.vendedor_id', $this->vendedor));
    }

    /**
     * Con qué abren las hojas de un manifiesto: "ruta:3", "vendedor:7" o '' (todo).
     */
    public function deHojas(): string
    {
        return match (true) {
            $this->ruta !== null     => 'ruta:'.$this->ruta,
            $this->vendedor !== null => 'vendedor:'.$this->vendedor,
            default                  => '',
        };
    }
}
