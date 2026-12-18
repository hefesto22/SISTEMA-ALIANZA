<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Factura en la matricial (Epson LX-350) por QZ Tray
|--------------------------------------------------------------------------
|
| Con la impresora "Epson LX-350 · media carta" la factura sale como texto
| ESC/P directo a la impresora (QZ Tray), igual que el Formato Hosana de
| Distribuidora Hozana: letra de la impresora, nítida y rápida, y un salto
| de página por forma para que la auto tear-off corte en la perforación.
| Lo arma App\Domain\Facturacion\FacturaMatricial.
|
| Papel: forma continua de 9 1/2 x 5 1/2 pulgadas (la parte que se
| desprende es de 8.5 x 5.5). A 12 cpi y 8 lpi caben 96 columnas y 44
| líneas: 1 de margen y 92 de texto. Con 4 de margen la factura quedaba
| pegada a la perforación de la derecha (prueba en la LX-350, 18/12/2026);
| con 1 queda centrada.
|
| Mismas variables de entorno que Distribuidora Hozana.
|
*/

return [

    // Caracteres por línea (sin el margen izquierdo).
    'chars_per_line' => (int) env('ESCP_CHARS_PER_LINE', 92),

    // 12cpi (elite), 10cpi (pica) o condensed (17 cpi).
    'pitch' => env('ESCP_PITCH', '12cpi'),

    // 8lpi (compacto) o 6lpi.
    'line_spacing' => env('ESCP_LINE_SPACING', '8lpi'),

    // Largo de la forma en líneas: 5.5 pulgadas a 8 lpi = 44.
    'page_length_lines' => (int) env('ESCP_PAGE_LENGTH', 44),

    // Líneas que se dejan en blanco al final de cada forma (la perforación).
    'bottom_margin_lines' => (int) env('ESCP_BOTTOM_MARGIN', 2),

    // lq (letter quality) o draft.
    'quality' => env('ESCP_QUALITY', 'lq'),

    // Negrita y doble golpe: más oscuro en la cinta.
    'emphasized'    => (bool) env('ESCP_EMPHASIZED', true),
    'double_strike' => (bool) env('ESCP_DOUBLE_STRIKE', true),

    // Fuente residente (0 = Roman).
    'font' => (int) env('ESCP_FONT', 0),

    // Margen izquierdo en columnas (1 columna = 1/12 de pulgada a 12 cpi).
    'left_margin' => (int) env('ESCP_LEFT_MARGIN', 1),

    // Parte del nombre de la impresora en Windows; si no la encuentra, la predeterminada.
    'printer_name_hint' => env('ESCP_PRINTER', 'LX-350'),

];
