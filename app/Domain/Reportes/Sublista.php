<?php

declare(strict_types=1);

namespace App\Domain\Reportes;

use App\Domain\Facturacion\DiaDeFacturacion;
use App\Domain\Facturacion\ResumenDelDia;
use App\Enums\EntregaFactura;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\CargaReposicion;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Reposicion;
use App\Models\Ruta;
use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Sublistas de un manifiesto (los pedidos de un día de una bodega: "Hojas"
 * de los cuadros de Pedidos), para tabular, cargar el camión y verificar la
 * entrega:
 *  - de productos: un renglón por producto con lo que se cobra, en cajas y en
 *    unidades sueltas (cada una en su columna), y su total con ISV;
 *  - de facturas: por ruta, con el cliente, el vendedor y el total, y el
 *    subtotal de cada ruta.
 * En Impreso y Liquidado salen de las facturas (delManifiesto): solo las
 * vigentes del manifiesto que el usuario ve y que van en el camión; las
 * anuladas no salen y las ventas en bodega que el cliente se llevó tampoco
 * (se dice cuántas). En Pendiente y Validado, que todavía no tienen factura,
 * salen de los pedidos de ese estado (dePedidos): el número es el del
 * pedido y la ruta, la que va a llevar al facturar (pedidosDe).
 * Los regalos de las promociones se suman en la fila de su producto (y en
 * los totales de bultos y unidades; el dinero no, van en L 0.00) y, aparte,
 * la lista de bonificaciones dice cuáles llevan regalo y cuánto, con
 * cuántas facturas (o pedidos) (2026-12-23, pedido del cliente: «que
 * aparezca siempre sumado en ese producto; en bonificaciones, solo que diga
 * que esos productos llevan bonificación»; antes iban aparte, sin sumar). Se puede sacar de todo el
 * manifiesto, de una ruta ("ruta:3"), de un vendedor ("vendedor:7") o de una
 * zona, el municipio del cliente ("zona:12", 2026-12-23); las
 * opciones del filtro son los que tienen algo en él. Al final de las dos,
 * las órdenes de cambio que van con el manifiesto (lo que se le lleva a cada
 * cliente por un cambio por cambio).
 *
 * Hoja: App\Http\Controllers\ManifiestoController.
 *
 * @phpstan-type SublistaCajas list<array{sigla: string, cantidad: int}>
 * @phpstan-type SublistaProducto array{grupo: string, codigo: string, descripcion: string, udc: string, cajas: SublistaCajas, unidades: int, total: float, facturas: int}
 * @phpstan-type SublistaFactura array{numero: string, cliente: string, codigo: string, vendedor: string, total: float, regalo: bool}
 * @phpstan-type SublistaRuta array{ruta: string, facturas: list<SublistaFactura>, total: float}
 * @phpstan-type SublistaCambio array{numero: string, cliente: string, ruta: string|null, lleva: string, devolucion: string}
 * @phpstan-type SublistaOpciones array{rutas: array<string, string>, vendedores: array<string, string>, zonas: array<string, string>}
 * @phpstan-type SublistaDocumento array{id: int, numero: string, cliente: string, total: float, pedido: Pedido, ruta: Ruta|null}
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
 *     dePedidos: bool,
 *     estado: EstadoPedido|null,
 * }
 *
 * "facturas" es cuántas van (facturas o, de Pendiente y Validado, pedidos).
 */
final class Sublista
{
    /** El grupo de los productos que todavía no tienen tipo: va al final de la sublista. */
    public const SIN_TIPO = 'SIN TIPO';

    /** Lo que se carga de cada pedido para la sublista de productos. */
    private const ITEMS = ['items.presentacion.unidadMedida', 'items.producto:id,codigo,descripcion,proveedor_id,categoria_id,tipo_producto_id', 'items.producto.proveedor:id,nombre,nombre_corto', 'items.producto.categoria:id,nombre', 'items.producto.tipo:id,nombre'];

