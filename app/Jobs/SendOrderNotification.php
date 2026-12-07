<?php

namespace App\Jobs;

use App\Models\SentNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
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
        $notificationId = $this->notification->getKey();

        $lock = Cache::store('redis')
            ->lock("race-lab:notification:{$notificationId}", 30);

        if (! $lock->get()) {
            Log::info('REDIS LOCK LAB - lock ocupado', [
                'pid' => getmypid(),
                'notification_id' => $notificationId,
            ]);

            $this->release(15);

            return;
        }

        try {
            Log::info('REDIS LOCK LAB - lock adquirido', [
                'pid' => getmypid(),
                'notification_id' => $notificationId,
            ]);

            $status = SentNotification::query()
                ->findOrFail($notificationId)
                ->status;

            if (! in_array($status, ['pending', 'failed'], true)) {
                Log::info('REDIS LOCK LAB - processamento ignorado', [
                    'pid' => getmypid(),
                    'notification_id' => $notificationId,
                    'status' => $status,
                ]);

                return;
            }

            sleep(10);

            $updated = $this->notification->newQuery()
                ->whereKey($notificationId)
                ->whereIn('status', ['pending', 'failed'])
                ->update([
                    'status' => 'sent',
                    'sent_at' => now(),
                ]);

            Log::info('REDIS LOCK LAB - resultado', [
                'pid' => getmypid(),
                'notification_id' => $notificationId,
                'updated_rows' => $updated,
            ]);

            if ($updated === 1) {
                Log::info('Notificação do pedido processada com sucesso.', [
                    'notification_id' => $notificationId,
                    'order_id' => $this->notification->order_id,
                ]);
            }
        } finally {
            $released = $lock->release();

            Log::info('REDIS LOCK LAB - liberacao', [
                'pid' => getmypid(),
                'notification_id' => $notificationId,
                'released' => $released,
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
