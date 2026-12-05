<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Precios\ActualizarPrecioProducto;
use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\MotivoCambioPrecio;
use App\Models\Bodega;
use App\Models\Existencia;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

/**
 * El conteo de una bodega subido de un solo (Inventario → Kárdex): la
 * primera carga del inventario y los conteos para cuadrar. De paso, el
 * costo y el precio de cada producto (por unidad y con ISV, 2026-12-01,
 * pedido del cliente): la plantilla trae los de ahora y, si alguno no es
 * el correcto, se escribe el bueno en «Nuevo costo» o «Nuevo precio».
 *
 *  1. plantilla(): el Excel de la bodega, un renglón por producto activo
 *     (o que tenga algo), con la caja en que viene («Caja»: CJ18), lo que
 *     dice el sistema y vacías «Cajas» (las cerradas) y «Unidades» (las
 *     sueltas, de las cajas abiertas) para llenarlas a mano o en el Excel.
 *     Si un producto viene en dos cajas (CJ32 y CJ24), sale un renglón por
 *     caja y las unidades van en el primero (son las sueltas de las dos).
 *  2. leer(): lo que se llenó. Lo que se deje vacío no se toca. Se reconoce
 *     el producto por su ID o, si no viene (un Excel hecho aparte), por su
 *     código; sin «Caja», «Cajas» es la caja más grande (y «Cajas 2», la
 *     que sigue). También lee el formato de una fila por presentación
 *     («Contado», con el ID de la presentación o el código y la
 *     presentación: CJ12, UN).
 *  3. revisar(): qué cambia (lo del sistema → lo contado), para verlo antes.
 *  4. aplicar(): deja cada una en lo contado (AjustarExistencia: un
 *     "Ajuste por conteo" en el kárdex con la nota). Todo o nada.
 *  5. aplicarPrecios(): los costos y precios nuevos de ESA bodega, con
 *     ActualizarPrecioProducto (queda el historial, motivo manual, con la
 *     nota). El costo es uno por unidad: con el de la caja o el de la
 *     unidad, todas sus presentaciones quedan con ese por unidad × lo que
 *     traen y su precio se recalcula con su % (salvo las de precio fijo).
 *     El precio nuevo es el de esa presentación (la caja o la unidad) y
 *     queda fijo. Solo quien puede editar productos (Update:Producto).
 *  6. inventarioCompleto(): si el archivo es el inventario completo de la
 *     bodega (no un conteo para cuadrar), los productos que trae se venden
 *     en ella y quedan con sus propios costos y precios (los del archivo:
 *     los de ahora o el «Nuevo…»; PreciosDeBodega), y los activos que no
 *     trae ya no se venden ahí.
 *
 * Los costos y precios de la plantilla y de la revisión son los de la
 * bodega (o los de base si todavía no tiene los suyos).
 *
 * El conteo mueve la existencia también en una bodega con stock infinito:
 * así se carga el inventario antes de apagarlo.
 *
 * @phpstan-type ConteoFila array{presentacionId: int, contado: int, fila: int}
 * @phpstan-type ConteoCambio array{codigo: string, producto: string, sigla: string, sistema: int, contado: int, diferencia: int}
 * @phpstan-type ConteoPrecio array{productoId: int, presentacionId: int, costo: float|null, precio: float|null, fila: int}
 * @phpstan-type ConteoCambioPrecio array{codigo: string, producto: string, sigla: string, costo: float, costoNuevo: float|null, precio: float, precioNuevo: float|null}
 */
final class ConteoDeInventario
{
    /** Columnas que se leen: ID o Código; «Caja»/«Cajas» (y «Caja 2»/«Cajas 2»…) y «Unidades». */
    public const ID = 'ID';

    public const CODIGO = 'Código';

    public const CAJA = 'Caja';

    public const CAJAS = 'Cajas';

    public const UNIDADES = 'Unidades';

    /** Formato de una fila por presentación: «Presentación» y «Contado». */
    public const PRESENTACION = 'Presentación';

    public const CONTADO = 'Contado';

    /** Así empieza la línea de la plantilla que dice de qué bodega es. */
    public const BODEGA = 'Bodega:';

    /** Costo y precio con ISV de la caja y de la unidad: los de ahora y los nuevos (se llenan si no son esos). */
    public const COSTO_CAJA = 'Costo caja';

    public const NUEVO_COSTO_CAJA = 'Nuevo costo caja';

    public const PRECIO_CAJA = 'Precio caja';

    public const NUEVO_PRECIO_CAJA = 'Nuevo precio caja';

    public const COSTO_UNIDAD = 'Costo UN';

    public const NUEVO_COSTO_UNIDAD = 'Nuevo costo UN';

    public const PRECIO_UNIDAD = 'Precio UN';

    public const NUEVO_PRECIO_UNIDAD = 'Nuevo precio UN';

    /** Medio centavo: lo que se escribió igual a lo que ya tiene no es un cambio. */
    private const CENTAVO = 0.005;

    public function __construct(private readonly AjustarExistencia $ajustar) {}

