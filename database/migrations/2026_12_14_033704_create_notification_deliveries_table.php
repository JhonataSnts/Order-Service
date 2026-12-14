<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Experimento #006: simula os registros de um provedor externo de notificações.
 *
 * Cada linha representa um envio confirmado pelo provedor.
 * Sem UNIQUE em notification_id: a duplicação é o que o experimento mede.
 * Sem chave estrangeira: estes dados pertencem a outro sistema e precisam
 * sobreviver ao reset das tabelas do Order Service entre as rodadas.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->string('run_id', 64);
            $table->unsignedBigInteger('notification_id');
            $table->string('strategy', 32);
            $table->unsignedInteger('worker_pid');
            $table->char('job_uuid', 36);
            $table->unsignedTinyInteger('attempt');
            $table->unsignedSmallInteger('latency_ms');
            $table->dateTime('started_at', 6);
            $table->dateTime('finished_at', 6);

            $table->index(['run_id', 'notification_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
    }
};
