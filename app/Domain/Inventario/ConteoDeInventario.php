<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Domain\Exceptions\ReglaNegocioException;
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
 * primera carga del inventario y los conteos para cuadrar. Solo cantidades:
 * los precios y los costos ya están en el catálogo.
 *
 *  1. plantilla(): el Excel de la bodega, un renglón por producto activo
 *     (o que tenga algo), con lo que dice el sistema, la caja en que viene
 *     («Caja»: CJ18) y vacías «Cajas» (las cerradas) y «Unidades» (las
 *     sueltas, de las cajas abiertas) para llenarlas a mano o en el Excel.
 *     Si un producto viene en dos cajas (CJ48 y CJ32), salen «Caja 2» y
 *     «Cajas 2».
 *  2. leer(): lo que se llenó. Lo que se deje vacío no se toca. Se reconoce
 *     el producto por su ID o, si no viene (un Excel hecho aparte), por su
 *     código; sin «Caja», «Cajas» es la caja más grande. También lee el
 *     formato de una fila por presentación («Contado», con el ID de la
 *     presentación o el código y la presentación: CJ12, UN).
 *  3. revisar(): qué cambia (lo del sistema → lo contado), para verlo antes.
 *  4. aplicar(): deja cada una en lo contado (AjustarExistencia: un
 *     "Ajuste por conteo" en el kárdex con la nota). Todo o nada.
 *
 * El conteo mueve la existencia también en una bodega con stock infinito:
 * así se carga el inventario antes de apagarlo.
 *
 * @phpstan-type ConteoFila array{presentacionId: int, contado: int, fila: int}
 * @phpstan-type ConteoCambio array{codigo: string, producto: string, sigla: string, sistema: int, contado: int, diferencia: int}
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

    public function __construct(private readonly AjustarExistencia $ajustar) {}

    /**
     * La plantilla: por proveedor y producto, una fila [ID del producto,
     * Código, Producto, Proveedor, En el sistema ("5 CJ18 · 16 UN"), Caja
     * (CJ18), Cajas (vacío), Caja 2, Cajas 2…, Unidades (vacío)], y cuántas
     * cajas trae el producto que más trae (cuántas parejas Caja/Cajas van).
     *
     * @return array{cajas: int, filas: list<list<string|int|null>>}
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

        $datos = [];
        $cajas = 1;

        foreach ($productos as $producto) {
            $siglas = array_map(fn (Presentacion $caja): string => $caja->sigla(), self::cajasDe($producto, $hay));
            $sistema = [];

            foreach ($producto->presentaciones->sortByDesc('contenido') as $presentacion) {
                if (($hay[$presentacion->id] ?? 0) !== 0) {
                    $sistema[] = $hay[$presentacion->id].' '.$presentacion->sigla();
                }
            }

            $cajas = max($cajas, count($siglas));
            $datos[] = [$producto, $siglas, $sistema === [] ? '0' : implode(' · ', $sistema)];
        }

        $filas = [];

        foreach ($datos as [$producto, $siglas, $sistema]) {
            $fila = [$producto->id, (string) $producto->codigo, $producto->descripcion, $producto->proveedor->nombre, $sistema];

            for ($k = 0; $k < $cajas; $k++) {
                array_push($fila, $siglas[$k] ?? null, null);
            }

            $fila[] = null;
            $filas[] = $fila;
        }

        return ['cajas' => $cajas, 'filas' => $filas];
    }

    /**
     * Los títulos de las columnas de la plantilla con esas cajas.
     *
     * @return list<string>
     */
    public static function titulos(int $cajas): array
    {
        $titulos = [self::ID, self::CODIGO, 'Producto', 'Proveedor', 'En el sistema'];

        for ($k = 1; $k <= $cajas; $k++) {
            $titulos[] = $k === 1 ? self::CAJA : self::CAJA." {$k}";
            $titulos[] = $k === 1 ? self::CAJAS : self::CAJAS." {$k}";
        }

        $titulos[] = self::UNIDADES;

        return $titulos;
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
            'Sacado el '.now()->format('d/m/Y h:i a').' por '.$usuario->name.'. En el sistema: lo que había al sacarla.',
            'Escriba en «Cajas» las cajas cerradas (de la que dice «Caja») y en «Unidades» las sueltas, de las cajas abiertas. Deje vacío lo que no contó: no se toca. No cambie las columnas ID, Código ni Caja.',
        ];
    }

    /**
     * Lo que se llenó en el archivo (Excel o CSV). Lo vacío no viene. Si
     * algo no se entiende, no se sube nada: dice qué fila.
     *
     * @return list<ConteoFila>
     *
     * @throws ReglaNegocioException
     */
    public static function leer(string $ruta, Bodega $bodega): array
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

        if ($errores !== []) {
            throw new ReglaNegocioException(implode(' ', array_slice($errores, 0, 8)).(count($errores) > 8 ? ' Y '.(count($errores) - 8).' más.' : ''));
        }

        if ($filas === []) {
            throw new ReglaNegocioException('El archivo no trae nada contado.');
        }

        return $filas;
    }

    /**
     * Qué cambia en la bodega con ese conteo, del producto con más diferencia
     * al de menos.
     *
     * @param list<ConteoFila> $filas
     *
     * @return array{cambios: list<ConteoCambio>, iguales: int, entran: int, salen: int}
     */
    public static function revisar(Bodega $bodega, array $filas): array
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

        return ['cambios' => $cambios, 'iguales' => $iguales, 'entran' => $entran, 'salen' => $salen];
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

        if (! isset($columnas[self::ID]) && ! isset($columnas[self::CODIGO], $columnas[self::PRESENTACION])) {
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
            $contado = $fila[$columnas[self::CONTADO]] ?? null;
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
