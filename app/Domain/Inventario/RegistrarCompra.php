<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Precios\ActualizarPrecioProducto;
use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\MetodoCosto;
use App\Enums\MotivoCambioPrecio;
use App\Enums\PrecioEnCompra;
use App\Enums\TipoMovimiento;
use App\Models\Bodega;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Configuracion;
use App\Models\Existencia;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Entra una compra de un proveedor a una bodega, en dos pasos (2026-12-21,
 * pedido del cliente: «se pueden equivocar, así que deben de corregirla»):
 *
 *  - guardar(): la registra por validar. Revisa lo mismo que al entrar
 *    (presentación, cantidad, costo y cuánto había de los de stock
 *    infinito) y guarda lo que trae en compras.borrador, con su total. No
 *    toca la bodega, ni costos ni precios; se puede editar (guardar() con
 *    la compra) las veces que haga falta.
 *  - validar(): entra, como se explica abajo, y ya no se cambia.
 *
 * ejecutar() hace los dos de una vez.
 *
 * Al validar, cada línea es un producto
 * en una de sus presentaciones (CJ de 48, CJ de 32, UN…); un mismo
 * producto puede venir en varias en la misma compra. Por cada línea:
 *
 * 1. El costo de la factura (de la presentación completa, con ISV si el
 *    producto es gravado) se pasa a sin ISV, como se guarda. Si la línea
 *    trae el TOTAL de la factura (2026-12-29, pedido del cliente: es más
 *    fácil copiar los L 1,600 de las 5 cajas), ese manda: el costo de cada
 *    una es total ÷ cantidad (alDia()) y la línea suma ese total exacto, sin
 *    los centavos que se irían al redondear el costo. Hay facturas que traen
 *    los precios SIN el ISV y lo suman hasta abajo ($sinIsv, 2026-12-29):
 *    ahí a lo gravado se le suma primero (lineasConIsv()). Y si algo de la
 *    factura no llegó (llegaron), entra lo que llegó, a lo que costó cada
 *    una según lo facturado; lo que no llegó queda anotado en la compra
 *    (compras.facturado menos total) para reclamarlo.
 * 2. El costo es uno por unidad del producto (ActualizarPrecioProducto) y
 *    el nuevo sale según Configuración:
 *      - promedio: (las unidades que hay del producto en ESA bodega, en
 *        cualquier presentación, × su costo ahí + las que entran × lo que
 *        costó cada una) ÷ total. Si no había (o no tenía costo), el de compra.
 *      - último: el de compra.
 *    Todas las presentaciones quedan con ese costo por unidad × lo que
 *    traen: una CJ24 a 240 y una CJ18 a 189 dan el mismo jabón a 10.21.
 * 3. El precio de cada presentación (ActualizarPrecioProducto, que deja el
 *    historial): la que va con % se recalcula con el suyo y la de precio
 *    fijo se queda en su monto, solo cambia el costo. En la compra se
 *    puede escoger otra cosa por producto (precio_venta, PrecioEnCompra;
 *    2026-12-29, pedido del cliente): dejar el precio de hoy, que queda
 *    fijo, o ajustarlo con el %, que queda "Con %". Del 2026-12-19 al
 *    2026-12-29 el fijo siempre pasaba a "Con %".
 * 4. Suma a la existencia de esa presentación en ESA bodega y deja el
 *    renglón en el kárdex.
 *
 * Un producto lo puede vender más de un proveedor (2026-12-19): si se le
 * compra a uno que no es el suyo, queda anotado en sus otros proveedores
 * (Producto::otrosProveedores). La categoría y el % siguen siendo los del
 * principal.
 *
 * Costo, precio, existencia y compras son de cada bodega
 * (App\Domain\Precios\PreciosDeBodega): la que todavía no tiene los suyos
 * de ese producto parte de los de base y desde esta compra queda con los
 * suyos. Lo que se compra se vende en esa bodega.
 *
 * Un producto con stock infinito en esa bodega (2026-12-08): antes de que
 * entre la compra se le quita y cada presentación queda en lo que había de
 * verdad ($habia, que pide la compra), como conteo interno "AL QUITAR EL
 * STOCK INFINITO · COMPRA N". Sin eso no se registra: así la compra suma a
 * lo que hay contado. El de todas las bodegas (Productos y precios), desde
 * el 2026-12-19 igual: pasa a ser de cada bodega donde se vende (en las
 * demás se sigue vendiendo sin límite) y en la de la compra se quita así.
 *
 * @phpstan-type LineaDeCompra array{producto_id: int, presentacion_id: int, cantidad: int, costo: float, total?: float|null, confirmado?: bool, precio_venta?: string|null, llegaron?: int|null}
 * @phpstan-type LineaAlDia array{producto_id: int, presentacion_id: int, cantidad: int, costo: float, total: float|null, confirmado: bool, precio_venta: string|null, llegaron: int|null}
 */
