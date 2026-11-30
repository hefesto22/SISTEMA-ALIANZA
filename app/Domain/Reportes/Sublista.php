<?php

declare(strict_types=1);

namespace App\Domain\Reportes;

use App\Domain\Facturacion\DiaDeFacturacion;
use App\Domain\Facturacion\ResumenDelDia;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Reposicion;
use App\Models\Ruta;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Sublistas de un manifiesto (los pedidos de un día de una bodega: "Hojas"
 * de los cuadros de Pedidos > Impreso y Liquidado), para tabular, cargar el
 * camión y verificar la entrega:
 *  - de productos: un renglón por producto con lo que se cobra, en cajas y en
 *    unidades sueltas (cada una en su columna), y su total con ISV;
 *  - de facturas: por ruta, con el cliente, el vendedor y el total, y el
 *    subtotal de cada ruta.
 * Los regalos de las promociones no se suman: van aparte (bonificaciones),
 * con cuántas facturas los llevan. Solo las facturas vigentes del manifiesto
 * que el usuario ve y que van en el camión: las anuladas no salen y las
 * ventas en bodega que el cliente se llevó tampoco (se dice cuántas). Se
 * puede sacar de todo el manifiesto, de una ruta ("ruta:3") o de un vendedor
 * ("vendedor:7"); las opciones del filtro son los que tienen facturas en él.
 * Al final de las dos, las órdenes de cambio que van con el manifiesto (lo
 * que se le lleva a cada cliente por un cambio por cambio).
 *
 * Hoja: App\Http\Controllers\ManifiestoController.
 *
 * @phpstan-type SublistaCajas list<array{sigla: string, cantidad: int}>
 * @phpstan-type SublistaProducto array{codigo: string, descripcion: string, udc: string, cajas: SublistaCajas, unidades: int, total: float, facturas: int}
 * @phpstan-type SublistaFactura array{numero: string, cliente: string, codigo: string, vendedor: string, total: float, regalo: bool}
 * @phpstan-type SublistaRuta array{ruta: string, facturas: list<SublistaFactura>, total: float}
 * @phpstan-type SublistaCambio array{numero: string, cliente: string, ruta: string|null, lleva: string, devolucion: string}
 * @phpstan-type SublistaOpciones array{rutas: array<string, string>, vendedores: array<string, string>}
 * @phpstan-type SublistaDatos array{
 *     manifiesto: string,
 *     dia: string,
 *     fecha: string,
 *     fechaCorta: string,
 *     bodega: string,
 *     filtro: string|null,
 *     filtroNombre: string,
 *     rutas: list<SublistaRuta>,
 *     productos: list<SublistaProducto>,
 *     regalos: list<SublistaProducto>,
 *     facturas: int,
 *     clientes: int,
 *     vendedores: int,
 *     conRegalo: int,
 *     cajas: int,
 *     unidades: int,
 *     cajasRegalo: int,
 *     unidadesRegalo: int,
 *     total: float,
 *     anuladas: int,
 *     enBodega: int,
 *     numeros: string|null,
 *     cambios: list<SublistaCambio>,
 *     opciones: SublistaOpciones,
 * }
 */
