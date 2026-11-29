<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\Factura;
use App\Models\Pedido;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lo que se escogió arriba de los cuadros de Pedidos (vista por día): una
 * bodega (administración), una ruta, un vendedor o un conductor (el que
 * sale con la carga). Los cuadros cuentan solo esas facturas o pedidos, y
 * Ver, Hojas, Cargar camión, Imprimir y Validar salen ya con eso.
 *
 *  - Pendiente y Por imprimir: bodega y vendedor (la ruta queda fija al
 *    facturar).
 *  - Impreso: bodega, ruta y vendedor.
 *  - Cargado: también el conductor (las que llevó en alguna carga).
 */
final readonly class FiltroDeCuadros
{
    public function __construct(
        public ?int $bodega = null,
        public ?int $ruta = null,
        public ?int $vendedor = null,
        public ?int $conductor = null,
    ) {}

    public function vacio(): bool
    {
        return $this->bodega === null && $this->ruta === null && $this->vendedor === null && $this->conductor === null;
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
                ->when($this->vendedor !== null, fn (Builder $p): Builder => $p->where('vendedor_id', $this->vendedor))))
            ->when($this->conductor !== null, fn (Builder $q): Builder => $q->whereIn(
                'facturas.id',
                CargaFactura::query()->whereIn('carga_id', Carga::query()->where('repartidor_id', $this->conductor)->select('id'))->select('factura_id'),
            ));
    }

    /**
     * Los pedidos que pasan (Pendiente y Por imprimir: bodega y vendedor).
     *
     * @param Builder<Pedido> $query
     *
     * @return Builder<Pedido>
     */
    public function pedidos(Builder $query): Builder
    {
        return $query
            ->when($this->bodega !== null, fn (Builder $q): Builder => $q->where('pedidos.bodega_id', $this->bodega))
            ->when($this->vendedor !== null, fn (Builder $q): Builder => $q->where('pedidos.vendedor_id', $this->vendedor));
    }

    /**
     * Si la factura (con su pedido) pasa por bodega, ruta y vendedor: las
     * que se suben al camión con Cargar camión.
     */
    public function pasa(Factura $factura): bool
    {
        return ($this->bodega === null || $factura->bodega_id === $this->bodega)
            && ($this->ruta === null || $factura->pedido->ruta_id === $this->ruta)
            && ($this->vendedor === null || $factura->pedido->vendedor_id === $this->vendedor);
    }

    /**
     * Con qué abren las hojas de un manifiesto: "ruta:3", "vendedor:7",
     * "conductor:9" o '' (todo).
     */
    public function deHojas(): string
    {
        return match (true) {
            $this->ruta !== null      => 'ruta:'.$this->ruta,
            $this->vendedor !== null  => 'vendedor:'.$this->vendedor,
            $this->conductor !== null => 'conductor:'.$this->conductor,
            default                   => '',
        };
    }
}