final class RegistrarCompra
{
    public function __construct(
        private readonly ActualizarPrecioProducto $precios,
        private readonly MoverExistencia $mover,
        private readonly StockInfinitoEnBodega $stockInfinito,
    ) {}

    /**
     * Registra y valida de una vez.
     *
     * @param list<LineaDeCompra> $lineas costo = lo que dice la factura por la presentación completa, con ISV si es gravado; total = el de la línea en la factura, si se escribió ese (manda sobre el costo); cantidad = la de la factura y llegaron = las que de verdad llegaron, si fueron menos
     * @param array<int, array<int, int>> $habia [producto_id => [presentacion_id => lo que había antes de la compra]] de los que tienen stock infinito en la bodega
     */
    public function ejecutar(
        Bodega $bodega,
        Proveedor $proveedor,
        array $lineas,
        User $usuario,
        ?string $facturaProveedor = null,
        ?Carbon $fecha = null,
        ?string $notas = null,
        array $habia = [],
    ): Compra {
        return DB::transaction(fn (): Compra => $this->validar(
            $this->guardar($bodega, $proveedor, $lineas, $usuario, $facturaProveedor, $fecha, $notas, $habia),
            $usuario,
        ));
    }

    /**
     * La registra por validar o, con $compra, la cambia (solo si todavía no
     * está validada). No toca la bodega.
     *
     * @param list<LineaDeCompra> $lineas costo = lo que dice la factura por la presentación completa, con ISV si es gravado; total = el de la línea en la factura, si se escribió ese (manda sobre el costo); cantidad = la de la factura y llegaron = las que de verdad llegaron, si fueron menos
     * @param array<int, array<int, int>> $habia [producto_id => [presentacion_id => lo que había antes de la compra]] de los que tienen stock infinito en la bodega
     * @param float|null $totalFactura el que viene impreso en la factura, para ver si cuadra (Compra::diferenciaConFactura); null si no se escribió
     * @param bool $sinIsv si la factura trae los precios sin ISV (lo suma hasta abajo): a lo gravado se le suma
     *
     * @throws ReglaNegocioException
     */
    public function guardar(
        Bodega $bodega,
        Proveedor $proveedor,
        array $lineas,
        User $usuario,
        ?string $facturaProveedor = null,
        ?Carbon $fecha = null,
        ?string $notas = null,
        array $habia = [],
        ?Compra $compra = null,
        ?float $totalFactura = null,
        bool $sinIsv = false,
    ): Compra {
        $lineas = array_map(self::alDia(...), $lineas);
        $conIsv = self::lineasConIsv($lineas, $sinIsv);
        [$subtotal, $isv] = $this->revisar($bodega, $conIsv, $habia);
        $facturado = array_sum(array_map(self::facturadoDe(...), $conIsv));

        return DB::transaction(function () use ($bodega, $proveedor, $lineas, $usuario, $facturaProveedor, $fecha, $notas, $habia, $compra, $totalFactura, $sinIsv, $subtotal, $isv, $facturado): Compra {
            $datos = [
                'bodega_id'         => $bodega->id,
                'proveedor_id'      => $proveedor->id,
                'factura_proveedor' => filled($facturaProveedor) ? trim((string) $facturaProveedor) : null,
                'fecha'             => ($fecha ?? now())->toDateString(),
                'notas'             => filled($notas) ? trim((string) $notas) : null,
                'borrador'          => ['lineas' => $lineas, 'habia' => $habia, 'sin_isv' => $sinIsv],
                'subtotal'          => round($subtotal, 2),
                'isv'               => round($isv, 2),
                'total'             => round($subtotal + $isv, 2),
                'facturado'         => round($facturado, 2),
                'total_factura'     => $totalFactura !== null && $totalFactura > 0 ? round($totalFactura, 2) : null,
            ];

            if ($compra === null) {
                return Compra::query()->create([...$datos, 'user_id' => $usuario->id]);
            }

            $compra = Compra::query()->lockForUpdate()->findOrFail($compra->id);

            if ($compra->estaAnulada()) {
                throw new ReglaNegocioException("La compra {$compra->numero} está anulada: ya no se cambia.");
            }

            if ($compra->estaValidada()) {
                throw new ReglaNegocioException("La compra {$compra->numero} ya está validada: ya no se cambia. Si entró mal, anúlela y regístrela de nuevo.");
            }

            $compra->forceFill($datos)->save();

            return $compra;
        });
    }