final class Sublista
{
    /**
     * @return SublistaDatos
     */
    public static function delManifiesto(User $usuario, Manifiesto $manifiesto, ?string $filtro): array
    {
        $todas = Factura::query()
            ->visiblesPara($usuario)
            ->where('facturas.manifiesto_id', $manifiesto->id)
            ->with([
                'pedido.cliente:id,codigo,nombre',
                'pedido.vendedor:id,name,codigo',
                'pedido.ruta.bodega',
                'pedido.items.presentacion.unidadMedida',
                'pedido.items.producto:id,codigo,descripcion',
            ])
            ->orderBy('facturas.numero')
            ->get();

        $anuladas = $todas->filter(fn (Factura $factura): bool => $factura->estaAnulada())->count();
        $vigentes = $todas->reject(fn (Factura $factura): bool => $factura->estaAnulada())->values();
        $enBodega = $vigentes->filter(fn (Factura $factura): bool => $factura->pedido->se_lo_lleva)->count();
        $vigentes = $vigentes->reject(fn (Factura $factura): bool => $factura->pedido->se_lo_lleva)->values();
        $opciones = self::opciones($vigentes);
        $filtro = self::filtroValido($filtro, $opciones);
        $facturas = $vigentes->filter(fn (Factura $factura): bool => self::pasa($factura, $filtro))->values();

        [$productos, $regalos] = self::productos($facturas);
        $primera = $facturas->first();
        $ultima = $facturas->last();
        $dia = $manifiesto->fecha->toDateString();

        return [
            'manifiesto'     => $manifiesto->codigo,
            'dia'            => $dia,
            'fecha'          => ResumenDelDia::fechaLarga($dia),
            'fechaCorta'     => $manifiesto->fecha->format('d/m/Y'),
            'bodega'         => $manifiesto->bodega->nombre,
            'filtro'         => $filtro,
            'filtroNombre'   => $filtro === null ? 'Todas las rutas' : ($opciones['rutas'][$filtro] ?? $opciones['vendedores'][$filtro] ?? ''),
            'rutas'          => self::porRuta($facturas),
            'productos'      => $productos,
            'regalos'        => $regalos,
            'facturas'       => $facturas->count(),
            'clientes'       => $facturas->pluck('pedido.cliente_id')->unique()->count(),
            'vendedores'     => $facturas->pluck('pedido.vendedor_id')->unique()->count(),
            'conRegalo'      => $facturas->filter(fn (Factura $factura): bool => self::llevaRegalo($factura->pedido))->count(),
            'cajas'          => self::sumaCajas($productos),
            'unidades'       => (int) array_sum(array_column($productos, 'unidades')),
            'cajasRegalo'    => self::sumaCajas($regalos),
            'unidadesRegalo' => (int) array_sum(array_column($regalos, 'unidades')),
            'total'          => round((float) $facturas->sum('total'), 2),
            'anuladas'       => $anuladas,
            'enBodega'       => $enBodega,
            'numeros'        => $primera === null || $ultima === null ? null : DiaDeFacturacion::rango((string) $primera->numero, (string) $ultima->numero),
            'cambios'        => self::cambios($manifiesto, $filtro),
            'opciones'       => $opciones,
        ];
    }

    /**
     * Solo las opciones del filtro de un manifiesto (para el modal de sus hojas).
     *
     * @return SublistaOpciones
     */
    public static function opcionesDelManifiesto(User $usuario, Manifiesto $manifiesto): array
    {
        $facturas = Factura::query()
            ->visiblesPara($usuario)
            ->where('facturas.manifiesto_id', $manifiesto->id)
            ->with(['pedido.vendedor:id,name,codigo', 'pedido.ruta.bodega'])
            ->get()
            ->reject(fn (Factura $factura): bool => $factura->estaAnulada() || $factura->pedido->se_lo_lleva);

        return self::opciones($facturas);
    }

    /**
     * Las rutas y vendedores que tienen facturas en el manifiesto, para
     * escoger uno: ["ruta:3" => "Ruta CO2", "vendedor:7" => "HO46 · MARLON …"].
     *
     * @param Collection<int, Factura> $facturas
     *
     * @return SublistaOpciones
     */
    private static function opciones(Collection $facturas): array
    {
        $rutas = [];
        $vendedores = [];

        foreach ($facturas as $factura) {
            $pedido = $factura->pedido;
            $ruta = $pedido->ruta;

            if ($ruta !== null) {
                $rutas['ruta:'.$ruta->id] = self::nombreDeRuta($ruta);
            }

            $vendedores['vendedor:'.$pedido->vendedor_id] = self::vendedor($pedido);
        }

        asort($rutas, SORT_NATURAL);
        asort($vendedores);

        return ['rutas' => $rutas, 'vendedores' => $vendedores];
    }

