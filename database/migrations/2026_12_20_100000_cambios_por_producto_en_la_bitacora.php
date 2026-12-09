<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lo que cambió de cada producto en la bitácora del manifiesto
     * (App\Models\Bitacora::$cambios): al cambiar la preventa, al validar y
     * al corregir, de cuánto a cuánto. Lo de antes queda vacío (null): ahí
     * no se anotaba.
     */
    public function up(): void
    {
        Schema::table('bitacoras', function (Blueprint $table): void {
            $table->jsonb('cambios')->nullable()->after('detalle');
        });
    }

    public function down(): void
    {
        Schema::table('bitacoras', function (Blueprint $table): void {
            $table->dropColumn('cambios');
        });
    }
};
