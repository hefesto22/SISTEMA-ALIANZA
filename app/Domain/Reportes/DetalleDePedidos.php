<?php

declare(strict_types=1);

namespace App\Domain\Reportes;

use App\Domain\Cargas\HojaDeCarga;
use App\Domain\Pedidos\AnularNoEntregado;
use App\Domain\Pedidos\CambiosDeLineas;
use App\Enums\AccionBitacora;
use App\Enums\EntregaFactura;
use App\Enums\EstadoPedido;
use App\Enums\TipoDevolucion;
use App\Models\Bitacora;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\Devolucion;
use App\Models\DevolucionItem;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Lo que pasó con cada pedido, producto por producto (Ver liquidación →
 * Ver detalle, y la hoja Bitácora del manifiesto): lo que pidió el
 * vendedor, lo que salió en la factura, lo que devolvió el cliente y lo que
 * se le entregó; cada cambio (en la preventa, al validar, al corregir, la
 * devolución) con quién lo hizo y a qué hora; y los pasos del pedido
 * (levantó, cambió, validó, imprimió, devolución, entregada).
 *
 * Lo que pidió es lo de la preventa antes de que se cambiara (el "antes"
 * del primer cambio anotado). Los cambios por producto se anotan desde el
 * 2026-12-08 (Bitacora::$cambios, CambiosDeLineas); en lo de antes, si lo
 * que salió no es lo que pidió, se dice "Al validar" con quien validó (o
 * "Al validar o al corregir" si se corrigió), y los cambios a la preventa
 * no se saben.
 *
 * @phpstan-type DetalleCambio array{tipo: string, texto: string, quien: string, hora: string}
 * Lo que devolvió va en la fila de su medida; si devolvió sueltas de una caja
 * (o de otra medida que no salió), en la fila de la caja: «2 UN» en
 * devolvioOtra y lo que se entregó en unidades («10 UN», entregoTexto).
 * @phpstan-type DetalleLinea array{producto: string, sigla: string, codigo: string, pidio: int, salio: int|null, devolvio: int, devolvioOtra: list<string>, entrego: int|null, entregoTexto: string|null, cambios: list<DetalleCambio>}
 * @phpstan-type DetallePaso array{que: string, quien: string, hora: string, tono: string}
 * @phpstan-type DetallePedido array{id: int, numero: string, cliente: string, municipio: string|null, ruta: string|null, vendedor: string, factura: string|null, estado: string, como: string, pasos: list<DetallePaso>, lineas: list<DetalleLinea>, regalos: list<string>, pidio: float, salio: float|null, devolvio: float, entrego: float|null, cambiados: int, devoluciones: list<string>}
 */
final class DetalleDePedidos
{
    /**
     * Los pedidos de las facturas de una liquidación, por pedido.
     *
     * @return array<int, DetallePedido>
     */
    public static function deLaCarga(Carga $carga): array
    {
        $ids = Factura::query()
            ->whereIn('id', CargaFactura::query()->where('carga_id', $carga->id)->select('factura_id'))
            ->pluck('pedido_id')
            ->all();

        return self::de(array_values(array_unique(array_map(intval(...), $ids))));
    }

