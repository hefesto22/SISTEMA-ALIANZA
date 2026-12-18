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
    | se imprime mañana). Antes de esa hora solo ve las de días anteriores y
    | las de los vendedores con "Se factura el mismo día" en Usuarios.
    | Administración las ve siempre. null: bodega las ve desde que se guardan.
    */
    'bodega_ve_las_del_dia_desde' => env('PEDIDOS_BODEGA_VE_LAS_DEL_DIA_DESDE', '23:59'),

];
