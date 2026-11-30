<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bitácora de cada manifiesto (App\Models\Bitacora): lo que se hizo y
     * quién. Lo de antes se rehace con lo que quedó guardado en los pedidos,
     * las facturas, las devoluciones, las órdenes de cambio y las
     * liquidaciones (las copias de antes no tienen quién ni cuándo).
     */
    public function up(): void
    {
        Schema::create('bitacoras', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('manifiesto_id')->constrained('manifiestos')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('pedido_id')->nullable()->constrained('pedidos')->nullOnDelete();
            $table->string('accion', 30);
            $table->string('detalle', 500);
            $table->timestamp('created_at')->nullable();

            $table->index(['manifiesto_id', 'created_at']);
        });

        $this->loDeAntes();
    }

    public function down(): void
    {
        Schema::dropIfExists('bitacoras');
    }

    private function loDeAntes(): void
    {
        $dinero = fn (string $columna): string => "'L. ' || to_char({$columna}, 'FM999,999,999,990.00')";
        $insertar = 'INSERT INTO bitacoras (manifiesto_id, user_id, pedido_id, accion, detalle, created_at) ';

        // Se abrió con su primera preventa.
        DB::statement($insertar.<<<'SQL'
            SELECT m.id, primera.vendedor_id, primera.id, 'abrio', 'Con la primera preventa del día', COALESCE(primera.created_at, m.created_at)
            FROM manifiestos m
            LEFT JOIN LATERAL (
                SELECT p.id, p.vendedor_id, p.created_at FROM pedidos p WHERE p.manifiesto_id = m.id ORDER BY p.created_at, p.id LIMIT 1
            ) primera ON true
            SQL);

        // Las preventas.
        DB::statement($insertar.<<<'SQL'
            SELECT p.manifiesto_id, p.vendedor_id, p.id, 'preventa', COALESCE(p.numero, '') || ' · ' || c.nombre, p.created_at
            FROM pedidos p JOIN clientes c ON c.id = p.cliente_id
            WHERE p.manifiesto_id IS NOT NULL
            SQL);

        // Validados y corregidos (de los corregidos, la última vez).
        DB::statement($insertar."
            SELECT p.manifiesto_id, p.validado_por, p.id, 'valido', COALESCE(p.numero, '') || ' · ' || c.nombre || ' · ' || {$dinero('p.total')}, p.validado_at
            FROM pedidos p JOIN clientes c ON c.id = p.cliente_id
            WHERE p.manifiesto_id IS NOT NULL AND p.validado_at IS NOT NULL
        ");
        DB::statement($insertar."
            SELECT p.manifiesto_id, p.corregido_por, p.id, 'corrigio', COALESCE(p.numero, '') || ' · ' || c.nombre || ' · quedó en ' || {$dinero('p.total')}, p.corregido_at
            FROM pedidos p JOIN clientes c ON c.id = p.cliente_id
            WHERE p.manifiesto_id IS NOT NULL AND p.corregido_at IS NOT NULL
        ");

        // Facturas: la impresión, el "no salió" (la última vez) y la anulación.
        DB::statement($insertar."
            SELECT f.manifiesto_id, f.emitida_por, f.pedido_id, 'imprimio',
                   f.numero || ' · ' || COALESCE(p.numero, '') || ' · ' || f.cliente_nombre || ' · ' || {$dinero('f.total')}
                   || COALESCE(' · sustituye a la ' || r.numero, ''),
                   f.fecha_emision
            FROM facturas f JOIN pedidos p ON p.id = f.pedido_id LEFT JOIN facturas r ON r.id = f.reemplaza_a_id
            WHERE f.manifiesto_id IS NOT NULL
        ");
        DB::statement($insertar.<<<'SQL'
            SELECT f.manifiesto_id, f.reintento_por, f.pedido_id, 'no_salio', f.numero || ' · ' || f.cliente_nombre, f.reintento_at
            FROM facturas f
            WHERE f.manifiesto_id IS NOT NULL AND f.reintento_at IS NOT NULL
            SQL);
        DB::statement($insertar.<<<'SQL'
            SELECT f.manifiesto_id, f.anulada_por, f.pedido_id, 'anulo_factura', f.numero || ' · ' || f.cliente_nombre || COALESCE(' · ' || f.motivo_anulacion, ''), f.anulada_at
            FROM facturas f
            WHERE f.manifiesto_id IS NOT NULL AND f.anulada_at IS NOT NULL
            SQL);

        // Devoluciones (en el manifiesto de su factura).
        DB::statement($insertar."
            SELECT COALESCE(f.manifiesto_id, p.manifiesto_id), d.user_id, d.pedido_id, 'devolucion',
                   COALESCE(d.numero, '') || ' · ' || CASE d.tipo WHEN 'credito' THEN 'Crédito' ELSE 'Cambio' END
                   || CASE WHEN d.falto THEN ' (le faltó)' ELSE '' END
                   || ' · ' || COALESCE(p.numero, '') || ' · ' || c.nombre || ' · ' || {$dinero('d.total')},
                   d.created_at
            FROM devoluciones d JOIN pedidos p ON p.id = d.pedido_id JOIN clientes c ON c.id = d.cliente_id LEFT JOIN facturas f ON f.id = d.factura_id
            WHERE COALESCE(f.manifiesto_id, p.manifiesto_id) IS NOT NULL
        ");

        // Órdenes de cambio que salieron con el manifiesto.
        DB::statement($insertar.<<<'SQL'
            SELECT r.manifiesto_id, NULL, NULL, 'orden', COALESCE(r.numero, '') || ' · ' || c.nombre || ' · salió de la bodega', r.impresa_at
            FROM reposiciones r JOIN clientes c ON c.id = r.cliente_id
            WHERE r.manifiesto_id IS NOT NULL AND r.impresa_at IS NOT NULL
            SQL);

        // La liquidación: cuándo se abrió y cuándo se liquidó, con el cuadre.
        DB::statement($insertar.<<<'SQL'
            SELECT g.manifiesto_id, g.created_by, NULL, 'abrio_liquidacion', 'Empezó a liquidar', g.created_at
            FROM cargas g
            WHERE g.manifiesto_id IS NOT NULL
            SQL);
        DB::statement($insertar."
            SELECT g.manifiesto_id, g.liquidada_por, NULL, 'liquido',
                   'Debía traer ' || {$dinero('COALESCE(g.debe_traer, 0)')} || ' · trajo ' || {$dinero('COALESCE(g.trajo, 0)')} || ' · '
                   || CASE WHEN ABS(COALESCE(g.diferencia, 0)) < 0.005 THEN 'Cuadra'
                           WHEN g.diferencia < 0 THEN 'Falta ' || {$dinero('ABS(g.diferencia)')}
                           ELSE 'Sobra ' || {$dinero('g.diferencia')} END,
                   g.liquidada_at
            FROM cargas g
            WHERE g.manifiesto_id IS NOT NULL AND g.liquidada_at IS NOT NULL
        ");
    }
};
