<?php

declare(strict_types=1);

namespace App\Providers;

use App\Filament\Resources\Pedidos\Pages\CreatePedido;
use App\Filament\Resources\Pedidos\Pages\EditPedido;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Filament\Resources\Pedidos\Pages\ViewPedido;
use App\Filament\Resources\Productos\Pages\ListProductos;
use App\Listeners\RecordUserLogin;
use App\Policies\ActivityPolicy;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Spatie\Activitylog\Models\Activity;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // ─── Localización global ────────────────────────────────────────
        // Carbon usa el locale para diffForHumans, translatedFormat, etc.
        // Sin esto, las fechas mostrarán "Monday April 26 2026" en vez
        // de "lunes 26 de abril de 2026".
        $locale = (string) config('app.locale', 'es');
        Carbon::setLocale($locale);
        CarbonImmutable::setLocale($locale);

        // setlocale() afecta a strftime() y formatos del sistema PHP.
        // Útil cuando código legacy usa estas funciones.
        @setlocale(LC_TIME, 'es_HN.UTF-8', 'es_ES.UTF-8', 'es_ES', 'es');
        @setlocale(LC_MONETARY, 'es_HN.UTF-8', 'es_ES.UTF-8', 'es_ES', 'es');

        // ─── Filament: forzar locale español al renderizar el panel ─────
        // Garantiza que mensajes, validaciones y acciones de Filament
        // siempre estén en español, sin importar el header Accept-Language
        // del browser del usuario.
        FilamentView::registerRenderHook(
            'panels::body.start',
            fn (): string => '',
        );
        // El locale se setea automáticamente al servir Filament.
        Filament::serving(function (): void {
            app()->setLocale((string) config('app.locale', 'es'));
        });

        // ─── Pedidos, "Uno por uno" ─────────────────────────────────────
        // Junto al buscador: el cambio de vista y cuántos pedidos se ven y
        // cuánto suman (filament/pedidos/barra-lista). Va aquí y no en el
        // panel: el panel registra sus ganchos al arrancar, y en las pruebas
        // (Livewire::test) no arranca.
        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_START,
            fn (): string => view('filament.pedidos.barra-lista')->render(),
            scopes: ListPedidos::class,
        );

        // Pedidos en el celular: el título con sus botones al lado y el
        // formulario como los ajustes del teléfono (filament/pedidos/estilos-movil).
        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_START,
            fn (): string => view('filament.pedidos.estilos-movil')->render(),
            scopes: [ListPedidos::class, CreatePedido::class, EditPedido::class, ViewPedido::class],
        );

        // Productos y precios, compacta: filas más bajas y los colores de la
        // existencia (filament/productos/estilos).
        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_START,
            fn (): string => view('filament.productos.estilos')->render(),
            scopes: ListProductos::class,
        );

        // ─── Eventos ────────────────────────────────────────────────────
        Event::listen(Login::class, RecordUserLogin::class);

        // ─── Políticas de modelos de paquetes ───────────────────────────
        // Laravel no encuentra sola la política del Activity de
        // spatie/laravel-activitylog (no está en App\Models): sin esto,
        // Registros de actividad lo veía cualquiera (2026-12-03).
        Gate::policy(Activity::class, ActivityPolicy::class);
    }
}
