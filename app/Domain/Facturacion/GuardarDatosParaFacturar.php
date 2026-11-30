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
 * (Receptor).
 */
final class GuardarDatosParaFacturar
{
    /**
     * @param array{con?: mixed, rtn?: mixed, identidad?: mixed, propietario?: mixed} $datos con: 'rtn' o 'dni' (sin escoger, el DNI)
     */
    public function ejecutar(Cliente $cliente, array $datos): Cliente
    {
        // Sin escoger: el DNI, salvo que solo haya puesto el RTN.
        $con = $datos['con'] ?? (filled($datos['rtn'] ?? null) && blank($datos['identidad'] ?? null) ? 'rtn' : 'dni');
        $propietario = trim(is_string($datos['propietario'] ?? null) ? $datos['propietario'] : '');

        if ($con === 'rtn') {
            $rtn = preg_replace('/\D+/', '', is_string($datos['rtn'] ?? null) ? $datos['rtn'] : '') ?? '';

            if (! preg_match(RTN::REGEX, $rtn)) {
                throw new ReglaNegocioException('El RTN lleva '.RTN::LONGITUD.' dígitos, sin guiones.');
            }

            $cliente->rtn = $rtn;
        } elseif ($con === 'dni') {
            $identidad = preg_replace('/\D+/', '', is_string($datos['identidad'] ?? null) ? $datos['identidad'] : '') ?? '';

            if (! preg_match(Receptor::REGEX_IDENTIDAD, $identidad)) {
                throw new ReglaNegocioException('El DNI lleva '.Receptor::LARGO_IDENTIDAD.' dígitos, sin guiones.');
            }

            if ($propietario === '') {
                throw new ReglaNegocioException('Con el DNI va el nombre del cliente (nombres y apellidos).');
            }

            $cliente->identidad = $identidad;
        } else {
            throw new ReglaNegocioException('Escoja si el cliente da RTN o DNI.');
        }

        if ($propietario !== '') {
            $cliente->propietario = mb_substr($propietario, 0, 120);
        }

        $cliente->save();

        return $cliente;
    }
}
