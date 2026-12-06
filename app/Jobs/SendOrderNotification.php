<?php

namespace App\Jobs;

use App\Models\SentNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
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
        $notification = SentNotification::query()
            ->findOrFail($this->notification->getKey());

        $version = (int) $notification->version;

        Log::info('OPTIMISTIC LAB - leitura realizada', [
            'pid' => getmypid(),
            'notification_id' => $notification->id,
            'status' => $notification->status,
            'version' => $version,
        ]);

        if (!in_array($notification->status, ['pending', 'failed'], true)) {
            return;
        }

        sleep(10);

        $updated = SentNotification::query()
            ->whereKey($notification->getKey())
            ->where('version', $version)
            ->whereIn('status', ['pending', 'failed'])
            ->update([
                'status' => 'sent',
                'sent_at' => now(),
                'version' => DB::raw('version + 1'),
            ]);

        Log::info('OPTIMISTIC LAB - resultado', [
            'pid' => getmypid(),
            'notification_id' => $notification->id,
            'expected_version' => $version,
            'updated_rows' => $updated,
        ]);

        if ($updated === 1) {
            Log::info('Notificação processada com sucesso.', [
                'notification_id' => $notification->id,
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
