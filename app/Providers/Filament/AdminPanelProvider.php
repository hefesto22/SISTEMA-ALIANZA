<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Enums\TemaPanel;
use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Models\BrandingSetting;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Throwable;

class AdminPanelProvider extends PanelProvider
{
    /**
     * Los campos de texto se ven en mayúsculas mientras se escribe (menos
     * correo, contraseña y la pantalla de entrada; los ejemplos en gris
     * quedan como se escribieron). Lo que se guarda lo pasa a mayúsculas el
     * modelo. La regla de la pantalla de entrada repite los :not() para
     * pesar más que la de mayúsculas (si no, el correo se veía en mayúsculas).
     */
    private const ESTILO_MAYUSCULAS = '<style>'
        .'.fi-fo-text-input input:not([type=email]):not([type=password]):not([type=url]),'
        .'.fi-fo-textarea textarea{text-transform:uppercase}'
        .'.fi-simple-layout .fi-fo-text-input input:not([type=email]):not([type=password]):not([type=url]),'
        .'.fi-fo-text-input input::placeholder,.fi-fo-textarea textarea::placeholder{text-transform:none}'
        .'</style>';

    /**
     * Modales pensados para el teléfono (clase "modal-telefono" en la
     * ventana): el botón de guardar ocupa el ancho, Cancelar queda a un lado.
     */
    private const ESTILO_MODALES = '<style>'
        .'.fi-modal-window.modal-telefono .fi-modal-footer-actions{display:grid!important;grid-template-columns:1fr auto!important}'
        .'.fi-modal-window.modal-telefono .fi-modal-footer-actions>*{width:100%}'
        .'</style>';

    /**
     * Listados:
     *  - no sale la ruta "Pedidos > Listado" arriba del título: no dice nada
     *    que no diga el menú (en Ver, Editar o Crear sí queda, para regresar);
     *  - la columna con clase "celda-recortada" toma el espacio que sobra y su
     *    texto queda en una línea, cortado con "…" si no cabe;
     *  - tabla con clase "tabla-celular" (y stackedOnMobile): en el celular
     *    cada registro sale como tarjeta compacta, sin el nombre de cada
     *    columna arriba de su valor ni "Ordenar por"; el botón con clase
     *    "accion-principal" ocupa el ancho que sobra, y el de clase
     *    "solo-celular" no sale en pantallas grandes.
     */
    private const ESTILO_LISTADOS = '<style>'
        .'.fi-resource-list-records-page .fi-breadcrumbs{display:none}'
        .'.fi-ta-cell.celda-recortada{width:100%;max-width:0;min-width:8rem}'
        .'.fi-ta-cell.celda-recortada>.fi-ta-col{min-width:0}'
        .'.fi-ta-cell.celda-recortada .fi-ta-text,.fi-ta-cell.celda-recortada .fi-ta-text>*{display:block;min-width:0;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
        .'.tabla-celular .fi-ta-cell-label{display:none}'
        .'@media (max-width:767px){.tabla-celular .fi-ta-table-stacked-header-cell{display:none}.tabla-celular .fi-ta-row .fi-ta-actions{width:100%;gap:.5rem}.tabla-celular .fi-ta-row .fi-ta-actions .accion-principal{flex:1 1 auto;justify-content:center}}'
        .'@media (min-width:768px){.tabla-celular .solo-celular{display:none!important}}'
        .'</style>';

