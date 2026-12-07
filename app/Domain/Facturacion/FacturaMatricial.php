<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Domain\Creditos\CuentaDelCliente;
use App\Models\DatosFiscales;
use App\Models\Pedido;
use App\Models\Ruta;
use App\Support\NumeroALetras;
use Illuminate\Support\Str;

/**
 * La factura en texto para la matricial (Epson LX-350), como el Formato
 * Hosana de Distribuidora Hozana: se manda como ESC/P directo a la
 * impresora con QZ Tray (letra de la impresora: nítida, oscura y rápida) y
 * cada forma termina con un salto de página, así la auto tear-off corta en
 * la perforación y no se pierde papel.
 *
 * El mismo texto sale en la pantalla (paginas()) y en la impresora
 * (escp()): lo que se ve es lo que sale. Va en ASCII (sin tildes ni eñes)
 * para que salga igual en cualquier LX-350, sin importar su tabla de
 * caracteres.
 *
 * Si la factura no cabe en una forma, el encabezado completo va solo en la
 * primera; las demás llevan una línea con la factura y "Pagina X de Y" y
 * los títulos de la tabla, y los totales y las firmas van en la última.
 * Un producto (con sus notas) nunca queda partido entre dos formas.
 *
 * Ajustes en config/escp.php.
 */
final class FacturaMatricial
{
    private const ESC = "\x1B";

    private const FF = "\x0C";

    /** Lo menos que le queda a la descripción aunque las otras columnas crezcan. */
    private const DESCRIPCION_MINIMA = 16;

    private readonly int $ancho;

    private readonly int $caben;

    public function __construct(private readonly DatosFiscales $fiscales, private readonly bool $firmado = true)
    {
        $this->ancho = max(60, (int) config('escp.chars_per_line', 92));
        $this->caben = max(20, (int) config('escp.page_length_lines', 44) - max(0, (int) config('escp.bottom_margin_lines', 2)));
    }

    /**
     * Las formas de la factura (o del pedido sin factura), cada una con sus líneas.
     *
     * @return list<list<string>>
     */
    public function paginas(Pedido $pedido): array
    {
        $factura = $pedido->factura;
        $encabezado = $this->encabezado($pedido);
        ['titulos' => $titulos, 'renglones' => $renglones] = $this->tabla($pedido);
        $pie = $this->pie($pedido);

        $todo = count($encabezado) + count($titulos) + self::cuantas($renglones) + count($pie);

        if ($todo <= $this->caben) {
            return [[...$encabezado, ...$titulos, ...array_merge(...$renglones), ...$pie]];
        }

        // Qué productos van en cada forma; la primera lleva el encabezado con "Pagina 1 de N"
        // a la derecha de la línea de la factura (o en una línea aparte si no cabe).
        $dondeVaLaPagina = $this->lineaDelDocumento($encabezado, 'Pagina 99 de 99');
        $hojas = [];
        $hoja = [];
        $espacio = $this->caben - count($encabezado) - ($dondeVaLaPagina === null ? 1 : 0) - count($titulos);

        foreach ($renglones as $renglon) {
            if ($hoja !== [] && self::cuantas($hoja) + count($renglon) > $espacio) {
                $hojas[] = $hoja;
                $hoja = [];
                $espacio = $this->caben - 1 - count($titulos);
            }

            $hoja[] = $renglon;
        }

        $hojas[] = $hoja;

        // Si los totales no caben debajo del último producto, van solos en otra forma.
        if (self::cuantas($hoja) + count($pie) > $espacio) {
            $hojas[] = [];
        }

        $total = count($hojas);
        $documento = $factura !== null ? "Factura: {$factura->numero}" : 'Pedido: '.$pedido->numero;
        $paginas = [];

        foreach ($hojas as $i => $productos) {
            $numero = 'Pagina '.($i + 1).' de '.$total;

            if ($i > 0) {
                $lineas = $this->ladoALado("{$documento}  (continuacion)", $numero);
            } elseif ($dondeVaLaPagina === null) {
                $lineas = [...$encabezado, ...$this->ladoALado('', $numero)];
            } else {
                $lineas = $encabezado;
                $lineas[$dondeVaLaPagina] = $this->ladoALado(rtrim($lineas[$dondeVaLaPagina]), $numero)[0];
                $lineas = array_values($lineas);
            }

            if ($productos !== []) {
                $lineas = [...$lineas, ...$titulos, ...array_merge(...$productos)];
            }

            if ($i === $total - 1) {
                $lineas = [...$lineas, ...$pie];
            }

            $paginas[] = $lineas;
        }

        return $paginas;
    }

