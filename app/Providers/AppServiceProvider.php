<?php

namespace App\Providers;

use App\Services\Notifications\ClaimThenSend;
use App\Services\Notifications\NotificationSendingStrategy;
use App\Services\Notifications\ReadThenWrite;
use App\Services\Notifications\SimulatedNotificationProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SimulatedNotificationProvider::class, fn (): SimulatedNotificationProvider => new SimulatedNotificationProvider(
            minLatencyMs: (int) config('lab.latency_ms.min'),
            maxLatencyMs: (int) config('lab.latency_ms.max'),
            runId: (string) config('lab.run_id'),
        ));

        // Sem configuração, vale a versão C. Um valor desconhecido falha em vez
        // de cair no padrão: uma flag digitada errado não pode rodar outra
        // estratégia calada.
        $this->app->bind(NotificationSendingStrategy::class, fn (Application $app): NotificationSendingStrategy => match ($strategy = config('lab.notification_strategy') ?? ClaimThenSend::NAME) {
            ClaimThenSend::NAME => $app->make(ClaimThenSend::class),
            ReadThenWrite::NAME => $app->make(ReadThenWrite::class),
            default => throw new InvalidArgumentException("Estratégia de notificação desconhecida: '{$strategy}'."),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
