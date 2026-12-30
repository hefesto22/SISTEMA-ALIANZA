<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Domain\Creditos\CuentaDelCliente;
use App\Models\Bodega;
use App\Models\DatosFiscales;
use App\Models\Factura;
use App\Models\FacturaServicio;
use App\Models\Pedido;
use App\Models\Ruta;
use App\Models\UnidadMedida;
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
 * El encabezado va por partes (el negocio, la factura y el cliente, con
 * una raya entre ellas) y los importes alineados por el punto, con una raya
 * encima del TOTAL.
 *
 * Si la factura no cabe en una forma, el encabezado completo va solo en la
 * primera ("Pagina 1 de N" a la derecha del rango); las demás empiezan con
 * una línea con la factura, el cliente y la página, y los títulos de la
 * tabla. Todas menos la última terminan con "Continua en la pagina N"; los
 * totales y las firmas van en la última. Un producto (con sus notas) nunca
 * queda partido entre dos formas.
 *
 * La factura de servicios a Jaremar (FacturaServicio, 2026-12-30), que no
 * sale de un pedido, va con el mismo formato: un renglón por sede y, en
 * lugar de la ruta y el pedido, solo el vendedor.
 *
 * Ajustes en config/escp.php.
 */
final class FacturaMatricial
{
    private const ESC = "\x1B";

    private const FF = "\x0C";

    /** Quita la letra comprimida (condensed), por si la impresora la trae puesta de fábrica. */
    private const DC2 = "\x12";

    /** Lo menos que le queda a la descripción aunque las otras columnas crezcan. */
    private const DESCRIPCION_MINIMA = 16;

