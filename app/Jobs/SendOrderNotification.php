<?php

namespace App\Jobs;

use Illuminate\Support\Facades\DB;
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
        $processed = DB::transaction(function (): bool {
            $notification = SentNotification::query()
                ->whereKey($this->notification->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            Log::info('LOCK LAB - bloqueio adquirido', [
                'pid' => getmypid(),
                'notification_id' => $notification->id,
                'status' => $notification->status,
            ]);

            if ($notification->status === 'sent') {
                return false;
            }

            // Apenas para simular uma operação demorada
            sleep(10);

            $notification->status = 'sent';
            $notification->sent_at = now();
            $notification->save();

            return true;
        });

        Log::info('LOCK LAB - resultado', [
            'pid' => getmypid(),
            'processed' => $processed,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        $this->notification->newQuery()
            ->whereKey($this->notification->getKey())
            ->where('status', 'pending')
            ->update(['status' => 'failed']);
    }
}
