<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Models\Cliente;
use App\Models\Factura;

/**
 * A quién va la factura (Reglamento del Régimen de Facturación, Acuerdo
 * 481-2017, art. 11):
 *
 *  - Cliente con RTN: siempre a nombre del negocio (la razón social) con
 *    su RTN.
 *  - Sin RTN y de hasta L 10,000: a CONSUMIDOR FINAL.
 *  - Sin RTN y de más de L 10,000: a nombre del cliente (nombres y
 *    apellidos de la persona) con su DNI en el espacio del RTN. Sin esos
 *    datos no se valida ni se imprime (ValidarDespacho, ImprimirFacturas).
 *
 * La que no va al negocio con su RTN lleva además "Entregar a": el negocio
 * y el nombre del cliente (sin el código), para saber a quién se le entrega
 * aunque salga a consumidor final. Con RTN no hace falta: ya dice a quién.
 *
 * Los datos se le piden al cliente una vez y quedan guardados en él
 * (clientes.rtn, o identidad y propietario): el pedido los pide al escoger
 * un cliente que no los tiene. Si no da ninguno, sus facturas de hasta
 * L 10,000 salen a consumidor final, entregar al negocio.
 */
final readonly class Receptor
{
    /**
     * Hasta cuánto (incluido) la factura sin RTN puede salir a consumidor
     * final. El SAR lo puede cambiar por acuerdo de carácter general.
     */
    public const CONSUMIDOR_FINAL_HASTA = 10_000.0;

    public const CONSUMIDOR_FINAL = 'CONSUMIDOR FINAL';

    public const LARGO_IDENTIDAD = 13;

    public const REGEX_IDENTIDAD = '/^\d{13}$/';

    /**
     * @param string $nombre lo que va en "Cliente:" de la factura
     * @param string|null $documento lo que va en el espacio del RTN: el RTN o "DNI 0401-1990-01234"
     * @param string|null $entregarA el negocio y el nombre del cliente; null con RTN (ya dice a quién)
     */
    public function __construct(
        public string $nombre,
        public ?string $documento,
        public bool $consumidorFinal,
        public ?string $entregarA,
    ) {}

    /**
     * Cómo saldría hoy la factura de $total para el cliente.
     */
    public static function para(Cliente $cliente, float $total): self
    {
        if (filled($cliente->rtn)) {
            return new self($cliente->nombre, $cliente->rtn, false, null);
        }

        $entregarA = self::entregarA($cliente->nombre, $cliente->propietario);

        if (! self::pasaDelTope($total)) {
            return new self(self::CONSUMIDOR_FINAL, null, true, $entregarA);
        }

        return new self(
            filled($cliente->propietario) ? (string) $cliente->propietario : $cliente->nombre,
            filled($cliente->identidad) ? self::dni((string) $cliente->identidad) : null,
            false,
            $entregarA,
        );
    }

    /**
     * Como salió la factura (lo que se guardó al emitirla). Las de antes de
     * estos datos salen igual que antes: el negocio y su RTN, si tenía.
     */
    public static function deFactura(Factura $factura): self
    {
        if (filled($factura->cliente_rtn)) {
            return new self($factura->cliente_nombre, $factura->cliente_rtn, false, null);
        }

        $entregarA = self::entregarA($factura->cliente_nombre, $factura->cliente_propietario);

        if ($factura->consumidor_final) {
            return new self(self::CONSUMIDOR_FINAL, null, true, $entregarA);
        }

        if (filled($factura->cliente_identidad)) {
            return new self(
                filled($factura->cliente_propietario) ? (string) $factura->cliente_propietario : $factura->cliente_nombre,
                self::dni((string) $factura->cliente_identidad),
                false,
                $entregarA,
            );
        }

        return new self($factura->cliente_nombre, null, false, $entregarA);
    }

    /**
     * Lo que se guarda en la factura al emitirla.
     *
     * @return array{cliente_nombre: string, cliente_rtn: string|null, cliente_propietario: string|null, cliente_identidad: string|null, consumidor_final: bool}
     */
    public static function datosDeFactura(Cliente $cliente, float $total): array
    {
        return [
            'cliente_nombre'      => $cliente->nombre,
            'cliente_rtn'         => filled($cliente->rtn) ? $cliente->rtn : null,
            'cliente_propietario' => filled($cliente->propietario) ? $cliente->propietario : null,
            'cliente_identidad'   => filled($cliente->identidad) ? $cliente->identidad : null,
            'consumidor_final'    => self::para($cliente, $total)->consumidorFinal,
        ];
    }

    /**
     * Si tiene con qué facturarle cualquier monto: el RTN, o el DNI con el
     * nombre del cliente. Al que no, el pedido se los pide.
     */
    public static function tieneDatos(Cliente $cliente): bool
    {
        return filled($cliente->rtn) || (filled($cliente->identidad) && filled($cliente->propietario));
    }

    /**
     * Por qué no se le puede facturar $total (null si sí se puede): pasa de
     * L 10,000 y no tiene RTN ni DNI con su nombre.
     */
    public static function falta(Cliente $cliente, float $total): ?string
    {
        if (! self::pasaDelTope($total) || self::tieneDatos($cliente)) {
            return null;
        }

        return 'la factura es de '.lempiras($total).': pasa de '.lempiras(self::CONSUMIDOR_FINAL_HASTA)
            .' y el cliente '.$cliente->nombre.' no tiene RTN ni DNI con su nombre. Pídaselos y póngalos en Clientes';
    }

    /**
     * @param string|null $pedido el número del pedido, para el mensaje
     */
    public static function asegurar(Cliente $cliente, float $total, ?string $pedido = null): void
    {
        $falta = self::falta($cliente, $total);

        if ($falta !== null) {
            throw new ReglaNegocioException(($pedido !== null ? "Pedido {$pedido}: " : 'No se puede facturar: ').$falta.'.');
        }
    }

    public static function pasaDelTope(float $total): bool
    {
        return round($total, 2) > self::CONSUMIDOR_FINAL_HASTA;
    }

    /**
     * "DNI 0401-1990-01234": el tipo y el número del documento, como va en el espacio del RTN.
     */
    public static function dni(string $numero): string
    {
        return 'DNI '.self::formatoIdentidad($numero);
    }

    public static function formatoIdentidad(string $numero): string
    {
        if (! preg_match(self::REGEX_IDENTIDAD, $numero)) {
            return $numero;
        }

        return substr($numero, 0, 4).'-'.substr($numero, 4, 4).'-'.substr($numero, 8);
    }

    /**
     * "ABARROTERÍA BELÉN · JOSÉ PEÑA", o solo el negocio si no hay nombre del cliente.
     */
    private static function entregarA(string $negocio, ?string $persona): string
    {
        return collect([$negocio, $persona])
            ->filter(fn (?string $parte): bool => filled($parte))
            ->implode(' · ');
    }
}
