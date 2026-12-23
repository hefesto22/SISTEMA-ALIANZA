<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Models\Cliente;
use App\Models\Factura;
use App\Models\Pedido;
use App\Models\Ruta;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lo que se escogió arriba de los cuadros de Pedidos (vista por
 * manifiesto): una bodega (administración) y una o varias rutas,
 * vendedores o zonas (el municipio del cliente; 2026-12-23, pedido del
 * cliente: «solo las de La Entrada o solo las de La Montañita»), en todas las pestañas. Los cuadros cuentan solo esas facturas o pedidos, y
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

    /** @var list<int> Las zonas escogidas: el municipio del cliente (ninguna = todas). */
    public array $zonas;

    /**
     * @param int|list<int>|null $ruta una ruta o varias
     * @param int|list<int>|null $vendedor un vendedor o varios
     * @param int|list<int>|null $zona una zona (municipio) o varias
     */
    public function __construct(
        public ?int $bodega = null,
        int|array|null $ruta = null,
        int|array|null $vendedor = null,
        int|array|null $zona = null,
    ) {
        $this->rutas = self::lista($ruta);
        $this->vendedores = self::lista($vendedor);
        $this->zonas = self::lista($zona);
    }

    public function vacio(): bool
    {
        return $this->bodega === null && $this->rutas === [] && $this->vendedores === [] && $this->zonas === [];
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
            ->when($this->rutas !== [] || $this->vendedores !== [] || $this->zonas !== [], fn (Builder $q): Builder => $q->whereHas('pedido', fn (Builder $pedido): Builder => $pedido
                ->when($this->rutas !== [], fn (Builder $p): Builder => $p->whereIn('ruta_id', $this->rutas))
                ->when($this->vendedores !== [], fn (Builder $p): Builder => $p->whereIn('vendedor_id', $this->vendedores))
                ->when($this->zonas !== [], fn (Builder $p): Builder => $p->whereIn('cliente_id', $this->clientesDeLasZonas()))));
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
            ->when($this->vendedores !== [], fn (Builder $q): Builder => $q->whereIn('pedidos.vendedor_id', $this->vendedores))
            ->when($this->zonas !== [], fn (Builder $q): Builder => $q->whereIn('pedidos.cliente_id', $this->clientesDeLasZonas()));
    }

    /**
     * Los clientes de las zonas escogidas (subconsulta).
     *
     * @return Builder<Cliente>
     */
    private function clientesDeLasZonas(): Builder
    {
        return Cliente::query()->whereIn('municipio_id', $this->zonas)->select('id');
    }

    /**
     * Con qué abren las hojas de un manifiesto: las rutas, los vendedores y
     * las zonas escogidos ("ruta:3,ruta:5,vendedor:7,zona:12") o '' (todo).
     */
    public function deHojas(): string
    {
        return implode(',', [
            ...array_map(fn (int $ruta): string => 'ruta:'.$ruta, $this->rutas),
            ...array_map(fn (int $vendedor): string => 'vendedor:'.$vendedor, $this->vendedores),
            ...array_map(fn (int $zona): string => 'zona:'.$zona, $this->zonas),
        ]);
    }

    /**
     * El vendedor cuyas facturas se liquidan aparte ("Liquidar" del cuadro
     * con un solo vendedor escogido y sin ruta); null: se liquida todo el
     * manifiesto.
     */
    public function vendedorParaLiquidar(): ?int
    {
        return count($this->vendedores) === 1 && $this->rutas === [] && $this->zonas === [] ? $this->vendedores[0] : null;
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
