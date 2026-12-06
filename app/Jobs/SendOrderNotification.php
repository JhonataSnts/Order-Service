<?php

namespace App\Jobs;

use App\Models\SentNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendOrderNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [10, 30];

    public function __construct(public SentNotification $notification) {}

    public function handle(): void
    {
        $updated = $this->notification->newQuery()
            ->whereKey($this->notification->getKey())
            ->whereIn('status', ['pending', 'failed'])
            ->update(['status' => 'sent', 'sent_at' => now()]);

        if ($updated === 1) {
            Log::info('Notificação do pedido processada com sucesso.', [
                'notification_id' => $this->notification->getKey(),
                'order_id' => $this->notification->order_id,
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