    /**
     * Entra la compra que está por validar: existencia, costos, precios y
     * kárdex; a los de stock infinito se les quita con lo que había.
     *
     * @throws ReglaNegocioException
     */
    public function validar(Compra $compra, User $usuario): Compra
    {
        return DB::transaction(function () use ($compra, $usuario): Compra {
            $compra = Compra::query()->lockForUpdate()->findOrFail($compra->id);

            if ($compra->estaAnulada()) {
                throw new ReglaNegocioException("La compra {$compra->numero} está anulada: no se valida.");
            }

            if ($compra->estaValidada()) {
                throw new ReglaNegocioException("La compra {$compra->numero} ya está validada.");
            }

            [$escritas, $habia, $sinIsv] = self::delBorrador($compra);

            if ($escritas === []) {
                throw new ReglaNegocioException("La compra {$compra->numero} no trae productos: edítela y agréguelos.");
            }

            // Con ISV y solo lo que llegó: lo demás no entra ni mueve nada.
            $lineas = array_values(array_filter(self::lineasConIsv($escritas, $sinIsv), fn (array $linea): bool => self::entran($linea) > 0));

            if ($lineas === []) {
                throw new ReglaNegocioException("De la compra {$compra->numero} no llegó ningún producto: edítela o anúlela.");
            }

            $bodega = Bodega::query()->findOrFail($compra->bodega_id);
            $proveedor = Proveedor::query()->findOrFail($compra->proveedor_id);

            $this->quitarStockInfinito($compra, $bodega, $lineas, $habia, $usuario);

            $metodo = Configuracion::actual()->metodo_costo;
            $subtotal = 0.0;
            $isv = 0.0;

            // En orden de producto y presentación, como los despachos: así una
            // compra y un despacho al mismo tiempo bloquean en el mismo orden.
            usort($lineas, fn (array $a, array $b): int => [$a['producto_id'], $a['presentacion_id']] <=> [$b['producto_id'], $b['presentacion_id']]);

            // Antes de que entre ninguna: así vale lo mismo para todas las líneas del producto.
            $precios = self::preciosDeVenta($lineas, $bodega->id);

            foreach ($lineas as $linea) {
                $item = $this->linea($compra, $bodega, $proveedor, $linea, $precios[$linea['producto_id']] ?? [], $metodo, $usuario);
                $subtotal += $item->subtotal;
                $isv += $item->isv;
            }

            $compra->forceFill([
                'subtotal'     => round($subtotal, 2),
                'isv'          => round($isv, 2),
                'total'        => round($subtotal + $isv, 2),
                'validada_at'  => now(),
                'validada_por' => $usuario->id,
            ])->save();

            return $compra;
        });
    }

    /**
     * Lo que trae la compra por validar, como lo recibe validar().
     *
     * @return array{0: list<LineaAlDia>, 1: array<int, array<int, int>>, 2: bool} las líneas como se escribieron, cuánto había de los de stock infinito y si los precios vienen sin ISV
     */
    public static function delBorrador(Compra $compra): array
    {
        $borrador = $compra->borrador ?? [];
        $lineas = [];
        $habia = [];

        foreach (is_array($borrador['lineas'] ?? null) ? $borrador['lineas'] : [] as $linea) {
            if (! is_array($linea) || ! is_numeric($linea['producto_id'] ?? null)) {
                continue;
            }

            $lineas[] = [
                'producto_id'     => (int) $linea['producto_id'],
                'presentacion_id' => is_numeric($linea['presentacion_id'] ?? null) ? (int) $linea['presentacion_id'] : 0,
                'cantidad'        => is_numeric($linea['cantidad'] ?? null) ? (int) $linea['cantidad'] : 0,
                'costo'           => is_numeric($linea['costo'] ?? null) ? (float) $linea['costo'] : 0.0,
                'total'           => is_numeric($linea['total'] ?? null) ? (float) $linea['total'] : null,
                'confirmado'      => ($linea['confirmado'] ?? false) === true,
                'precio_venta'    => is_string($linea['precio_venta'] ?? null) ? $linea['precio_venta'] : null,
                'llegaron'        => is_numeric($linea['llegaron'] ?? null) ? (int) $linea['llegaron'] : null,
            ];
        }

        foreach (is_array($borrador['habia'] ?? null) ? $borrador['habia'] : [] as $producto => $presentaciones) {
            foreach (is_array($presentaciones) ? $presentaciones : [] as $presentacion => $cantidad) {
                if (is_numeric($cantidad)) {
                    $habia[(int) $producto][(int) $presentacion] = (int) $cantidad;
                }
            }
        }

        return [$lineas, $habia, ($borrador['sin_isv'] ?? false) === true];
    }