    /**
     * Lo que se manda a la impresora: el arranque (letra, paso, interlineado,
     * largo de la forma, margen) y cada forma con su salto de página.
     *
     * @param list<list<string>> $paginas
     */
    public function escp(array $paginas): string
    {
        $bytes = $this->arranque();

        foreach ($paginas as $lineas) {
            foreach ($lineas as $linea) {
                $bytes .= $linea."\r\n";
            }

            $bytes .= self::FF;
        }

        return $bytes.self::ESC.'@';
    }

    /**
     * Para la hoja en pantalla: la letra y el renglón que dan el mismo
     * tamaño que la impresora (Courier a 10 pt mide 1/12 de pulgada: 12 cpi)
     * y el margen izquierdo en columnas.
     *
     * @return array{letra: string, renglon: string, margen: int}
     */
    public function medidas(): array
    {
        return [
            'letra' => match (config('escp.pitch', '12cpi')) {
                '10cpi'     => '12pt',
                'condensed' => '7pt',
                default     => '10pt',
            },
            'renglon' => config('escp.line_spacing', '8lpi') === '6lpi' ? '12pt' : '9pt',
            'margen'  => max(0, (int) config('escp.left_margin', 4)),
        ];
    }

    /**
     * El texto en ASCII imprimible: sin tildes ni eñes ("PEÑA" → "PENA").
     */
    public static function ascii(string $texto): string
    {
        $texto = strtr($texto, ['N°' => 'No.', 'Nº' => 'No.', '°' => 'o', 'º' => 'o', 'ª' => 'a', '·' => '-', '¿' => '', '¡' => '']);

        return (string) preg_replace('/[^\x20-\x7E]/', '', Str::ascii($texto));
    }

    private function arranque(): string
    {
        $s = self::ESC.'@';
        $s .= self::ESC.'x'.(config('escp.quality', 'lq') === 'draft' ? "\x00" : "\x01");
        $s .= self::ESC.'k'.chr(max(0, min(255, (int) config('escp.font', 0))));

        $s .= match (config('escp.pitch', '12cpi')) {
            '10cpi'     => self::ESC.'P',
            'condensed' => self::ESC.'P'."\x0F",
            default     => self::ESC.'M',
        };

        if ((bool) config('escp.emphasized', true)) {
            $s .= self::ESC.'E';
        }

        if ((bool) config('escp.double_strike', true)) {
            $s .= self::ESC.'G';
        }

        $s .= config('escp.line_spacing', '8lpi') === '6lpi' ? self::ESC.'2' : self::ESC.'0';
        $s .= self::ESC.'C'.chr(max(1, min(127, (int) config('escp.page_length_lines', 44))));

        $margen = max(0, min(255, (int) config('escp.left_margin', 4)));

        if ($margen > 0) {
            $s .= self::ESC.'l'.chr($margen);
        }

        return $s;
    }