    /**
     * Las órdenes de cambio que van con el manifiesto (con el filtro, las de
     * los clientes de esa ruta o ese vendedor).
     *
     * @return list<SublistaCambio>
     */
    private static function cambios(Manifiesto $manifiesto, ?string $filtro): array
    {
        $cambios = [];

        foreach (Reposicion::query()->where('manifiesto_id', $manifiesto->id)->with(['cliente:id,nombre', 'pedido.ruta.bodega', 'pedido.vendedor:id,name', 'devolucion:id,numero', 'devolucion.items.presentacion.unidadMedida', 'devolucion.items.presentacion.producto'])->orderBy('id')->get() as $orden) {
            $pedido = $orden->pedido;

            if ($filtro !== null && ($pedido === null || ! in_array($filtro, ['ruta:'.$pedido->ruta_id, 'vendedor:'.$pedido->vendedor_id], true))) {
                continue;
            }

            $cambios[] = [
                'numero'     => (string) $orden->numero,
                'cliente'    => $orden->cliente->nombre,
                'ruta'       => $orden->deRuta(),
                'lleva'      => $orden->texto(),
                'devolucion' => (string) $orden->devolucion->numero,
            ];
        }

        return $cambios;
    }

    /**
     * El filtro si es uno de los que hay en el manifiesto; si no, ninguno (todo).
     *
     * @param SublistaOpciones $opciones
     */
    private static function filtroValido(?string $filtro, array $opciones): ?string
    {
        return $filtro !== null && (isset($opciones['rutas'][$filtro]) || isset($opciones['vendedores'][$filtro])) ? $filtro : null;
    }

    private static function pasa(Factura $factura, ?string $filtro): bool
    {
        return match (true) {
            $filtro === null                      => true,
            str_starts_with($filtro, 'ruta:')     => 'ruta:'.$factura->pedido->ruta_id === $filtro,
            str_starts_with($filtro, 'vendedor:') => 'vendedor:'.$factura->pedido->vendedor_id === $filtro,
            default                               => true,
        };
    }

    /**
     * "Ruta CO22": solo el código, sin el nombre de la zona.
     */
    private static function nombreDeRuta(Ruta $ruta): string
    {
        return 'Ruta '.$ruta->codigo();
    }

    /**
     * "HO46 · MARLON JOSUE HENRIQUEZ VILLEDA".
     */
    private static function vendedor(Pedido $pedido): string
    {
        return self::persona($pedido->vendedor);
    }

    /**
     * "HO46 · MARLON JOSUE HENRIQUEZ VILLEDA" (sin código, solo el nombre).
     */
    private static function persona(User $usuario): string
    {
        return filled($usuario->codigo) ? $usuario->codigo.' · '.$usuario->name : $usuario->name;
    }

    private static function llevaRegalo(Pedido $pedido): bool
    {
        return $pedido->items->contains(fn (PedidoItem $item): bool => $item->bonificacion && $item->cantidadFacturable() > 0);
    }

    /**
     * Las facturas por ruta (las rutas por su código; sin ruta, al final),
     * cada una con su subtotal.
     *
     * @param Collection<int, Factura> $facturas
     *
     * @return list<SublistaRuta>
     */
    private static function porRuta(Collection $facturas): array
    {
        $grupos = [];

        foreach ($facturas as $factura) {
            $pedido = $factura->pedido;
            $ruta = $pedido->ruta;
            $clave = $ruta === null ? 'zzz' : $ruta->codigo();
            $grupos[$clave] ??= ['ruta' => $ruta === null ? 'Sin ruta' : self::nombreDeRuta($ruta), 'facturas' => [], 'total' => 0.0];
            $grupos[$clave]['facturas'][] = [
                'numero'   => $factura->numero,
                'cliente'  => $factura->cliente_nombre,
                'codigo'   => (string) $pedido->cliente->codigo,
                'vendedor' => self::vendedor($pedido),
                'total'    => round($factura->total, 2),
                'regalo'   => self::llevaRegalo($pedido),
            ];
            $grupos[$clave]['total'] = round($grupos[$clave]['total'] + $factura->total, 2);
        }

        ksort($grupos, SORT_NATURAL);

        return array_values($grupos);
    }

