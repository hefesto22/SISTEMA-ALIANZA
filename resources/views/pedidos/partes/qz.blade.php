{{--
    window.imprimirMatricial(base64, impresora): manda el texto ESC/P a la
    matricial con QZ Tray (https://qz.io), como Distribuidora Hozana. QZ
    Tray tiene que estar abierto en la computadora de la bodega. La
    librería se carga la primera vez que se usa. Devuelve el nombre de la
    impresora; si QZ Tray no responde o no hay impresora, falla (quien la
    llama abre entonces el diálogo de imprimir del navegador).

    Sin certificado: QZ Tray pide permiso ("Allow") a la página.
--}}
<script>
    window.imprimirMatricial ??= (() => {
        const libreria = 'https://cdn.jsdelivr.net/npm/qz-tray@2.2.4/qz-tray.js';
        let cargando = null;

        const cargar = () => {
            if (window.qz) {
                return Promise.resolve(window.qz);
            }

            cargando ??= new Promise((resolver, fallar) => {
                const script = document.createElement('script');

                script.src = libreria;
                script.onload = () => (window.qz ? resolver(window.qz) : fallar(new Error('no cargó la librería de QZ Tray')));
                script.onerror = () => {
                    cargando = null;
                    script.remove();
                    fallar(new Error('no se pudo descargar la librería de QZ Tray'));
                };
                document.head.appendChild(script);
            });

            return cargando;
        };

        return async (base64, nombre) => {
            const qz = await cargar();

            qz.security.setCertificatePromise((resolver) => resolver());
            qz.security.setSignaturePromise(() => (resolver) => resolver());

            if (! qz.websocket.isActive()) {
                await qz.websocket.connect({ retries: 1, delay: 1 });
            }

            let impresora = null;

            if (nombre) {
                try {
                    impresora = await qz.printers.find(nombre);
                } catch (error) {
                    impresora = null;
                }
            }

            impresora ||= await qz.printers.getDefault();

            if (Array.isArray(impresora)) {
                impresora = impresora[0];
            }

            if (! impresora) {
                throw new Error('no se encontró la impresora');
            }

            await qz.print(qz.configs.create(impresora), [{ type: 'raw', format: 'base64', data: base64 }]);

            return impresora;
        };
    })();
</script>