    /**
     * De las facturas del manifiesto (Impreso y Liquidado).
     *
     * @return SublistaDatos
     */
    public static function delManifiesto(User $usuario, Manifiesto $manifiesto, ?string $filtro): array
    {
        $todas = Factura::query()
            ->visiblesPara($usuario)
            ->where('facturas.manifiesto_id', $manifiesto->id)
            ->with([
                'pedido.cliente:id,codigo,nombre,municipio_id',
                'pedido.cliente.municipio:id,nombre',
                'pedido.vendedor:id,name,codigo',
                'pedido.ruta.bodega',
                'pedido.items.presentacion.unidadMedida',
                'pedido.items.producto:id,codigo,descripcion,proveedor_id,categoria_id,tipo_producto_id',
                'pedido.items.producto.proveedor:id,nombre,nombre_corto',
                'pedido.items.producto.categoria:id,nombre',
                'pedido.items.producto.tipo:id,nombre',
            ])
            ->orderBy('facturas.numero')
            ->get();

        $vigentes = $todas->reject(fn (Factura $factura): bool => $factura->estaAnulada())->values();
        $enBodega = $vigentes->filter(fn (Factura $factura): bool => $factura->pedido->se_lo_lleva)->count();
        $documentos = $vigentes
            ->reject(fn (Factura $factura): bool => $factura->pedido->se_lo_lleva)
            ->map(fn (Factura $factura): array => self::deFactura($factura))
            ->values();

        return self::armar(self::cabecera($manifiesto), $documentos, $filtro, $todas->count() - $vigentes->count(), $enBodega, null, fn (?string $cual): array => self::cambios($manifiesto, $cual));
    }

    /**
     * De las facturas de una salida (Salidas: las que se escogieron para el
     * camión, de uno o varios manifiestos): las vigentes que van (o fueron)
     * en ella, para el tabulado y la sublista de facturas del camión. Al
     * final, las órdenes de cambio que lleva.
     *
     * @return SublistaDatos
     */
    public static function deSalida(Carga $salida, ?string $filtro): array
    {
        $facturas = self::facturasDeSalida($salida);
        $vigentes = $facturas->reject(fn (Factura $factura): bool => $factura->estaAnulada())->values();

        return self::armar(
            ['codigo' => $salida->nombre(), 'fecha' => $salida->created_at ?? $salida->fecha, 'bodega' => $salida->bodega->nombre],
            $vigentes->map(fn (Factura $factura): array => self::deFactura($factura))->values(),
            $filtro,
            $facturas->count() - $vigentes->count(),
            0,
            null,
            fn (?string $cual): array => self::cambiosDeSalida($salida, $cual),
        );
    }

    /**
     * La vista previa del tabulado (o de la sublista de facturas) de las
     * facturas que se están escogiendo para una salida, antes de crearla:
     * las vigentes de esas que el usuario ve.
     *
     * @param list<int> $ids
     *
     * @return SublistaDatos
     */
    public static function deFacturas(User $usuario, array $ids, ?string $filtro): array
    {
        $facturas = self::conLoDeLaSublista(Factura::query()->visiblesPara($usuario)->whereIn('facturas.id', $ids)->where('facturas.estado', EstadoFactura::Vigente))->get();
        $bodega = $facturas->first()?->bodega->nombre ?? '';

        return self::armar(
            ['codigo' => 'Vista previa', 'fecha' => now(), 'bodega' => $bodega],
            $facturas->map(fn (Factura $factura): array => self::deFactura($factura))->values(),
            $filtro,
            0,
            0,
            null,
            fn (?string $cual): array => [],
        );
    }

    /**
     * Las rutas y vendedores de una salida, para el modal de sus hojas.
     *
     * @return SublistaOpciones
     */
    public static function opcionesDeSalida(Carga $salida): array
    {
        return self::opciones(self::facturasDeSalida($salida)
            ->reject(fn (Factura $factura): bool => $factura->estaAnulada())
            ->map(fn (Factura $factura): array => self::deFactura($factura))
            ->values());
    }

