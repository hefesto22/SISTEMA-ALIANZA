<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\ValueObjects\RTN;
use App\Models\Cliente;

/**
 * Guarda en el cliente el RTN, o el DNI con el nombre del cliente, que el
 * vendedor le pidió al tomar el pedido (PedidoForm, "Datos para facturar").
 * Se piden una vez: de ahí en adelante sus facturas salen con ellos
 * (Receptor). Si solo da su nombre, se guarda el nombre (va en "Entregar
 * a"); el DNI no va sin el nombre.
 */
final class GuardarDatosParaFacturar
{
    /**
     * @param array{rtn?: mixed, identidad?: mixed, propietario?: mixed} $datos el RTN o el DNI (o los dos); con el DNI solo, el nombre del cliente
     */
    public function ejecutar(Cliente $cliente, array $datos): Cliente
    {
        $rtn = self::digitos($datos['rtn'] ?? null);
        $identidad = self::digitos($datos['identidad'] ?? null);
        $propietario = trim(is_string($datos['propietario'] ?? null) ? $datos['propietario'] : '');

        if ($rtn === '' && $identidad === '' && $propietario === '') {
            throw new ReglaNegocioException('Ponga el RTN o el DNI del cliente.');
        }

        if ($rtn !== '' && ! preg_match(RTN::REGEX, $rtn)) {
            throw new ReglaNegocioException('El RTN lleva '.RTN::LONGITUD.' dígitos, sin guiones.');
        }

        if ($identidad !== '' && ! preg_match(Receptor::REGEX_IDENTIDAD, $identidad)) {
            throw new ReglaNegocioException('El DNI lleva '.Receptor::LARGO_IDENTIDAD.' dígitos, sin guiones.');
        }

        if ($identidad !== '' && $rtn === '' && $propietario === '') {
            throw new ReglaNegocioException('Con el DNI va el nombre del cliente (nombres y apellidos).');
        }

        if ($rtn !== '') {
            $cliente->rtn = $rtn;
        }

        if ($identidad !== '') {
            $cliente->identidad = $identidad;
        }

        if ($propietario !== '') {
            $cliente->propietario = mb_substr($propietario, 0, 120);
        }

        $cliente->save();

        return $cliente;
    }

    private static function digitos(mixed $valor): string
    {
        return preg_replace('/\D+/', '', is_string($valor) ? $valor : '') ?? '';
    }
}