    /**
     * El emisor, la factura y el cliente.
     *
     * @return list<string>
     */
    private function encabezado(Pedido $pedido): array
    {
        $f = $this->fiscales;
        $factura = $pedido->factura;
        $razon = $f->razon_social ?: $f->nombreParaMostrar();
        $comercial = filled($f->nombre_comercial) && $f->nombre_comercial !== $razon ? $f->nombre_comercial : null;

        $bodega = $pedido->bodega;
        $municipio = $bodega->municipio !== null && ! str_contains(mb_strtoupper($bodega->nombre), mb_strtoupper($bodega->municipio->nombre)) ? $bodega->municipio->etiqueta() : null;
        $establecimiento = self::juntar([$bodega->nombre, $bodega->direccion, $municipio], ', ');

        $lineas = [
            ...$this->centrado($razon),
            ...$this->centrado(self::juntar([$comercial, filled($f->rtn) ? 'RTN: '.$f->rtn : null])),
            ...$this->centrado(self::juntar([$f->direccion, filled($f->telefono) ? 'Tel: '.$f->telefono : null, filled($f->correo) ? 'Correo: '.$f->correo : null])),
            ...$this->centrado('Establecimiento: '.$establecimiento),
        ];

        $cliente = $pedido->cliente;
        $total = $factura->total ?? $pedido->total;
        $receptor = $factura !== null ? Receptor::deFactura($factura) : Receptor::para($cliente, (float) $total);

        if ($factura !== null) {
            $sello = match (true) {
                ! $factura->exists => 'VISTA PREVIA',
                ! $this->firmado   => 'COPIA - SIN VALOR FISCAL',
                default            => '',
            };

            $lineas = [
                ...$lineas,
                ...$this->ladoALado("CAI: {$factura->cai}   Fecha limite de emision: ".$factura->fecha_limite->format('d/m/Y'), 'FACTURA'),
                ...$this->renglon("Rango autorizado: del {$factura->rango_desde} al {$factura->rango_hasta}"),
                ...$this->ladoALado(
                    "Factura: {$factura->numero}".($factura->exists ? '' : ' (se confirma al imprimir)').'   Fecha: '.$factura->fecha_emision->format('d/m/Y h:i A'),
                    $sello,
                ),
            ];
        } else {
            $lineas = [
                ...$lineas,
                ...$this->ladoALado($pedido->estado->getLabel().' - '.($pedido->estaValidado() ? 'sin factura todavia' : 'vista previa'), 'PEDIDO'),
                ...$this->ladoALado("Pedido: {$pedido->numero}   Fecha: ".$pedido->fecha->format('d/m/Y'), 'SIN VALOR FISCAL'),
            ];
        }

        $lineas = [...$lineas, ...$this->renglon('Cliente: '.$receptor->nombre.'   RTN: '.($receptor->documento ?? '-').'   Tel: '.($cliente->telefono ?: '-'))];

        if ($receptor->entregarA !== null) {
            $lineas = [...$lineas, ...$this->renglon('Entregar a: '.$receptor->entregarA)];
        }

        $direccion = self::juntar([$cliente->direccion, $cliente->municipio?->nombre, $cliente->municipio?->departamento->nombre], ', ');
        $lineas = [...$lineas, ...$this->renglon('Direccion: '.$direccion)];

        $aCredito = $factura !== null ? $factura->a_credito : $pedido->a_credito;
        $vence = $factura !== null ? $factura->vence_el : ($aCredito ? CuentaDelCliente::venceEl() : null);
        $pago = $aCredito ? 'CREDITO '.CuentaDelCliente::PLAZO.' DIAS'.($vence !== null ? ', vence '.$vence->format('d/m/Y') : '') : 'CONTADO';
        $ruta = $pedido->ruta ?? Ruta::delPedido($pedido);

        $lineas = [...$lineas, ...$this->renglon(self::juntar([
            'Ruta: '.($ruta?->codigo() ?? 'SIN RUTA'),
            'Pago: '.$pago,
            'Vendedor: '.($pedido->vendedor->codigo ?: $pedido->vendedor->name),
            $factura !== null ? "Pedido: {$pedido->numero} del ".$pedido->fecha->format('d/m/Y') : null,
        ]))];

        if ($pedido->fuera_de_ruta) {
            $lineas = [...$lineas, ...$this->renglon('Fuera de ruta: '.$pedido->motivo_fuera_ruta)];
        }

        $anulada = $factura?->reemplazaA;

        if ($anulada !== null) {
            $lineas = [...$lineas, ...$this->renglon("Sustituye a la factura No. {$anulada->numero}, ANULADA el ".$anulada->anulada_at?->format('d/m/Y').'. Retire esa hoja al cliente y marquela ANULADA.')];
        }

        if ($factura !== null) {
            $lineas = [...$lineas, ...$this->exonerado()];
        }

        return $lineas;
    }

