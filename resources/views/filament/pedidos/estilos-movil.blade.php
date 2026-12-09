{{--
    Pedidos en el celular (diseño del 2026-12-09, canvas «Pedidos compacto»,
    «Pedidos · en el celular»). Va al inicio de las páginas de Pedidos: la
    lista, Nueva preventa, Cambiar y Ver (PanelsRenderHook::PAGE_START;
    AppServiceProvider).
      - Arriba: el título con sus botones a la derecha si caben (si no, abajo
        del título), y el texto de abajo más chico. Si hay otro botón al lado (Validar todos), "Nueva
        preventa" es solo el + (ListPedidos::getHeaderActions, pf-nueva).
      - El formulario: la fecha en un solo renglón (PedidoForm, pf-fila) y
        los interruptores a la derecha de su nombre, como en los ajustes del
        teléfono.
    La lista (las filas, la barra) tiene sus estilos en tarjeta y barra-lista.
--}}
<style>
    @media (max-width: 639px) {
        /* Los botones van al lado del título solo si caben; si no (Ver un pedido: Cambiar y Anular),
           bajan a su propio renglón. El título no se parte (nowrap): eso decide si caben. */
        .fi-resource-pedidos .fi-header { flex-direction: row; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 0.75rem; }
        .fi-resource-pedidos .fi-header > div:first-child:not(.fi-header-actions-ctn) { flex: 1 1 0; }
        .fi-resource-pedidos .fi-header-heading { font-size: 1.5rem; line-height: 2rem; white-space: nowrap; }
        .fi-resource-pedidos .fi-header-subheading { margin-top: 0.2rem; font-size: 0.875rem; line-height: 1.35; }
        .fi-resource-pedidos .fi-header-actions-ctn { flex: none; align-self: flex-start; gap: 0.5rem; }
        .fi-resource-pedidos .fi-header-actions-ctn > .fi-ac { flex: none; gap: 0.5rem; }
        .fi-resource-pedidos .fi-header-actions-ctn:has(.fi-btn:not(.pf-nueva)) .pf-nueva { width: 2.25rem; padding: 0; gap: 0; font-size: 0; justify-content: center; }
    }

    @media (max-width: 767px) {
        .fi-resource-pedidos .fi-fo-field.pf-fila { grid-template-columns: minmax(0, 1fr) auto; align-items: center; column-gap: 0.75rem; }
        .fi-resource-pedidos .fi-fo-field.pf-fila .fi-fo-field-content-col { width: 10.5rem; }
        .fi-resource-pedidos .fi-fo-field-label:has(> .fi-toggle) { width: 100%; flex-direction: row-reverse; justify-content: space-between; }
    }
</style>