    /**
     * Las facturas de la salida que van o fueron en ella (no las que se
     * quitaron), con lo que piden las sublistas.
     *
     * @return EloquentCollection<int, Factura>
     */
    private static function facturasDeSalida(Carga $salida): EloquentCollection
    {
        return self::conLoDeLaSublista(Factura::query()->whereIn('facturas.id', CargaFactura::query()->where('carga_id', $salida->id)->select('factura_id')))->get();
    }

    /**
     * Con lo que piden las sublistas (cliente, vendedor, ruta y productos), por número.
     *
     * @param Builder<Factura> $query
     *
     * @return Builder<Factura>
     */
    private static function conLoDeLaSublista(Builder $query): Builder
    {
        return $query
            ->with([
                'bodega:id,nombre',
                'pedido.cliente:id,codigo,nombre,municipio_id',
                'pedido.cliente.municipio:id,nombre',
                'pedido.vendedor:id,name,codigo',
                'pedido.ruta.bodega',
                'pedido.items.presentacion.unidadMedida',
                'pedido.items.producto:id,codigo,descripcion,proveedor_id,categoria_id,tipo_producto_id',
                'pedido.items.producto.proveedor:id,nombre,nombre_corto',
                'pedido.items.producto.categoria:id,nombre',
                'pedido.items.producto.tipo:id,nombre',
            ])
            ->orderBy('facturas.numero');
    }

    /**
     * El encabezado de las hojas de un manifiesto.
     *
     * @return array{codigo: string, fecha: CarbonInterface, bodega: string}
     */
    private static function cabecera(Manifiesto $manifiesto): array
    {
        return ['codigo' => $manifiesto->codigo, 'fecha' => $manifiesto->fecha, 'bodega' => $manifiesto->bodega->nombre];
    }

    /**
     * De los pedidos del manifiesto que todavía no tienen factura (Pendiente
     * o Validado): lo que se va a facturar.
     *
     * @return SublistaDatos
     */
    public static function dePedidos(User $usuario, Manifiesto $manifiesto, EstadoPedido $estado, ?string $filtro): array
    {
        $pedidos = self::pedidosDe($usuario, $manifiesto, $estado, self::ITEMS);
        $enBodega = $pedidos->filter(fn (Pedido $pedido): bool => $pedido->se_lo_lleva)->count();
        $documentos = $pedidos
            ->reject(fn (Pedido $pedido): bool => $pedido->se_lo_lleva)
            ->map(fn (Pedido $pedido): array => self::dePedido($pedido))
            ->values();

        return self::armar(self::cabecera($manifiesto), $documentos, $filtro, 0, $enBodega, $estado, fn (?string $cual): array => self::cambios($manifiesto, $cual));
    }

    /**
     * Los pedidos del manifiesto en ese estado que el usuario ve, del más
     * viejo al más nuevo, cada uno con la ruta que lleva puesta en su
     * relación ruta: la que quedó al facturar o, si todavía no se factura, la
     * que va a llevar (Ruta::delPedidoEnSql, la regla de Ruta::delPedido).
     *
     * @param list<string> $con lo que se carga además del cliente y el vendedor
     *
     * @return Collection<int, Pedido>
     */
    public static function pedidosDe(User $usuario, Manifiesto $manifiesto, EstadoPedido $estado, array $con = []): Collection
    {
        $pedidos = Pedido::query()
            ->visiblePara($usuario)
            ->where('pedidos.manifiesto_id', $manifiesto->id)
            ->where('pedidos.estado', $estado)
            ->select('pedidos.*')
            ->selectRaw(Ruta::delPedidoEnSql().' AS ruta_que_lleva')
            ->with(['cliente:id,codigo,nombre,municipio_id', 'cliente.municipio:id,nombre', 'vendedor:id,name,codigo', ...$con])
            ->orderBy('pedidos.id')
            ->get();

        $ids = $pedidos->map(fn (Pedido $pedido): int => (int) $pedido->getAttribute('ruta_que_lleva'))->filter()->unique()->values()->all();
        $rutas = $ids === [] ? collect() : Ruta::query()->with('bodega')->findMany($ids)->keyBy('id');

        foreach ($pedidos as $pedido) {
            $pedido->setRelation('ruta', $rutas->get((int) $pedido->getAttribute('ruta_que_lleva')));
        }

        return $pedidos;
    }

