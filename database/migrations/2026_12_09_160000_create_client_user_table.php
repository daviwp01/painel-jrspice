<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vínculo N:N usuário ↔ empresa: um usuário passa a ver contratos de
 * várias empresas (Meus Produtos). users.client_id continua existindo como
 * empresa primária (compatibilidade) e é copiado para o pivot no backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_user', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->unique(['user_id', 'client_id']);
        });

        DB::table('client_user')->insertUsing(
            ['user_id', 'client_id'],
            DB::table('users')->whereNotNull('client_id')->select('id', 'client_id'),
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('client_user');
    }
};
