<?php

declare(strict_types=1);

namespace App\Filament\Resources\FacturasJaremar\Pages;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Jaremar\FacturarServicio;
use App\Domain\Jaremar\ServicioJaremar;
use App\Filament\Resources\FacturasJaremar\FacturaJaremarResource;
use App\Filament\Support\Acceso;
use App\Models\FacturaServicio;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * Nueva factura a Jaremar (diseño aprobado el 2026-12-30): se escribe la
 * "Venta para pago" de cada sede, en el orden de la hoja que manda Jaremar;
 * el subtotal, el ISV y el cobro salen solos (ServicioJaremar). Con el
 * total de la hoja dice si cuadra. "Ver factura" enseña la hoja y de ahí se
 * factura y se imprime.
 */
class CreateFacturaJaremar extends Page
{
    protected static string $resource = FacturaJaremarResource::class;

    protected string $view = 'filament.facturas-jaremar.nueva';

    /** "2026-11" */
    public string $mes = '';

    /** @var array<string, string> [código de la sede => venta para pago] */
    public array $ventas = [];

    /** @var array<string, string> [código de la sede => por ciento] */
    public array $tarifas = [];

    /** El "Total Pago" que dice la hoja, para comparar. */
    public string $hoja = '';

    #[Locked]
    public bool $facturada = false;

    public static function canAccess(array $parameters = []): bool
    {
        return FacturaJaremarResource::canCreate();
    }

    public function mount(): void
    {
        $this->mes = ServicioJaremar::mesQueToca()->format('Y-m');
        $this->ventas = array_map(fn (): string => '', ServicioJaremar::SEDES);
        $this->tarifas = array_map(fn (float $tarifa): string => (string) $tarifa, ServicioJaremar::tarifas());
    }

    public function getTitle(): string
    {
        return 'Nueva factura a Jaremar';
    }

    public function getSubheading(): string
    {
        return 'Escriba la venta de cada sede como viene en la hoja. Lo demás se calcula solo.';
    }

    /**
     * Cada sede con lo que le toca, y los totales.
     *
     * @return array{sedes: array<string, array{sede: string, subtotal: float, isv: float, total: float}>, venta: float, subtotal: float, isv: float, total: float}
     */
    public function cuentas(): array
    {
        $sedes = [];
        $venta = $subtotal = $isv = 0.0;

        foreach (ServicioJaremar::SEDES as $codigo => $sede) {
            $c = ServicioJaremar::calcular(ServicioJaremar::numero($this->ventas[$codigo] ?? null), ServicioJaremar::numero($this->tarifas[$codigo] ?? null));
            $sedes[$codigo] = ['sede' => $sede, 'subtotal' => $c['subtotal'], 'isv' => $c['isv'], 'total' => $c['total']];
            $venta += $c['venta'];
            $subtotal += $c['subtotal'];
            $isv += $c['isv'];
        }

        return ['sedes' => $sedes, 'venta' => round($venta, 2), 'subtotal' => round($subtotal, 2), 'isv' => round($isv, 2), 'total' => round($subtotal + $isv, 2)];
    }

    /**
     * Lo que dice al lado del total de la hoja.
     *
     * @return array{texto: string, clase: 'nada'|'si'|'no'}
     */
    public function cuadre(float $total): array
    {
        $hoja = ServicioJaremar::numero($this->hoja);

        if ($hoja <= 0) {
            return ['texto' => 'Escríbalo para comparar', 'clase' => 'nada'];
        }

        $diferencia = round(abs($total - $hoja), 2);

        return match (true) {
            $diferencia === 0.0                    => ['texto' => 'Cuadra', 'clase' => 'si'],
            ServicioJaremar::cuadra($total, $hoja) => ['texto' => 'Cuadra · '.lempiras($diferencia).' de redondeo', 'clase' => 'si'],
            default                                => ['texto' => 'No cuadra: '.lempiras($diferencia).' de diferencia', 'clase' => 'no'],
        };
    }

    /**
     * La que ya tiene ese mes.
     */
    public function yaFacturada(): ?FacturaServicio
    {
        $mes = ServicioJaremar::mes($this->mes);

        return $mes === null ? null : FacturarServicio::delMes($mes);
    }

    /**
     * "Ver factura": la hoja como va a salir y, de ahí, Facturar e imprimir.
     */
    public function facturarAction(): Action
    {
        return Action::make('facturar')
            ->label('Ver factura')
            ->size('lg')
            ->disabled(fn (): bool => $this->facturada)
            ->modalIcon(Heroicon::OutlinedPrinter)
            ->modalHeading(fn (): string => 'Factura a Jaremar · '.(ServicioJaremar::meses()[$this->mes] ?? ''))
            ->modalDescription(function (): string {
                $cuadre = $this->cuadre($this->cuentas()['total']);

                return $cuadre['clase'] === 'no'
                    ? 'Ojo, con la hoja de Jaremar no cuadra: '.str_replace('No cuadra: ', '', $cuadre['texto']).'. Revise las ventas antes de facturar.'
                    : 'Así va a salir. El número del CAI se toma al facturar.';
            })
            ->modalWidth(Width::FiveExtraLarge)
            ->mountUsing(function (Action $action): void {
                if ($this->borrador() === null) {
                    $action->cancel();
                }
            })
            ->modalContent(function (): ?View {
                $borrador = $this->borrador(avisar: false);

                return $borrador === null ? null : FacturaJaremarResource::hoja($borrador);
            })
            ->modalSubmitActionLabel('Facturar e imprimir')
            ->modalCancelActionLabel('Corregir datos')
            ->action(function (): void {
                $usuario = Acceso::usuario() ?? abort(403);
                abort_unless(FacturaJaremarResource::canCreate(), 403);
                $mes = ServicioJaremar::mes($this->mes);

                if ($mes === null) {
                    return;
                }

                try {
                    $factura = app(FacturarServicio::class)->emitir($mes, $this->ventas, $this->tarifas, $usuario);
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title('No se facturó')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                $this->facturada = true;
                FacturaJaremarResource::imprimir($this, $factura);
            });
    }

    /**
     * Cuando ya se mandó a la impresora, al listado.
     */
    #[On('hoja-impresa')]
    public function alListado(): void
    {
        if ($this->facturada) {
            $this->redirect(FacturaJaremarResource::getUrl());
        }
    }

    private function borrador(bool $avisar = true): ?FacturaServicio
    {
        $mes = ServicioJaremar::mes($this->mes);

        try {
            return $mes === null ? null : FacturarServicio::borrador($mes, $this->ventas, $this->tarifas);
        } catch (ReglaNegocioException $e) {
            if ($avisar) {
                Notification::make()->title('Todavía no se puede facturar')->body($e->getMessage())->warning()->send();
            }

            return null;
        }
    }
}
