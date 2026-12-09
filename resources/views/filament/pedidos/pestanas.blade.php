{{--
    Las pestañas de Pedidos (App\Filament\Resources\Pedidos\Pages\ListPedidos::content,
    clase pd-pestanas): a todo lo ancho y parejas, cada una con su ícono, sin
    espacio vacío a los lados (diseño compacto del 2026-12-09, canvas «Pedidos
    por manifiesto compacto»). En el celular se desplazan de lado.
--}}
<style>
    .pd-pestanas .fi-tabs { display: grid; grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); gap: 0.25rem; width: 100%; max-width: 100%; margin-inline: 0; padding: 0.35rem; }
    .pd-pestanas .fi-tabs .fi-tabs-item { justify-content: center; }
    @media (max-width: 767px) {
        .pd-pestanas .fi-tabs { display: flex; overflow-x: auto; }
    }
</style>