    /**
     * Los espacios del adquiriente exonerado, con raya hasta llenar el renglón.
     *
     * @return list<string>
     */
    private function exonerado(): array
    {
        $etiquetas = ['O.C. Exenta:', 'Const. Reg. Exon.:', 'Reg. SAG:'];
        $fijo = mb_strlen('Adquiriente Exonerado:') + array_sum(array_map(mb_strlen(...), $etiquetas)) + 8;
        $raya = str_repeat('_', max(3, intdiv($this->ancho - $fijo, 3)));

        return $this->renglon('Adquiriente Exonerado: '.implode('  ', array_map(fn (string $etiqueta): string => "{$etiqueta} {$raya}", $etiquetas)));
    }

    /**
     * Los títulos de la tabla y cada producto con sus líneas (la
     * descripción que no cabe y las notas siguen debajo). Las columnas
     * toman el ancho de lo más largo de esta factura y la descripción el
     * resto; la de descuento solo va si alguno lleva.
     *
     * @return array{titulos: list<string>, renglones: list<list<string>>}
     */
    private function tabla(Pedido $pedido): array
    {
        $filas = [];
        $notas = [];
        $conDescuento = false;

        foreach (RenglonFactura::delPedido($pedido, $pedido->estaValidado()) as $renglon) {
            $filas[] = [
                'cj'          => self::ascii($renglon->bulto() ?? ''),
                'un'          => self::ascii($renglon->suelto() ?? ''),
                'codigo'      => self::ascii($renglon->producto()->codigo),
                'descripcion' => self::ascii(self::limpio($renglon->producto()->descripcion)),
                'precio'      => number_format($renglon->precioUnidad(), 2),
                'descuento'   => number_format($renglon->descuento(), 2),
                'isv'         => number_format($renglon->isv(), 2),
                'total'       => number_format($renglon->total(), 2),
                'letra'       => $renglon->gravado() ? 'G' : 'E',
            ];
            $notas[] = array_map(fn (string $nota): string => self::ascii(self::limpio($nota)), $renglon->notas());
            $conDescuento = $conDescuento || $renglon->descuento() != 0.0;
        }

        $columnas = ['cj' => 'Bulto', 'un' => 'Unid.', 'codigo' => 'Codigo', 'precio' => 'P.Unit', 'descuento' => 'Desc.', 'isv' => 'ISV', 'total' => 'Total', 'letra' => ''];

        if (! $conDescuento) {
            unset($columnas['descuento']);
        }

        $anchos = [];

        foreach ($columnas as $clave => $titulo) {
            $ancho = max(in_array($clave, ['cj', 'un'], true) ? 3 : 1, strlen($titulo));

            foreach ($filas as $fila) {
                $ancho = max($ancho, strlen($fila[$clave]));
            }

            $anchos[$clave] = $ancho;
        }

        // Antes de la descripción: Bulto, Unid. y código, cada uno con su espacio; después, el resto.
        $antes = $anchos['cj'] + $anchos['un'] + $anchos['codigo'] + 3;
        $despues = (int) array_sum($anchos) - $anchos['cj'] - $anchos['un'] - $anchos['codigo'] + count($columnas) - 3;
        $descripcion = max(self::DESCRIPCION_MINIMA, $this->ancho - $antes - $despues);
        $sangria = str_repeat(' ', $antes);
        $renglones = [];

        foreach ($filas as $i => $celdas) {
            $partes = self::partir($celdas['descripcion'], $descripcion);
            $lineas = [$this->fila(['descripcion' => array_shift($partes) ?? ''] + $celdas, $anchos, $descripcion)];

            foreach ($partes as $parte) {
                $lineas[] = $sangria.$parte;
            }

            foreach ($notas[$i] as $nota) {
                foreach (self::partir($nota, max(self::DESCRIPCION_MINIMA, $this->ancho - $antes - 2)) as $parte) {
                    $lineas[] = $sangria.'  '.$parte;
                }
            }

            $renglones[] = $lineas;
        }

        $raya = str_repeat('-', $this->ancho);

        return [
            'titulos'   => [$raya, $this->fila(['descripcion' => 'Descripcion'] + $columnas, $anchos, $descripcion), $raya],
            'renglones' => $renglones,
        ];
    }