    /**
     * La línea con su costo al día: si trae el total de la factura, cada una
     * cuesta total ÷ cantidad (la facturada, aunque no hayan llegado todas);
     * si no, el costo que se escribió. Si llegaron todas, llegaron es null.
     *
     * @param LineaDeCompra $linea
     *
     * @return LineaAlDia
     */
    public static function alDia(array $linea): array
    {
        $total = round($linea['total'] ?? 0.0, 2);

        return [
            'producto_id'     => $linea['producto_id'],
            'presentacion_id' => $linea['presentacion_id'],
            'cantidad'        => $linea['cantidad'],
            'costo'           => $total > 0 && $linea['cantidad'] > 0 ? round($total / $linea['cantidad'], 4) : $linea['costo'],
            'total'           => $total > 0 ? $total : null,
            'confirmado'      => $linea['confirmado'] ?? false,
            'precio_venta'    => $linea['precio_venta'] ?? null,
            'llegaron'        => ($linea['llegaron'] ?? null) === $linea['cantidad'] ? null : $linea['llegaron'] ?? null,
        ];
    }

    /**
     * Las líneas con sus montos CON ISV, como los usa todo lo demás. Si la
     * factura los trae sin él, se le suma a los productos gravados (los
     * exentos quedan igual).
     *
     * @param list<LineaDeCompra> $lineas
     *
     * @return list<LineaAlDia>
     */
    public static function lineasConIsv(array $lineas, bool $sinIsv): array
    {
        $lineas = array_map(self::alDia(...), $lineas);

        if (! $sinIsv || $lineas === []) {
            return $lineas;
        }

        $gravados = array_flip(array_map(intval(...), Producto::query()->whereKey(array_values(array_unique(array_column($lineas, 'producto_id'))))->where('gravado', true)->pluck('id')->all()));
        $factor = 1 + CalculadoraPrecio::tasaIsv();

        // La millonésima es para que el medio centavo suba siempre (1,391.30 × 1.15 = 1,599.995 → 1,600.00), igual que en la pantalla.
        return array_map(fn (array $linea): array => isset($gravados[$linea['producto_id']])
            ? self::alDia([
                ...$linea,
                'costo' => round($linea['costo'] * $factor + 0.000000001, 4),
                'total' => $linea['total'] === null ? null : round($linea['total'] * $factor + 0.000001, 2),
            ])
            : $linea, $lineas);
    }

    /**
     * Cuántas entran a la bodega: las que llegaron, o todas las facturadas.
     *
     * @param LineaDeCompra $linea
     */
    public static function entran(array $linea): int
    {
        return $linea['llegaron'] ?? $linea['cantidad'];
    }

    /**
     * Lo que suma lo que entra de la línea: todo lo facturado o, si no
     * llegaron todas, las que llegaron a lo que costó cada una.
     *
     * @param LineaDeCompra $linea
     */
    public static function totalDe(array $linea): float
    {
        $entran = self::entran($linea);

        return $entran === $linea['cantidad'] ? self::facturadoDe($linea) : round(round($linea['costo'], 4) * $entran, 2);
    }

    /**
     * Lo que suma la línea en la factura: el total si se escribió; si no,
     * costo × cantidad.
     *
     * @param LineaDeCompra $linea
     */
    public static function facturadoDe(array $linea): float
    {
        $total = round($linea['total'] ?? 0.0, 2);

        return $total > 0 ? $total : round(round($linea['costo'], 4) * $linea['cantidad'], 2);
    }

