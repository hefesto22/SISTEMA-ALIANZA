<?php

declare(strict_types=1);

namespace App\Filament\Schemas\Components;

use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\PrecioEnCompra;
use App\Filament\Support\Acceso;
use App\Models\Compra;
use App\Models\Configuracion;
use App\Models\Existencia;
use App\Models\Presentacion;
use App\Models\Producto;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Renderless;

/**
 * Productos de una compra como lista tipo carrito, como en la preventa:
 * arriba un buscador con los productos del proveedor escogido; se toca uno
 * y entra a la lista en su presentación más grande. Cada fila: en qué
 * presentación viene (CJ de 48, CJ de 32, UN…), cantidad con − y +, y dos
 * campos enlazados, con ISV como viene en la factura: el costo de cada una
 * y el total de la línea (2026-12-29, pedido del cliente: compran 5 cajas y
 * es más fácil copiar los L 1,600 de las 5). Se escribe uno y el otro sale
 * solo; si se escribió el total, ese manda: al cambiar la cantidad se queda
 * y cambia el costo de cada una. Si de un producto vienen varias
 * presentaciones (10 CJ48, 10 CJ32 y 5 UN), "+ Otra presentación" agrega
 * otra fila del mismo producto.
 *
 * Abajo, la cuenta para revisarla contra la factura ("5 CJ24 · L 320.00
 * cada caja con ISV · L 278.26 sin ISV · L 13.33 cada unidad") y «Cómo
 * queda»: la caja y la unidad juntas, con el costo de hoy, el de esta
 * compra, en cuánto queda (promedio con lo que había o último, según
 * Configuración) y su precio con su %, con la misma cuenta que
 * RegistrarCompra: el costo es uno por unidad del producto, así que todas
 * sus líneas de la compra lo mueven. Ahí mismo se escoge, por producto, si
 * el precio de venta se deja en el actual (queda fijo) o se ajusta con el %
 * (PrecioEnCompra; 2026-12-29); sin escoger, el fijo se queda y el que va
 * con % sale del costo.
 *
 * Desde que entra el producto, aunque no tenga costo todavía, la línea dice
 * su % de utilidad: el suyo o el de su categoría (2026-12-30).
 *
 * Arriba del buscador se dice si los precios de la factura ya traen el ISV o
 * vienen sin él (campo hermano «sin_isv», 2026-12-29: hay facturas que lo
 * suman hasta abajo); de entrada, como vino la última de ese proveedor
 * (ultimaSinIsv()). Si algo no llegó, la cantidad es la de la factura y
 * «No llegó completo» pide cuántas llegaron: entran esas, a lo que costó
 * cada una según lo facturado.
 *
 * Si el costo cambia más de 25 % avisa y con más de 50 % (error de dedo)
 * hay que marcar «Sí, el costo está bien» para registrar (sinConfirmar()).
 * Abajo de la lista, el total impreso en la factura (campo hermano
 * «total_factura», opcional) y si cuadra; si no cuadra pero cuadraría con el
 * ISV sumado (o sin sumarlo), lo ofrece. Y la barra con el total y
 * "Registrar compra".
 *
 * Estado: list<array{producto_id: int, presentacion_id: int, cantidad: int, costo: float, total: float|null, confirmado: bool, precio_venta: string|null, llegaron: int|null}>,
 * igual que lo lee CompraForm::lineas() y lo recibe RegistrarCompra; total
 * solo si se escribió el de la línea; precio_venta solo si se escogió (el
 * mismo en todas las líneas del producto); llegaron solo si no llegaron
 * todas.
 *
 * Si un producto tiene stock infinito en la bodega de la compra (o en todas),
 * debajo de su última fila pide cuánto había de cada presentación antes de la compra
 * (va en el campo hermano «conteos»: ['p{producto}' => ['r{presentación}' =>
 * cantidad]], CompraForm::conteos()); al registrar se le quita el stock
 * infinito (RegistrarCompra).
 *
 * Vista: resources/views/filament/compras/lineas-compra.blade.php
 */