    /**
     * Lo que se cobra de cada producto y, aparte, los regalos, por
     * descripción: las cajas de cada presentación ("CJ48") y las unidades
     * sueltas (la base), con el total con ISV de lo que se cobra.
     *
     * @param Collection<int, Factura> $facturas
     *
     * @return array{0: list<SublistaProducto>, 1: list<SublistaProducto>}
     */
    private static function productos(Collection $facturas): array
    {
        /** @var array<int, array{codigo: string, descripcion: string, cajas: array<string, int>, unidades: int, base: string, total: float, facturas: array<int, true>}> $cobra */
        $cobra = [];
        $regalo = $cobra;

        foreach ($facturas as $factura) {
            foreach ($factura->pedido->items as $item) {
                $cantidad = $item->cantidadFacturable();

                if ($cantidad <= 0) {
                    continue;
                }

                $id = $item->producto_id;
                $fila = $item->bonificacion ? ($regalo[$id] ?? null) : ($cobra[$id] ?? null);
                $fila ??= ['codigo' => (string) $item->producto->codigo, 'descripcion' => $item->producto->descripcion, 'cajas' => [], 'unidades' => 0, 'base' => 'UN', 'total' => 0.0, 'facturas' => []];
                $presentacion = $item->presentacion;

                if ($presentacion->es_base || $presentacion->contenido <= 1) {
                    $fila['unidades'] += $cantidad;
                    $fila['base'] = $presentacion->sigla();
                } else {
                    $fila['cajas'][$presentacion->sigla()] = ($fila['cajas'][$presentacion->sigla()] ?? 0) + $cantidad;
                }

                $fila['total'] = round($fila['total'] + $item->total, 2);
                $fila['facturas'][$factura->id] = true;

                if ($item->bonificacion) {
                    $regalo[$id] = $fila;
                } else {
                    $cobra[$id] = $fila;
                }
            }
        }

        return [self::renglones($cobra), self::renglones($regalo)];
    }

    /**
     * @param array<int, array{codigo: string, descripcion: string, cajas: array<string, int>, unidades: int, base: string, total: float, facturas: array<int, true>}> $filas
     *
     * @return list<SublistaProducto>
     */
    private static function renglones(array $filas): array
    {
        $renglones = [];

        foreach ($filas as $fila) {
            ksort($fila['cajas'], SORT_NATURAL);
            $cajas = [];

            foreach ($fila['cajas'] as $sigla => $cantidad) {
                $cajas[] = ['sigla' => (string) $sigla, 'cantidad' => $cantidad];
            }

            $udc = array_column($cajas, 'sigla');

            if ($fila['unidades'] > 0) {
                $udc[] = $fila['base'];
            }

            $renglones[] = [
                'codigo'      => $fila['codigo'],
                'descripcion' => $fila['descripcion'],
                'udc'         => implode('/', $udc),
                'cajas'       => $cajas,
                'unidades'    => $fila['unidades'],
                'total'       => $fila['total'],
                'facturas'    => count($fila['facturas']),
            ];
        }

        usort($renglones, fn (array $a, array $b): int => [$a['descripcion'], $a['codigo']] <=> [$b['descripcion'], $b['codigo']]);

        return $renglones;
    }

    /**
     * @param list<SublistaProducto> $productos
     */
    private static function sumaCajas(array $productos): int
    {
        $cajas = 0;

        foreach ($productos as $producto) {
            $cajas += (int) array_sum(array_column($producto['cajas'], 'cantidad'));
        }

        return $cajas;
    }

    /**
     * Las opciones del filtro de los pedidos pendientes (Hoja de alisto): la
     * ruta de cada uno es la que va a llevar al facturar (Ruta::delPedido).
     *
     * @param Collection<int, Pedido> $pedidos con cliente y vendedor
     *
     * @return array{rutas: array<string, string>, vendedores: array<string, string>, de: array<int, string|null>}
     */
    public static function opcionesDePedidos(Collection $pedidos): array
    {
        $rutas = [];
        $vendedores = [];
        $de = [];

        foreach ($pedidos as $pedido) {
            $ruta = $pedido->ruta ?? Ruta::delPedido($pedido);
            $de[$pedido->id] = $ruta === null ? null : 'ruta:'.$ruta->id;

            if ($ruta !== null) {
                $rutas['ruta:'.$ruta->id] = self::nombreDeRuta($ruta);
            }

            $vendedores['vendedor:'.$pedido->vendedor_id] = self::vendedor($pedido);
        }

        asort($rutas, SORT_NATURAL);
        asort($vendedores);

        return ['rutas' => $rutas, 'vendedores' => $vendedores, 'de' => $de];
    }
}
