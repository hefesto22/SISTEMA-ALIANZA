<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Reglas de los pedidos que pueden cambiar por instalación
|--------------------------------------------------------------------------
*/

return [

    /*
    | Desde qué hora del día el encargado de bodega ve las preventas que los
    | vendedores levantaron ESE día (2026-12-18, pedido del cliente: lo de hoy
    | se imprime mañana). Antes de esa hora solo ve las de días anteriores,
    | las que él levantó y las que escogió en Pedidos → «Salen hoy» (desde el
    | 2026-12-19; antes eran las del vendedor con "Se factura el mismo día").
    | Administración las ve siempre. null: bodega las ve desde que se guardan.
    |
    | Desde el 2026-12-22 va apagado (null): ya se factura el mismo día, así
    | que bodega ve las preventas en tiempo real. Para volver a esperar hasta
    | la noche: PEDIDOS_BODEGA_VE_LAS_DEL_DIA_DESDE=23:59 en el .env.
    */
    'bodega_ve_las_del_dia_desde' => env('PEDIDOS_BODEGA_VE_LAS_DEL_DIA_DESDE'),

    /*
    | El % que se le descuenta al cliente mayorista, a todo lo que se cobra,
    | venda quien venda (2026-12-23, pedido del cliente: «si el cliente es
    | mayorista, no importa qué vendedor le venda, se le aplica el 3 %»).
    */
    'descuento_mayorista' => (float) env('PEDIDOS_DESCUENTO_MAYORISTA', 3),

];