    /**
     * Una fila de la tabla: las cantidades, el código y la descripción a la
     * izquierda; los montos a la derecha.
     *
     * @param array<string, string> $celdas
     * @param array<string, int> $anchos las columnas que van, sin la descripción
     */
    private function fila(array $celdas, array $anchos, int $descripcion): string
    {
        $partes = [];

        foreach ($anchos as $clave => $ancho) {
            $partes[] = match ($clave) {
                'cj', 'un', 'letra' => str_pad($celdas[$clave] ?? '', $ancho),
                'codigo'            => str_pad($celdas['codigo'] ?? '', $ancho).' '.str_pad($celdas['descripcion'] ?? '', $descripcion),
                default             => str_pad($celdas[$clave] ?? '', $ancho, ' ', STR_PAD_LEFT),
            };
        }

        return substr(rtrim(implode(' ', $partes)), 0, $this->ancho);
    }

    /**
     * Fin del detalle, importes (a la derecha, con las leyendas a la
     * izquierda: gravado o exento y las medidas que salen, "CJ = caja,
     * SQ = saco, UN = unidad"), el total en letras y las firmas.
     *
     * @return list<string>
     */
    private function pie(Pedido $pedido): array
    {
        $factura = $pedido->factura;

        [$exento, $gravado] = $factura !== null
            ? [$factura->importe_exento, $factura->importe_gravado]
            : EmitirFactura::importes($pedido);
        $descuento = $factura->descuento ?? $pedido->descuento;
        $isv = $factura->isv ?? $pedido->isv;
        $total = $factura->total ?? $pedido->total;

        $importes = [
            ['Importe Exonerado:', 0.0],
            ['Importe Exento:', $exento],
            ['Importe Gravado 15%:', $gravado],
            ['Importe Gravado 18%:', 0.0],
            ['Sub Total:', $exento + $gravado + $descuento],
            ['Descuento:', $descuento],
            ['I.S.V. 15%:', $isv],
            ['I.S.V. 18%:', 0.0],
            ['TOTAL:', $total],
        ];

        $etiqueta = 0;
        $montos = [];

        foreach ($importes as [$texto, $valor]) {
            $etiqueta = max($etiqueta, strlen($texto) + 1);
            $montos[] = 'L. '.number_format($valor, 2);
        }

        $monto = max(array_map(strlen(...), $montos));
        $bloque = $etiqueta + $monto;
        $izquierda = max(self::DESCRIPCION_MINIMA, $this->ancho - $bloque - 2);

        $leyendas = [];

        if (filled($pedido->notas)) {
            $leyendas[] = 'Observaciones: '.self::limpio($pedido->notas);
        }

        $leyendas[] = 'G = gravado 15%, E = exento';
        $medidas = RenglonFactura::leyenda(RenglonFactura::delPedido($pedido, $pedido->estaValidado()));

        if ($medidas !== '') {
            $leyendas[] = $medidas;
        }

        if ($factura !== null) {
            $leyendas[] = $this->fiscales->leyenda ?: 'La Factura Es Un Derecho, Exijala';
            $leyendas[] = 'Original: Cliente - Copia: Emisor';
        } elseif (! $pedido->estaValidado()) {
            $leyendas[] = 'Pedido pendiente: cantidades pedidas y precios de hoy; bodega confirma al validar.';
        }

        $izquierdas = [];

        foreach ($leyendas as $leyenda) {
            array_push($izquierdas, ...self::partir(self::ascii($leyenda), $izquierda));
        }

        $fin = $factura !== null ? ' Fin del Detalle de la Factura ' : ' Fin del Detalle del Pedido ';
        $lado = intdiv($this->ancho - strlen($fin), 2);
        $lineas = [str_repeat('-', $lado).$fin.str_repeat('-', $this->ancho - $lado - strlen($fin))];

        foreach ($importes as $i => [$texto]) {
            $derecha = str_pad($texto, $etiqueta).str_pad($montos[$i], $monto, ' ', STR_PAD_LEFT);
            $lineas[] = str_pad($izquierdas[$i] ?? '', $this->ancho - $bloque).$derecha;
        }

        foreach (array_slice($izquierdas, count($importes)) as $resto) {
            $lineas[] = $resto;
        }

        $tercio = intdiv($this->ancho, 3);
        $firmas = ['Nombre Completo', 'No. Identificacion', 'Firma de Recibido'];

        return [
            ...$lineas,
            ...$this->renglon('SON: '.NumeroALetras::lempiras($total)),
            '',
            '',
            rtrim(implode('', array_map(fn (): string => str_pad(str_repeat('_', $tercio - 6), $tercio, ' ', STR_PAD_BOTH), $firmas))),
            rtrim(implode('', array_map(fn (string $firma): string => str_pad($firma, $tercio, ' ', STR_PAD_BOTH), $firmas))),
        ];
    }