    /**
     * Lo que se revisa al registrarla (y otra vez al validarla, en linea()):
     * al menos un producto, cada uno en una presentación suya activa, con
     * cantidad y costo, y de los que tienen stock infinito en la bodega (o
     * en todas) cuánto había de cada presentación. Lo que no llegó no cuenta.
     * Devuelve el subtotal y el ISV como quedarán.
     *
     * @param list<LineaAlDia> $lineas con sus montos con ISV (lineasConIsv())
     * @param array<int, array<int, int>> $habia
     *
     * @return array{0: float, 1: float}
     *
     * @throws ReglaNegocioException
     */
    private function revisar(Bodega $bodega, array $lineas, array $habia): array
    {
        if ($lineas === []) {
            throw new ReglaNegocioException('Agregue al menos un producto a la compra.');
        }

        $ids = array_values(array_unique(array_map(fn (array $linea): int => $linea['producto_id'], $lineas)));
        $productos = Producto::query()->whereKey($ids)->with('presentaciones.unidadMedida')->get()->keyBy('id');
        $subtotal = 0.0;
        $isv = 0.0;

        foreach ($lineas as $linea) {
            $producto = $productos->get($linea['producto_id']);

            if (! $producto instanceof Producto) {
                throw new ReglaNegocioException('Uno de los productos de la compra ya no está en el catálogo.');
            }

            $presentacion = $producto->presentaciones->firstWhere('id', $linea['presentacion_id']);

            if (! $presentacion instanceof Presentacion || ! $presentacion->activo) {
                throw new ReglaNegocioException("Escoja en qué presentación viene {$producto->etiqueta()}.");
            }

            if ($linea['cantidad'] < 1) {
                throw new ReglaNegocioException("La cantidad de {$producto->etiqueta()} debe ser de 1 en adelante.");
            }

            if (round($linea['costo'], 4) <= 0) {
                throw new ReglaNegocioException("El costo de {$producto->etiqueta()} debe ser mayor que cero.");
            }

            if ($linea['llegaron'] !== null && ($linea['llegaron'] < 0 || $linea['llegaron'] > $linea['cantidad'])) {
                throw new ReglaNegocioException("De {$producto->etiqueta()} no pueden llegar más de las que trae la factura ({$linea['cantidad']}).");
            }

            $total = self::totalDe($linea);
            $sinIsv = $producto->gravado ? round($total / (1 + CalculadoraPrecio::tasaIsv()), 2) : $total;
            $subtotal += $sinIsv;
            $isv += round($total - $sinIsv, 2);
        }

        // De lo que entra; al que no llegó no se le toca el stock infinito.
        $entran = array_values(array_unique(array_column(array_filter($lineas, fn (array $linea): bool => self::entran($linea) > 0), 'producto_id')));

        if ($entran === []) {
            throw new ReglaNegocioException('No llegó ningún producto de la compra: no hay nada que registrar.');
        }

        $conStock = array_values(array_unique([
            ...StockInfinitoEnBodega::de($bodega->id, $entran),
            ...array_map(intval(...), $productos->only($entran)->where('stock_infinito', true)->modelKeys()),
        ]));
        sort($conStock);

        foreach ($conStock as $id) {
            $producto = $productos->get($id);

            if (! $producto instanceof Producto) {
                continue;
            }

            $cuanto = $habia[$producto->id] ?? [];
            $falta = $producto->presentacionesActivas()->first(fn (Presentacion $presentacion): bool => ! array_key_exists($presentacion->id, $cuanto));

            if ($cuanto === [] || $falta !== null) {
                throw new ReglaNegocioException("{$producto->descripcion} tiene stock infinito en esta bodega: escriba cuánto había antes de esta compra.");
            }
        }

        return [$subtotal, $isv];
    }

