<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Models\Bodega;
use App\Models\Cai;
use App\Models\DatosFiscales;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

/**
 * Carga los datos fiscales y el CAI que autorizó el SAR (2026-12-17: las
 * solicitudes SAR-927 de alianza y de hosana, pasadas a
 * database/seeders/data/fiscal/*.json):
 *
 *  - los datos del obligado tributario que van en la factura (razón social,
 *    nombre comercial, RTN, domicilio, teléfono y correo);
 *  - el CAI con su fecha límite y, por establecimiento y punto de emisión,
 *    el rango de cada documento que emite el sistema: la factura (01) y la
 *    nota de crédito (06). La nota de débito (07) y la guía de remisión (08)
 *    vienen en la solicitud pero el sistema no las emite: no se cargan;
 *  - a qué bodegas sirve cada establecimiento: "todas" (global, comparten el
 *    correlativo) o los códigos de las bodegas. Con "bodegas": null queda
 *    pendiente y no se carga (2026-12-17: por ahora solo Santa Rosa de
 *    Copán; Ocotepeque y Santa Bárbara, después);
 *  - los CAI de prueba de un documento se apagan cuando todas las bodegas
 *    activas ya tienen un CAI del SAR de ese documento. Mientras alguna no lo
 *    tenga, siguen (para que esa bodega no se quede sin facturar) y se avisa.
 *
 * Lo que ya está (mismo CAI, establecimiento, punto y documento) no se toca:
 * se puede volver a correr. Lo corre `facturacion:datos-sar`.
 *
 * @phpstan-type DocumentoSar array{establecimiento: string, punto_emision: string, tipo: string, desde: int, hasta: int, bodegas: list<Bodega>}
 * @phpstan-type PlanSar array{fiscales: array{razon_social: string, nombre_comercial: string, rtn: string, direccion: string, telefono: string, correo: string}, cai: string, fecha_limite: Carbon, crear: list<DocumentoSar>, ya: list<DocumentoSar>, pendientes: list<string>, apagar: list<Cai>, sinCai: array<string, list<string>>, otros: list<Cai>}
 */
final class DatosDelSar
{
    /** Los documentos que emite el sistema. */
    public const DOCUMENTOS = [Cai::FACTURA => 'Factura', Cai::NOTA_CREDITO => 'Nota de crédito'];