    /** Donde empiezan los datos del cliente: "Direccion:  BO. LA CRUZ…". */
    private const ETIQUETA = 12;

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
    public function paginas(Pedido|FacturaServicio $documento): array
    {
        ['titulos' => $titulos, 'renglones' => $renglones] = $documento instanceof Pedido ? $this->tabla($documento) : $this->tablaDeServicio($documento);
        $pie = $this->pie($documento);
        $encabezado = $this->encabezado($documento);

        if (count($encabezado) + count($titulos) + self::cuantas($renglones) + count($pie) <= $this->caben) {
            return [[...$encabezado, ...$titulos, ...array_merge(...$renglones), ...$pie]];
        }

        // Qué productos van en cada forma. La primera lleva el encabezado con "Pagina 1 de N"
        // (se mide con el número más largo) y las que siguen, una línea con la factura y el
        // cliente; todas menos la última terminan con "Continua en la pagina N".
        $hojas = [];
        $hoja = [];
        $espacio = $this->caben - count($this->encabezado($documento, 'Pagina 99 de 99')) - count($titulos) - 1;

        foreach ($renglones as $renglon) {
            if ($hoja !== [] && self::cuantas($hoja) + count($renglon) > $espacio) {
                $hojas[] = $hoja;
                $hoja = [];
                $espacio = $this->caben - 1 - count($titulos) - 1;
            }

            $hoja[] = $renglon;
        }

        $hojas[] = $hoja;

        // La última no lleva "Continua…": si los totales no caben debajo del último producto, van solos en otra forma.
        if (self::cuantas($hoja) + count($pie) > $espacio + 1) {
            $hojas[] = [];
        }

        $total = count($hojas);
        $paginas = [];

        foreach ($hojas as $i => $productos) {
            $numero = 'Pagina '.($i + 1).' de '.$total;
            $lineas = $i === 0 ? $this->encabezado($documento, $numero) : [$this->continuacion($documento, $numero)];

            if ($productos !== []) {
                $lineas = [...$lineas, ...$titulos, ...array_merge(...$productos)];
            }

            $paginas[] = $i === $total - 1
                ? [...$lineas, ...$pie]
                : [...$lineas, ...$this->divisor('Continua en la pagina '.($i + 2), '-')];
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
            'margen'  => max(0, (int) config('escp.left_margin', 1)),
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

        // ESC @ deja lo que la impresora tenga de fábrica: si ahí está la
        // letra comprimida, ESC M no la quita y sale a 20 cpi (pequeña, en
        // la mitad de la hoja). Por eso se quita aparte (DC2), y el doble
        // ancho (ESC W 0).
        $s .= match (config('escp.pitch', '12cpi')) {
            '10cpi'     => self::ESC.'P'.self::DC2,
            'condensed' => self::ESC.'P'."\x0F",
            default     => self::ESC.'M'.self::DC2,
        };
        $s .= self::ESC.'W'."\x00";

        if ((bool) config('escp.emphasized', true)) {
            $s .= self::ESC.'E';
        }

        if ((bool) config('escp.double_strike', true)) {
            $s .= self::ESC.'G';
        }

        $s .= config('escp.line_spacing', '8lpi') === '6lpi' ? self::ESC.'2' : self::ESC.'0';
        $s .= self::ESC.'C'.chr(max(1, min(127, (int) config('escp.page_length_lines', 44))));

        $margen = max(0, min(255, (int) config('escp.left_margin', 1)));

        if ($margen > 0) {
            $s .= self::ESC.'l'.chr($margen);
        }

        return $s;
    }

    /**
     * El emisor, la factura y el cliente, por partes:
     *  - el negocio: el nombre, la dirección (en líneas parejas, cortada en
     *    una coma), RTN, teléfono y correo, y una raya con el establecimiento;
     *  - la factura: número y fecha, CAI y su fecha límite, el rango (a su
     *    derecha el sello y $pagina, "Pagina 1 de 3");
     *  - tras la raya "Cliente", a quién va, con los datos en una columna:
     *    cliente (RTN y teléfono a la derecha), entregar a, dirección y ruta,
     *    vendedor y pedido (el pago a la derecha).
     *
     * @return list<string>
     */
    private function encabezado(Pedido|FacturaServicio $documento, string $pagina = ''): array
    {
        return $documento instanceof Pedido ? $this->encabezadoDePedido($documento, $pagina) : $this->encabezadoDeServicio($documento, $pagina);
    }

    /**
     * El negocio: el nombre, la dirección, RTN, teléfono y correo, y la raya con el establecimiento.
     *
     * @return list<string>
     */
    private function emisor(Bodega $bodega): array
    {
        $f = $this->fiscales;
        $razon = $f->razon_social ?: $f->nombreParaMostrar();
        $comercial = filled($f->nombre_comercial) && $f->nombre_comercial !== $razon ? $f->nombre_comercial : null;

        $municipio = $bodega->municipio !== null && ! str_contains(mb_strtoupper($bodega->nombre), mb_strtoupper($bodega->municipio->nombre)) ? $bodega->municipio->etiqueta() : null;
        $establecimiento = self::juntar([$bodega->nombre, $bodega->direccion, $municipio], ', ');

        return [
            ...$this->centrado($razon),
            ...$this->centrado(self::limpio($f->direccion), parejo: true),
            ...$this->centrado(self::juntar([$comercial, filled($f->rtn) ? 'RTN: '.$f->rtn : null, filled($f->telefono) ? 'Tel: '.$f->telefono : null, filled($f->correo) ? 'Correo: '.$f->correo : null]), parejo: true),
            ...$this->divisor('Establecimiento: '.$establecimiento, '='),
        ];
    }

    /**
     * La factura: número y fecha, CAI y su fecha límite, y el rango con el sello y la página a su derecha.
     *
     * @return list<string>
     */
    private function autorizacion(Factura|FacturaServicio $factura, string $pagina): array
    {
        $sello = match (true) {
            ! $factura->exists      => 'VISTA PREVIA',
            $factura->estaAnulada() => 'ANULADA',
            ! $this->firmado        => 'COPIA - SIN VALOR FISCAL',
            default                 => '',
        };

        return [
            ...$this->ladoALado("FACTURA No. {$factura->numero}".($factura->exists ? '' : ' (se confirma al imprimir)'), 'Fecha: '.$factura->fecha_emision->format('d/m/Y h:i A')),
            ...$this->ladoALado("CAI: {$factura->cai}", 'Fecha limite de emision: '.$factura->fecha_limite->format('d/m/Y')),
            ...$this->ladoALado("Rango autorizado: {$factura->rango_desde} al {$factura->rango_hasta}", self::juntar([$sello, $pagina], ' - ')),
        ];
    }

    /**
     * Si sustituye a una anulada: cuál, y qué hacer con esa hoja.
     *
     * @return list<string>
     */
    private function sustituye(Factura|FacturaServicio|null $anulada): array
    {
        return $anulada === null ? [] : $this->renglon("Sustituye a la factura No. {$anulada->numero}, ANULADA el ".$anulada->anulada_at?->format('d/m/Y').'. Retire esa hoja al cliente y marquela ANULADA.');
    }

    /**
     * El de la factura a Jaremar: como el de las demás, sin ruta ni pedido.
     *
     * @return list<string>
     */
    private function encabezadoDeServicio(FacturaServicio $factura, string $pagina): array
    {
        return [
            ...$this->emisor($factura->bodega),
            ...$this->autorizacion($factura, $pagina),
            ...$this->divisor('Cliente', '-'),
            ...$this->ladoALado(str_pad('Cliente:', self::ETIQUETA).self::limpio($factura->cliente_nombre), 'RTN: '.$factura->cliente_rtn.'   Tel: '.($factura->cliente_telefono ?: '-')),
            ...$this->conEtiqueta('Direccion:', (string) $factura->cliente_direccion),
            ...$this->ladoALado(str_pad('Vendedor:', self::ETIQUETA).self::limpio($factura->vendedor), 'Pago: CONTADO'),
            ...$this->sustituye($factura->reemplazaA),
            ...$this->exonerado(),
        ];
    }

    /**
     * El de un pedido: con factura o, si todavía no tiene, el del pedido.
     *
     * @return list<string>
     */
    private function encabezadoDePedido(Pedido $pedido, string $pagina): array
    {
        $factura = $pedido->factura;
        $lineas = $this->emisor($pedido->bodega);
        $cliente = $pedido->cliente;
        $total = $factura->total ?? $pedido->total;
        $receptor = $factura !== null ? Receptor::deFactura($factura) : Receptor::para($cliente, (float) $total);

        if ($factura !== null) {
            $lineas = [...$lineas, ...$this->autorizacion($factura, $pagina)];
        } else {
            $lineas = [
                ...$lineas,
                ...$this->ladoALado("PEDIDO No. {$pedido->numero}", 'Fecha: '.$pedido->fecha->format('d/m/Y')),
                ...$this->ladoALado($pedido->estado->getLabel().' - '.($pedido->estaValidado() ? 'sin factura todavia' : 'vista previa'), self::juntar(['SIN VALOR FISCAL', $pagina], ' - ')),
            ];
        }

        $lineas = [
            ...$lineas,
            ...$this->divisor('Cliente', '-'),
            ...$this->ladoALado(str_pad('Cliente:', self::ETIQUETA).self::limpio($receptor->nombre), 'RTN: '.($receptor->documento ?? '-').'   Tel: '.($cliente->telefono ?: '-')),
        ];

        if ($receptor->entregarA !== null) {
            $lineas = [...$lineas, ...$this->conEtiqueta('Entregar a:', $receptor->entregarA)];
        }

        $direccion = self::juntar([$cliente->direccion, $cliente->municipio?->nombre, $cliente->municipio?->departamento->nombre], ', ');
        $lineas = [...$lineas, ...$this->conEtiqueta('Direccion:', $direccion)];

        $aCredito = $factura !== null ? $factura->a_credito : $pedido->a_credito;
        $vence = $factura !== null ? $factura->vence_el : ($aCredito ? CuentaDelCliente::venceEl() : null);
        $pago = $aCredito ? 'CREDITO '.CuentaDelCliente::PLAZO.' DIAS'.($vence !== null ? ', vence '.$vence->format('d/m/Y') : '') : 'CONTADO';
        $ruta = $pedido->ruta ?? Ruta::delPedido($pedido);

        $lineas = [...$lineas, ...$this->ladoALado(
            str_pad('Ruta:', self::ETIQUETA).self::juntar([
                $ruta?->codigo() ?? 'SIN RUTA',
                'Vendedor: '.($pedido->vendedor->codigo ?: $pedido->vendedor->name),
                $factura !== null ? "Pedido: {$pedido->numero} del ".$pedido->fecha->format('d/m/Y') : null,
            ]),
            'Pago: '.$pago,
        )];

        if ($pedido->fuera_de_ruta) {
            $lineas = [...$lineas, ...$this->renglon('Fuera de ruta: '.$pedido->motivo_fuera_ruta)];
        }

        if ($factura !== null) {
            $lineas = [...$lineas, ...$this->sustituye($factura->reemplazaA), ...$this->exonerado()];
        }

        return $lineas;
    }

    /**
     * La primera línea de las formas que siguen: la factura (o el pedido),
     * el cliente y "(continuacion)", con la página a la derecha. Siempre una
     * sola línea: si no cabe, el nombre del cliente se acorta.
     */
    private function continuacion(Pedido|FacturaServicio $documento, string $pagina): string
    {
        $factura = $documento instanceof Pedido ? $documento->factura : $documento;
        $titulo = self::ascii($factura !== null ? "FACTURA No. {$factura->numero}" : 'PEDIDO No. '.$documento->numero);
        $receptor = match (true) {
            $factura instanceof FacturaServicio => $factura->cliente_nombre,
            $factura !== null                   => Receptor::deFactura($factura)->nombre,
            $documento instanceof Pedido        => Receptor::para($documento->cliente, (float) $documento->total)->nombre,
            default                             => '',
        };
        $nombre = self::ascii(self::limpio($receptor));
        $izquierda = $titulo.'   (continuacion)';
        $cabe = $this->ancho - strlen($pagina) - 2 - strlen($izquierda) - strlen('   Cliente: ');

        if ($cabe >= 8 && $nombre !== '') {
            $izquierda = $titulo.'   Cliente: '.rtrim(substr($nombre, 0, $cabe)).'   (continuacion)';
        }

        $espacio = $this->ancho - strlen($izquierda) - strlen($pagina);

        return $espacio >= 2 ? $izquierda.str_repeat(' ', $espacio).$pagina : substr($izquierda.'  '.$pagina, 0, $this->ancho);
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

        return $this->armarTabla($filas, $notas, $conDescuento);
    }

    /**
     * La de la factura a Jaremar: una unidad por sede, con su subtotal de precio.
     *
     * @return array{titulos: list<string>, renglones: list<list<string>>}
     */
    private function tablaDeServicio(FacturaServicio $factura): array
    {
        $filas = [];

        foreach ($factura->items as $item) {
            $filas[] = [
                'cj'          => '',
                'un'          => '1 '.UnidadMedida::BASE,
                'codigo'      => self::ascii($item->codigo),
                'descripcion' => self::ascii(self::limpio($item->descripcion)),
                'precio'      => number_format($item->subtotal, 2),
                'descuento'   => number_format(0, 2),
                'isv'         => number_format($item->isv, 2),
                'total'       => number_format($item->total, 2),
                'letra'       => 'G',
            ];
        }

        return $this->armarTabla($filas, array_fill(0, count($filas), []), conDescuento: false);
    }

    /**
     * @param list<array<string, string>> $filas
     * @param list<list<string>> $notas las de cada fila
     *
     * @return array{titulos: list<string>, renglones: list<list<string>>}
     */
    private function armarTabla(array $filas, array $notas, bool $conDescuento): array
    {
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
     * Fin del detalle; a la derecha los importes ("L." en una columna y los
     * montos alineados por el punto, con una raya encima del TOTAL) y a la
     * izquierda, por grupos y con un renglón en blanco entre ellos si caben:
     * las observaciones (el título y debajo el texto), gravado o exento y las
     * medidas que salen ("CJ = caja, SQ = saco, UN = unidad"), y la leyenda y
     * Original/Copia. Después el total en letras y las firmas.
     *
     * @return list<string>
     */
    private function pie(Pedido|FacturaServicio $documento): array
    {
        $pedido = $documento instanceof Pedido ? $documento : null;
        $factura = $documento instanceof Pedido ? $documento->factura : $documento;

        [$exento, $gravado, $descuento] = match (true) {
            $factura instanceof FacturaServicio => [0.0, $factura->importe_gravado, 0.0],
            $factura !== null                   => [$factura->importe_exento, $factura->importe_gravado, $factura->descuento],
            $pedido !== null                    => [...EmitirFactura::importes($pedido), $pedido->descuento],
            default                             => [0.0, 0.0, 0.0],
        };
        $isv = $factura->isv ?? $documento->isv;
        $total = $factura->total ?? $documento->total;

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
            $montos[] = number_format((float) $valor, 2);
        }

        $monto = max(8, ...array_map(strlen(...), $montos)) + 1;
        $bloque = $etiqueta + 2 + $monto;
        $derecha = [];

        foreach ($importes as $i => [$texto]) {
            if ($texto === 'TOTAL:') {
                $derecha[] = str_repeat('-', $bloque);
            }

            $derecha[] = str_pad($texto, $etiqueta).'L.'.str_pad($montos[$i], $monto, ' ', STR_PAD_LEFT);
        }

        $izquierda = max(self::DESCRIPCION_MINIMA, $this->ancho - $bloque - 2);
        $grupos = [];

        if (filled($pedido?->notas)) {
            $grupos[] = ['Observaciones:', ...array_map(fn (string $parte): string => '  '.$parte, self::partir(self::ascii(self::limpio($pedido->notas)), $izquierda - 2))];
        }

        $grupos[] = self::partirTodas(['G = gravado 15%, E = exento', $pedido !== null ? RenglonFactura::leyenda(RenglonFactura::delPedido($pedido, $pedido->estaValidado())) : 'UN = unidad'], $izquierda);

        if ($factura !== null) {
            $grupos[] = self::partirTodas([$this->fiscales->leyenda ?: 'La Factura Es Un Derecho, Exijala', 'Original: Cliente - Copia: Emisor'], $izquierda);
        } elseif ($pedido !== null && ! $pedido->estaValidado()) {
            $grupos[] = self::partirTodas(['Pedido pendiente: cantidades pedidas y precios de hoy; bodega confirma al validar.'], $izquierda);
        }

        // Un renglón en blanco entre los grupos, si así caben al lado de los importes.
        $conEspacio = self::cuantas($grupos) + count($grupos) - 1 <= count($derecha);
        $izquierdas = [];

        foreach ($grupos as $i => $grupo) {
            if ($i > 0 && $conEspacio) {
                $izquierdas[] = '';
            }

            array_push($izquierdas, ...$grupo);
        }

        $fin = $factura !== null ? ' Fin del Detalle de la Factura ' : ' Fin del Detalle del Pedido ';
        $lado = intdiv($this->ancho - strlen($fin), 2);
        $lineas = [str_repeat('-', $lado).$fin.str_repeat('-', $this->ancho - $lado - strlen($fin))];

        foreach ($derecha as $i => $texto) {
            $lineas[] = str_pad($izquierdas[$i] ?? '', $this->ancho - $bloque).$texto;
        }

        foreach (array_slice($izquierdas, count($derecha)) as $resto) {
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
     * Centrado; si no cabe, en varias líneas centradas (con $parejo, de
     * largo parecido y cortadas en una coma: parejo()).
     *
     * @return list<string>
     */
    private function centrado(string $texto, bool $parejo = false): array
    {
        $texto = self::ascii($texto);

        if ($texto === '') {
            return [];
        }

        $partes = match (true) {
            strlen($texto) <= $this->ancho => [$texto],
            $parejo                        => self::parejo($texto, $this->ancho),
            default                        => self::partir($texto, $this->ancho),
        };

        return array_map(fn (string $parte): string => str_repeat(' ', intdiv($this->ancho - strlen($parte), 2)).$parte, $partes);
    }

    /**
     * Una raya a lo ancho con $texto en medio ("=== Establecimiento: … ===",
     * "--- Cliente ---"). Si el texto no cabe, sus primeras líneas van
     * centradas y la raya lleva la última.
     *
     * @return list<string>
     */
    private function divisor(string $texto, string $raya): array
    {
        $texto = self::ascii(self::limpio($texto));
        $partes = strlen($texto) + 8 <= $this->ancho ? [$texto] : self::parejo($texto, $this->ancho - 8);
        $ultima = ' '.(string) array_pop($partes).' ';
        $lado = intdiv($this->ancho - strlen($ultima), 2);

        return [
            ...array_map(fn (string $parte): string => str_repeat(' ', intdiv($this->ancho - strlen($parte), 2)).$parte, $partes),
            str_repeat($raya, $lado).$ultima.str_repeat($raya, $this->ancho - $lado - strlen($ultima)),
        ];
    }

    /**
     * "Direccion:  BO. LA CRUZ…": el dato en la columna de los datos del
     * cliente; si no cabe, sigue debajo en la misma columna.
     *
     * @return list<string>
     */
    private function conEtiqueta(string $etiqueta, string $valor): array
    {
        $lineas = [];

        foreach (self::partir(self::ascii(self::limpio($valor)), $this->ancho - self::ETIQUETA) as $i => $parte) {
            $lineas[] = str_pad($i === 0 ? $etiqueta : '', self::ETIQUETA).$parte;
        }

        return $lineas;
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
     * Las mismas líneas que partir(), pero de largo parecido y, si se
     * puede, cortadas después de una coma ("SANTA ROSA DE COPAN, COL. VILLA
     * BELEN," / "CALLE HACIA EL CUROC, 1 CUADRA DELANTE DE IMPORTADORA LEO").
     *
     * @return list<string>
     */
    private static function parejo(string $texto, int $ancho): array
    {
        $cuantas = count(self::partir($texto, $ancho));

        if ($cuantas === 1) {
            return [trim($texto)];
        }

        $comas = array_values(array_filter(array_map(trim(...), preg_split('/(?<=,)/', $texto) ?: []), fn (string $parte): bool => $parte !== ''));
        $palabras = preg_split('/\s+/', trim($texto)) ?: [];

        foreach ([$comas, $palabras] as $partes) {
            if ($partes === [] || max(array_map(strlen(...), $partes)) > $ancho) {
                continue;
            }

            for ($largo = (int) ceil(strlen($texto) / $cuantas); $largo <= $ancho; $largo++) {
                $lineas = self::juntarHasta($partes, $largo);

                if (count($lineas) === $cuantas) {
                    return $lineas;
                }
            }
        }

        return self::partir($texto, $ancho);
    }

    /**
     * Las partes, una tras otra con un espacio, en líneas de hasta $ancho.
     *
     * @param list<string> $partes
     *
     * @return list<string>
     */
    private static function juntarHasta(array $partes, int $ancho): array
    {
        $lineas = [];
        $linea = '';

        foreach ($partes as $parte) {
            if ($linea === '') {
                $linea = $parte;
            } elseif (strlen($linea) + 1 + strlen($parte) <= $ancho) {
                $linea .= ' '.$parte;
            } else {
                $lineas[] = $linea;
                $linea = $parte;
            }
        }

        $lineas[] = $linea;

        return $lineas;
    }

    /**
     * Cada texto (en ASCII) partido en líneas de hasta $ancho; los vacíos no van.
     *
     * @param list<string> $textos
     *
     * @return list<string>
     */
    private static function partirTodas(array $textos, int $ancho): array
    {
        $lineas = [];

        foreach ($textos as $texto) {
            $texto = self::ascii(self::limpio($texto));

            if ($texto !== '') {
                array_push($lineas, ...self::partir($texto, $ancho));
            }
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
