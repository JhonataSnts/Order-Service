<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Experimento #006: um envio confirmado pelo provedor externo simulado.
 */
class NotificationDelivery extends Model
{
    public $timestamps = false;

    /**
     * Sem este formato, o Laravel grava datas como 'Y-m-d H:i:s' e descarta
     * os microssegundos antes de chegarem à coluna DATETIME(6).
     */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'run_id',
        'notification_id',
        'strategy',
        'worker_pid',
        'job_uuid',
        'attempt',
        'latency_ms',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'notification_id' => 'integer',
            'worker_pid' => 'integer',
            'attempt' => 'integer',
            'latency_ms' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
