<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * Por qué faltó o sobró dinero al liquidar un manifiesto (L 1.00 o más; los
 * centavos se liquidan sin motivo, App\Domain\Cargas\CuentaCarga::REDONDEO).
 * Queda en la liquidación (cargas.motivo_diferencia), con la explicación en
 * la nota, y en la bitácora del manifiesto.
 */
enum MotivoDiferencia: string implements HasDescription, HasLabel
{
    // Cuando falta.
    case ClienteDebe = 'cliente_debe';
    case Vuelto = 'vuelto';
    case Billete = 'billete';
    case GastoRuta = 'gasto_ruta';

    // Cuando sobra.
    case Abono = 'abono';
    case PagoDeMas = 'pago_de_mas';
    case OtroDia = 'otro_dia';

    // Las dos.
    case Otro = 'otro';

    public function getLabel(): string
    {
        return match ($this) {
            self::ClienteDebe => 'Un cliente quedó debiendo',
            self::Vuelto      => 'Error al dar el vuelto',
            self::Billete     => 'Billete falso o dañado',
            self::GastoRuta   => 'Gasto en la ruta',
            self::Abono       => 'Un cliente pagó algo que debía',
            self::PagoDeMas   => 'Le pagaron de más',
            self::OtroDia     => 'Dinero de otro día',
            self::Otro        => 'Otro motivo',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::ClienteDebe => 'No pagó todo: se le cobra en la próxima visita.',
            self::Vuelto      => 'Se le dio cambio de más a un cliente.',
            self::Billete     => 'No se pudo recibir como pago.',
            self::GastoRuta   => 'Combustible, peaje o reparación, con su recibo.',
            self::Abono       => 'Abono a una cuenta de antes.',
            self::PagoDeMas   => 'Se le devuelve en la próxima visita.',
            self::OtroDia     => 'Cobro de otra ruta o de otro manifiesto.',
            self::Otro        => 'Cuéntelo en la explicación.',
        };
    }

    /**
     * Si sirve para esa diferencia: los de faltante cuando falta (negativa),
     * los de sobrante cuando sobra; "Otro motivo", para las dos.
     */
    public function sirvePara(float $diferencia): bool
    {
        return match ($this) {
            self::ClienteDebe, self::Vuelto, self::Billete, self::GastoRuta => $diferencia < 0,
            self::Abono, self::PagoDeMas, self::OtroDia                     => $diferencia > 0,
            self::Otro                                                      => true,
        };
    }

    /**
     * Los que se ofrecen para esa diferencia: [valor => nombre].
     *
     * @return array<string, string>
     */
    public static function opciones(float $diferencia): array
    {
        $opciones = [];

        foreach (self::cases() as $motivo) {
            if ($motivo->sirvePara($diferencia)) {
                $opciones[$motivo->value] = $motivo->getLabel();
            }
        }

        return $opciones;
    }

    /**
     * Lo que dice debajo de cada uno: [valor => descripción].
     *
     * @return array<string, string>
     */
    public static function descripciones(float $diferencia): array
    {
        $descripciones = [];

        foreach (self::cases() as $motivo) {
            if ($motivo->sirvePara($diferencia)) {
                $descripciones[$motivo->value] = $motivo->getDescription();
            }
        }

        return $descripciones;
    }
}