    /**
     * Los productos de la compra con stock infinito en esta bodega (o en
     * todas: deTodasABodegas()): se les quita y cada presentación que se
     * vende queda en lo que había antes de la compra (conteo interno). Si
     * falta alguna, no se registra.
     *
     * @param list<LineaDeCompra> $lineas
     * @param array<int, array<int, int>> $habia
     *
     * @throws ReglaNegocioException
     */
    private function quitarStockInfinito(Compra $compra, Bodega $bodega, array $lineas, array $habia, User $usuario): void
    {
        $ids = array_values(array_unique(array_map(fn (array $linea): int => $linea['producto_id'], $lineas)));
        $this->deTodasABodegas($bodega, $ids, $usuario);
        $conStock = StockInfinitoEnBodega::de($bodega->id, $ids);

        if ($conStock === []) {
            return;
        }

        $productos = Producto::query()
            ->whereKey($conStock)
            ->with('presentaciones.unidadMedida')
            ->orderBy('id')
            ->get();

        foreach ($productos as $producto) {
            $cuanto = $habia[$producto->id] ?? [];
            $falta = $producto->presentacionesActivas()->first(fn (Presentacion $presentacion): bool => ! array_key_exists($presentacion->id, $cuanto));

            if ($cuanto === [] || $falta !== null) {
                throw new ReglaNegocioException("{$producto->descripcion} tiene stock infinito en esta bodega: escriba cuánto había antes de esta compra.");
            }

            $this->stockInfinito->quitarYContar($bodega->id, $producto, $cuanto, $usuario, StockInfinitoEnBodega::AL_QUITAR." · compra {$compra->numero}");
        }
    }

    /**
     * Los de la compra con stock infinito de todas las bodegas: pasa a ser de
     * cada bodega donde se venden (y de la de la compra, que se lo quita
     * después con lo que había). En las demás se siguen vendiendo igual.
     *
     * @param list<int> $productoIds
     */
    private function deTodasABodegas(Bodega $bodega, array $productoIds, User $usuario): void
    {
        $productos = Producto::query()->whereKey($productoIds)->where('stock_infinito', true)->lockForUpdate()->get();

        if ($productos->isEmpty()) {
            return;
        }

        $bodegas = array_values(array_map(intval(...), Bodega::query()->activas()->whereKeyNot($bodega->id)->pluck('id')->all()));

        foreach ($productos as $producto) {
            foreach ($bodegas as $otra) {
                if (PreciosDeBodega::seVende($producto->id, $otra)) {
                    $this->stockInfinito->poner($otra, [$producto->id], StockInfinitoEnBodega::ERA_DE_TODAS, $usuario);
                }
            }

            $this->stockInfinito->poner($bodega->id, [$producto->id], StockInfinitoEnBodega::ERA_DE_TODAS, $usuario);
            $producto->forceFill(['stock_infinito' => false])->save();
        }
    }

    /**
     * Qué se hace con el precio de venta de cada producto de la compra, como
     * se escogió (PrecioEnCompra): [producto => [presentación => si queda
     * fijo en el que tiene]]. La que no queda fija sale del costo con su %.
     *
     * @param list<LineaDeCompra> $lineas
     *
     * @return array<int, array<int, array{fijo: bool}>>
     */
    private static function preciosDeVenta(array $lineas, int $bodegaId): array
    {
        $decisiones = [];

        foreach ($lineas as $linea) {
            $decisiones[$linea['producto_id']] ??= PrecioEnCompra::tryFrom($linea['precio_venta'] ?? '');
        }

        $precios = [];

        foreach ($decisiones as $productoId => $decision) {
            foreach (PreciosDeBodega::deProducto($productoId, $bodegaId) as $id => $presentacion) {
                $precios[$productoId][$id] = ['fijo' => PrecioEnCompra::seDeja($decision, $presentacion->precio, $presentacion->precio_fijo)];
            }
        }

        return $precios;
    }

    /**
     * Costo (sin ISV) con que queda cuando entran $entran a $costoEntra y
     * había $existencia (en la bodega) a $costoActual. Las
     * cantidades pesan igual en cualquier medida: unidades con costos de la
     * presentación completa dan el costo de la presentación completa.
     */
    public static function costoNuevo(MetodoCosto $metodo, int $existencia, float $costoActual, int $entran, float $costoEntra): float
    {
        if ($metodo === MetodoCosto::Ultimo || $existencia <= 0 || $costoActual <= 0) {
            return round($costoEntra, 4);
        }

        return round(($existencia * $costoActual + $entran * $costoEntra) / ($existencia + $entran), 4);
    }