    /**
     * Qué se haría con ese archivo, sin cambiar nada.
     *
     * @return PlanSar
     *
     * @throws ReglaNegocioException
     */
    public static function revisar(string $ruta): array
    {
        $datos = self::leer($ruta);
        $f = is_array($datos['datos_fiscales'] ?? null) ? $datos['datos_fiscales'] : [];
        $fiscales = [
            'razon_social'     => self::texto($f, 'razon_social'),
            'nombre_comercial' => self::texto($f, 'nombre_comercial'),
            'rtn'              => self::texto($f, 'rtn'),
            'direccion'        => self::texto($f, 'direccion'),
            'telefono'         => self::texto($f, 'telefono'),
            'correo'           => self::texto($f, 'correo'),
        ];

        if ($fiscales['razon_social'] === '' || $fiscales['direccion'] === '') {
            throw new ReglaNegocioException('Faltan la razón social o el domicilio en los datos fiscales.');
        }

        if (preg_match('/^\d{14}$/', $fiscales['rtn']) !== 1) {
            throw new ReglaNegocioException("El RTN «{$fiscales['rtn']}» no tiene 14 dígitos.");
        }

        $cai = mb_strtoupper(self::texto($datos, 'cai'));

        if (preg_match(Cai::FORMATO, $cai) !== 1) {
            throw new ReglaNegocioException("El CAI «{$cai}» no tiene el formato del SAR (XXXXXX-XXXXXX-XXXXXX-XXXXXX-XXXXXX-XX).");
        }

        try {
            $fecha = Carbon::createFromFormat('Y-m-d', self::texto($datos, 'fecha_limite'));
        } catch (Throwable) {
            $fecha = null;
        }

        if (! $fecha instanceof Carbon) {
            throw new ReglaNegocioException('La fecha límite de emisión va como AAAA-MM-DD.');
        }

        $fechaLimite = $fecha->startOfDay();

        if ($fechaLimite->lt(today())) {
            throw new ReglaNegocioException('La fecha límite de emisión ya pasó: '.$fechaLimite->format('d/m/Y').'.');
        }

        $crear = [];
        $ya = [];
        $pendientes = [];

        foreach (is_array($datos['establecimientos'] ?? null) ? $datos['establecimientos'] : [] as $e) {
            $e = is_array($e) ? $e : [];
            $establecimiento = self::texto($e, 'establecimiento');
            $punto = self::texto($e, 'punto_emision');

            if (preg_match('/^\d{3}$/', $establecimiento) !== 1 || preg_match('/^\d{3}$/', $punto) !== 1) {
                throw new ReglaNegocioException('El establecimiento y el punto de emisión van con 3 dígitos (000, 001).');
            }

            if (($e['bodegas'] ?? null) === null) {
                $pendientes[] = "{$establecimiento}-{$punto}";

                continue;
            }

            $bodegas = self::bodegas($e['bodegas'], $establecimiento);

            foreach (is_array($e['documentos'] ?? null) ? $e['documentos'] : [] as $tipo => $rango) {
                $tipo = (string) $tipo;

                if (! array_key_exists($tipo, self::DOCUMENTOS)) {
                    throw new ReglaNegocioException("El documento {$tipo} no lo emite el sistema: solo factura (01) y nota de crédito (06).");
                }

                [$desde, $hasta] = is_array($rango) ? array_values($rango) + [0, 0] : [0, 0];
                $desde = is_numeric($desde) ? (int) $desde : 0;
                $hasta = is_numeric($hasta) ? (int) $hasta : 0;

                if ($desde < 1 || $hasta < $desde || $hasta > Cai::CORRELATIVO_MAXIMO) {
                    throw new ReglaNegocioException("El rango de {$establecimiento}-{$punto}-{$tipo} no está bien: del {$desde} al {$hasta}.");
                }

                $documento = ['establecimiento' => $establecimiento, 'punto_emision' => $punto, 'tipo' => $tipo, 'desde' => $desde, 'hasta' => $hasta, 'bodegas' => $bodegas];
                $existe = Cai::query()->where('cai', $cai)->where('establecimiento', $establecimiento)->where('punto_emision', $punto)->where('tipo_documento', $tipo)->exists();

                if ($existe) {
                    $ya[] = $documento;

                    continue;
                }

                $choca = Cai::query()
                    ->where('establecimiento', $establecimiento)
                    ->where('punto_emision', $punto)
                    ->where('tipo_documento', $tipo)
                    ->where('rango_desde', '<=', $hasta)
                    ->where('rango_hasta', '>=', $desde)
                    ->first();

                if ($choca !== null) {
                    throw new ReglaNegocioException("El rango de {$establecimiento}-{$punto}-{$tipo} choca con el CAI {$choca->cai} ({$choca->numero($choca->rango_desde)} al {$choca->numero($choca->rango_hasta)}).");
                }

                $crear[] = $documento;
            }
        }

        if ($crear === [] && $ya === []) {
            throw new ReglaNegocioException('El archivo no trae ningún rango de factura o nota de crédito para cargar.');
        }

        $otros = array_values(Cai::query()->with('bodegas')->where('activo', true)->where('cai', '!=', $cai)->whereNotIn('cai', Cai::DE_PRUEBA)->orderBy('id')->get()->all());
        $apagar = [];
        $sinCai = [];

        foreach (array_keys(self::DOCUMENTOS) as $tipo) {
            $faltan = self::sinCai($tipo, [...$crear, ...$ya], $otros);

            if ($faltan === []) {
                array_push($apagar, ...Cai::query()->whereIn('cai', Cai::DE_PRUEBA)->where('tipo_documento', $tipo)->where('activo', true)->orderBy('id')->get()->all());
            } else {
                $sinCai[$tipo] = $faltan;
            }
        }

        return ['fiscales' => $fiscales, 'cai' => $cai, 'fecha_limite' => $fechaLimite, 'crear' => $crear, 'ya' => $ya, 'pendientes' => $pendientes, 'apagar' => $apagar, 'sinCai' => $sinCai, 'otros' => $otros];
    }