    /**
     * La plantilla: por proveedor y producto, un renglón por caja (la más
     * grande primero; uno solo si no viene en caja): [ID del producto,
     * Código, Producto, Proveedor, Caja (CJ18), Sistema (cajas), Cajas
     * (vacío), Sistema (UN), Unidades (vacío)]. Las unidades van solo en
     * el primer renglón del producto; en los demás, y en las cajas de un
     * producto que no viene en caja, lo del sistema va en null (no aplica).
     * Al final, con ISV (si es gravado), el costo y el precio de esa caja y
     * los de la unidad (en el primer renglón, como las unidades), cada uno
     * con su «Nuevo…» vacío.
     *
     * @return list<array{0: int, 1: string, 2: string, 3: string, 4: string|null, 5: int|null, 6: null, 7: int|null, 8: null, 9: float|null, 10: null, 11: float|null, 12: null, 13: float|null, 14: null, 15: float|null, 16: null}>
     */
    public static function plantilla(Bodega $bodega): array
    {
        $hay = self::hay($bodega->id);
        $conExistencia = array_keys(array_filter($hay, fn (int $cantidad): bool => $cantidad !== 0));

        $productos = Producto::query()
            ->where(fn (Builder $q): Builder => $q->where('activo', true)->orWhereHas('presentaciones', fn (Builder $p): Builder => $p->whereKey($conExistencia)))
            ->with(['proveedor:id,nombre', 'presentaciones.unidadMedida'])
            ->get()
            ->sort(fn (Producto $a, Producto $b): int => [$a->proveedor->nombre, $a->descripcion] <=> [$b->proveedor->nombre, $b->descripcion]);

        // Los costos y precios de esta bodega (o los de base si no tiene los suyos).
        PreciosDeBodega::aProductos($productos, $bodega->id);

        $filas = [];

        foreach ($productos as $producto) {
            $base = $producto->presentaciones->first(fn (Presentacion $presentacion): bool => $presentacion->es_base);
            $sueltas = $base === null ? 0 : ($hay[$base->id] ?? 0);
            $cajas = self::cajasDe($producto, $hay);
            $costo = $base === null ? null : CalculadoraPrecio::conIsv((float) $base->costo, $producto->gravado);
            $precio = $base === null ? null : CalculadoraPrecio::conIsv((float) $base->precio, $producto->gravado);

            foreach ($cajas === [] ? [null] : $cajas as $i => $caja) {
                $filas[] = [
                    $producto->id,
                    (string) $producto->codigo,
                    $producto->descripcion,
                    $producto->proveedor->nombre,
                    $caja?->sigla(),
                    $caja === null ? null : ($hay[$caja->id] ?? 0),
                    null,
                    $i === 0 ? $sueltas : null,
                    null,
                    $caja === null ? null : CalculadoraPrecio::conIsv((float) $caja->costo, $producto->gravado),
                    null,
                    $caja === null ? null : CalculadoraPrecio::conIsv((float) $caja->precio, $producto->gravado),
                    null,
                    $i === 0 ? $costo : null,
                    null,
                    $i === 0 ? $precio : null,
                    null,
                ];
            }
        }

        return $filas;
    }

    /**
     * Los títulos de las columnas de la plantilla.
     *
     * @return list<string>
     */
    public static function titulos(): array
    {
        return [self::ID, self::CODIGO, 'Producto', 'Proveedor', self::CAJA, 'Sistema (cajas)', self::CAJAS, 'Sistema (UN)', self::UNIDADES, self::COSTO_CAJA, self::NUEVO_COSTO_CAJA, self::PRECIO_CAJA, self::NUEVO_PRECIO_CAJA, self::COSTO_UNIDAD, self::NUEVO_COSTO_UNIDAD, self::PRECIO_UNIDAD, self::NUEVO_PRECIO_UNIDAD];
    }

    /**
     * Las líneas de arriba de la plantilla (la segunda dice la bodega: al
     * subirla se revisa que sea la misma).
     *
     * @return list<string>
     */
    public static function encabezado(Bodega $bodega, User $usuario): array
    {
        return [
            'Conteo de inventario',
            self::BODEGA." {$bodega->codigo} · {$bodega->nombre}",
            'Sacado el '.now()->format('d/m/Y h:i a').' por '.$usuario->name.'. «Sistema»: lo que había al sacarla.',
            'Escriba en «Cajas» las cajas cerradas y en «Unidades» las sueltas (si viene en dos cajas, las unidades van en el primer renglón). Costos y precios con ISV (los exentos, sin ISV): si alguno no es el correcto, escriba el bueno en su «Nuevo…» (el costo es uno por unidad: basta el de la caja o el de la unidad). Lo vacío no se toca. No cambie ID, Código ni Caja.',
        ];
    }

    /**
     * Lo contado en el archivo (Excel o CSV). Lo vacío no viene. Si algo no
     * se entiende, no se sube nada: dice qué fila.
     *
     * @return list<ConteoFila>
     *
     * @throws ReglaNegocioException
     */
    public static function leer(string $ruta, Bodega $bodega): array
    {
        return self::leerTodo($ruta, $bodega)['filas'];
    }