    /**
     * @param LineaDeCompra $linea
     * @param array<int, array{fijo: bool}> $precios si cada presentación del producto queda con precio fijo (preciosDeVenta())
     */
    private function linea(Compra $compra, Bodega $bodega, Proveedor $proveedor, array $linea, array $precios, MetodoCosto $metodo, User $usuario): CompraItem
    {
        $producto = Producto::query()->with('categoria')->lockForUpdate()->findOrFail($linea['producto_id']);

        // Se le compró a otro proveedor que el suyo: queda anotado que ese también lo vende.
        if (! $producto->loVende($proveedor->id)) {
            $producto->otrosProveedores()->syncWithoutDetaching([$proveedor->id]);
        }

        $presentacion = Presentacion::query()->with('unidadMedida')->whereKey($linea['presentacion_id'])->where('producto_id', $producto->id)->first();

        if (! $presentacion instanceof Presentacion || ! $presentacion->activo) {
            throw new ReglaNegocioException("Escoja en qué presentación viene {$producto->etiqueta()}.");
        }

        $cantidad = self::entran($linea);
        $costoIngresado = round($linea['costo'], 4);

        if ($cantidad < 1) {
            throw new ReglaNegocioException("La cantidad de {$producto->etiqueta()} debe ser de 1 en adelante.");
        }

        if ($costoIngresado <= 0) {
            throw new ReglaNegocioException("El costo de {$producto->etiqueta()} debe ser mayor que cero.");
        }

        $unidades = $cantidad * $presentacion->contenido;
        $costoCompra = CalculadoraPrecio::aUnidadSinIsv($costoIngresado, $producto->gravado);

        // Con el costo que tiene en esta bodega (o el de base si todavía no tiene el suyo).
        PreciosDeBodega::aplicar([$presentacion], $bodega->id);

        // Las unidades del producto en esta bodega, en todas sus
        // presentaciones, antes de esta línea (el costo por unidad es uno).
        $hay = (int) Existencia::query()
            ->join('presentaciones', 'presentaciones.id', '=', 'existencias.presentacion_id')
            ->where('existencias.producto_id', $producto->id)
            ->where('existencias.bodega_id', $bodega->id)
            ->sum(DB::raw('existencias.cantidad * presentaciones.contenido'));
        $costoAnterior = $producto->precio_actualizado_at === null ? null : $presentacion->costo;
        $costoNuevo = self::costoNuevo($metodo, $hay, $presentacion->costo, $unidades, $costoCompra);

        // Cómo estaban los precios de venta: se guarda por si se anula la compra.
        $antes = PreciosDeBodega::deProducto($producto->id, $bodega->id);

        $this->precios->ejecutar($producto, MotivoCambioPrecio::Compra, $usuario, $precios, "COMPRA {$compra->numero} · {$bodega->nombre}", costos: [$presentacion->id => $costoNuevo], bodegaId: $bodega->id);
        $presentacion->refresh();
        PreciosDeBodega::aplicar([$presentacion], $bodega->id);
        $presentacion->setRelation('producto', $producto);
        $despues = PreciosDeBodega::deProducto($producto->id, $bodega->id);
        $preciosVenta = [];

        foreach ($antes as $id => $suya) {
            $quedo = $despues[$id] ?? $suya;
            $preciosVenta[] = ['presentacion_id' => $suya->id, 'antes' => $suya->precio, 'antes_fijo' => $suya->precio_fijo, 'despues' => $quedo->precio, 'despues_fijo' => $quedo->precio_fijo];
        }

        PreciosDeBodega::marcar($bodega->id, [$producto->id], true);

        $this->mover->ejecutar($bodega->id, $presentacion, $cantidad, TipoMovimiento::Compra, $usuario, compraId: $compra->id, costo: $costoCompra, nota: "COMPRA {$compra->numero}");

        // El total de la línea es el de la factura; el ISV sale de ahí.
        $total = self::totalDe($linea);
        $subtotal = $producto->gravado ? round($total / (1 + CalculadoraPrecio::tasaIsv()), 2) : $total;

        return CompraItem::query()->create([
            'compra_id'       => $compra->id,
            'producto_id'     => $producto->id,
            'presentacion_id' => $presentacion->id,
            'cantidad'        => $cantidad,
            'unidades'        => $unidades,
            'costo_ingresado' => $costoIngresado,
            'costo_unidad'    => round($costoCompra / max(1, $presentacion->contenido), 4),
            'gravado'         => $producto->gravado,
            'subtotal'        => $subtotal,
            'isv'             => round($total - $subtotal, 2),
            'total'           => $total,
            'costo_anterior'  => $costoAnterior,
            'costo_nuevo'     => $presentacion->costo,
            'precio_nuevo'    => $presentacion->precio,
            'precios_venta'   => $preciosVenta,
        ]);
    }
}
