// Service worker del sistema (lo registra resources/views/pwa/cabeza.blade.php).
// No guarda nada en caché: deja la app instalable y, si no hay internet al
// abrir una pantalla, muestra un aviso en vez de la página de error del celular.
const SIN_CONEXION = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
    + '<meta name="viewport" content="width=device-width, initial-scale=1"><title>Sin conexión</title>'
    + '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;padding:1.5rem;text-align:center;'
    + 'font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#fafafa;color:#18181b}'
    + 'h1{font-size:1.25rem;margin:0 0 .5rem}p{margin:0;color:#52525b}'
    + 'button{margin-top:1.25rem;font:inherit;font-weight:600;padding:.8rem 1.6rem;border:0;border-radius:.7rem;background:#18181b;color:#fff}</style>'
    + '</head><body><div><h1>Sin conexión</h1><p>Revise el internet del celular y vuelva a intentar.</p>'
    + '<button onclick="location.reload()">Reintentar</button></div></body></html>';

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('fetch', (event) => {
    if (event.request.mode !== 'navigate' || event.request.method !== 'GET') {
        return;
    }

    event.respondWith(
        fetch(event.request).catch(() => new Response(SIN_CONEXION, {
            headers: { 'Content-Type': 'text/html; charset=utf-8' },
        })),
    );
});