    /**
     * Todos los pedidos del manifiesto (también los anulados), por número.
     *
     * @return list<DetallePedido>
     */
    public static function delManifiesto(Manifiesto $manifiesto): array
    {
        $ids = Pedido::query()
            ->where('manifiesto_id', $manifiesto->id)
            ->orderBy('numero')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        return array_values(self::de(array_values(array_map(intval(...), $ids))));
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, DetallePedido>
     */
    public static function de(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $pedidos = Pedido::query()
            ->whereKey($ids)
            ->with([
                'cliente.municipio',
                'vendedor',
                'ruta.bodega',
                'validador',
                'items.producto',
                'items.presentacion.unidadMedida',
                'facturas',
            ])
            ->get()
            ->keyBy('id');

        $anotado = [];

        foreach (Bitacora::query()->whereIn('pedido_id', $ids)->with('usuario')->orderBy('created_at')->orderBy('id')->get() as $anotada) {
            $anotado[(int) $anotada->pedido_id][] = $anotada;
        }

        $devuelto = [];

        foreach (Devolucion::query()->whereIn('pedido_id', $ids)->with(['usuario', 'items.motivoDevolucion', 'items.producto', 'items.presentacion.unidadMedida'])->orderBy('id')->get() as $devolucion) {
            $devuelto[$devolucion->pedido_id][] = $devolucion;
        }

        $facturas = $pedidos->flatMap(fn (Pedido $pedido): array => $pedido->facturas->modelKeys())->all();
        $renglones = CargaFactura::query()
            ->whereIn('factura_id', $facturas)
            ->with('carga.liquidador')
            ->orderBy('id')
            ->get()
            ->keyBy('factura_id');

        $detalles = [];

        foreach ($ids as $id) {
            $pedido = $pedidos->get($id);

            if ($pedido instanceof Pedido) {
                $detalles[$id] = self::delPedido($pedido, $anotado[$id] ?? [], $devuelto[$id] ?? [], $renglones->all());
            }
        }

        return $detalles;
    }

    /**
     * "NORMAN OMAR VARGAS HERNANDEZ" → "Norman Vargas"; "RONALD GONZALEZ" → "Ronald Gonzalez".
     */
    public static function corto(string $nombre): string
    {
        $partes = preg_split('/\s+/', trim($nombre)) ?: [];

        if (count($partes) < 2) {
            return mb_convert_case(trim($nombre), MB_CASE_TITLE);
        }

        $apellido = count($partes) >= 4 ? $partes[2] : $partes[count($partes) - 1];

        return mb_convert_case($partes[0].' '.$apellido, MB_CASE_TITLE);
    }

    /**
     * @param list<Bitacora> $anotado lo que se anotó del pedido, del más viejo al más nuevo
     * @param list<Devolucion> $devoluciones
     * @param array<array-key, CargaFactura> $renglones [factura => renglón de su liquidación]
     *
     * @return DetallePedido
     */
    private static function delPedido(Pedido $pedido, array $anotado, array $devoluciones, array $renglones): array
    {
        $dia = $pedido->fecha->toDateString();
        $ultima = $pedido->facturas->last();
        $renglon = $ultima instanceof Factura ? ($renglones[$ultima->id] ?? null) : null;
        [$estado, $como] = self::estado($pedido, $ultima, $renglon);
        $valido = $pedido->validado_at !== null && $estado !== 'pendiente';

        // Cada producto en su medida (sin los regalos): lo que pide y sale hoy.
        $filas = [];
        $regalos = [];
        // [línea del pedido => su presentación]: de qué fila se devolvió.
        $porLinea = [];

        foreach ($pedido->items->sortBy('id') as $item) {
            $sigla = $item->presentacion->sigla();

            if ($item->bonificacion) {
                $regalos[] = "{$item->cantidadFacturable()} {$sigla} · {$item->producto->descripcion}";

                continue;
            }

            $porLinea[$item->id] = $item->presentacion_id;
            $filas[$item->presentacion_id] ??= self::fila($item->producto->descripcion, $sigla, $item->presentacion->unidadMedida->codigo, CambiosDeLineas::unitario($item), $item->producto_id, max(1, $item->contenido));
            $filas[$item->presentacion_id]['pide'] += $item->cantidad;
            $filas[$item->presentacion_id]['sale'] += $item->cantidadFacturable();
        }

        // Los cambios anotados por producto: el primer "antes" de la preventa es lo que pidió.
        $pidioAntes = [];
        $conDetalle = false;

        foreach ($anotado as $anotada) {
            $tipo = match ($anotada->accion) {
                AccionBitacora::Cambio   => 'Preventa',
                AccionBitacora::Valido   => 'Al validar',
                AccionBitacora::Corrigio => 'Al corregir',
                default                  => null,
            };

            if ($tipo === null || $anotada->cambios === null) {
                continue;
            }

            $conDetalle = $conDetalle || $anotada->accion !== AccionBitacora::Cambio;

            foreach ($anotada->cambios as $cambio) {
                $id = (int) $cambio['presentacion_id'];
                $filas[$id] ??= self::fila((string) $cambio['producto'], (string) $cambio['sigla'], (string) preg_replace('/\d+/', '', (string) $cambio['sigla']), (float) $cambio['unitario'], null, max(1, (int) preg_replace('/\D/', '', (string) $cambio['sigla'])));

                if ($anotada->accion === AccionBitacora::Cambio) {
                    $pidioAntes[$id] ??= (int) $cambio['antes'];
                }

                $filas[$id]['cambios'][] = [
                    'tipo'  => (int) $cambio['despues'] > (int) $cambio['antes'] ? 'sube' : 'baja',
                    'texto' => $tipo.': '.self::deA((int) $cambio['antes'], (int) $cambio['despues']),
                    'quien' => self::quien($anotada->usuario),
                    'hora'  => self::hora($anotada->created_at, $dia),
                ];
            }
        }

        foreach ($filas as $id => $fila) {
            $filas[$id]['pidio'] = $pidioAntes[$id] ?? $fila['pide'];
        }

        // Lo de antes del 2026-12-08: no se anotaba qué cambió al validar.
        if ($valido && ! $conDetalle) {
            foreach ($filas as $id => $fila) {
                if ($fila['sale'] !== $fila['pidio']) {
                    $filas[$id]['cambios'][] = [
                        'tipo'  => $fila['sale'] > $fila['pidio'] ? 'sube' : 'baja',
                        'texto' => ($pedido->corregido_at === null ? 'Al validar: ' : 'Al validar o al corregir: ').self::deA($fila['pidio'], $fila['sale']),
                        'quien' => self::quien($pedido->validador),
                        'hora'  => self::hora($pedido->validado_at, $dia),
                    ];
                }
            }
        }

        // Lo que devolvió (o le faltó), de cada devolución.
        $devolvio = 0.0;
        $lasDevoluciones = [];

        foreach ($devoluciones as $devolucion) {
            $credito = $devolucion->tipo === TipoDevolucion::Credito;
            $devolvio += $credito ? $devolucion->total : 0.0;
            $lasDevoluciones[] = $devolucion->numero.' · '.$devolucion->tipo->getLabel().' · '.lempiras($devolucion->total);

            foreach ($devolucion->items as $item) {
                $sigla = $item->presentacion->sigla();
                $contenido = max(1, $item->presentacion->contenido);
                $id = self::filaDe($filas, $item, $porLinea);
                $filas[$id] ??= self::fila($item->producto->descripcion, $sigla, $item->presentacion->unidadMedida->codigo, 0.0, $item->producto_id, $contenido);

                if ($id === $item->presentacion_id) {
                    $filas[$id]['devolvio'] += $item->cantidad;
                } else {
                    // Sueltas de una caja (u otra medida que no salió): se cuentan en unidades.
                    $filas[$id]['devolvioOtra'][] = "{$item->cantidad} {$sigla}";
                    $filas[$id]['devueltasBase'] += $item->cantidad * $contenido;
                    $filas[$id]['baseSigla'] ??= $contenido === 1 ? $sigla : 'UN';
                }

                $motivo = $item->motivoDevolucion?->etiqueta() ?? (filled($devolucion->motivo) ? mb_strtoupper((string) $devolucion->motivo) : null);
                $filas[$id]['cambios'][] = [
                    'tipo'  => 'dev',
                    'texto' => ($devolucion->falto || $item->faltante ? 'Le faltó ' : 'Devolvió ')."{$item->cantidad} {$sigla} · ".$devolucion->numero.' · '.$devolucion->tipo->getLabel().($motivo === null ? '' : ' · '.$motivo),
                    'quien' => self::quien($devolucion->usuario),
                    'hora'  => self::hora($devolucion->created_at, $dia),
                ];
            }
        }

        $entregada = in_array($estado, ['entregada', 'se_lo_llevo'], true);
        $sinEntregar = in_array($estado, ['no_entregada', 'anulado'], true);
        $lineas = [];
        $pidio = 0.0;
        $cambiados = 0;

        foreach ($filas as $fila) {
            $salio = $valido ? $fila['sale'] : null;
            // Con sueltas devueltas de una caja, lo que se entregó va en unidades.
            $mezcla = $fila['devolvioOtra'] !== [];
            $quedan = $salio === null ? 0 : max(0, ($salio - $fila['devolvio']) * $fila['contenido'] - $fila['devueltasBase']);
            $pidio += $fila['pidio'] * $fila['unitario'];
            $cambiados += collect($fila['cambios'])->contains(fn (array $cambio): bool => $cambio['tipo'] !== 'dev') ? 1 : 0;

            $lineas[] = [
                'producto'     => $fila['producto'],
                'sigla'        => $fila['sigla'],
                'codigo'       => mb_strtolower($fila['codigo']),
                'pidio'        => $fila['pidio'],
                'salio'        => $salio,
                'devolvio'     => $fila['devolvio'],
                'devolvioOtra' => $fila['devolvioOtra'],
                'entrego'      => match (true) {
                    $salio === null       => null,
                    $entregada && $mezcla => null,
                    $entregada            => max(0, $salio - $fila['devolvio']),
                    $sinEntregar          => 0,
                    default               => null,
                },
                'entregoTexto' => $entregada && $mezcla && $salio !== null ? $quedan.' '.($fila['baseSigla'] ?? 'UN') : null,
                'cambios'      => $fila['cambios'],
            ];
        }

        $vigente = $pedido->facturas->first(fn (Factura $factura): bool => ! $factura->estaAnulada());
        $salio = $valido ? round(($vigente ?? ($estado === 'no_entregada' ? $ultima : null))->total ?? $pedido->total, 2) : null;

        return [
            'id'        => $pedido->id,
            'numero'    => (string) ($pedido->numero ?? '#'.$pedido->id),
            'cliente'   => $pedido->cliente->nombre,
            'municipio' => $pedido->cliente->municipio?->nombre,
            'ruta'      => $pedido->ruta?->codigo(),
            'vendedor'  => $pedido->vendedor->name,
            'factura'   => $ultima instanceof Factura ? HojaDeCarga::corto($ultima->numero) : null,
            'estado'    => $estado,
            'como'      => $como,
            'pasos'     => self::pasos($pedido, $anotado, $renglon, $dia),
            'lineas'    => $lineas,
            'regalos'   => $regalos,
            'pidio'     => round($pidio, 2),
            'salio'     => $salio,
            'devolvio'  => round($devolvio, 2),
            'entrego'   => match (true) {
                $salio === null => null,
                $entregada      => round(max(0.0, $salio - $devolvio), 2),
                $sinEntregar    => 0.0,
                default         => null,
            },
            'cambiados'    => $cambiados,
            'devoluciones' => $lasDevoluciones,
        ];
    }

    /**
     * Cómo terminó el pedido: [clave, en palabras].
     *
     * @return array{0: string, 1: string}
     */
    private static function estado(Pedido $pedido, ?Factura $ultima, ?CargaFactura $renglon): array
    {
        return match (true) {
            $ultima !== null && $ultima->estaAnulada() && str_starts_with((string) $ultima->motivo_anulacion, AnularNoEntregado::MOTIVO) => ['no_entregada', 'No se entregó: se anuló'],
            $pedido->estado === EstadoPedido::Anulado                                                                                    => ['anulado', 'Pedido anulado'],
            $pedido->estado === EstadoPedido::Pendiente                                                                                  => ['pendiente', 'Por validar'],
            $pedido->estado === EstadoPedido::PorImprimir                                                                                => ['validado', 'Validado, sin imprimir'],
            $renglon?->estado === EntregaFactura::Entregada                                                                              => ['entregada', 'Entregada'],
            $pedido->se_lo_lleva                                                                                                         => ['se_lo_llevo', 'Se lo llevó de la bodega'],
            default                                                                                                                      => ['en_ruta', 'Impresa, sin liquidar'],
        };
    }

    /**
     * Los pasos del pedido, del más viejo al más nuevo; al final, si se
     * entregó, quién lo liquidó.
     *
     * @param list<Bitacora> $anotado
     *
     * @return list<DetallePaso>
     */
    private static function pasos(Pedido $pedido, array $anotado, ?CargaFactura $renglon, string $dia): array
    {
        $pasos = [];

        foreach ($anotado as $anotada) {
            [$que, $tono] = match ($anotada->accion) {
                AccionBitacora::Preventa     => ['Levantó la preventa', ''],
                AccionBitacora::Cambio       => ['Cambió la preventa', 'sube'],
                AccionBitacora::Anulo        => ['Anuló el pedido', 'alerta'],
                AccionBitacora::Valido       => $anotada->cambios === null ? ['Validó', ''] : ($anotada->cambios === [] ? ['Validó sin cambios', ''] : ['Validó con cambios', 'baja']),
                AccionBitacora::Corrigio     => ['Corrigió', 'baja'],
                AccionBitacora::Imprimio     => ['Imprimió la factura '.HojaDeCarga::corto(Str::before($anotada->detalle, ' · ')), 'imprime'],
                AccionBitacora::Copia        => ['Imprimió una copia', 'imprime'],
                AccionBitacora::NoSalio      => ['Volvió a imprimir (no salió)', 'imprime'],
                AccionBitacora::AnuloFactura => str_contains($anotada->detalle, AnularNoEntregado::MOTIVO) ? ['No se entregó: factura anulada', 'alerta'] : ['Anuló la factura', 'alerta'],
                AccionBitacora::Devolucion   => ['Devolución '.Str::before($anotada->detalle, ' · '), 'dev'],
                default                      => [$anotada->accion->getLabel(), $anotada->accion->tono()],
            };

            $pasos[] = [
                'que'   => $que,
                'quien' => self::quien($anotada->usuario),
                'hora'  => self::hora($anotada->created_at, $dia),
                'tono'  => $tono,
            ];
        }

        if ($renglon !== null && $renglon->estado === EntregaFactura::Entregada) {
            $pasos[] = [
                'que'   => 'Entregada',
                'quien' => self::quien($renglon->carga->liquidador),
                'hora'  => self::hora($renglon->carga->liquidada_at, $dia),
                'tono'  => 'bien',
            ];
        }

        return $pasos;
    }

    /**
     * @return array{producto: string, sigla: string, codigo: string, unitario: float, producto_id: int|null, contenido: int, pide: int, sale: int, pidio: int, devolvio: int, devolvioOtra: list<string>, devueltasBase: int, baseSigla: string|null, cambios: list<DetalleCambio>}
     */
    private static function fila(string $producto, string $sigla, string $codigo, float $unitario, ?int $productoId, int $contenido): array
    {
        return [
            'producto'      => $producto,
            'sigla'         => $sigla,
            'codigo'        => $codigo,
            'unitario'      => $unitario,
            'producto_id'   => $productoId,
            'contenido'     => $contenido,
            'pide'          => 0,
            'sale'          => 0,
            'pidio'         => 0,
            'devolvio'      => 0,
            'devolvioOtra'  => [],
            'devueltasBase' => 0,
            'baseSigla'     => null,
            'cambios'       => [],
        ];
    }

    /**
     * La fila de lo que devolvió: la de su misma medida si salió algo de
     * ella; si no, la de la línea de la que se devolvió (sueltas de una caja)
     * o la de otra medida del mismo producto que salió; si no hay, la suya.
     *
     * @param array<int, array{producto_id: int|null, sale: int}> $filas
     * @param array<int, int> $porLinea [línea del pedido => su presentación]
     */
    private static function filaDe(array $filas, DevolucionItem $item, array $porLinea): int
    {
        if (($filas[$item->presentacion_id]['sale'] ?? 0) > 0) {
            return $item->presentacion_id;
        }

        $deLaLinea = $item->pedido_item_id === null ? null : ($porLinea[$item->pedido_item_id] ?? null);

        if ($deLaLinea !== null && ($filas[$deLaLinea]['sale'] ?? 0) > 0) {
            return $deLaLinea;
        }

        foreach ($filas as $id => $fila) {
            if ($fila['producto_id'] === $item->producto_id && $fila['sale'] > 0) {
                return $id;
            }
        }

        return $item->presentacion_id;
    }

    /**
     * "3 → 5"; "agregó 4"; "quitó 2".
     */
    private static function deA(int $antes, int $despues): string
    {
        return match (true) {
            $antes === 0   => "agregó {$despues}",
            $despues === 0 => "quitó {$antes} ({$antes} → 0)",
            default        => "{$antes} → {$despues}",
        };
    }

    private static function quien(?User $usuario): string
    {
        return $usuario === null ? 'Sistema' : $usuario->name;
    }

    /**
     * "07:02 am"; si no fue el día del pedido, "09/12 07:02 am".
     */
    private static function hora(?Carbon $cuando, string $dia): string
    {
        if ($cuando === null) {
            return '—';
        }

        return $cuando->toDateString() === $dia ? $cuando->format('h:i a') : $cuando->format('d/m h:i a');
    }
}