    /**
     * Las bodegas activas que se quedarían sin un CAI del SAR de ese
     * documento (ni propio ni global).
     *
     * @param list<DocumentoSar> $documentos los de este archivo
     * @param list<Cai> $otros los demás CAI del SAR activos
     *
     * @return list<string>
     */
    private static function sinCai(string $tipo, array $documentos, array $otros): array
    {
        $global = false;
        $cubiertas = [];

        foreach ($documentos as $d) {
            if ($d['tipo'] === $tipo) {
                $global = $global || $d['bodegas'] === [];
                array_push($cubiertas, ...array_map(fn (Bodega $b): int => $b->id, $d['bodegas']));
            }
        }

        foreach ($otros as $cai) {
            if ($cai->tipo_documento === $tipo && $cai->fecha_limite->gte(today())) {
                $global = $global || $cai->bodegas->isEmpty();
                array_push($cubiertas, ...array_map(intval(...), $cai->bodegas->pluck('id')->all()));
            }
        }

        if ($global) {
            return [];
        }

        return array_values(array_map(strval(...), Bodega::query()->where('activa', true)->whereNotIn('id', $cubiertas)->orderBy('nombre')->pluck('nombre')->all()));
    }

    /**
     * Hace lo revisado, todo o nada.
     *
     * @param PlanSar $plan
     *
     * @return array{creados: int, apagados: int}
     */
    public static function aplicar(array $plan): array
    {
        return DB::transaction(function () use ($plan): array {
            DatosFiscales::actual()->update($plan['fiscales']);

            foreach ($plan['crear'] as $d) {
                $cai = Cai::query()->create([
                    'cai'             => $plan['cai'],
                    'establecimiento' => $d['establecimiento'],
                    'punto_emision'   => $d['punto_emision'],
                    'tipo_documento'  => $d['tipo'],
                    'rango_desde'     => $d['desde'],
                    'rango_hasta'     => $d['hasta'],
                    'fecha_limite'    => $plan['fecha_limite'],
                    'activo'          => true,
                    'notas'           => 'SAR-927 · '.self::DOCUMENTOS[$d['tipo']],
                ]);
                $cai->bodegas()->sync(array_map(fn (Bodega $b): int => $b->id, $d['bodegas']));
            }

            foreach ($plan['apagar'] as $prueba) {
                $prueba->update(['activo' => false]);
            }

            return ['creados' => count($plan['crear']), 'apagados' => count($plan['apagar'])];
        });
    }

    /**
     * Para enseñarlo: "000-001-01-01555001 al 000-001-01-01615000".
     *
     * @param DocumentoSar $documento
     */
    public static function rango(string $cai, array $documento): string
    {
        $modelo = new Cai(['cai' => $cai, 'establecimiento' => $documento['establecimiento'], 'punto_emision' => $documento['punto_emision'], 'tipo_documento' => $documento['tipo']]);

        return $modelo->numero($documento['desde']).' al '.$modelo->numero($documento['hasta']);
    }

    /**
     * @return array<mixed>
     *
     * @throws ReglaNegocioException
     */
    private static function leer(string $ruta): array
    {
        if (! is_file($ruta)) {
            throw new ReglaNegocioException("No existe el archivo {$ruta}.");
        }

        try {
            $datos = json_decode((string) file_get_contents($ruta), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ReglaNegocioException('El archivo no es un JSON válido.');
        }

        return is_array($datos) ? $datos : [];
    }

    /**
     * "todas" = global (sin bodegas); si no, los códigos de las bodegas.
     *
     * @return list<Bodega>
     *
     * @throws ReglaNegocioException
     */
    private static function bodegas(mixed $valor, string $establecimiento): array
    {
        if ($valor === 'todas') {
            return [];
        }

        if (! is_array($valor) || $valor === []) {
            throw new ReglaNegocioException("Falta decir qué bodegas usan el establecimiento {$establecimiento}: \"todas\" o los códigos de las bodegas.");
        }

        $bodegas = [];

        foreach ($valor as $codigo) {
            $codigo = mb_strtoupper(is_string($codigo) ? trim($codigo) : '');
            $bodega = Bodega::query()->where('codigo', $codigo)->first();

            if ($bodega === null) {
                throw new ReglaNegocioException("No existe la bodega {$codigo} (establecimiento {$establecimiento}).");
            }

            $bodegas[] = $bodega;
        }

        return $bodegas;
    }

    /**
     * @param array<mixed> $datos
     */
    private static function texto(array $datos, string $clave): string
    {
        $valor = $datos[$clave] ?? null;

        return is_scalar($valor) ? trim((string) $valor) : '';
    }
}
