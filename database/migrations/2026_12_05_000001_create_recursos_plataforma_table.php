<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('recursos_plataforma')) {
            Schema::create('recursos_plataforma', function (Blueprint $table): void {
                $table->id();
                $table->string('tipo', 30)->index(); // tutorial | manual | blog | evento
                $table->string('titulo', 200);
                $table->text('descripcion')->nullable();
                $table->longText('contenido')->nullable();
                $table->string('url', 500)->nullable();
                $table->string('archivo_ruta', 500)->nullable();
                $table->string('archivo_nombre', 255)->nullable();
                $table->dateTime('fecha_evento')->nullable();
                $table->string('lugar_evento', 200)->nullable();
                $table->boolean('publicado')->default(true)->index();
                $table->integer('orden')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('recursos_plataforma');
    }
};

