<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('contratos')) {
            Schema::create('contratos', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('dependencia_id')->index();
                $table->unsignedBigInteger('area_id')->nullable()->index();
                $table->string('tipo', 20)->default('contrato');
                $table->string('numero', 100);
                $table->text('descripcion')->nullable();
                $table->unsignedInteger('cantidad_partidas')->default(1);
                $table->string('estatus', 20)->default('activo');
                $table->timestamps();
                $table->softDeletes();

                $table->index(['dependencia_id', 'numero']);
            });
        }

        if (Schema::hasTable('servicios') && ! Schema::hasColumn('servicios', 'contrato_id')) {
            Schema::table('servicios', function (Blueprint $table): void {
                $table->unsignedBigInteger('contrato_id')->nullable()->after('equipo_id')->index();
                $table->unsignedInteger('partida_numero')->nullable()->after('contrato_id');
            });
        }

        if (Schema::hasTable('tickets') && ! Schema::hasColumn('tickets', 'contrato_id')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->unsignedBigInteger('contrato_id')->nullable()->after('equipo_id')->index();
                $table->unsignedInteger('partida_numero')->nullable()->after('contrato_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('tickets') && Schema::hasColumn('tickets', 'contrato_id')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->dropColumn(['contrato_id', 'partida_numero']);
            });
        }

        if (Schema::hasTable('servicios') && Schema::hasColumn('servicios', 'contrato_id')) {
            Schema::table('servicios', function (Blueprint $table): void {
                $table->dropColumn(['contrato_id', 'partida_numero']);
            });
        }

        Schema::dropIfExists('contratos');
    }
};

