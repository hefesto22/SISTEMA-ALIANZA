{{--
    Para instalar el sistema como app (InstalarAppController): va en la
    página /instalar y en el panel (AdminPanelProvider, HEAD_END). Todo
    relativo al dominio, así sirve igual en alianza y en hosana.
--}}
<link rel="manifest" href="/manifest.webmanifest">
<meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#18181b" media="(prefers-color-scheme: dark)">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="{{ \App\Http\Controllers\InstalarAppController::nombre() }}">
<link rel="apple-touch-icon" href="{{ \App\Http\Controllers\InstalarAppController::carpetaIconos() }}/apple-touch-icon.png">
<script>
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register('/sw.js').catch(function () {});
        });
    }
</script>
