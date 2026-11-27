<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Detalle y anulación de pedidos del e-commerce en api_ventas_referencias.
 *
 * - contacto_* / envio_* / total_cobrado / pagado_at / medio_pago: lo que informa
 *   la web al confirmar el pedido. Son informativos: lo que se factura sigue siendo
 *   el precio SIGAV de cada renglón de `ventas`, y el envío no se factura.
 * - anulado_at / anulado_por / anulado_motivo: pedido anulado desde "Ventas e-commerce"
 *   (se devolvió el stock y no se puede facturar).
 * Guarded con hasTable/hasColumn, mismo criterio que 2026_10_28_000000_ecommerce_facturacion.
 */
class EcommercePedidoDetalle extends Migration
{
    private const COLUMNAS = [
        'contacto_email', 'contacto_telefono',
        'envio_costo', 'envio_transportista', 'envio_modalidad', 'envio_direccion',
        'envio_ciudad', 'envio_provincia', 'envio_codigo_postal',
        'total_cobrado', 'pagado_at', 'medio_pago',
        'anulado_at', 'anulado_por', 'anulado_motivo',
    ];

    public function up()
    {
        if (!Schema::hasTable('api_ventas_referencias')) {
            return;
        }

        Schema::table('api_ventas_referencias', function (Blueprint $t) {
            $tabla = 'api_ventas_referencias';
            if (!Schema::hasColumn($tabla, 'contacto_email')) {
                $t->string('contacto_email', 255)->nullable();
            }
            if (!Schema::hasColumn($tabla, 'contacto_telefono')) {
                $t->string('contacto_telefono', 50)->nullable();
            }
            if (!Schema::hasColumn($tabla, 'envio_costo')) {
                $t->decimal('envio_costo', 10, 2)->nullable();
            }
            if (!Schema::hasColumn($tabla, 'envio_transportista')) {
                $t->string('envio_transportista', 50)->nullable();
            }
            if (!Schema::hasColumn($tabla, 'envio_modalidad')) {
                // "domicilio" | "retiro"
                $t->string('envio_modalidad', 20)->nullable();
            }
            if (!Schema::hasColumn($tabla, 'envio_direccion')) {
                $t->string('envio_direccion', 255)->nullable();
            }
            if (!Schema::hasColumn($tabla, 'envio_ciudad')) {
                $t->string('envio_ciudad', 100)->nullable();
            }
            if (!Schema::hasColumn($tabla, 'envio_provincia')) {
                $t->string('envio_provincia', 100)->nullable();
            }
            if (!Schema::hasColumn($tabla, 'envio_codigo_postal')) {
                $t->string('envio_codigo_postal', 20)->nullable();
            }
            if (!Schema::hasColumn($tabla, 'total_cobrado')) {
                // Lo que cobró la web (productos + envío). Informativo: no se factura.
                $t->decimal('total_cobrado', 12, 2)->nullable();
            }
            if (!Schema::hasColumn($tabla, 'pagado_at')) {
                $t->timestamp('pagado_at')->nullable();
            }
            if (!Schema::hasColumn($tabla, 'medio_pago')) {
                $t->string('medio_pago', 120)->nullable();
            }
            if (!Schema::hasColumn($tabla, 'anulado_at')) {
                $t->timestamp('anulado_at')->nullable();
            }
            if (!Schema::hasColumn($tabla, 'anulado_por')) {
                $t->string('anulado_por', 200)->nullable();
            }
            if (!Schema::hasColumn($tabla, 'anulado_motivo')) {
                $t->string('anulado_motivo', 500)->nullable();
            }
        });
    }

    public function down()
    {
        if (!Schema::hasTable('api_ventas_referencias')) {
            return;
        }
        $existentes = array_values(array_filter(self::COLUMNAS, function ($columna) {
            return Schema::hasColumn('api_ventas_referencias', $columna);
        }));
        if ($existentes) {
            Schema::table('api_ventas_referencias', function (Blueprint $t) use ($existentes) {
                $t->dropColumn($existentes);
            });
        }
    }
}
