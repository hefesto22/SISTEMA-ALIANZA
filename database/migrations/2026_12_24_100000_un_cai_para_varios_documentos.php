<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El SAR da un solo CAI para varios documentos y establecimientos
 * (2026-12-17, las solicitudes SAR-927 de alianza y de hosana): el mismo
 * CAI va en la factura (01), la nota de crédito (06), la de débito (07) y
 * la guía de remisión (08) de cada establecimiento. Cada uno es un renglón
 * de `cais`, así que el CAI deja de ser único solo: lo único es el CAI con
 * su establecimiento, punto de emisión y documento.
 *
 * Y la nota de crédito del SAR es el 06 (el 07 es la nota de débito): los
 * CAI que estaban como 07 pasan a 06.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cais', function (Blueprint $table): void {
            $table->dropUnique(['cai']);
            $table->unique(['cai', 'establecimiento', 'punto_emision', 'tipo_documento']);
        });

        DB::table('cais')->where('tipo_documento', '07')->update(['tipo_documento' => '06']);
    }

    public function down(): void
    {
        DB::table('cais')->where('tipo_documento', '06')->update(['tipo_documento' => '07']);

        Schema::table('cais', function (Blueprint $table): void {
            $table->dropUnique(['cai', 'establecimiento', 'punto_emision', 'tipo_documento']);
            $table->unique(['cai']);
        });
    }
};
