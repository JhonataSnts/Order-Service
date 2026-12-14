<?php

namespace App\Jobs;

use App\Models\SentNotification;
use App\Services\Notifications\DeliveryAttempt;
use App\Services\Notifications\NotificationSendingStrategy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SendOrderNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [10, 30];

    public function __construct(public SentNotification $notification) {}

    public function handle(): void
    {
        $strategy = app(NotificationSendingStrategy::class);

        $sent = $strategy->send($this->notification->getKey(), new DeliveryAttempt(
            // Sem job de fila (handle() chamado direto), cada chamada conta
            // como um job distinto.
            jobUuid: $this->job?->uuid() ?? (string) Str::uuid(),
            attempt: $this->attempts(),
        ));

        if ($sent) {
            Log::info('Notificação do pedido processada com sucesso.', [
                'notification_id' => $this->notification->getKey(),
                'order_id' => $this->notification->order_id,
                'strategy' => $strategy->name(),
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->notification->newQuery()
            ->whereKey($this->notification->getKey())
            ->where('status', 'pending')
            ->update(['status' => 'failed']);
    }
}