    /**
     * "41 por validar", "1 validado", "10 validados".
     */
    public static function cuantos(int $cuantos, EstadoPedido $estado): string
    {
        return number_format($cuantos).' '.self::estado($estado, $cuantos);
    }

    /**
     * "por validar" o "validado(s)" (Pendiente o Validado).
     */
    public static function estado(EstadoPedido $estado, int $cuantos = 2): string
    {
        return $estado === EstadoPedido::Pendiente ? 'por validar' : ($cuantos === 1 ? 'validado' : 'validados');
    }

    /**
     * Solo las opciones del filtro de un manifiesto (para el modal de sus
     * hojas): de sus facturas o, con un estado (Pendiente o Validado), de
     * esos pedidos.
     *
     * @return SublistaOpciones
     */
    public static function opcionesDelManifiesto(User $usuario, Manifiesto $manifiesto, ?EstadoPedido $estado = null): array
    {
        if ($estado !== null) {
            return self::opciones(self::pedidosDe($usuario, $manifiesto, $estado)
                ->reject(fn (Pedido $pedido): bool => $pedido->se_lo_lleva)
                ->map(fn (Pedido $pedido): array => self::dePedido($pedido)));
        }

        $facturas = Factura::query()
            ->visiblesPara($usuario)
            ->where('facturas.manifiesto_id', $manifiesto->id)
            ->with(['pedido.vendedor:id,name,codigo', 'pedido.ruta.bodega', 'pedido.cliente:id,municipio_id', 'pedido.cliente.municipio:id,nombre'])
            ->get()
            ->reject(fn (Factura $factura): bool => $factura->estaAnulada() || $factura->pedido->se_lo_lleva);

        return self::opciones($facturas->map(fn (Factura $factura): array => self::deFactura($factura)));
    }

    /**
     * Las sublistas de esas facturas o pedidos (los que van en el camión).
     *
     * @param array{codigo: string, fecha: CarbonInterface, bodega: string} $de el manifiesto (o la salida)
     * @param Collection<int, SublistaDocumento> $todos
     * @param Closure(?string): list<SublistaCambio> $cambios las órdenes de cambio que van (con el filtro)
     *
     * @return SublistaDatos
     */
    private static function armar(array $de, Collection $todos, ?string $filtro, int $anuladas, int $enBodega, ?EstadoPedido $estado, Closure $cambios): array
    {
        $opciones = self::opciones($todos);
        $filtro = self::filtroValido($filtro, $opciones);
        $documentos = $todos->filter(fn (array $documento): bool => self::pasa($documento, $filtro))->values();

        [$productos, $regalos] = self::productos($documentos);
        $primero = $documentos->first();
        $ultimo = $documentos->last();
        $dia = $de['fecha']->toDateString();

        return [
            'manifiesto'     => $de['codigo'],
            'dia'            => $dia,
            'fecha'          => ResumenDelDia::fechaLarga($dia),
            'fechaCorta'     => $de['fecha']->format('d/m/Y'),
            'bodega'         => $de['bodega'],
            'filtro'         => $filtro,
            'filtroNombre'   => $filtro === null ? 'Todas las rutas' : implode(', ', array_map(fn (string $clave): string => $opciones['rutas'][$clave] ?? $opciones['vendedores'][$clave] ?? $opciones['zonas'][$clave] ?? '', explode(',', $filtro))),
            'rutas'          => self::porRuta($documentos),
            'productos'      => $productos,
            'regalos'        => $regalos,
            'facturas'       => $documentos->count(),
            'clientes'       => $documentos->map(fn (array $documento): int => $documento['pedido']->cliente_id)->unique()->count(),
            'vendedores'     => $documentos->map(fn (array $documento): int => $documento['pedido']->vendedor_id)->unique()->count(),
            'conRegalo'      => $documentos->filter(fn (array $documento): bool => self::llevaRegalo($documento['pedido']))->count(),
            'cajas'          => self::sumaCajas($productos),
            'unidades'       => (int) array_sum(array_column($productos, 'unidades')),
            'cajasRegalo'    => self::sumaCajas($regalos),
            'unidadesRegalo' => (int) array_sum(array_column($regalos, 'unidades')),
            'total'          => round((float) $documentos->sum('total'), 2),
            'anuladas'       => $anuladas,
            'enBodega'       => $enBodega,
            'numeros'        => $estado !== null || $primero === null || $ultimo === null ? null : DiaDeFacturacion::rango($primero['numero'], $ultimo['numero']),
            'cambios'        => $cambios($filtro),
            'opciones'       => $opciones,
            'dePedidos'      => $estado !== null,
            'estado'         => $estado,
        ];
    }

