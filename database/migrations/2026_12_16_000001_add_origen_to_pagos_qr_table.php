<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * [CAJA QR 2026-12-16] Origen del QR: portal (auto-servicio) o caja
     * (generado por el admin en oficina para pago presencial), y quién lo
     * generó. Null en filas legacy = portal.
     */
    public function up(): void
    {
        Schema::table('pagos_qr', function (Blueprint $table) {
            $table->string('origen', 10)->nullable()->default('portal')
                  ->after('glosa')
                  ->comment('portal | caja');
            $table->foreignId('generado_por_id')->nullable()->after('origen')
                  ->comment('Usuario admin que generó el QR en caja (null en portal)');
        });
    }

    public function down(): void
    {
        Schema::table('pagos_qr', function (Blueprint $table) {
            $table->dropColumn(['origen', 'generado_por_id']);
        });
    }
};
