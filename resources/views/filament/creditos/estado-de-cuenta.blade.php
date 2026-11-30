{{--
    Estado de cuenta de un cliente (modal de Cuentas por cobrar): arriba lo
    vendido a crédito, lo devuelto, lo abonado y lo que debe; luego cada
    factura a crédito con lo abonado a ella (de la más vieja a la más nueva)
    y cuándo vence, y abajo los abonos (los anulados, tachados, con el
    motivo). Administración puede anular un abono (CuentasPorCobrar::anularAbonoAction).
    Datos: $cliente, $e = App\Domain\Creditos\CuentaDelCliente::estado(), $puedeAnular.
--}}
@php
    /** @var array<string, mixed> $e */
    $facturas = $e['facturas'];
    $abonos = $e['abonos'];
@endphp

<style>
    .ec { --ec-tenue: var(--gray-500); --ec-borde: var(--gray-200); display: grid; grid-template-columns: minmax(0, 1fr); gap: 1.1rem; }
    .dark .ec { --ec-tenue: var(--gray-400); --ec-borde: rgb(255 255 255 / 0.1); }
    .ec-cifras { display: grid; gap: 0.6rem; grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr)); }
    .ec-cifra { padding: 0.65rem 0.8rem; border-radius: 0.6rem; border: 1px solid var(--ec-borde); }
    .ec-cifra span { display: block; font-size: 0.68rem; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--ec-tenue); }
    .ec-cifra b { display: block; margin-top: 0.15rem; font-size: 1.05rem; font-variant-numeric: tabular-nums; }
    .ec-cifra.debe b { color: var(--warning-600); }
    .ec-cifra.pagado b { color: var(--success-600); }
    .ec h3 { margin: 0 0 0.4rem; font-size: 0.8rem; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; color: var(--ec-tenue); }
    .ec-tabla { overflow-x: auto; border: 1px solid var(--ec-borde); border-radius: 0.6rem; }
    .ec table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
    .ec th { padding: 0.5rem 0.7rem; text-align: left; font-size: 0.7rem; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; color: var(--ec-tenue); background: color-mix(in oklab, var(--gray-400) 8%, transparent); white-space: nowrap; }
    .ec td { padding: 0.5rem 0.7rem; border-top: 1px solid var(--ec-borde); vertical-align: top; }
    .ec .n { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .ec .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 0.78rem; white-space: nowrap; }
    .ec small { display: block; color: var(--ec-tenue); font-size: 0.75rem; }
    .ec-estado { display: inline-block; padding: 0.05rem 0.45rem; border-radius: 0.35rem; font-size: 0.72rem; font-weight: 700; white-space: nowrap; }
    .ec-estado.pagada { color: var(--success-700); background: color-mix(in oklab, var(--success-500) 14%, transparent); }
    .ec-estado.vence { color: var(--warning-700); background: color-mix(in oklab, var(--warning-500) 16%, transparent); }
    .ec-estado.vencida { color: var(--danger-700); background: color-mix(in oklab, var(--danger-500) 14%, transparent); }
    .ec tr.anulado td { color: var(--ec-tenue); }
    .ec tr.anulado td.monto { text-decoration: line-through; }
    .ec-vacio { padding: 1rem; text-align: center; color: var(--ec-tenue); }
    .ec-anular { padding: 0; border: 0; background: none; cursor: pointer; font-size: 0.78rem; font-weight: 600; color: var(--danger-600); }
    .ec-anular:hover { text-decoration: underline; }
</style>

<div class="ec">
    <div class="ec-cifras">
        <div class="ec-cifra"><span>Vendido a crédito</span><b>{{ lempiras($e['credito']) }}</b></div>
        <div class="ec-cifra"><span>Devuelto</span><b>{{ lempiras($e['devuelto']) }}</b></div>
        <div class="ec-cifra"><span>Abonado</span><b>{{ lempiras($e['abonado']) }}</b></div>
        <div @class(['ec-cifra', 'debe' => $e['saldo'] > 0.005, 'pagado' => $e['saldo'] <= 0.005])>
            <span>Debe</span>
            <b>{{ $e['saldo'] > 0.005 ? lempiras($e['saldo']) : 'Nada' }}</b>
        </div>
    </div>

    <section>
        <h3>Facturas a crédito</h3>
        <div class="ec-tabla">
            @if ($facturas === [])
                <div class="ec-vacio">No tiene facturas a crédito.</div>
            @else
                <table>
                    <thead>
                        <tr>
                            <th>Factura</th>
                            <th>Vence</th>
                            <th class="n">Total</th>
                            <th class="n">Devuelto</th>
                            <th class="n">Abonado</th>
                            <th class="n">Debe</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($facturas as $f)
                            <tr>
                                <td><span class="mono">{{ $f['numero'] }}</span><small>del {{ $f['fecha'] }}</small></td>
                                <td>{{ $f['vence'] ?? '—' }}</td>
                                <td class="n">{{ number_format($f['total'], 2) }}</td>
                                <td class="n">{{ $f['devuelto'] > 0 ? number_format($f['devuelto'], 2) : '—' }}</td>
                                <td class="n">{{ $f['abonado'] > 0 ? number_format($f['abonado'], 2) : '—' }}</td>
                                <td class="n"><b>{{ $f['saldo'] > 0.005 ? number_format($f['saldo'], 2) : '—' }}</b></td>
                                <td>
                                    @if ($f['saldo'] <= 0.005)
                                        <span class="ec-estado pagada">Pagada</span>
                                    @elseif ($f['diasVencida'] > 0)
                                        <span class="ec-estado vencida">Vencida {{ $f['diasVencida'] === 1 ? '1 día' : $f['diasVencida'].' días' }}</span>
                                    @else
                                        <span class="ec-estado vence">Por pagar</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </section>

    <section>
        <h3>Abonos</h3>
        <div class="ec-tabla">
            @if ($abonos === [])
                <div class="ec-vacio">Todavía no ha abonado.</div>
            @else
                <table>
                    <thead>
                        <tr>
                            <th>Abono</th>
                            <th>Cómo pagó</th>
                            <th class="n">Monto</th>
                            <th>Anotó</th>
                            @if ($puedeAnular)
                                <th></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($abonos as $abono)
                            <tr @class(['anulado' => $abono->estaAnulado()])>
                                <td><span class="mono">{{ $abono->numero }}</span><small>{{ $abono->fecha->format('d/m/Y') }}</small></td>
                                <td>
                                    {{ $abono->forma->getLabel() }}
                                    @if (filled($abono->banco) || filled($abono->referencia))
                                        <small>{{ collect([$abono->banco, $abono->referencia])->filter()->implode(' · ') }}</small>
                                    @endif
                                    @if (filled($abono->nota))
                                        <small>{{ $abono->nota }}</small>
                                    @endif
                                    @if ($abono->estaAnulado())
                                        <small>Anulado{{ $abono->anulador ? ' por '.$abono->anulador->name : '' }} el {{ $abono->anulado_at?->format('d/m/Y') }}: {{ $abono->motivo_anulacion }}</small>
                                    @endif
                                </td>
                                <td class="n monto"><b>{{ number_format($abono->monto, 2) }}</b></td>
                                <td>{{ $abono->usuario?->name ?? '—' }}</td>
                                @if ($puedeAnular)
                                    <td class="n">
                                        @unless ($abono->estaAnulado())
                                            <button type="button" class="ec-anular" wire:click="mountAction('anularAbono', { abono: {{ $abono->id }} })">Anular</button>
                                        @endunless
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </section>
</div>