    /**
     * Lo contado y los costos y precios nuevos del archivo («Nuevo costo» y
     * «Nuevo precio», por unidad y con ISV, tal como se escribieron).
     *
     * @return array{filas: list<ConteoFila>, precios: list<ConteoPrecio>}
     *
     * @throws ReglaNegocioException
     */
    public static function leerTodo(string $ruta, Bodega $bodega): array
    {
        try {
            $celdas = IOFactory::load($ruta)->getActiveSheet()->toArray(null, true, false, false);
        } catch (Throwable) {
            throw new ReglaNegocioException('No se pudo leer el archivo: súbalo en Excel (.xlsx), como la plantilla.');
        }

        // Filas y columnas contadas desde 0.
        $hoja = array_values(array_map(array_values(...), $celdas));

        [$titulos, $textos] = self::filaDeTitulos($hoja, $bodega);

        [$filas, $errores] = in_array(self::comparable(self::CONTADO), $textos, true)
            ? self::porPresentacion($hoja, $titulos, $textos)
            : self::porProducto($hoja, $titulos, $textos);
        [$precios, $erroresPrecios] = self::preciosDe($hoja, $titulos, $textos);
        $errores = [...$errores, ...$erroresPrecios];

        if ($errores !== []) {
            throw new ReglaNegocioException(implode(' ', array_slice($errores, 0, 8)).(count($errores) > 8 ? ' Y '.(count($errores) - 8).' más.' : ''));
        }

        if ($filas === [] && $precios === []) {
            throw new ReglaNegocioException('El archivo no trae nada contado ni precios nuevos.');
        }

        return ['filas' => $filas, 'precios' => $precios];
    }

    /**
     * Qué cambia en la bodega con ese conteo, del producto con más diferencia
     * al de menos. Si es el inventario completo, también qué productos ya no
     * se venderán en ella («fuera»: los activos que no vienen en el archivo)
     * y cuáles vuelven a venderse («vuelven»), por nombre.
     *
     * @param list<ConteoFila> $filas
     * @param list<ConteoPrecio> $precios
     *
     * @return array{cambios: list<ConteoCambio>, iguales: int, entran: int, salen: int, precios: list<ConteoCambioPrecio>, completo: bool, fuera: list<string>, vuelven: list<string>}
     */
    public static function revisar(Bodega $bodega, array $filas, array $precios = [], bool $completo = false): array
    {
        $hay = self::hay($bodega->id);
        $presentaciones = Presentacion::query()
            ->with(['producto:id,codigo,descripcion', 'unidadMedida'])
            ->whereKey(array_column($filas, 'presentacionId'))
            ->get()
            ->keyBy('id');

        $cambios = [];
        $iguales = 0;
        $entran = 0;
        $salen = 0;

        foreach ($filas as $fila) {
            $presentacion = $presentaciones->get($fila['presentacionId']);

            if (! $presentacion instanceof Presentacion) {
                continue;
            }

            $sistema = $hay[$presentacion->id] ?? 0;
            $diferencia = $fila['contado'] - $sistema;

            if ($diferencia === 0) {
                $iguales++;

                continue;
            }

            $entran += $diferencia > 0 ? 1 : 0;
            $salen += $diferencia < 0 ? 1 : 0;
            $cambios[] = [
                'codigo'     => (string) $presentacion->producto->codigo,
                'producto'   => $presentacion->producto->descripcion,
                'sigla'      => $presentacion->sigla(),
                'sistema'    => $sistema,
                'contado'    => $fila['contado'],
                'diferencia' => $diferencia,
            ];
        }

        usort($cambios, fn (array $a, array $b): int => [abs($b['diferencia']), $a['producto']] <=> [abs($a['diferencia']), $b['producto']]);

        $cambiosDePrecio = array_map(fn (array $c): array => [
            'codigo'      => (string) $c['producto']->codigo,
            'producto'    => $c['producto']->descripcion,
            'sigla'       => $c['presentacion']->sigla(),
            'costo'       => $c['costo'],
            'costoNuevo'  => $c['costoNuevo'],
            'precio'      => $c['precio'],
            'precioNuevo' => $c['precioNuevo'],
        ], self::preciosQueCambian($precios, $bodega->id));

        $fuera = [];
        $vuelven = [];

        if ($completo) {
            $enArchivo = self::productosDelArchivo($filas, $precios);
            $noSeVenden = PreciosDeBodega::noSeVendenEn($bodega->id);

            /** @var list<string> $fuera */
            $fuera = Producto::query()
                ->where('activo', true)
                ->whereNotIn('id', [...$enArchivo, ...$noSeVenden])
                ->orderBy('descripcion')
                ->pluck('descripcion')
                ->all();

            /** @var list<string> $vuelven */
            $vuelven = Producto::query()
                ->whereKey(array_values(array_intersect($enArchivo, $noSeVenden)))
                ->orderBy('descripcion')
                ->pluck('descripcion')
                ->all();
        }

        return ['cambios' => $cambios, 'iguales' => $iguales, 'entran' => $entran, 'salen' => $salen, 'precios' => $cambiosDePrecio, 'completo' => $completo, 'fuera' => $fuera, 'vuelven' => $vuelven];
    }

    /**
     * Deja cada presentación en lo contado (todo o nada). Devuelve cuántas cambiaron.
     *
     * @param list<ConteoFila> $filas
     */
    public function aplicar(Bodega $bodega, array $filas, User $usuario, string $nota): int
    {
        $presentaciones = Presentacion::query()->with(['producto', 'unidadMedida'])->whereKey(array_column($filas, 'presentacionId'))->get()->keyBy('id');

        // En orden de presentación: dos conteos al mismo tiempo bloquean en el mismo orden.
        usort($filas, fn (array $a, array $b): int => $a['presentacionId'] <=> $b['presentacionId']);

        return DB::transaction(function () use ($bodega, $filas, $usuario, $nota, $presentaciones): int {
            $cambiaron = 0;

            foreach ($filas as $fila) {
                $presentacion = $presentaciones->get($fila['presentacionId']);

                if ($presentacion instanceof Presentacion && $this->ajustar->ejecutar($bodega->id, $presentacion, $fila['contado'], $usuario, $nota) !== null) {
                    $cambiaron++;
                }
            }

            return $cambiaron;
        });
    }

