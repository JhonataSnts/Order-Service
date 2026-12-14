<?php

namespace Tests\Feature;

use App\Models\NotificationDelivery;
use App\Models\SentNotification;
use App\Services\Notifications\ClaimThenSend;
use App\Services\Notifications\DeliveryAttempt;
use App\Services\Notifications\NotificationSendingStrategy;
use App\Services\Notifications\ReadThenWrite;
use App\Services\Notifications\SimulatedNotificationProvider;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotificationSendingStrategyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Mantém o job criado pelo POST na fila, sem executá-lo.
        config(['queue.default' => 'database']);
    }

    /**
     * O phpunit.xml fixa NOTIFICATION_STRATEGY para isolar a suíte do .env
     * local. Por isso o padrão do código é verificado com a configuração
     * ausente, e não lendo o valor carregado.
     */
    public function test_claim_then_send_is_used_when_no_strategy_is_configured(): void
    {
        config(['lab.notification_strategy' => null]);

        $this->assertInstanceOf(ClaimThenSend::class, app(NotificationSendingStrategy::class));
    }

    public function test_the_suite_runs_with_claim_then_send_regardless_of_local_env(): void
    {
        $this->assertSame(ClaimThenSend::NAME, config('lab.notification_strategy'));
    }

    public function test_read_then_write_can_be_selected(): void
    {
        config(['lab.notification_strategy' => ReadThenWrite::NAME]);

        $this->assertInstanceOf(ReadThenWrite::class, app(NotificationSendingStrategy::class));
    }

    public function test_an_unknown_strategy_is_rejected_instead_of_falling_back(): void
    {
        config(['lab.notification_strategy' => 'read_then_writ']);

        $this->expectException(InvalidArgumentException::class);

        app(NotificationSendingStrategy::class);
    }

    #[DataProvider('strategies')]
    public function test_a_pending_notification_is_sent_once_and_marked_sent(string $strategyClass): void
    {
        $notificationId = $this->createPendingNotification();
        $strategy = $this->strategy($strategyClass, $this->provider());

        $this->assertTrue($strategy->send($notificationId, new DeliveryAttempt('job-a', 1)));

        $this->assertDatabaseHas('sent_notifications', ['id' => $notificationId, 'status' => 'sent']);
        $delivery = NotificationDelivery::sole();
        $this->assertSame($notificationId, $delivery->notification_id);
        $this->assertSame($strategy->name(), $delivery->strategy);
    }

    #[DataProvider('strategies')]
    public function test_a_sent_notification_is_not_sent_again(string $strategyClass): void
    {
        $notificationId = $this->createPendingNotification();
        $strategy = $this->strategy($strategyClass, $this->provider());

        $strategy->send($notificationId, new DeliveryAttempt('job-a', 1));
        $this->assertFalse($strategy->send($notificationId, new DeliveryAttempt('job-b', 1)));

        $this->assertDatabaseCount('notification_deliveries', 1);
    }

    #[DataProvider('strategies')]
    public function test_a_failed_notification_can_be_sent(string $strategyClass): void
    {
        $notificationId = $this->createPendingNotification();
        SentNotification::whereKey($notificationId)->update(['status' => 'failed']);

        $sent = $this->strategy($strategyClass, $this->provider())
            ->send($notificationId, new DeliveryAttempt('job-a', 1));

        $this->assertTrue($sent);
        $this->assertDatabaseCount('notification_deliveries', 1);
    }

    /**
     * Uma segunda tentativa roda durante a latência da primeira: é a janela
     * da race, reproduzida sem depender do escalonamento dos processos.
     */
    public function test_read_then_write_sends_twice_when_a_second_attempt_runs_during_the_first_delivery(): void
    {
        $notificationId = $this->createPendingNotification();

        $this->sendWithSecondAttemptDuringDelivery(ReadThenWrite::class, $notificationId);

        $this->assertDatabaseCount('notification_deliveries', 2);
        $this->assertEqualsCanonicalizing(
            ['job-first', 'job-second'],
            NotificationDelivery::pluck('job_uuid')->all(),
        );
    }

    public function test_claim_then_send_sends_once_when_a_second_attempt_runs_during_the_first_delivery(): void
    {
        $notificationId = $this->createPendingNotification();

        $this->sendWithSecondAttemptDuringDelivery(ClaimThenSend::class, $notificationId);

        $this->assertSame('job-first', NotificationDelivery::sole()->job_uuid);
    }

    public function test_claim_then_send_marks_sent_before_the_delivery_happens(): void
    {
        $notificationId = $this->createPendingNotification();
        $statusDuringDelivery = null;
        $provider = $this->provider(function () use ($notificationId, &$statusDuringDelivery): void {
            $statusDuringDelivery = SentNotification::whereKey($notificationId)->value('status');
        });

        (new ClaimThenSend($provider))->send($notificationId, new DeliveryAttempt('job-a', 1));

        // A base do post 2: um kill -9 neste ponto deixaria 'sent' sem envio.
        $this->assertSame('sent', $statusDuringDelivery);
    }

    public function test_read_then_write_keeps_pending_until_the_delivery_finishes(): void
    {
        $notificationId = $this->createPendingNotification();
        $statusDuringDelivery = null;
        $provider = $this->provider(function () use ($notificationId, &$statusDuringDelivery): void {
            $statusDuringDelivery = SentNotification::whereKey($notificationId)->value('status');
        });

        (new ReadThenWrite($provider))->send($notificationId, new DeliveryAttempt('job-a', 1));

        $this->assertSame('pending', $statusDuringDelivery);
    }

    public function test_the_delivery_records_run_strategy_worker_and_attempt(): void
    {
        $notificationId = $this->createPendingNotification();
        $provider = new SimulatedNotificationProvider(0, 0, 'run-xyz');

        (new ReadThenWrite($provider))->send($notificationId, new DeliveryAttempt('job-a', 2));

        $delivery = NotificationDelivery::sole();
        $this->assertSame('run-xyz', $delivery->run_id);
        $this->assertSame(ReadThenWrite::NAME, $delivery->strategy);
        $this->assertSame(getmypid(), $delivery->worker_pid);
        $this->assertSame('job-a', $delivery->job_uuid);
        $this->assertSame(2, $delivery->attempt);
        $this->assertSame(0, $delivery->latency_ms);
        $this->assertTrue($delivery->finished_at->greaterThanOrEqualTo($delivery->started_at));
    }

    public function test_the_queued_job_records_its_payload_uuid_and_attempt(): void
    {
        $this->createPendingNotification();
        $payloadUuid = json_decode(DB::table('jobs')->sole()->payload, true)['uuid'];

        $this->artisan('queue:work database --once --sleep=0')->assertSuccessful();

        $delivery = NotificationDelivery::sole();
        $this->assertSame($payloadUuid, $delivery->job_uuid);
        $this->assertSame(1, $delivery->attempt);
        $this->assertSame(ClaimThenSend::NAME, $delivery->strategy);
        $this->assertSame('testing', $delivery->run_id);
    }

    public function test_the_provider_rejects_an_invalid_latency_range(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SimulatedNotificationProvider(300, 100, 'run-xyz');
    }

    public static function strategies(): array
    {
        return [
            'versão B' => [ReadThenWrite::class],
            'versão C' => [ClaimThenSend::class],
        ];
    }

    private function sendWithSecondAttemptDuringDelivery(string $strategyClass, int $notificationId): void
    {
        $strategy = null;
        $provider = $this->provider(function () use (&$strategy, $notificationId): void {
            /** @var NotificationSendingStrategy $strategy atribuída antes do primeiro envio */
            $strategy->send($notificationId, new DeliveryAttempt('job-second', 1));
        });
        $strategy = $this->strategy($strategyClass, $provider);

        $strategy->send($notificationId, new DeliveryAttempt('job-first', 1));
    }

    /**
     * Provedor sem latência real. O callback roda uma única vez, no lugar da
     * espera do primeiro envio.
     */
    private function provider(?Closure $duringFirstDelivery = null): SimulatedNotificationProvider
    {
        return new class($duringFirstDelivery) extends SimulatedNotificationProvider
        {
            public function __construct(private ?Closure $duringFirstDelivery)
            {
                parent::__construct(0, 0, 'test');
            }

            protected function wait(int $milliseconds): void
            {
                $callback = $this->duringFirstDelivery;
                $this->duringFirstDelivery = null;

                $callback?->__invoke();
            }
        };
    }

    private function strategy(string $strategyClass, SimulatedNotificationProvider $provider): NotificationSendingStrategy
    {
        return new $strategyClass($provider);
    }

    private function createPendingNotification(): int
    {
        $this->postJson('/api/orders', [
            'customer_id' => 1,
            'items' => [['product_id' => 101, 'quantity' => 1]],
        ])->assertCreated();

        return SentNotification::sole()->id;
    }
}
