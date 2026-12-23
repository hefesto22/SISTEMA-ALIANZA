<?php

declare(strict_types=1);

namespace App\Domain\Pedidos;

use App\Enums\Rol;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Venta en bodega (mayoreo): la hace un usuario de bodega (User::vendeEnBodega)
 * al cliente que llega a la bodega. Él queda como vendedor del pedido.
 *
 *  - Puede dar un descuento a todo el pedido, hasta el tope que tiene en
 *    Usuarios (`descuento_maximo`). RecalcularPedido lo reparte en las
 *    líneas sin promoción, sin bajar del costo.
 *  - Al guardar queda validada (sale de la bodega; si faltan sueltas, se
 *    abren solas las cajas) y lista para imprimir.
 *  - Se la lleva el cliente (no va en camión) o va en camión (queda en
 *    Impreso para cargarla).
 *  - No cuenta para comisiones.
 *  - No se vende más de lo disponible (lo que hay menos lo apartado en
 *    preventas pendientes), aunque "controlar existencias" esté apagado:
 *    lo que ya se vendió en preventa no se vende otra vez en el mostrador
 *    (LineasPedido::controlaDisponible). En una bodega con stock infinito
 *    no hay límite y no sale nada (ModoInventario).
 *
 * Descuento del vendedor de ruta (2026-12-18, pedido del cliente): el que
 * tiene descuento en Usuarios (`descuento_maximo`) se lo puede dar, hasta
 * su tope, a los clientes mayoristas (`clientes.mayorista`). El pedido sigue
 * siendo de preventa (no es venta en bodega): va en camión, se valida como
 * siempre y cuenta para su comisión, con la venta ya rebajada. Los demás
 * vendedores de ruta no dan descuento. Ver topeDeDescuento().
 *
 * Al cliente mayorista el descuento es automático y es siempre el mismo
 * (descuentoMayorista(), 3 %), venda quien venda, aunque tenga 0 en
 * Usuarios (2026-12-23; del 22/12 era el tope de quien vendía), sin escribirlo,
 * y a todos los productos que se cobran (aunque en Usuarios su descuento
 * sea solo de un proveedor), gravados o exentos, también los que traen
 * promoción (RecalcularPedido). Al mayorista no lo frena el costo.
 */
final class VentaEnBodega
{
    public function __construct(
        private readonly ValidarDespacho $validar,
    ) {}

    /**
     * Lo del formulario del pedido, revisado según quién vende y a quién: el
     * % no pasa del tope que tiene (topeDeDescuento) ni baja de 0. Si no es
     * venta en bodega, va en camión. No confía en lo que mandó el formulario.
     *
     * @param array<string, mixed> $data con vendedor_id y cliente_id
     *
     * @return array<string, mixed>
     */
    public static function datos(array $data): array
    {
        $vendedor = is_numeric($data['vendedor_id'] ?? null) ? User::query()->find((int) $data['vendedor_id']) : null;
        $enBodega = $vendedor instanceof User && $vendedor->vendeEnBodega();
        $porcentaje = is_numeric($data['descuento_mayoreo_porcentaje'] ?? null) ? (float) $data['descuento_mayoreo_porcentaje'] : 0.0;
        $tope = self::topeDeDescuento($vendedor, $data['cliente_id'] ?? null);

        // Al mayorista, el 3 % solo, venda quien venda, y a todos los productos (2026-12-23).
        $mayorista = self::esMayorista($data['cliente_id'] ?? null);

        $data['en_bodega'] = $enBodega;
        $data['descuento_mayoreo_porcentaje'] = $mayorista
            ? self::descuentoMayorista()
            : round(max(0.0, min($porcentaje, $tope)), 2);
        // Si su descuento es solo en lo de un proveedor (Usuarios), el pedido lo guarda; al mayorista no.
        $data['descuento_proveedor_id'] = $data['descuento_mayoreo_porcentaje'] > 0 && ! $mayorista ? $vendedor?->descuento_proveedor_id : null;
        $data['se_lo_lleva'] = $enBodega && filter_var($data['se_lo_lleva'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $data;
    }

    /**
     * Hasta cuánto descuento puede dar $vendedor en un pedido de $clienteId:
     *  - el que vende en bodega, su tope (`descuento_maximo`), a cualquiera;
     *  - el vendedor de ruta, su tope, solo si el cliente es mayorista;
     *  - nadie más (0).
     */
    public static function topeDeDescuento(?User $vendedor, mixed $clienteId): float
    {
        if ($vendedor === null || $vendedor->descuento_maximo <= 0) {
            return 0.0;
        }

        if ($vendedor->vendeEnBodega()) {
            return $vendedor->descuento_maximo;
        }

        if (! $vendedor->hasRole(Rol::Vendedor->value) || ! is_numeric($clienteId)) {
            return 0.0;
        }

        return Cliente::query()->whereKey((int) $clienteId)->where('mayorista', true)->exists() ? $vendedor->descuento_maximo : 0.0;
    }

    /**
     * El % del cliente mayorista (config pedidos.descuento_mayorista, 3 %),
     * venda quien venda.
     */
    public static function descuentoMayorista(): float
    {
        $porcentaje = config('pedidos.descuento_mayorista', 3);

        return round(max(0.0, min(100.0, is_numeric($porcentaje) ? (float) $porcentaje : 3.0)), 2);
    }

    /**
     * ¿El cliente (su id) es mayorista? A él el descuento va solo.
     */
    public static function esMayorista(mixed $clienteId): bool
    {
        return is_numeric($clienteId) && Cliente::query()->whereKey((int) $clienteId)->where('mayorista', true)->exists();
    }

    /**
     * ¿El vendedor escogido en el pedido (su id) vende en bodega?
     */
    public static function esDe(mixed $vendedorId): bool
    {
        $vendedor = is_numeric($vendedorId) ? User::query()->find((int) $vendedorId) : null;

        return $vendedor instanceof User && $vendedor->vendeEnBodega();
    }

    /**
     * Los que venden en bodega (User::vendeEnBodega), para que la pantalla
     * del pedido sepa cuándo no deja pasar de lo disponible.
     *
     * @return list<int>
     */
    public static function vendedores(): array
    {
        return array_values(array_map(intval(...), User::query()
            ->whereNotNull('bodega_id')
            ->whereHas('roles', fn (Builder $query): Builder => $query->where('name', Rol::Bodega->value))
            ->whereDoesntHave('roles', fn (Builder $query): Builder => $query->where('name', Rol::Vendedor->value))
            ->pluck('id')
            ->all()));
    }

    /**
     * La deja validada (sale todo lo pedido, con las cajas que haya que
     * abrir) y por imprimir. Si no se puede (por ejemplo, con "controlar
     * existencias" y algo no alcanza), lanza la excepción y el pedido queda
     * pendiente para validarlo a mano.
     */
    public function validar(Pedido $pedido, User $usuario): Pedido
    {
        return $this->validar->ejecutar($pedido, [], $usuario);
    }
}
