<?php

declare(strict_types=1);

use App\Enums\TemaPanel;
use App\Models\BrandingSetting;
use App\Support\MarcaDelPanel;
use Illuminate\Support\Facades\Cache;

/*
 * El ícono de la pestaña cuando no hay uno cargado en Configuración: las
 * iniciales del sistema ("DH", "DA") en el color del tema (2026-12-19,
 * pedido del cliente: "que el ícono por defecto sea DH y DA").
 */
beforeEach(function (): void {
    // El panel deja BrandingSetting::current() en caché: se borra para leer la fila de esta prueba.
    Cache::flush();
});

test('las iniciales son la primera letra de las dos primeras palabras, como el cuadrito del menú', function (): void {
    expect(MarcaDelPanel::iniciales('Distribuidora Hosana'))->toBe('DH')
        ->and(MarcaDelPanel::iniciales('Distribuidora Alianza'))->toBe('DA')
        ->and(MarcaDelPanel::iniciales('  olympo '))->toBe('O');
});

test('el color del tema pasa de oklch a hexadecimal', function (): void {
    expect(MarcaDelPanel::hex('oklch(0.141 0.005 286)'))->toBe('#09090b')
        ->and(MarcaDelPanel::hex('#2563EB'))->toBe('#2563eb')
        ->and(MarcaDelPanel::hex('no es un color'))->toBe('#18181b');
});

test('sin favicon cargado, la pestaña lleva las iniciales en el color del tema; también en la pantalla de entrar', function (): void {
    config(['app.brand_name' => 'Distribuidora Hosana']);
    BrandingSetting::query()->delete();
    BrandingSetting::query()->create(['primary_color' => '#f59e0b', 'tema' => TemaPanel::Azul->value]);
    $azul = MarcaDelPanel::hex(TemaPanel::Azul->paleta()[600]);

    $respuesta = $this->get('/favicon.svg')->assertOk();

    expect($respuesta->headers->get('Content-Type'))->toStartWith('image/svg+xml')
        ->and($respuesta->getContent())->toContain('>DH</text>')
        ->and($respuesta->getContent())->toContain('fill="'.$azul.'"')
        ->and(MarcaDelPanel::urlDelFavicon())->toContain('/favicon.svg?v=');

    $this->get('/login')
        ->assertOk()
        ->assertSee('/favicon.svg?v=', false);

    config(['app.brand_name' => 'Distribuidora Alianza']);

    expect($this->get('/favicon.svg')->getContent())->toContain('>DA</text>');
});

test('con un favicon cargado en Configuración, va ese', function (): void {
    BrandingSetting::query()->delete();
    BrandingSetting::query()->create(['primary_color' => '#f59e0b', 'favicon_path' => 'branding/mi-icono.png']);

    expect(MarcaDelPanel::urlDelFavicon())->toEndWith('branding/mi-icono.png');
});
