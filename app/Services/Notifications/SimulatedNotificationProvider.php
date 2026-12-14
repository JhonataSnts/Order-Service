<?php

namespace App\Services\Notifications;

use App\Models\NotificationDelivery;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Experimento #006: simula a chamada a um provedor externo de notificações.
 *
 * A latência modela o tempo de uma chamada HTTP; não foi medida em um
 * provedor real. A linha em notification_deliveries só é gravada depois da
 * latência: ela representa um envio que o provedor recebeu e confirmou. Se o
 * processo morrer durante a espera, nenhum envio fica registrado.
 *
 * Limitação: aqui "o provedor recebeu" e "o chamador soube" são o mesmo
 * instante. Na realidade, a resposta pode se perder depois do recebimento.
 */
class SimulatedNotificationProvider
{
    public function __construct(
        private readonly int $minLatencyMs,
        private readonly int $maxLatencyMs,
        private readonly string $runId,
    ) {
        if ($minLatencyMs < 0 || $maxLatencyMs < $minLatencyMs) {
            throw new InvalidArgumentException(
                "Latência inválida: mínimo {$minLatencyMs} ms, máximo {$maxLatencyMs} ms."
            );
        }
    }

    public function deliver(int $notificationId, string $strategy, DeliveryAttempt $attempt): NotificationDelivery
    {
        $latencyMs = random_int($this->minLatencyMs, $this->maxLatencyMs);

        $startedAt = Carbon::now();
        $this->wait($latencyMs);
        $finishedAt = Carbon::now();

        return NotificationDelivery::create([
            'run_id' => $this->runId,
            'notification_id' => $notificationId,
            'strategy' => $strategy,
            'worker_pid' => getmypid(),
            'job_uuid' => $attempt->jobUuid,
            'attempt' => $attempt->attempt,
            'latency_ms' => $latencyMs,
            'started_at' => $startedAt,
            'finished_at' => $finishedAt,
        ]);
    }

    protected function wait(int $milliseconds): void
    {
        if ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
    }
}