    /**
     * Los costos y precios nuevos de la bodega (los que de verdad cambian).
     * Devuelve cuántos productos cambiaron. Todo o nada.
     *
     * @param list<ConteoPrecio> $precios
     *
     * @throws ReglaNegocioException
     */
    public function aplicarPrecios(Bodega $bodega, array $precios, User $usuario, string $nota): int
    {
        $cambios = self::preciosQueCambian($precios, $bodega->id);

        if ($cambios === []) {
            return 0;
        }

        if (! $usuario->can('update', Producto::class)) {
            throw new ReglaNegocioException('No tiene permiso para cambiar costos ni precios: deje vacías las columnas «Nuevo…» (o que lo suba administración).');
        }

        $porProducto = [];

        foreach ($cambios as $c) {
            $porProducto[$c['producto']->id][] = $c;
        }

        return DB::transaction(function () use ($porProducto, $usuario, $nota, $bodega): int {
            $actualizar = app(ActualizarPrecioProducto::class);

            foreach ($porProducto as $suyos) {
                $producto = $suyos[0]['producto'];
                $costos = [];
                $nuevos = [];

                foreach ($suyos as $c) {
                    $presentacion = $c['presentacion'];

                    // Con un costo basta: de él sale el de todas (ActualizarPrecioProducto::porUnidad).
                    if ($c['costoNuevo'] !== null && $costos === []) {
                        $costos[$presentacion->id] = CalculadoraPrecio::aUnidadSinIsv($c['costoNuevo'], $producto->gravado);
                    }

                    if ($c['precioNuevo'] !== null) {
                        $nuevos[$presentacion->id] = ['precio' => CalculadoraPrecio::aUnidadSinIsv($c['precioNuevo'], $producto->gravado), 'fijo' => true];
                    }
                }

                $actualizar->ejecutar($producto, MotivoCambioPrecio::Manual, $usuario, $nuevos, $nota, $costos, $bodega->id);
            }

            return count($porProducto);
        });
    }

    /**
     * El inventario completo de la bodega: los productos del archivo se
     * venden en ella y quedan con sus propios costos y precios (los que ya
     * tenían en ella o, si no tenían, los de base; los «Nuevo…» los pone
     * aplicarPrecios()), y los activos que no vienen ya no se venden ahí.
     * Lo contado lo deja aplicar(). Se llama dentro de la transacción.
     *
     * @param list<ConteoFila> $filas
     * @param list<ConteoPrecio> $precios
     *
     * @return array{fuera: int, vuelven: int}
     */
    public function inventarioCompleto(Bodega $bodega, array $filas, array $precios): array
    {
        $enArchivo = self::productosDelArchivo($filas, $precios);

        PreciosDeBodega::copiarBase($bodega->id, $enArchivo);

        $vuelven = PreciosDeBodega::marcar($bodega->id, $enArchivo, true);
        $fuera = PreciosDeBodega::marcar(
            $bodega->id,
            array_values(Producto::query()->where('activo', true)->whereNotIn('id', $enArchivo)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()),
            false,
        );

        return ['fuera' => $fuera, 'vuelven' => $vuelven];
    }

