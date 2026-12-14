<?php

/*
 * Configuração do Experimento #006.
 *
 * Workers leem estes valores ao iniciar. Depois de mudar o .env:
 * php artisan config:cache e reiniciar os workers.
 */
return [

    // claim_then_send (C) ou read_then_write (B, vulnerável). Ausente, o
    // AppServiceProvider usa claim_then_send.
    'notification_strategy' => env('NOTIFICATION_STRATEGY'),

    // Identifica a rodada em cada linha de notification_deliveries.
    'run_id' => env('LAB_RUN_ID', 'unset'),

    // Latência sorteada do provedor simulado, em milissegundos.
    'latency_ms' => [
        'min' => (int) env('LAB_LATENCY_MIN_MS', 100),
        'max' => (int) env('LAB_LATENCY_MAX_MS', 300),
    ],

];
