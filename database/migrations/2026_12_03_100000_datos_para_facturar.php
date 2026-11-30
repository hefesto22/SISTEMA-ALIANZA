<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Datos para facturar (Acuerdo 481-2017, art. 11; App\Domain\Facturacion\Receptor).
     *
     *  - clientes.propietario: el nombre del cliente (nombres y apellidos de
     *    la persona); el nombre del negocio sigue en clientes.nombre.
     *  - clientes.identidad: el DNI (13 dígitos) del que no tiene RTN.
     *  - facturas.cliente_propietario y cliente_identidad: los datos con que
     *    salió la factura; consumidor_final: si salió a CONSUMIDOR FINAL
     *    (sin RTN y de hasta L 10,000). Las facturas de antes quedan como
     *    salieron (sin esos datos).
     */
    public function up(): void
    {
        Schema::table('clientes', function (Blueprint $table): void {
            $table->string('propietario', 120)->nullable()->after('nombre');
            $table->string('identidad', 13)->nullable()->after('rtn');
            $table->index('identidad');
        });

        Schema::table('facturas', function (Blueprint $table): void {
            $table->string('cliente_propietario', 120)->nullable()->after('cliente_rtn');
            $table->string('cliente_identidad', 13)->nullable()->after('cliente_propietario');
            $table->boolean('consumidor_final')->default(false)->after('cliente_identidad');
        });
    }

    public function down(): void
    {
        Schema::table('facturas', function (Blueprint $table): void {
            $table->dropColumn(['cliente_propietario', 'cliente_identidad', 'consumidor_final']);
        });

        Schema::table('clientes', function (Blueprint $table): void {
            $table->dropIndex(['identidad']);
            $table->dropColumn(['propietario', 'identidad']);
        });
    }
};