    /**
     * Los productos que trae el archivo (contados o con un «Nuevo…»).
     *
     * @param list<ConteoFila> $filas
     * @param list<ConteoPrecio> $precios
     *
     * @return list<int>
     */
    private static function productosDelArchivo(array $filas, array $precios): array
    {
        $contados = $filas === [] ? [] : Presentacion::query()
            ->whereKey(array_column($filas, 'presentacionId'))
            ->pluck('producto_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return array_values(array_unique([...$contados, ...array_column($precios, 'productoId')]));
    }

    /**
     * Las presentaciones a las que de verdad les cambia el costo o el precio
     * en la bodega (lo escrito, con ISV, contra lo que tienen ahí; medio
     * centavo de diferencia no es cambio). Con el producto y la
     * presentación, para guardarlos.
     *
     * @param list<ConteoPrecio> $precios
     *
     * @return list<array{producto: Producto, presentacion: Presentacion, costo: float, costoNuevo: float|null, precio: float, precioNuevo: float|null}>
     */
    private static function preciosQueCambian(array $precios, int $bodegaId): array
    {
        if ($precios === []) {
            return [];
        }

        $productos = Producto::query()->with(['categoria', 'presentaciones.unidadMedida'])->whereKey(array_column($precios, 'productoId'))->get()->keyBy('id');
        PreciosDeBodega::aProductos($productos, $bodegaId);
        $cambios = [];

        foreach ($precios as $p) {
            $producto = $productos->get($p['productoId']);
            $presentacion = $producto?->presentaciones->first(fn (Presentacion $una): bool => $una->id === $p['presentacionId']);

            if (! $producto instanceof Producto || $presentacion === null) {
                continue;
            }

            $costo = CalculadoraPrecio::conIsv((float) $presentacion->costo, $producto->gravado);
            $precio = CalculadoraPrecio::conIsv((float) $presentacion->precio, $producto->gravado);
            $costoNuevo = $p['costo'] !== null && abs($p['costo'] - $costo) >= self::CENTAVO ? $p['costo'] : null;
            $precioNuevo = $p['precio'] !== null && abs($p['precio'] - $precio) >= self::CENTAVO ? $p['precio'] : null;

            if ($costoNuevo === null && $precioNuevo === null) {
                continue;
            }

            $cambios[] = ['producto' => $producto, 'presentacion' => $presentacion, 'costo' => $costo, 'costoNuevo' => $costoNuevo, 'precio' => $precio, 'precioNuevo' => $precioNuevo];
        }

        return $cambios;
    }

    /**
     * Los costos y precios nuevos de cada renglón: los de la caja (la que
     * dice «Caja») y los de la unidad. Montos de más de 0; cada presentación,
     * una sola vez. El costo es uno por unidad: si en un producto se escribe
     * más de uno, tienen que cuadrar (por unidad).
     *
     * @param array<int, array<int, mixed>> $hoja
     * @param list<string> $textos
     *
     * @return array{0: list<ConteoPrecio>, 1: list<string>}
     */
    private static function preciosDe(array $hoja, int $titulos, array $textos): array
    {
        // [título => [de la caja (true) o de la unidad, costo (true) o precio]].
        $columnas = [];

        foreach ([self::NUEVO_COSTO_CAJA => [true, true], self::NUEVO_PRECIO_CAJA => [true, false], self::NUEVO_COSTO_UNIDAD => [false, true], self::NUEVO_PRECIO_UNIDAD => [false, false]] as $titulo => $tipo) {
            $columna = array_search(self::comparable($titulo), $textos, true);

            if ($columna !== false) {
                $columnas[$titulo] = [(int) $columna, ...$tipo];
            }
        }

        if ($columnas === []) {
            return [[], []];
        }

        $columnaId = array_search(self::comparable(self::ID), $textos, true);
        $columnaCodigo = array_search(self::comparable(self::CODIGO), $textos, true);
        $columnaCaja = array_search(self::comparable(self::CAJA), $textos, true);
        [$porId, $porCodigo] = self::productosDe($hoja, $titulos, $columnaId === false ? null : (int) $columnaId, $columnaCodigo === false ? null : (int) $columnaCodigo);

        // [presentación => [producto, costo, precio, fila]].
        $nuevos = [];
        $errores = [];
        // [producto => [costo por unidad con ISV, fila]]: el costo es uno por unidad.
        $porUnidad = [];

        foreach ($hoja as $i => $fila) {
            if ($i <= $titulos) {
                continue;
            }

            $numero = $i + 1;
            $escritos = array_filter($columnas, fn (array $c): bool => trim((string) ($fila[$c[0]] ?? '')) !== '');

            if ($escritos === []) {
                continue;
            }

            $id = $columnaId === false ? null : ($fila[$columnaId] ?? null);
            $codigo = $columnaCodigo === false ? '' : mb_strtoupper(trim((string) ($fila[$columnaCodigo] ?? '')));
            $producto = is_numeric($id) && (int) $id > 0 ? ($porId[(int) $id] ?? null) : ($porCodigo[$codigo] ?? null);

            if ($producto === null) {
                $errores[] = "Fila {$numero}: no se encontró el producto (revise el ID o el código).";

                continue;
            }

            $sigla = $columnaCaja === false ? '' : mb_strtoupper(trim((string) ($fila[$columnaCaja] ?? '')));

            foreach ($escritos as $titulo => [$columna, $deCaja, $esCosto]) {
                $presentacion = self::presentacionDelConteo($producto, $deCaja ? ($sigla === '' ? 1 : $sigla) : null);

                if ($presentacion === null) {
                    $errores[] = $deCaja ? "Fila {$numero} ({$titulo}): ese producto no viene en caja." : "Fila {$numero} ({$titulo}): ese producto no se vende por unidad.";

                    continue;
                }

                $monto = self::monto($fila[$columna] ?? null);

                if ($monto === null) {
                    $errores[] = "Fila {$numero} ({$titulo}): «".trim((string) ($fila[$columna] ?? '')).'» no es un monto (un número mayor que 0, con ISV).';

                    continue;
                }

                $ya = $nuevos[$presentacion->id] ?? null;

                if ($ya !== null && $ya[3] !== $numero) {
                    $errores[] = "Fila {$numero}: {$presentacion->sigla()} de ese producto ya viene en la fila {$ya[3]}.";

                    continue;
                }

                if ($esCosto) {
                    $unidad = $monto / max(1, $presentacion->contenido);
                    $otro = $porUnidad[$producto->id] ?? null;

                    if ($otro !== null && abs($otro[0] - $unidad) >= self::CENTAVO) {
                        $errores[] = "Fila {$numero} ({$titulo}): no cuadra con el costo de la fila {$otro[1]} (el costo es uno por unidad): escriba solo uno.";

                        continue;
                    }

                    $porUnidad[$producto->id] ??= [$unidad, $numero];
                }

                $nuevos[$presentacion->id] = [
                    $producto->id,
                    $esCosto ? $monto : ($ya[1] ?? null),
                    $esCosto ? ($ya[2] ?? null) : $monto,
                    $numero,
                ];
            }
        }

        $precios = [];

        foreach ($nuevos as $presentacionId => [$productoId, $costo, $precio, $numero]) {
            $precios[] = ['productoId' => $productoId, 'presentacionId' => $presentacionId, 'costo' => $costo, 'precio' => $precio, 'fila' => $numero];
        }

        return [$precios, $errores];
    }

    /**
     * Un monto escrito: más de 0, con o sin "L" y comas de miles (null si no lo es).
     */
    private static function monto(mixed $valor): ?float
    {
        $texto = is_string($valor) ? str_replace([',', 'L', 'l', ' '], '', trim($valor)) : $valor;

        if (! is_numeric($texto) || (float) $texto <= 0) {
            return null;
        }

        return round((float) $texto, 4);
    }

    /**
     * Lo que hay de cada presentación en la bodega.
     *
     * @return array<int, int>
     */
    private static function hay(int $bodegaId): array
    {
        return array_map(intval(...), Existencia::query()->where('bodega_id', $bodegaId)->pluck('cantidad', 'presentacion_id')->all());
    }

    /**
     * Las cajas de un producto, de la más grande a la más chica: las que se
     * venden y las que tienen algo en la bodega.
     *
     * @param array<int, int> $hay
     *
     * @return list<Presentacion>
     */
    private static function cajasDe(Producto $producto, array $hay): array
    {
        return array_values($producto->presentaciones
            ->filter(fn (Presentacion $presentacion): bool => ! $presentacion->es_base && ($presentacion->activo || ($hay[$presentacion->id] ?? 0) !== 0))
            ->sortByDesc('contenido')
            ->all());
    }

    /**
     * La fila de los títulos (desde 0) y sus textos para comparar. Revisa
     * que el archivo sea de esa bodega (si dice de cuál es).
     *
     * @param array<int, array<int, mixed>> $hoja
     *
     * @return array{0: int, 1: list<string>}
     *
     * @throws ReglaNegocioException
     */
    private static function filaDeTitulos(array $hoja, Bodega $bodega): array
    {
        $id = self::comparable(self::ID);
        $codigo = self::comparable(self::CODIGO);

        foreach ($hoja as $i => $fila) {
            $textos = array_values(array_map(fn (mixed $celda): string => self::comparable((string) $celda), $fila));

            foreach ($textos as $texto) {
                if (preg_match('/^bodega:\s*([^\s·]+)/u', $texto, $bodegaDelArchivo) === 1 && mb_strtoupper($bodegaDelArchivo[1]) !== mb_strtoupper(self::comparable($bodega->codigo))) {
                    throw new ReglaNegocioException('Este archivo es del conteo de la bodega '.mb_strtoupper($bodegaDelArchivo[1]).", no de {$bodega->codigo} · {$bodega->nombre}.");
                }
            }

            $cuenta = array_filter($textos, fn (string $texto): bool => in_array($texto, [self::comparable(self::CONTADO), self::comparable(self::UNIDADES)], true) || preg_match('/^cajas( \d+)?$/', $texto) === 1);

            if ($cuenta !== [] && (in_array($id, $textos, true) || in_array($codigo, $textos, true))) {
                return [(int) $i, $textos];
            }
        }

        throw new ReglaNegocioException('El archivo no trae las columnas de la plantilla («ID» o «Código», y «Cajas» o «Unidades»): use la plantilla.');
    }

    /**
     * Para comparar títulos: sin tildes, en minúsculas y sin espacios de más.
     */
    private static function comparable(string $texto): string
    {
        return Str::lower(Str::ascii(trim($texto)));
    }

    /**
     * La plantilla: una fila por producto, con «Cajas» (de la que dice
     * «Caja»; sin esa columna, la más grande), «Cajas 2»… y «Unidades».
     *
     * @param array<int, array<int, mixed>> $hoja
     * @param list<string> $textos
     *
     * @return array{0: list<ConteoFila>, 1: list<string>}
     */
    private static function porProducto(array $hoja, int $titulos, array $textos): array
    {
        $columnaId = array_search(self::comparable(self::ID), $textos, true);
        $columnaCodigo = array_search(self::comparable(self::CODIGO), $textos, true);
        $unidades = array_search(self::comparable(self::UNIDADES), $textos, true);

        // [columna de «Cajas k» => [columna de «Caja k» (o null), el título, k]].
        $pares = [];

        foreach ($textos as $columna => $texto) {
            if (preg_match('/^cajas( (\d+))?$/', $texto, $partes) === 1) {
                $k = isset($partes[2]) ? (int) $partes[2] : 1;
                $caja = array_search($k === 1 ? 'caja' : "caja {$k}", $textos, true);
                $pares[$columna] = [$caja === false ? null : (int) $caja, $k === 1 ? self::CAJAS : self::CAJAS." {$k}", $k];
            }
        }

        [$porId, $porCodigo] = self::productosDe($hoja, $titulos, $columnaId === false ? null : (int) $columnaId, $columnaCodigo === false ? null : (int) $columnaCodigo);

        $filas = [];
        $errores = [];
        $vistas = [];

        foreach ($hoja as $i => $fila) {
            if ($i <= $titulos) {
                continue;
            }

            $numero = $i + 1;
            // [lo escrito, cuál (null: unidades; un número: la k-ésima caja; texto: la sigla), el título].
            $cuentas = [];

            foreach ($pares as $columna => [$columnaCaja, $titulo, $k]) {
                if (trim((string) ($fila[$columna] ?? '')) !== '') {
                    // Sin «Caja» (o vacía): la k-ésima caja, de la más grande a la más chica.
                    $sigla = $columnaCaja === null ? '' : mb_strtoupper(trim((string) ($fila[$columnaCaja] ?? '')));
                    $cuentas[] = [$fila[$columna], $sigla === '' ? $k : $sigla, $titulo];
                }
            }

            if ($unidades !== false && trim((string) ($fila[$unidades] ?? '')) !== '') {
                $cuentas[] = [$fila[$unidades], null, self::UNIDADES];
            }

            if ($cuentas === []) {
                continue;
            }

            $id = $columnaId === false ? null : ($fila[$columnaId] ?? null);
            $codigo = $columnaCodigo === false ? '' : mb_strtoupper(trim((string) ($fila[$columnaCodigo] ?? '')));
            $producto = is_numeric($id) && (int) $id > 0 ? ($porId[(int) $id] ?? null) : ($porCodigo[$codigo] ?? null);

            if ($producto === null) {
                $errores[] = "Fila {$numero}: no se encontró el producto (revise el ID o el código).";

                continue;
            }

            foreach ($cuentas as [$valor, $cual, $titulo]) {
                $presentacion = self::presentacionDelConteo($producto, $cual);

                if ($presentacion === null) {
                    $errores[] = match (true) {
                        $cual === null => "Fila {$numero} ({$titulo}): ese producto no se cuenta por unidad.",
                        $cual === 1    => "Fila {$numero} ({$titulo}): ese producto no viene en caja.",
                        is_int($cual)  => "Fila {$numero} ({$titulo}): ese producto no trae {$cual} cajas distintas.",
                        default        => "Fila {$numero} ({$titulo}): ese producto no viene en «{$cual}».",
                    };

                    continue;
                }

                $cantidad = self::cantidad($valor);

                if ($cantidad === null) {
                    $errores[] = "Fila {$numero} ({$titulo}): «".trim((string) $valor).'» no es una cantidad (un número entero, de 0 en adelante).';

                    continue;
                }

                if (isset($vistas[$presentacion->id])) {
                    $errores[] = "Fila {$numero}: {$presentacion->sigla()} de ese producto ya viene en la fila {$vistas[$presentacion->id]}.";

                    continue;
                }

                $vistas[$presentacion->id] = $numero;
                $filas[] = ['presentacionId' => $presentacion->id, 'contado' => $cantidad, 'fila' => $numero];
            }
        }

        return [$filas, $errores];
    }

    /**
     * La presentación que se contó de un producto: la base (unidades, null),
     * la caja de esa sigla, o la k-ésima caja de la más grande a la más chica.
     */
    private static function presentacionDelConteo(Producto $producto, int|string|null $cual): ?Presentacion
    {
        if ($cual === null) {
            return $producto->presentaciones->first(fn (Presentacion $presentacion): bool => $presentacion->es_base);
        }

        $cajas = $producto->presentaciones->reject(fn (Presentacion $presentacion): bool => $presentacion->es_base)->sortByDesc('contenido')->values();

        if (is_int($cual)) {
            return $cajas->get($cual - 1);
        }

        return $cajas->first(fn (Presentacion $presentacion): bool => mb_strtoupper($presentacion->sigla()) === $cual);
    }

    /**
     * Los productos del archivo, de una sola consulta: [por ID, por código (en mayúsculas)].
     *
     * @param array<int, array<int, mixed>> $hoja
     *
     * @return array{0: array<int, Producto>, 1: array<string, Producto>}
     */
    private static function productosDe(array $hoja, int $titulos, ?int $columnaId, ?int $columnaCodigo): array
    {
        $ids = [];
        $codigos = [];

        foreach ($hoja as $i => $fila) {
            if ($i <= $titulos) {
                continue;
            }

            $id = $columnaId === null ? null : ($fila[$columnaId] ?? null);
            $codigo = $columnaCodigo === null ? '' : mb_strtoupper(trim((string) ($fila[$columnaCodigo] ?? '')));

            if (is_numeric($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            } elseif ($codigo !== '') {
                $codigos[] = $codigo;
            }
        }

        $productos = Producto::query()
            ->where(fn (Builder $q): Builder => $q->whereKey(array_values(array_unique($ids)))->orWhereIn(DB::raw('upper(codigo)'), array_values(array_unique($codigos))))
            ->with('presentaciones.unidadMedida')
            ->get();

        $porId = [];
        $porCodigo = [];

        foreach ($productos as $producto) {
            $porId[$producto->id] = $producto;
            $porCodigo[mb_strtoupper((string) $producto->codigo)] = $producto;
        }

        return [$porId, $porCodigo];
    }

    /**
     * Una cantidad contada: un entero de 0 en adelante (null si no lo es).
     */
    private static function cantidad(mixed $valor): ?int
    {
        if (! is_numeric($valor) || (float) $valor < 0 || floor((float) $valor) !== (float) $valor) {
            return null;
        }

        return (int) $valor;
    }

    /**
     * Una fila por presentación: «Contado», con el ID de la presentación o,
     * si no viene (un Excel hecho aparte), el código y la presentación.
     *
     * @param array<int, array<int, mixed>> $hoja
     * @param list<string> $textos
     *
     * @return array{0: list<ConteoFila>, 1: list<string>}
     */
    private static function porPresentacion(array $hoja, int $titulos, array $textos): array
    {
        $columnas = [];

        foreach ([self::ID, self::CODIGO, self::PRESENTACION, self::CONTADO] as $titulo) {
            $donde = array_search(self::comparable($titulo), $textos, true);

            if ($donde !== false) {
                $columnas[$titulo] = (int) $donde;
            }
        }

        $columnaContado = $columnas[self::CONTADO] ?? null;

        if ($columnaContado === null || (! isset($columnas[self::ID]) && ! isset($columnas[self::CODIGO], $columnas[self::PRESENTACION]))) {
            return [[], ['El archivo trae «Contado» pero no «ID» (o «Código» y «Presentación»): use la plantilla.']];
        }

        $porCodigo = self::presentacionesPorCodigo($hoja, $titulos, $columnas);
        $existen = self::existen($hoja, $titulos, $columnas);
        $filas = [];
        $errores = [];
        $vistas = [];

        foreach ($hoja as $i => $fila) {
            if ($i <= $titulos) {
                continue;
            }

            $numero = $i + 1;
            $contado = $fila[$columnaContado] ?? null;
            $escrito = trim((string) $contado);

            if ($escrito === '') {
                continue;
            }

            $presentacion = self::presentacionDe($fila, $columnas, $porCodigo, $existen);

            if ($presentacion === null) {
                $errores[] = "Fila {$numero}: no se encontró el producto (revise el ID, o el código y la presentación).";

                continue;
            }

            $cantidad = self::cantidad($contado);

            if ($cantidad === null) {
                $errores[] = "Fila {$numero} (Contado): «{$escrito}» no es una cantidad (un número entero, de 0 en adelante).";

                continue;
            }

            if (isset($vistas[$presentacion])) {
                $errores[] = "Fila {$numero}: esa presentación ya viene en la fila {$vistas[$presentacion]}.";

                continue;
            }

            $vistas[$presentacion] = $numero;
            $filas[] = ['presentacionId' => $presentacion, 'contado' => $cantidad, 'fila' => $numero];
        }

        return [$filas, $errores];
    }

    /**
     * Los ID de presentación del archivo que existen (de una sola consulta).
     *
     * @param array<int, array<int, mixed>> $hoja
     * @param array<string, int> $columnas
     *
     * @return array<int, true>
     */
    private static function existen(array $hoja, int $titulos, array $columnas): array
    {
        if (! isset($columnas[self::ID])) {
            return [];
        }

        $ids = [];

        foreach ($hoja as $i => $fila) {
            $id = $fila[$columnas[self::ID]] ?? null;

            if ($i > $titulos && is_numeric($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        return array_fill_keys(array_map(intval(...), Presentacion::query()->whereKey(array_values(array_unique($ids)))->pluck('id')->all()), true);
    }

    /**
     * Para las filas sin ID: [código del producto => [sigla => presentación]].
     *
     * @param array<int, array<int, mixed>> $hoja
     * @param array<string, int> $columnas
     *
     * @return array<string, array<string, int>>
     */
    private static function presentacionesPorCodigo(array $hoja, int $titulos, array $columnas): array
    {
        if (! isset($columnas[self::CODIGO], $columnas[self::PRESENTACION])) {
            return [];
        }

        $codigos = [];

        foreach ($hoja as $i => $fila) {
            $codigo = mb_strtoupper(trim((string) ($fila[$columnas[self::CODIGO]] ?? '')));

            if ($i > $titulos && $codigo !== '') {
                $codigos[] = $codigo;
            }
        }

        $porCodigo = [];

        // Sin importar mayúsculas: «j1» es el J1.
        $productos = Producto::query()->whereIn(DB::raw('upper(codigo)'), array_values(array_unique($codigos)))->with('presentaciones.unidadMedida')->get();

        foreach ($productos as $producto) {
            foreach ($producto->presentaciones as $presentacion) {
                $porCodigo[mb_strtoupper((string) $producto->codigo)][mb_strtoupper($presentacion->sigla())] = $presentacion->id;
            }
        }

        return $porCodigo;
    }

    /**
     * La presentación de una fila: por su ID o, si no trae, por el código y la sigla.
     *
     * @param array<int, mixed> $fila
     * @param array<string, int> $columnas
     * @param array<string, array<string, int>> $porCodigo
     * @param array<int, true> $existen
     */
    private static function presentacionDe(array $fila, array $columnas, array $porCodigo, array $existen): ?int
    {
        $id = isset($columnas[self::ID]) ? ($fila[$columnas[self::ID]] ?? null) : null;

        if (is_numeric($id) && (int) $id > 0) {
            return isset($existen[(int) $id]) ? (int) $id : null;
        }

        if (! isset($columnas[self::CODIGO], $columnas[self::PRESENTACION])) {
            return null;
        }

        $codigo = mb_strtoupper(trim((string) ($fila[$columnas[self::CODIGO]] ?? '')));
        $sigla = mb_strtoupper(trim((string) ($fila[$columnas[self::PRESENTACION]] ?? '')));

        return $porCodigo[$codigo][$sigla] ?? null;
    }
}
