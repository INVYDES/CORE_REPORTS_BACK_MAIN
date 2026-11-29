<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('config_panel_usuarios')) {
            Schema::create('config_panel_usuarios', function (Blueprint $table) {
                $table->id();
                $table->string('usuario', 120)->unique();
                $table->string('nombre', 150)->nullable();
                $table->string('password');
                $table->boolean('es_un_solo_uso')->default(false);
                $table->timestamp('usado_en')->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamp('ultimo_acceso')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('config_panel_tokens')) {
            Schema::create('config_panel_tokens', function (Blueprint $table) {
                $table->id();
                $table->foreignId('config_panel_usuario_id')
                    ->constrained('config_panel_usuarios')
                    ->cascadeOnDelete();
                $table->string('token_hash', 64)->unique();
                $table->string('tipo', 20)->default('session'); // setup | session
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 500)->nullable();
                $table->timestamp('expires_at');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();

                $table->index(['tipo', 'expires_at']);
            });
        }

        if (! Schema::hasTable('configuracion_plataforma')) {
            Schema::create('configuracion_plataforma', function (Blueprint $table) {
                $table->id();
                $table->string('clave', 100)->unique();
                $table->string('grupo', 40)->index(); // pagos | correo
                $table->text('valor')->nullable();
                $table->boolean('cifrado')->default(false);
                $table->string('actualizado_por', 120)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('config_panel_tokens');
        Schema::dropIfExists('config_panel_usuarios');
        Schema::dropIfExists('configuracion_plataforma');
    }
};

