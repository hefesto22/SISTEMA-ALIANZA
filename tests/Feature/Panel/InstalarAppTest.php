<?php

declare(strict_types=1);

/**
 * El link para instalar el sistema en el celular ({dominio}/instalar).
 */
test('la página para instalar abre sin entrar y el panel enlaza el manifest', function (): void {
    $this->get('/instalar')
        ->assertOk()
        ->assertSee('/manifest.webmanifest', false)
        ->assertSee('/sw.js', false);

    $this->get('/login')
        ->assertOk()
        ->assertSee('/manifest.webmanifest', false);
});

test('el manifest trae lo que Chrome pide y sus íconos existen', function (): void {
    $respuesta = $this->get('/manifest.webmanifest')->assertOk();

    expect($respuesta->headers->get('Content-Type'))->toStartWith('application/manifest+json')
        ->and($respuesta->json('start_url'))->toBe('/')
        ->and($respuesta->json('display'))->toBe('standalone')
        ->and($respuesta->json('name'))->not->toBe('');

    /** @var array<int, array{src: string, sizes: string}> $lista */
    $lista = $respuesta->json('icons');
    $iconos = collect($lista);

    expect($iconos->pluck('sizes')->all())->toContain('192x192', '512x512');

    foreach ($lista as $icono) {
        expect(public_path(ltrim($icono['src'], '/')))->toBeFile();
    }
});

test('cada dominio tiene sus íconos: A para Alianza, H para Hosana', function (): void {
    foreach (['a', 'h'] as $letra) {
        foreach (['icono-192.png', 'icono-512.png', 'icono-maskable-512.png', 'apple-touch-icon.png'] as $archivo) {
            expect(public_path("pwa/{$letra}/{$archivo}"))->toBeFile();
        }
    }
});

test('el nombre que se ve sale de APP_BRAND_NAME, aparte de APP_NAME (que arma la cookie de la sesión)', function (): void {
    // Alianza: APP_NAME se queda como estaba (nadie sale del sistema) y se ve sin "PRUEBAS".
    config(['app.name' => 'Alianza Hozana PRUEBAS', 'app.brand_name' => 'Alianza Hozana']);

    $this->get('/manifest.webmanifest')
        ->assertOk()
        ->assertJsonPath('name', 'Alianza Hozana');

    $this->get('/login')
        ->assertOk()
        ->assertSee('Alianza Hozana')
        ->assertDontSee('PRUEBAS');
});

test('con "Distribuidora" adelante, el ícono va por el nombre que sigue: A para Alianza, H para Hosana', function (): void {
    foreach (['Distribuidora Alianza' => '/pwa/a/', 'Distribuidora Hosana' => '/pwa/h/', 'Alianza Hozana' => '/pwa/a/'] as $nombre => $carpeta) {
        config(['app.brand_name' => $nombre]);

        expect($this->get('/manifest.webmanifest')->assertOk()->json('icons.0.src'))->toStartWith($carpeta);
    }
});