    /**
     * Interruptores: el tema shadcn los pinta del mismo gris encendidos y
     * apagados en modo oscuro, y no se sabe cuál está prendido. Encendido va
     * en verde; apagado, gris con borde y (en oscuro) la bolita gris. Con
     * ".fi-body" ganan sobre las reglas del tema aunque carguen después.
     */
    private const ESTILO_INTERRUPTORES = '<style>'
        .'.fi-body .fi-toggle.fi-toggle-on.fi-color-primary{background-color:var(--success-600)!important}'
        .'.dark .fi-body .fi-toggle.fi-toggle-on.fi-color-primary{background-color:var(--success-500)!important}'
        .'.fi-body .fi-toggle.fi-toggle-off{background-color:var(--gray-200)!important;box-shadow:inset 0 0 0 1px var(--gray-300)}'
        .'.dark .fi-body .fi-toggle.fi-toggle-off{background-color:rgb(255 255 255/0.06)!important;box-shadow:inset 0 0 0 1px rgb(255 255 255/0.2)}'
        .'.dark .fi-body .fi-toggle.fi-toggle-off>div,.dark .fi-body .fi-toggle.fi-toggle-off>div>div:first-child{background-color:var(--gray-400)!important}'
        .'</style>';

    /**
     * Planes del proveedor (clase "plan-lineas" en sus líneas): los productos
     * escogidos salen en lista, uno por renglón, con el código arriba en gris
     * chiquito y el nombre abajo (las opciones traen el código en <i>); en
     * gris y no del color del tema, para que se lean como la hoja. Las
     * casillas, con menos relleno y sin las flechitas de número para que
     * quepan en la tabla; las de la mecánica, con el número al centro. La
     * hoja del proveedor ("plan-hoja") del alto de una casilla (en la misma
     * capa que el estilo de Filament, que usa !important).
     */
    private const ESTILO_PLANES = '<style>'
        .'.plan-lineas .fi-select-input-value-badges-ctn{width:100%;flex-direction:column;align-items:stretch;gap:.375rem}'
        .'.plan-lineas .fi-select-input-value-badges-ctn>.fi-badge{display:flex;justify-content:space-between;align-items:center;gap:.5rem;white-space:normal;overflow:visible;padding:.375rem .5rem;border-radius:.5rem;text-align:start}'
        .'.plan-lineas .fi-select-input-value-badges-ctn>.fi-badge.fi-color{background:var(--gray-50);color:var(--gray-950);--tw-ring-color:color-mix(in oklab,var(--gray-950) 10%,transparent)}'
        .'.dark .plan-lineas .fi-select-input-value-badges-ctn>.fi-badge.fi-color{background:rgb(255 255 255/.05);color:#fff;--tw-ring-color:rgb(255 255 255/.1)}'
        .'.plan-lineas .fi-select-input-value-badges-ctn .fi-badge-label{white-space:normal;overflow:visible;text-overflow:clip;line-height:1.1rem}'
        .'.plan-lineas .fi-badge-label i,.plan-lineas .fi-select-input-option i{display:block;font-style:normal;font-size:.6875rem;line-height:1rem;font-weight:500;color:var(--gray-500);font-variant-numeric:tabular-nums;letter-spacing:.02em}'
        .'.dark .plan-lineas .fi-badge-label i,.dark .plan-lineas .fi-select-input-option i{color:var(--gray-400)}'
        .'.plan-lineas .fi-badge.fi-color .fi-badge-delete-btn-icon{color:var(--gray-400)}'
        .'.plan-lineas td .fi-input,.plan-lineas td .fi-input-wrp-prefix{padding-inline:.5rem}'
        .'.plan-lineas .fi-sc-flex .fi-input{padding-inline:.25rem;text-align:center}'
        .'.plan-lineas input[type=number]{-moz-appearance:textfield;appearance:textfield}'
        .'.plan-lineas input[type=number]::-webkit-inner-spin-button,.plan-lineas input[type=number]::-webkit-outer-spin-button{-webkit-appearance:none;margin:0}'
        .'@layer components{.plan-hoja .filepond--drop-label{min-height:0!important;padding:.5rem .75rem!important}}'
        .'</style>';

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            // Path '/' = panel en la raíz. URLs limpias: /, /login, /dashboard, /users.
            // El sistema es 100% panel admin, sin frontend público (decisión de la plantilla).
            ->path('/')
            // Login con correo o código de usuario (HO01…) para los vendedores.
            ->login(Login::class)
            ->profile()
            // ── Branding dinámico desde BrandingSetting ─────────────────────
            // Logo y favicon se configuran desde el panel sin tocar código.
            // Colores: tema shadcn (openplain/filament-shadcn-theme) escogido
            // en Sistema → Configuración, con grises zinc como shadcn/ui.
            ->brandName(fn (): string => env('APP_BRAND_NAME', config('app.name', 'Olympo')))
            // Sin logo cargado: las iniciales en un cuadrito del color del tema y el nombre.
            ->brandLogo(fn (): string|HtmlString => self::brandingValue('logoUrl') ?? new HtmlString(view('filament.menu.marca')->render()))
            ->darkModeBrandLogo(fn (): ?string => self::brandingValue('logoUrl'))
            ->brandLogoHeight('2.5rem')
            ->favicon(fn (): ?string => self::brandingValue('faviconUrl'))
            // Closure: se evalúa en cada request, ya con la app completa, así
            // el tema recién escogido se ve al recargar.
            ->colors(fn (): array => [
                'primary' => self::paletaPrimaria(),
                'gray'    => Color::Zinc,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->plugins([
                FilamentShieldPlugin::make()
                    ->navigationGroup('Sistema')
                    ->navigationSort(2),
            ])
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->navigationGroups(['Ventas', 'Inventario', 'Precios', 'Reportes', 'Comisiones', 'Administración', 'Sistema'])
            ->sidebarWidth('17rem')
            ->sidebarCollapsibleOnDesktop()
            // Todo se guarda en MAYÚSCULAS (GuardaEnMayusculas): se escribe ya en mayúsculas.
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => self::ESTILO_MAYUSCULAS.self::ESTILO_MODALES.self::ESTILO_LISTADOS.self::ESTILO_INTERRUPTORES.self::ESTILO_PLANES.view('filament.menu.estilos')->render())
            // Para instalarlo como app en el celular (/instalar): manifest, ícono y service worker.
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => view('pwa.cabeza')->render())
            // Abajo del menú: quién entró, su rol y su bodega.
            ->renderHook(PanelsRenderHook::SIDEBAR_FOOTER, fn (): string => view('filament.menu.pie')->render())
            // Imprimir hojas de pedidos ahí mismo, sin abrir otra pestaña.
            ->renderHook(PanelsRenderHook::BODY_END, fn (): string => view('filament.imprimir-hoja')->render())
            // Pedidos, "Uno por uno": junto al buscador, el cambio de vista y cuántos pedidos se ven y cuánto suman.
            ->renderHook(TablesRenderHook::TOOLBAR_START, fn (): string => view('filament.pedidos.barra-lista')->render(), scopes: ListPedidos::class);
    }

    /**
     * Lee un atributo del singleton BrandingSetting con tolerancia a errores.
     *
     * Si la migración aún no se ha corrido (por ejemplo, durante el primer
     * `migrate` del setup), evitamos que Filament muera intentando leer
     * la tabla. En ese caso retornamos null y Filament usa su default.
     */
    private static function brandingValue(string $atributo): ?string
    {
        try {
            $valor = BrandingSetting::current()->{$atributo} ?? null;

            return is_string($valor) && $valor !== '' ? $valor : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Paleta del tema shadcn escogido en Configuración. Se lee directo de la
     * tabla (una fila, sin caché) para que el cambio se vea de inmediato. Si
     * la tabla aún no está migrada o no hay tema, usa el clásico de shadcn.
     *
     * @return array<int|string, string>
     */
    private static function paletaPrimaria(): array
    {
        try {
            $tema = TemaPanel::tryFrom((string) BrandingSetting::query()->value('tema'));
        } catch (Throwable) {
            $tema = null;
        }

        return ($tema ?? TemaPanel::Default)->paleta();
    }
}
