{{--
    {dominio}/instalar (InstalarAppController::pagina): el link para mandar
    a los vendedores. En Android, un botón que abre el "Instalar app" de
    Chrome (la primera vez Chrome pide que toquen la página y esperen unos
    30 s; mientras, dice "Preparando…"); en iPhone, los pasos de Safari
    (Apple no deja que una página lo haga sola); si se abre dentro de
    WhatsApp/Facebook, cómo abrirlo afuera.
    Abierta ya desde el ícono, pasa directo al sistema.
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>Instalar {{ $nombre }}</title>
    <link rel="icon" href="{{ $iconos }}/icono-192.png">
    @include('pwa.cabeza')
    <script>
        if (window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true) {
            location.replace('/');
        }
    </script>
    <style>
        :root { color-scheme: light dark; --fondo: #f4f4f5; --tarjeta: #fff; --texto: #18181b; --suave: #71717a; --linea: #e4e4e7; --boton: #18181b; --boton-texto: #fff; }
        @media (prefers-color-scheme: dark) { :root { --fondo: #09090b; --tarjeta: #18181b; --texto: #fafafa; --suave: #a1a1aa; --linea: #27272a; --boton: #fafafa; --boton-texto: #18181b; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 1.25rem; background: var(--fondo); color: var(--texto); font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height: 1.45; }
        main { width: 100%; max-width: 26rem; background: var(--tarjeta); border: 1px solid var(--linea); border-radius: 1.25rem; padding: 2rem 1.5rem 1.5rem; text-align: center; box-shadow: 0 10px 30px rgb(0 0 0 / 0.06); }
        .icono { width: 5.5rem; height: 5.5rem; border-radius: 1.25rem; box-shadow: 0 6px 16px rgb(0 0 0 / 0.18); }
        h1 { font-size: 1.4rem; margin: 1rem 0 0.25rem; letter-spacing: -0.01em; }
        .sub { margin: 0 0 1.5rem; color: var(--suave); }
        .btn { display: flex; align-items: center; justify-content: center; gap: 0.5rem; width: 100%; padding: 1rem; border: 0; border-radius: 0.85rem; background: var(--boton); color: var(--boton-texto); font: inherit; font-size: 1.05rem; font-weight: 700; text-decoration: none; cursor: pointer; }
        .pasos { text-align: left; margin: 0 0 1rem; padding: 0; list-style: none; counter-reset: paso; }
        .pasos li { counter-increment: paso; display: flex; gap: 0.75rem; align-items: flex-start; padding: 0.7rem 0; border-top: 1px solid var(--linea); }
        .pasos li:first-child { border-top: 0; }
        .pasos li::before { content: counter(paso); flex: none; display: grid; place-items: center; width: 1.6rem; height: 1.6rem; border-radius: 999px; background: var(--boton); color: var(--boton-texto); font-size: 0.85rem; font-weight: 700; }
        .tecla { display: inline-flex; align-items: center; justify-content: center; min-width: 1.7rem; height: 1.7rem; padding: 0 0.35rem; margin: 0 0.1rem; vertical-align: middle; border: 1px solid var(--linea); border-radius: 0.45rem; font-weight: 700; color: #2563eb; }
        .tecla svg { width: 1.1rem; height: 1.1rem; }
        .aviso { margin: 0 0 1rem; }
        .nota { margin: 0.75rem 0 0; font-size: 0.875rem; color: var(--suave); }
        .link { margin: 0; padding: 0.75rem; border-radius: 0.65rem; background: var(--fondo); font-weight: 600; word-break: break-all; }
        .ok { margin: 0 0 1rem; font-size: 1.05rem; font-weight: 600; }
        .seguir { display: inline-block; margin-top: 1.25rem; color: var(--suave); font-size: 0.9rem; }
        .btn:disabled { opacity: 0.75; cursor: default; }
        .girando { width: 1.1rem; height: 1.1rem; border: 2.5px solid currentColor; border-right-color: transparent; border-radius: 999px; animation: girar 0.8s linear infinite; }
        @keyframes girar { to { transform: rotate(360deg); } }
        details { margin-top: 1rem; text-align: left; }
        summary { cursor: pointer; color: var(--suave); font-size: 0.9rem; text-align: center; }
        details .pasos { margin-top: 0.75rem; }
        [hidden] { display: none !important; }
    </style>
</head>
<body>
<main>
    <img class="icono" src="{{ $iconos }}/icono-192.png" alt="">
    <h1>{{ $nombre }}</h1>
    <p class="sub">Instale el sistema en su celular y ábralo desde un ícono, como cualquier app.</p>

    {{-- Chrome (Android o computadora) ya ofrece instalar: un solo toque. --}}
    <section data-paso="boton" hidden>
        <button type="button" class="btn" id="instalar">Instalar app</button>
        <p class="nota" id="nota-boton">Queda en la pantalla de inicio. No hay que bajar nada de la Play Store.</p>
    </section>

    <section data-paso="android" hidden>
        <div id="otra-app" hidden>
            <p class="aviso">Lo abrió dentro de otra app (WhatsApp, Facebook…). Para instalarlo, ábralo en Chrome:</p>
            <a class="btn" id="abrir-chrome" href="#">Abrir en Chrome</a>
        </div>
        <details id="menu-android">
            <summary>¿No le funciona el botón? Hágalo desde el menú</summary>
            <ol class="pasos">
                <li><span>Toque el menú <span class="tecla">&#8942;</span> arriba a la derecha.</span></li>
                <li><span>Toque <b>Instalar app</b> o <b>Agregar a la pantalla principal</b>.</span></li>
                <li><span>Confirme con <b>Instalar</b>.</span></li>
            </ol>
        </details>
    </section>

    <section data-paso="iphone" hidden>
        <ol class="pasos" id="pasos-iphone"></ol>
        <p class="nota" id="nota-iphone" hidden>Si no le aparece <b>Agregar a inicio</b>, abra este link en Safari.</p>
    </section>

    <section data-paso="iphone-otra-app" hidden>
        <p class="aviso">Lo abrió dentro de otra app. Para instalarlo, abra este link en <b>Safari</b>:</p>
        <button type="button" class="btn" id="copiar">Copiar link</button>
        <p class="nota">Luego abra Safari, pegue el link arriba y siga los pasos.</p>
    </section>

    <section data-paso="compu" hidden>
        <p class="aviso">Para instalarlo en el celular, abra este link desde el celular:</p>
        <p class="link" id="link"></p>
    </section>

    <section data-paso="listo" hidden>
        <p class="ok">¡Listo! Ya tiene {{ $nombre }} en su pantalla de inicio.</p>
        <p class="nota">Ábralo desde el ícono.</p>
    </section>

    <a class="seguir" href="/">Seguir en el navegador</a>
</main>

<script>
    (function () {
        var ua = navigator.userAgent;
        var esIOS = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        var esAndroid = /Android/i.test(ua);
        var enOtraApp = /FBAN|FBAV|FB_IAB|Instagram|Line\/|WhatsApp|TikTok|musical_ly|Snapchat|GSA\/|; wv\)/i.test(ua);
        var link = location.origin + location.pathname;
        var compartir = '<span class="tecla"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-label="Compartir"><path d="M12 15V3"/><path d="M8 7l4-4 4 4"/><path d="M8 10H6a1 1 0 0 0-1 1v9a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-9a1 1 0 0 0-1-1h-2"/></svg></span>';
        var evento = null;

        function mostrar(paso, si) {
            document.querySelectorAll('[data-paso="' + paso + '"]').forEach(function (el) { el.hidden = !si; });
        }

        function listo() {
            ['boton', 'android', 'iphone', 'iphone-otra-app', 'compu'].forEach(function (p) { mostrar(p, false); });
            mostrar('listo', true);
        }

        document.getElementById('link').textContent = link;

        if (esIOS) {
            var otroNavegador = /CriOS|FxiOS|EdgiOS|OPiOS/.test(ua);
            var safari = /Safari\//.test(ua) && !otroNavegador && !enOtraApp;

            if (safari || otroNavegador) {
                var version = parseInt((ua.match(/Version\/(\d+)/) || [])[1] || '0', 10);
                var pasos = otroNavegador
                    ? ['Toque ' + compartir + ' <b>Compartir</b>, arriba en la barra de la dirección.', 'Toque <b>Agregar a inicio</b>.', 'Toque <b>Agregar</b>.']
                    : (version >= 26
                        ? ['Toque <span class="tecla">&middot;&middot;&middot;</span> abajo, a la par de la dirección.', 'Toque ' + compartir + ' <b>Compartir</b>.', 'Baje y toque <b>Agregar a inicio</b>.', 'Deje encendido <b>Abrir como app web</b> y toque <b>Agregar</b>.']
                        : ['Toque ' + compartir + ' <b>Compartir</b>, abajo al centro.', 'Baje y toque <b>Agregar a inicio</b>.', 'Toque <b>Agregar</b>, arriba a la derecha.']);

                document.getElementById('pasos-iphone').innerHTML = pasos.map(function (p) { return '<li><span>' + p + '</span></li>'; }).join('');
                document.getElementById('nota-iphone').hidden = !otroNavegador;
                mostrar('iphone', true);
            } else {
                mostrar('iphone-otra-app', true);
            }
        } else if (esAndroid) {
            document.getElementById('abrir-chrome').href = 'intent://' + location.host + location.pathname + '#Intent;scheme=https;package=com.android.chrome;end';
            document.getElementById('otra-app').hidden = !enOtraApp;
            document.getElementById('menu-android').open = enOtraApp;
            mostrar('boton', !enOtraApp);
            mostrar('android', true);
        } else {
            mostrar('compu', true);
        }

        // Chrome avisa cuando ya se puede instalar (puede tardar si es la primera vez que abren el sistema).
        var boton = document.getElementById('instalar');
        var notaBoton = document.getElementById('nota-boton');
        var espera = null;

        // Chrome todavía no deja instalar (primera vez): el toque ya cuenta;
        // falta que la página quede abierta unos 30 s. Si no llega, el menú.
        function preparar() {
            boton.disabled = true;
            boton.innerHTML = '<span class="girando"></span> Preparando…';
            notaBoton.textContent = 'La primera vez tarda unos 30 segundos. No cierre esta pantalla.';
            espera = setTimeout(function () {
                boton.disabled = false;
                boton.textContent = 'Instalar app';
                notaBoton.textContent = 'Chrome no dejó instalar con el botón. Hágalo desde el menú:';
                document.getElementById('menu-android').open = true;
            }, 45000);
        }

        window.addEventListener('beforeinstallprompt', function (e) {
            var estabaPreparando = espera !== null;

            evento = e;
            clearTimeout(espera);
            espera = null;
            boton.disabled = false;
            boton.textContent = esAndroid ? 'Instalar app' : 'Instalar en esta computadora';
            notaBoton.textContent = estabaPreparando ? '¡Ya está! Toque el botón otra vez para instalar.' : 'Queda en la pantalla de inicio. No hay que bajar nada de la Play Store.';
            mostrar('boton', true);
        });

        document.getElementById('instalar').addEventListener('click', function () {
            var e = evento;

            if (!e) {
                if (esAndroid && espera === null) {
                    preparar();
                }

                return;
            }

            evento = null;

            Promise.resolve()
                .then(function () { return e.prompt(); })
                .then(function () { return e.userChoice; })
                .then(function (r) {
                    if (r && r.outcome === 'accepted') {
                        listo();
                    } else {
                        mostrar('boton', false);
                        document.getElementById('menu-android').open = true;
                    }
                })
                .catch(function () {
                    mostrar('boton', false);
                    document.getElementById('menu-android').open = true;
                });
        });

        window.addEventListener('appinstalled', listo);

        document.getElementById('copiar').addEventListener('click', function () {
            var boton = this;

            function hecho() { boton.textContent = 'Link copiado ✓'; }

            function respaldo() {
                var campo = document.createElement('input');
                campo.value = link;
                document.body.appendChild(campo);
                campo.select();
                try { document.execCommand('copy'); hecho(); } catch (err) { boton.textContent = link; }
                campo.remove();
            }

            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(link).then(hecho, respaldo);
            } else {
                respaldo();
            }
        });
    })();
</script>
</body>
</html>