    /**
     * La línea de la factura (o del pedido) si le cabe $numero a la derecha.
     *
     * @param list<string> $encabezado
     */
    private function lineaDelDocumento(array $encabezado, string $numero): ?int
    {
        foreach ($encabezado as $i => $linea) {
            if (str_starts_with($linea, 'Factura: ') || str_starts_with($linea, 'Pedido: ')) {
                return strlen(rtrim($linea)) + 2 + strlen($numero) <= $this->ancho ? $i : null;
            }
        }

        return null;
    }

    /**
     * Centrado; si no cabe, en varias líneas centradas.
     *
     * @return list<string>
     */
    private function centrado(string $texto): array
    {
        $texto = self::ascii($texto);

        if ($texto === '') {
            return [];
        }

        return array_map(
            fn (string $parte): string => str_repeat(' ', intdiv($this->ancho - strlen($parte), 2)).$parte,
            strlen($texto) <= $this->ancho ? [$texto] : self::partir($texto, $this->ancho),
        );
    }

    /**
     * $izquierda pegado a la izquierda y $derecha a la derecha; si no caben
     * juntos, $derecha va en su propia línea.
     *
     * @return list<string>
     */
    private function ladoALado(string $izquierda, string $derecha): array
    {
        $izquierda = self::ascii($izquierda);
        $derecha = self::ascii($derecha);
        $espacio = $this->ancho - strlen($izquierda) - strlen($derecha);

        if ($espacio >= 2 || $derecha === '') {
            return $this->renglon($derecha === '' ? $izquierda : $izquierda.str_repeat(' ', $espacio).$derecha);
        }

        return [...$this->renglon($izquierda), str_pad($derecha, $this->ancho, ' ', STR_PAD_LEFT)];
    }

    /**
     * La línea tal cual si cabe; si no, partida por palabras (nunca se
     * recorta: RTN, ruta o el total en letras tienen que salir completos).
     *
     * @return list<string>
     */
    private function renglon(string $texto): array
    {
        $texto = self::ascii($texto);

        return strlen($texto) <= $this->ancho ? [$texto] : self::partir($texto, $this->ancho);
    }

    /**
     * Por palabras, en líneas de hasta $ancho (una palabra más larga se corta).
     *
     * @return list<string>
     */
    private static function partir(string $texto, int $ancho): array
    {
        $lineas = [];
        $linea = '';

        foreach (preg_split('/\s+/', trim($texto)) ?: [] as $palabra) {
            while (strlen($palabra) > $ancho) {
                if ($linea !== '') {
                    $lineas[] = $linea;
                    $linea = '';
                }

                $lineas[] = substr($palabra, 0, $ancho);
                $palabra = substr($palabra, $ancho);
            }

            if ($linea === '') {
                $linea = $palabra;
            } elseif (strlen($linea) + 1 + strlen($palabra) <= $ancho) {
                $linea .= ' '.$palabra;
            } else {
                $lineas[] = $linea;
                $linea = $palabra;
            }
        }

        if ($linea !== '' || $lineas === []) {
            $lineas[] = $linea;
        }

        return $lineas;
    }

    /**
     * @param list<string|null> $partes
     */
    private static function juntar(array $partes, string $entre = '   '): string
    {
        return implode($entre, array_filter(array_map(self::limpio(...), $partes), fn (string $parte): bool => $parte !== ''));
    }

    private static function limpio(?string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $texto));
    }

    /**
     * @param list<list<string>> $bloques
     */
    private static function cuantas(array $bloques): int
    {
        return array_sum(array_map(count(...), $bloques));
    }
}
