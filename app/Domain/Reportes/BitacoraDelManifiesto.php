<?php

declare(strict_types=1);

namespace App\Domain\Reportes;

use App\Models\Bitacora;
use App\Models\Manifiesto;
use App\Models\User;

/**
 * La bitácora de un manifiesto para su hoja (Hojas del manifiesto →
 * Bitácora, solo administración y super admin): todo lo que se hizo en él,
 * del más viejo al más nuevo y por día, con la hora, quién lo hizo, qué
 * hizo y sobre qué (pedido, factura, cliente, monto); y por persona,
 * cuántas cosas hizo y cuáles.
 *
 * Hoja: App\Http\Controllers\ManifiestoController (hoja bitacora).
 *
 * Arriba, cada pedido a detalle (DetalleDePedidos::delManifiesto): lo que
 * pidió, lo que salió, lo que se entregó y quién lo cambió. Cada anotación
 * trae lo que cambió de cada producto ("FROSTED FLAKES 600G UN: 3 → 5").
 *
 * @phpstan-import-type DetallePedido from DetalleDePedidos
 *
 * @phpstan-type BitacoraFila array{hora: string, quien: string, accion: string, tono: string, detalle: string, cambios: list<string>}
 * @phpstan-type BitacoraPersona array{quien: string, cuantas: int, que: string}
 */
final class BitacoraDelManifiesto
{
    /**
     * @return array{
     *     dias: array<string, list<BitacoraFila>>,
     *     movimientos: int,
     *     personas: list<BitacoraPersona>,
     *     desde: string|null,
     *     hasta: string|null,
     *     pedidos: list<DetallePedido>,
     * }
     */
    public static function datos(Manifiesto $manifiesto): array
    {
        $anotadas = $manifiesto->bitacora()
            ->with('usuario:id,name,codigo')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $dias = [];
        /** @var array<string, array{cuantas: int, que: array<string, int>}> $porPersona */
        $porPersona = [];

        foreach ($anotadas as $anotada) {
            $quien = self::quien($anotada->usuario);
            $accion = $anotada->accion->getLabel();
            $cuando = $anotada->created_at;
            $dia = $cuando === null ? 'Sin fecha' : mb_ucfirst($cuando->translatedFormat('l d/m/Y'));

            $dias[$dia][] = [
                'hora'    => $cuando === null ? '—' : $cuando->format('h:i a'),
                'quien'   => $quien,
                'accion'  => $accion,
                'tono'    => $anotada->accion->tono(),
                'detalle' => $anotada->detalle,
                'cambios' => self::cambios($anotada),
            ];

            $porPersona[$quien] ??= ['cuantas' => 0, 'que' => []];
            $porPersona[$quien]['cuantas']++;
            $porPersona[$quien]['que'][$accion] = ($porPersona[$quien]['que'][$accion] ?? 0) + 1;
        }

        $personas = [];

        foreach ($porPersona as $quien => $hizo) {
            arsort($hizo['que']);
            $personas[] = [
                'quien'   => (string) $quien,
                'cuantas' => $hizo['cuantas'],
                'que'     => implode(' · ', array_map(fn (string $accion, int $veces): string => "{$accion} {$veces}", array_keys($hizo['que']), $hizo['que'])),
            ];
        }

        usort($personas, fn (array $a, array $b): int => [$b['cuantas'], $a['quien']] <=> [$a['cuantas'], $b['quien']]);

        $primera = $anotadas->first(fn (Bitacora $anotada): bool => $anotada->created_at !== null);
        $ultima = $anotadas->last(fn (Bitacora $anotada): bool => $anotada->created_at !== null);

        return [
            'dias'        => $dias,
            'movimientos' => $anotadas->count(),
            'personas'    => $personas,
            'desde'       => $primera?->created_at?->format('d/m h:i a'),
            'hasta'       => $ultima?->created_at?->format('d/m h:i a'),
            'pedidos'     => DetalleDePedidos::delManifiesto($manifiesto),
        ];
    }

    /**
     * Lo que cambió de cada producto: "FROSTED FLAKES 600G UN: 3 → 5".
     *
     * @return list<string>
     */
    private static function cambios(Bitacora $anotada): array
    {
        return array_map(
            fn (array $cambio): string => trim($cambio['producto'].' '.$cambio['sigla']).': '.$cambio['antes'].' → '.$cambio['despues'],
            $anotada->cambios ?? [],
        );
    }

    /**
     * "HO46 · MARLON …"; sin usuario (lo anotó el sistema o ya no existe), "Sistema".
     */
    private static function quien(?User $usuario): string
    {
        if ($usuario === null) {
            return 'Sistema';
        }

        return filled($usuario->codigo) ? $usuario->codigo.' · '.$usuario->name : $usuario->name;
    }
}