class LineasCompra extends Field
{
    public const MAXIMO_LINEAS = 300;

    public const MAXIMO_CANTIDAD = 99999;

    /** Desde aquí avisa que el costo cambió mucho contra el de hoy (0.25 = 25 %). */
    public const CAMBIO_QUE_AVISA = 0.25;

    /** Si cambia más que esto hay que confirmar que está bien (0.5 = 50 %). */
    public const CAMBIO_QUE_SE_CONFIRMA = 0.5;

    /** @var view-string */
    protected string $view = 'filament.compras.lineas-compra';

    protected function setUp(): void
    {
        parent::setUp();

        $this->default([]);
        $this->required();
        $this->rule('array');
        $this->rule('max:'.self::MAXIMO_LINEAS);
        $this->validationMessages([
            'required' => 'Agregue al menos un producto.',
            'max'      => 'Una compra puede tener hasta '.self::MAXIMO_LINEAS.' productos.',
        ]);
        // Aquí y no por línea: el error de una línea no se vería en la lista.
        $this->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
            $sinCosto = self::sinCosto($value);

            if ($sinCosto !== []) {
                $fail('Falta el costo de '.implode(', ', $sinCosto).'.');
            }
        });
        $this->rule(fn (LineasCompra $component): Closure => function (string $attribute, mixed $value, Closure $fail) use ($component): void {
            $sinConfirmar = self::sinConfirmar($value, $component->bodegaDeLaCompra(), (bool) $component->makeGetUtility()('sin_isv'));

            if ($sinConfirmar !== []) {
                $fail('El costo de '.implode(', ', $sinConfirmar).' cambió más de '.(int) round(self::CAMBIO_QUE_SE_CONFIRMA * 100).' %. Revise la cantidad y el total; si está bien, marque «Sí, el costo está bien».');
            }
        });
    }

    /**
     * @param array<string, array<mixed>> $rules
     */
    public function dehydrateValidationRules(array &$rules): void
    {
        parent::dehydrateValidationRules($rules);

        $statePath = $this->getStatePath();

        $rules["{$statePath}.*.producto_id"] = ['required', 'integer', Rule::exists('productos', 'id')];
        $rules["{$statePath}.*.presentacion_id"] = ['required', 'integer', Rule::exists('presentaciones', 'id')];
        $rules["{$statePath}.*.cantidad"] = ['required', 'integer', 'min:1', 'max:'.self::MAXIMO_CANTIDAD];
        $rules["{$statePath}.*.costo"] = ['required', 'numeric', 'min:0.01'];
        $rules["{$statePath}.*.total"] = ['nullable', 'numeric', 'min:0.01'];
        $rules["{$statePath}.*.confirmado"] = ['nullable', 'boolean'];
        $rules["{$statePath}.*.precio_venta"] = ['nullable', Rule::enum(PrecioEnCompra::class)];
        $rules["{$statePath}.*.llegaron"] = ['nullable', 'integer', 'min:0', 'max:'.self::MAXIMO_CANTIDAD];
    }

    /**
     * Buscador: productos activos del proveedor escogido (el suyo o uno de
     * los que también lo venden) que se venden en la bodega de la compra
     * (sin escogerla todavía, todos), por código o nombre (vacío: los
     * primeros por nombre). Primero el código exacto. Si se escribió algo,
     * después hasta 10 de otros proveedores ('deOtro'): al registrar la
     * compra queda anotado que este también lo vende (RegistrarCompra).
     *
     * @return list<array<string, mixed>>
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function buscarProductos(string $buscar): array
    {
        $this->getLivewire()->skipRender();
        $proveedor = $this->makeGetUtility()('proveedor_id');

        if (! is_numeric($proveedor)) {
            return [];
        }

        $buscar = trim($buscar);
        $bodega = $this->bodegaDeLaCompra();

        $productos = self::buscados($buscar, $bodega)->deProveedor((int) $proveedor)->limit(30)->get();

        // De otros proveedores, solo buscando algo: un producto lo puede vender más de uno.
        $deOtros = $buscar === ''
            ? new Collection
            : self::buscados($buscar, $bodega)
                ->where('productos.proveedor_id', '!=', (int) $proveedor)
                ->whereNotExists(fn (QueryBuilder $q): QueryBuilder => $q
                    ->selectRaw('1')
                    ->from('producto_proveedor')
                    ->whereColumn('producto_proveedor.producto_id', 'productos.id')
                    ->where('producto_proveedor.proveedor_id', (int) $proveedor))
                ->limit(10)
                ->get();

        $todos = $productos->concat($deOtros);
        PreciosDeBodega::aProductos($todos, $bodega);
        $existencias = self::existencias($todos->modelKeys(), $bodega);
        $otros = array_flip(array_map(intval(...), $deOtros->modelKeys()));

        return array_values($todos
            ->map(fn (Producto $producto): array => [...self::datosDe($producto, $existencias), 'deOtro' => isset($otros[$producto->id])])
            ->all());
    }

    /**
     * Si la última compra de ese proveedor (que no se anuló) traía los
     * precios sin ISV: las facturas de un proveedor vienen siempre igual.
     * Null si no hay o es de antes de que se guardara.
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function ultimaSinIsv(int $proveedor): ?bool
    {
        $this->getLivewire()->skipRender();

        $borrador = Compra::query()
            ->where('proveedor_id', $proveedor)
            ->whereNull('anulada_at')
            ->whereNotNull('borrador')
            ->latest('id')
            ->first()?->borrador;

        return is_array($borrador) && is_bool($borrador['sin_isv'] ?? null) ? $borrador['sin_isv'] : null;
    }

    /**
     * Los activos que se venden en la bodega con ese código o nombre, el
     * código exacto primero.
     *
     * @return Builder<Producto>
     */
    private static function buscados(string $buscar, ?int $bodega): Builder
    {
        return Producto::query()
            ->activos()
            ->seVendeEn($bodega)
            ->buscar($buscar)
            ->orderByRaw('CASE WHEN UPPER(codigo) = ? THEN 0 ELSE 1 END', [mb_strtoupper($buscar)])
            ->orderBy('descripcion')
            ->with(['categoria', 'proveedor:id,nombre', 'otrosProveedores:id', 'presentaciones.unidadMedida']);
    }

    /**
     * Datos de los productos que ya están en las líneas (al volver de un
     * error), para dibujarlas.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getProductosDeLineas(): array
    {
        $ids = [];

        foreach (is_array($this->getState()) ? $this->getState() : [] as $linea) {
            if (is_array($linea) && is_numeric($linea['producto_id'] ?? null)) {
                $ids[] = (int) $linea['producto_id'];
            }
        }

        $productos = [];
        $bodega = $this->bodegaDeLaCompra();
        $existencias = self::existencias(array_values(array_unique($ids)), $bodega);
        $deLineas = Producto::query()->whereKey(array_unique($ids))->with(['categoria', 'proveedor:id,nombre', 'otrosProveedores:id', 'presentaciones.unidadMedida'])->get();
        PreciosDeBodega::aProductos($deLineas, $bodega);

        foreach ($deLineas as $producto) {
            $productos[$producto->id] = self::datosDe($producto, $existencias);
        }

        return $productos;
    }

    /**
     * Nombres de los productos que no traen costo (o traen 0).
     *
     * @return list<string>
     */
    public static function sinCosto(mixed $lineas): array
    {
        $ids = [];

        foreach (is_array($lineas) ? $lineas : [] as $linea) {
            if (! is_array($linea) || ! is_numeric($linea['producto_id'] ?? null)) {
                continue;
            }

            if (! is_numeric($linea['costo'] ?? null) || (float) $linea['costo'] <= 0) {
                $ids[] = (int) $linea['producto_id'];
            }
        }

        if ($ids === []) {
            return [];
        }

        /** @var list<string> $nombres */
        $nombres = Producto::query()->whereKey(array_unique($ids))->orderBy('descripcion')->pluck('descripcion')->all();

        return $nombres;
    }

    /**
     * Nombres de los productos con un costo que cambia más de 50 % contra el
     * de hoy en esa bodega y que no se confirmó («Sí, el costo está bien»).
     * El que todavía no tiene costo no tiene contra qué compararse y el que
     * no llegó no mueve el costo. Con $sinIsv, lo escrito viene sin él.
     *
     * @return list<string>
     */
    public static function sinConfirmar(mixed $lineas, ?int $bodegaId, bool $sinIsv = false): array
    {
        $revisar = [];

        foreach (is_array($lineas) ? $lineas : [] as $linea) {
            if (! is_array($linea) || ! is_numeric($linea['producto_id'] ?? null) || ! is_numeric($linea['presentacion_id'] ?? null) || (bool) ($linea['confirmado'] ?? false)) {
                continue;
            }

            $revisar[] = [
                'producto_id'     => (int) $linea['producto_id'],
                'presentacion_id' => (int) $linea['presentacion_id'],
                'cantidad'        => is_numeric($linea['cantidad'] ?? null) ? (int) $linea['cantidad'] : 0,
                'costo'           => is_numeric($linea['costo'] ?? null) ? (float) $linea['costo'] : 0.0,
                'total'           => is_numeric($linea['total'] ?? null) ? (float) $linea['total'] : null,
                'llegaron'        => is_numeric($linea['llegaron'] ?? null) ? (int) $linea['llegaron'] : null,
            ];
        }

        $revisar = array_filter(RegistrarCompra::lineasConIsv($revisar, $sinIsv), fn (array $linea): bool => $linea['costo'] > 0 && RegistrarCompra::entran($linea) > 0);

        if ($revisar === []) {
            return [];
        }

        $productos = Producto::query()
            ->whereKey(array_values(array_unique(array_column($revisar, 'producto_id'))))
            ->with(['categoria', 'presentaciones.unidadMedida'])
            ->get();
        PreciosDeBodega::aProductos($productos, $bodegaId);
        $nombres = [];

        foreach ($revisar as $linea) {
            $producto = $productos->firstWhere('id', $linea['producto_id']);
            $presentacion = $producto?->presentaciones->firstWhere('id', $linea['presentacion_id']);

            if (! $producto instanceof Producto || ! $presentacion instanceof Presentacion || $presentacion->costo <= 0) {
                continue;
            }

            $hoy = CalculadoraPrecio::aPantalla($presentacion->costo, $producto->gravado);

            if ($hoy > 0 && abs($linea['costo'] - $hoy) / $hoy > self::CAMBIO_QUE_SE_CONFIRMA) {
                $nombres[] = $producto->descripcion;
            }
        }

        return array_values(array_unique($nombres));
    }

    /**
     * Lo que el teléfono necesita de un producto: nombre, si es gravado, sus
     * presentaciones que se compran (la más grande primero) con su costo y
     * precio de hoy CON ISV (si es gravado), y lo necesario para sacar cómo
     * queda cada una con la compra igual que RegistrarCompra: su costo sin
     * ISV, lo que hay de ella en la bodega, su % de utilidad y si el precio
     * es fijo (los de esa bodega: PreciosDeBodega); y del producto, sus
     * unidades en la bodega (en cualquier presentación), su costo por unidad
     * y si tiene stock infinito: 'aqui' (solo en esa bodega: la compra pide
     * cuánto había y se lo quita, RegistrarCompra), 'todas' (en todas las
     * bodegas: desde el 2026-12-19 la compra también pide cuánto había, se
     * lo quita en esa bodega y en las demás sigue) o null. Viene de
     * PreciosDeBodega::aProductos.
     *
     * @param array<int, int> $existencias [presentacion_id => lo que hay en la bodega]
     *
     * @return array<string, mixed>
     */
    public static function datosDe(Producto $producto, array $existencias = []): array
    {
        $presentaciones = [];

        foreach ($producto->presentacionesActivas()->sortByDesc('contenido') as $presentacion) {
            $presentaciones[] = self::presentacionDe($presentacion, $producto, $existencias[$presentacion->id] ?? 0);
        }

        $unidades = 0;

        foreach ($producto->presentaciones as $presentacion) {
            $unidades += ($existencias[$presentacion->id] ?? 0) * max(1, $presentacion->contenido);
        }

        return [
            'id'           => $producto->id,
            'codigo'       => $producto->codigo,
            'descripcion'  => $producto->descripcion,
            'gravado'      => $producto->gravado,
            'proveedor_id' => $producto->proveedor_id,
            // El suyo y los que también lo venden; y de quién es (para "de DCASA").
            'proveedores'     => [$producto->proveedor_id, ...array_map(intval(...), $producto->otrosProveedores->modelKeys())],
            'proveedorNombre' => $producto->proveedor->nombre,
            'presentaciones'  => $presentaciones,
            'margen'          => $producto->margenAplicado(),
            'unidades'        => $unidades,
            'costoUnidad'     => $producto->costoReferencia(),
            'infinito'        => match (true) {
                $producto->stock_infinito    => 'todas',
                $producto->sinLimiteEnBodega => 'aqui',
                default                      => null,
            },
        ];
    }

    /**
     * Una presentación como la usa la compra: con su costo y precio de hoy.
     *
     * @return array<string, mixed>
     */
    private static function presentacionDe(Presentacion $presentacion, Producto $producto, int $existencia): array
    {
        return [
            'id'     => $presentacion->id,
            'sigla'  => $presentacion->sigla(),
            'nombre' => $presentacion->nombre(),
            'plural' => $presentacion->palabra(2),
            // "cada caja", "cada unidad".
            'medida'     => mb_strtolower($presentacion->unidadMedida->nombre),
            'contenido'  => $presentacion->contenido,
            'fijo'       => $presentacion->precio_fijo,
            'margen'     => $presentacion->margen ?? $producto->margenAplicado(),
            'costo'      => $presentacion->costo,
            'existencia' => $existencia,
            'costoHoy'   => $presentacion->costo > 0 ? CalculadoraPrecio::aPantalla($presentacion->costo, $producto->gravado) : 0.0,
            'precioHoy'  => round(CalculadoraPrecio::conIsv($presentacion->precio, $producto->gravado), 2),
        ];
    }

    /**
     * La bodega a la que entra la compra: la del encargado o la que escogió
     * administración (sin escoger todavía, null: costos de base y lo que hay
     * en todas).
     */
    public function bodegaDeLaCompra(): ?int
    {
        $usuario = Acceso::usuario();

        if ($usuario !== null && ! $usuario->veTodasLasBodegas()) {
            return $usuario->bodega_id;
        }

        $bodega = $this->makeGetUtility()('bodega_id');

        return is_numeric($bodega) ? (int) $bodega : null;
    }

    /**
     * Lo que hay de cada presentación de esos productos en la bodega de la
     * compra (su costo es de ella; sin bodega, en todas): [presentacion_id =>
     * cantidad en ella].
     *
     * @param array<mixed> $ids
     *
     * @return array<int, int>
     */
    private static function existencias(array $ids, ?int $bodegaId): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var array<int, int> $hay */
        $hay = Existencia::query()
            ->whereIn('producto_id', $ids)
            ->when($bodegaId !== null, fn (Builder $query): Builder => $query->where('bodega_id', $bodegaId))
            ->groupBy('presentacion_id')
            ->selectRaw('presentacion_id, SUM(cantidad) as total')
            ->pluck('total', 'presentacion_id')
            ->map(fn (mixed $cantidad): int => (int) $cantidad)
            ->all();

        return $hay;
    }

    /**
     * Para la cuenta de "quedará a": promedio o último costo (Configuración).
     */
    public static function metodoCosto(): string
    {
        return Configuracion::actual()->metodo_costo->value;
    }
}