    /**
     * @return SublistaDocumento
     */
    private static function deFactura(Factura $factura): array
    {
        return [
            'id'      => $factura->id,
            'numero'  => $factura->numero,
            'cliente' => $factura->cliente_nombre,
            'total'   => $factura->total,
            'pedido'  => $factura->pedido,
            'ruta'    => $factura->pedido->ruta,
        ];
    }

    /**
     * @return SublistaDocumento
     */
    private static function dePedido(Pedido $pedido): array
    {
        return [
            'id'      => $pedido->id,
            'numero'  => (string) $pedido->numero,
            'cliente' => $pedido->cliente->nombre,
            'total'   => $pedido->total,
            'pedido'  => $pedido,
            'ruta'    => $pedido->ruta,
        ];
    }

    /**
     * Las rutas y vendedores que tienen facturas (o pedidos) en el
     * manifiesto, para escoger uno: ["ruta:3" => "Ruta CO2", "vendedor:7" =>
     * "HO46 · MARLON …"].
     *
     * @param Collection<int, SublistaDocumento> $documentos
     *
     * @return SublistaOpciones
     */
    private static function opciones(Collection $documentos): array
    {
        $rutas = [];
        $vendedores = [];
        $zonas = [];

        foreach ($documentos as $documento) {
            $ruta = $documento['ruta'];

            if ($ruta !== null) {
                $rutas['ruta:'.$ruta->id] = self::nombreDeRuta($ruta);
            }

            $vendedores['vendedor:'.$documento['pedido']->vendedor_id] = self::vendedor($documento['pedido']);
            $municipio = $documento['pedido']->cliente->municipio;

            if ($municipio !== null) {
                $zonas['zona:'.$municipio->id] = $municipio->nombre;
            }
        }

        asort($rutas, SORT_NATURAL);
        asort($vendedores);
        asort($zonas);

        return ['rutas' => $rutas, 'vendedores' => $vendedores, 'zonas' => $zonas];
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

        foreach (Reposicion::query()->where('manifiesto_id', $manifiesto->id)->with(['cliente:id,nombre,municipio_id', 'pedido.ruta.bodega', 'pedido.vendedor:id,name', 'devolucion:id,numero', 'devolucion.items.presentacion.unidadMedida', 'devolucion.items.presentacion.producto'])->orderBy('id')->get() as $orden) {
            $pedido = $orden->pedido;

            if ($filtro !== null && ($pedido === null || ! self::coincide($filtro, $pedido->ruta_id, $pedido->vendedor_id, $orden->cliente->municipio_id))) {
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
     * Las órdenes de cambio que lleva la salida (con el filtro, las de los
     * clientes de esa ruta o ese vendedor).
     *
     * @return list<SublistaCambio>
     */
    private static function cambiosDeSalida(Carga $salida, ?string $filtro): array
    {
        $cambios = [];
        $renglones = CargaReposicion::query()
            ->where('carga_id', $salida->id)
            ->where('estado', '!=', EntregaFactura::OtraCarga->value)
            ->with(['reposicion.cliente:id,nombre,municipio_id', 'reposicion.pedido.ruta.bodega', 'reposicion.devolucion:id,numero', 'reposicion.devolucion.items.presentacion.unidadMedida', 'reposicion.devolucion.items.presentacion.producto'])
            ->orderBy('id')
            ->get();

        foreach ($renglones as $renglon) {
            $orden = $renglon->reposicion;
            $pedido = $orden->pedido;

            if ($filtro !== null && ($pedido === null || ! self::coincide($filtro, $pedido->ruta_id, $pedido->vendedor_id, $orden->cliente->municipio_id))) {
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
     * El filtro con lo que de él hay en el manifiesto: una o varias rutas y
     * uno o varios vendedores ("ruta:3,ruta:5,vendedor:7"; 2026-12-19,
     * pedido del cliente: "que se pueda seleccionar más de una ruta y más de
     * un vendedor"). Primero las rutas y luego los vendedores. Si no queda
     * ninguno, null (todo).
     *
     * @param SublistaOpciones $opciones
     */
    private static function filtroValido(?string $filtro, array $opciones): ?string
    {
        $rutas = [];
        $vendedores = [];
        $zonas = [];

        foreach (explode(',', (string) $filtro) as $clave) {
            $clave = trim($clave);

            if (isset($opciones['rutas'][$clave])) {
                $rutas[$clave] = $clave;
            } elseif (isset($opciones['vendedores'][$clave])) {
                $vendedores[$clave] = $clave;
            } elseif (isset($opciones['zonas'][$clave])) {
                $zonas[$clave] = $clave;
            }
        }

        $todas = [...array_values($rutas), ...array_values($vendedores), ...array_values($zonas)];

        return $todas === [] ? null : implode(',', $todas);
    }

    /**
     * @param SublistaDocumento $documento
     */
    private static function pasa(array $documento, ?string $filtro): bool
    {
        return $filtro === null || self::coincide($filtro, $documento['ruta']?->id, $documento['pedido']->vendedor_id, $documento['pedido']->cliente->municipio_id);
    }

    /**
     * Si la ruta, el vendedor y la zona (municipio del cliente) pasan el
     * filtro: con rutas escogidas, una de ellas; con vendedores, uno de
     * ellos; con zonas, una de ellas (todo lo que se escogió a la vez, como
     * arriba de los cuadros: FiltroDeCuadros).
     */
    private static function coincide(string $filtro, ?int $rutaId, int $vendedorId, ?int $municipioId = null): bool
    {
        $claves = explode(',', $filtro);
        $rutas = array_values(array_filter($claves, fn (string $clave): bool => str_starts_with($clave, 'ruta:')));
        $vendedores = array_values(array_filter($claves, fn (string $clave): bool => str_starts_with($clave, 'vendedor:')));
        $zonas = array_values(array_filter($claves, fn (string $clave): bool => str_starts_with($clave, 'zona:')));

        return ($rutas === [] || ($rutaId !== null && in_array('ruta:'.$rutaId, $rutas, true)))
            && ($vendedores === [] || in_array('vendedor:'.$vendedorId, $vendedores, true))
            && ($zonas === [] || ($municipioId !== null && in_array('zona:'.$municipioId, $zonas, true)));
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
     * Las facturas (o pedidos) por ruta (las rutas por su código; sin ruta,
     * al final), cada una con su subtotal.
     *
     * @param Collection<int, SublistaDocumento> $documentos
     *
     * @return list<SublistaRuta>
     */
    private static function porRuta(Collection $documentos): array
    {
        $grupos = [];

        foreach ($documentos as $documento) {
            $pedido = $documento['pedido'];
            $ruta = $documento['ruta'];
            $clave = $ruta === null ? 'zzz' : $ruta->codigo();
            $grupos[$clave] ??= ['ruta' => $ruta === null ? 'Sin ruta' : self::nombreDeRuta($ruta), 'facturas' => [], 'total' => 0.0];
            $grupos[$clave]['facturas'][] = [
                'numero'   => $documento['numero'],
                'cliente'  => $documento['cliente'],
                'codigo'   => (string) $pedido->cliente->codigo,
                'vendedor' => self::vendedor($pedido),
                'total'    => round($documento['total'], 2),
                'regalo'   => self::llevaRegalo($pedido),
            ];
            $grupos[$clave]['total'] = round($grupos[$clave]['total'] + $documento['total'], 2);
        }

        ksort($grupos, SORT_NATURAL);

        return array_values($grupos);
    }

    /**
     * Lo que sale de cada producto (lo que se cobra más lo regalado, que va
     * en L 0.00) y, aparte, solo los regalos, por descripción: las cajas de
     * cada presentación ("CJ48") y las unidades sueltas (la base), con el
     * total con ISV de lo que se cobra.
     *
     * @param Collection<int, SublistaDocumento> $documentos
     *
     * @return array{0: list<SublistaProducto>, 1: list<SublistaProducto>}
     */
    private static function productos(Collection $documentos): array
    {
        /** @var array<int, array{grupo: string, codigo: string, descripcion: string, cajas: array<string, int>, unidades: int, base: string, total: float, facturas: array<int, true>}> $cobra */
        $cobra = [];
        $regalo = $cobra;

        foreach ($documentos as $documento) {
            foreach ($documento['pedido']->items as $item) {
                $cantidad = $item->cantidadFacturable();

                if ($cantidad <= 0) {
                    continue;
                }

                $id = $item->producto_id;
                // El regalo también se suma en la fila de su producto (2026-12-23); su total es 0.
                $cobra[$id] = self::sumarAFila($cobra[$id] ?? null, $item, $cantidad, $documento['id']);

                if ($item->bonificacion) {
                    $regalo[$id] = self::sumarAFila($regalo[$id] ?? null, $item, $cantidad, $documento['id']);
                }
            }
        }

        return [self::renglones(self::completarCajas($cobra)), self::renglones(self::completarCajas($regalo))];
    }

    /**
     * Suma la línea a la fila de su producto (o la empieza): sus cajas o sus
     * unidades sueltas, su total y la factura (o el pedido) en que va.
     *
     * @param array{grupo: string, codigo: string, descripcion: string, cajas: array<string, int>, unidades: int, base: string, total: float, facturas: array<int, true>}|null $fila
     *
     * @return array{grupo: string, codigo: string, descripcion: string, cajas: array<string, int>, unidades: int, base: string, total: float, facturas: array<int, true>}
     */
    private static function sumarAFila(?array $fila, PedidoItem $item, int $cantidad, int $documento): array
    {
        $fila ??= ['grupo' => self::grupoDe($item->producto), 'codigo' => (string) $item->producto->codigo, 'descripcion' => $item->producto->descripcion, 'cajas' => [], 'unidades' => 0, 'base' => 'UN', 'total' => 0.0, 'facturas' => []];
        $presentacion = $item->presentacion;

        if ($presentacion->es_base || $presentacion->contenido <= 1) {
            $fila['unidades'] += $cantidad;
            $fila['base'] = $presentacion->sigla();
        } else {
            $fila['cajas'][$presentacion->sigla()] = ($fila['cajas'][$presentacion->sigla()] ?? 0) + $cantidad;
        }

        $fila['total'] = round($fila['total'] + $item->total, 2);
        $fila['facturas'][$documento] = true;

        return $fila;
    }

    /**
     * Las sueltas que completan una caja salen como caja (2026-12-19, pedido
     * del cliente: "si hay x cantidad de unidades y completan una caja se
     * coloca como una caja"; 20 UN de GALLETA MARÍA, que viene en CJ20, son
     * 1 CJ20). De la caja activa más grande del producto a la más chica; lo
     * que no completa ninguna queda en Unid.
     *
     * @param array<int, array{grupo: string, codigo: string, descripcion: string, cajas: array<string, int>, unidades: int, base: string, total: float, facturas: array<int, true>}> $filas
     *
     * @return array<int, array{grupo: string, codigo: string, descripcion: string, cajas: array<string, int>, unidades: int, base: string, total: float, facturas: array<int, true>}>
     */
    private static function completarCajas(array $filas): array
    {
        if ($filas === []) {
            return $filas;
        }

        $cajas = Presentacion::query()
            ->with('unidadMedida')
            ->whereIn('producto_id', array_keys($filas))
            ->where('activo', true)
            ->where('es_base', false)
            ->where('contenido', '>', 1)
            ->orderByDesc('contenido')
            ->orderBy('id')
            ->get()
            ->groupBy('producto_id');

        foreach ($filas as $id => $fila) {
            foreach ($cajas->get($id) ?? [] as $caja) {
                if ($fila['unidades'] < $caja->contenido) {
                    continue;
                }

                $completas = intdiv($fila['unidades'], $caja->contenido);
                $fila['cajas'][$caja->sigla()] = ($fila['cajas'][$caja->sigla()] ?? 0) + $completas;
                $fila['unidades'] -= $completas * $caja->contenido;
            }

            $filas[$id] = $fila;
        }

        return $filas;
    }

    /**
     * El grupo del producto en la sublista: su tipo ("GALLETAS"), sea del
     * proveedor que sea, o "SIN TIPO" si todavía no tiene (2026-12-19, pedido
     * del cliente: que lo del mismo tipo vaya seguido y que no salga el
     * proveedor).
     */
    public static function grupoDe(Producto $producto): string
    {
        $tipo = $producto->tipo_producto_id === null ? null : $producto->tipo;

        return $tipo === null ? self::SIN_TIPO : $tipo->nombre;
    }

    /**
     * Para ordenar los renglones: por grupo (los tipos por nombre y "SIN
     * TIPO" al final), descripción y código. Lo usa también la vista
     * Productos del modal de validar, para que vaya en el mismo orden.
     *
     * @return array{0: int, 1: string, 2: string, 3: string}
     */
    public static function claveDeOrden(string $grupo, string $descripcion, string $codigo): array
    {
        return [$grupo === self::SIN_TIPO ? 1 : 0, $grupo, $descripcion, $codigo];
    }

    /**
     * Los renglones por grupo (el tipo; 2026-12-19, pedido del cliente: "que
     * los detergentes y cosas así vayan seguidos") y dentro de cada grupo por
     * descripción y código; los que no tienen tipo, al final.
     *
     * @param array<int, array{grupo: string, codigo: string, descripcion: string, cajas: array<string, int>, unidades: int, base: string, total: float, facturas: array<int, true>}> $filas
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

            // UDC: las cajas ("CJ24", "CJ24/CJ12"). Las sueltas ya tienen su columna (Unid.),
            // así que la base solo va cuando no se pidió ninguna caja ("UN").
            $udc = array_column($cajas, 'sigla');

            if ($udc === [] && $fila['unidades'] > 0) {
                $udc[] = $fila['base'];
            }

            $renglones[] = [
                'grupo'       => $fila['grupo'],
                'codigo'      => $fila['codigo'],
                'descripcion' => $fila['descripcion'],
                'udc'         => implode('/', $udc),
                'cajas'       => $cajas,
                'unidades'    => $fila['unidades'],
                'total'       => $fila['total'],
                'facturas'    => count($fila['facturas']),
            ];
        }

        usort($renglones, fn (array $a, array $b): int => self::claveDeOrden($a['grupo'], $a['descripcion'], $a['codigo']) <=> self::claveDeOrden($b['grupo'], $b['descripcion'], $b['codigo']));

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
}
