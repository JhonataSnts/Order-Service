<?php

namespace Tests\Feature;

use App\Models\NotificationDelivery;
use App\Models\SentNotification;
use App\Services\CreateOrderService;
use App\Services\Notifications\ClaimThenSend;
use App\Services\Notifications\ReadThenWrite;
use App\Support\Lab\LabQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Prompts\Prompt;
use Tests\TestCase;

class LabCommandsTest extends TestCase
{
    use RefreshDatabase;

    private const RUN = 'testing';

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
        Http::preventStrayRequests();
    }

    // lab:prepare-run

    public function test_adjacent_spacing_puts_each_notification_copies_next_to_its_original(): void
    {
        $this->fakeOrdersApi();

        $this->prepareRun(['--spacing' => 'adjacent', '--orders' => 3])->assertSuccessful();

        [$a, $b, $c] = SentNotification::orderBy('id')->pluck('id')->all();
        $this->assertSame([$a, $a, $a, $b, $b, $b, $c, $c, $c], LabQueue::notificationIdsInDeliveryOrder());
        Http::assertSentCount(3);
    }

    public function test_spread_spacing_enqueues_all_originals_before_the_copies(): void
    {
        $this->fakeOrdersApi();

        $this->prepareRun(['--spacing' => 'spread', '--orders' => 3])->assertSuccessful();

        [$a, $b, $c] = SentNotification::orderBy('id')->pluck('id')->all();
        $this->assertSame([$a, $b, $c, $a, $b, $c, $a, $b, $c], LabQueue::notificationIdsInDeliveryOrder());
    }

    public function test_prepare_refuses_a_run_id_different_from_the_loaded_configuration(): void
    {
        $this->fakeOrdersApi();

        $this->prepareRun(['--run' => '006-B-adjacent-r1'])
            ->expectsOutputToContain('LAB_RUN_ID=testing')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_prepare_refuses_a_strategy_different_from_the_effective_one(): void
    {
        $this->fakeOrdersApi();

        $this->prepareRun(['--strategy' => ReadThenWrite::NAME])
            ->expectsOutputToContain('a estratégia efetiva é claim_then_send')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_prepare_refuses_an_unknown_spacing(): void
    {
        $this->fakeOrdersApi();

        $this->prepareRun(['--spacing' => 'juntas'])->assertFailed();

        Http::assertNothingSent();
    }

    public function test_prepare_requires_a_clean_state(): void
    {
        $this->createNotification();
        $this->fakeOrdersApi();

        $this->prepareRun()->expectsOutputToContain('Rode lab:reset')->assertFailed();

        Http::assertNothingSent();
    }

    public function test_prepare_refuses_a_run_id_that_already_has_deliveries(): void
    {
        NotificationDelivery::create($this->delivery(999, 'job-old', '10:00:00.000000', '10:00:00.100000'));
        $this->fakeOrdersApi();

        $this->prepareRun()->expectsOutputToContain('Use outro LAB_RUN_ID')->assertFailed();

        Http::assertNothingSent();
    }

    public function test_prepare_stops_at_the_first_order_that_is_not_created(): void
    {
        Http::fake(['*/api/orders' => Http::response(['message' => 'erro'], 422)]);

        $this->prepareRun()->expectsOutputToContain('HTTP 422')->assertFailed();

        Http::assertSentCount(1);
    }

    public function test_prepare_detects_a_web_server_writing_to_another_database(): void
    {
        // O servidor responde 201, mas grava em outro banco: nada chega aqui.
        Http::fake(['*/api/orders' => Http::response(['order_id' => 1], 201)]);

        $this->prepareRun()
            ->expectsOutputToContain('O servidor web provavelmente usa outro banco')
            ->assertFailed();

        Http::assertSentCount(1);
    }

    public function test_prepare_detects_a_web_server_using_another_queue(): void
    {
        // Mesmo banco, mas a fila do servidor não é a database deste banco.
        Http::fake(['*/api/orders' => function (Request $request) {
            $order = app(CreateOrderService::class)->create($request->data());
            DB::table('jobs')->delete();

            return Http::response(['order_id' => $order->id], 201);
        }]);

        $this->prepareRun()
            ->expectsOutputToContain('outra QUEUE_CONNECTION')
            ->assertFailed();

        Http::assertSentCount(1);
    }

    // lab:reset

    public function test_reset_clears_the_round_but_keeps_deliveries_and_ids_keep_growing(): void
    {
        $firstId = $this->createNotification();
        NotificationDelivery::create($this->delivery($firstId, 'job-a', '10:00:00.000000', '10:00:00.100000'));
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => '{}', 'exception' => 'x', 'failed_at' => now(),
        ]);

        $this->artisan('lab:reset')->assertSuccessful();

        foreach (['orders', 'order_items', 'sent_notifications', 'jobs', 'failed_jobs'] as $table) {
            $this->assertDatabaseEmpty($table);
        }
        $this->assertDatabaseCount('notification_deliveries', 1);
        $this->assertGreaterThan($firstId, $this->createNotification());
    }

    public function test_reset_refuses_while_a_job_is_reserved(): void
    {
        $this->createNotification();
        DB::table('jobs')->update(['reserved_at' => now()->timestamp]);

        $this->artisan('lab:reset')->expectsOutputToContain('reservado')->assertFailed();

        $this->assertDatabaseCount('orders', 1);
    }

    public function test_reset_asks_for_confirmation_in_production(): void
    {
        $this->createNotification();
        $this->app->detectEnvironment(fn (): string => 'production');

        // Fora do ambiente 'testing', o Laravel só usa a pergunta do Symfony (que o
        // expectsConfirmation responde) no Windows. No Linux sem TTY, como no CI, o
        // Laravel Prompts devolve o padrão sem perguntar. Força o mesmo caminho dos
        // testes em qualquer sistema; o Prompt::flushState() do tearDown desfaz isso.
        Prompt::fallbackWhen(true);

        $this->artisan('lab:reset')
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->assertFailed();

        $this->assertDatabaseCount('orders', 1);
    }

    // lab:report

    public function test_report_counts_duplicates_by_cause_overlaps_and_lost_sends(): void
    {
        [$race, $retry, $single, $lost, $secondWindow] = $this->finishedRoundWith(5);

        // Race: dois jobs distintos, envios sobrepostos em workers diferentes.
        NotificationDelivery::create($this->delivery($race, 'job-1', '10:00:00.000000', '10:00:00.200000', pid: 101));
        NotificationDelivery::create($this->delivery($race, 'job-2', '10:00:00.150000', '10:00:00.350000', pid: 102));
        // Segunda janela da versão B: jobs distintos, sem sobreposição, 0,4 ms de intervalo.
        NotificationDelivery::create($this->delivery($secondWindow, 'job-5', '10:00:03.000000', '10:00:03.200000', pid: 101));
        NotificationDelivery::create($this->delivery($secondWindow, 'job-6', '10:00:03.200400', '10:00:03.400000', pid: 102));
        // Retry: o mesmo job enviou duas vezes, sem sobreposição.
        NotificationDelivery::create($this->delivery($retry, 'job-3', '10:00:01.000000', '10:00:01.100000', attempt: 1));
        NotificationDelivery::create($this->delivery($retry, 'job-3', '10:01:31.000000', '10:01:31.250000', attempt: 2));
        NotificationDelivery::create($this->delivery($single, 'job-4', '10:00:02.000000', '10:00:02.300000'));
        SentNotification::whereKey($lost)->update(['status' => 'sent']);

        [$exitCode, $output] = $this->report();

        $this->assertSame(0, $exitCode);
        $this->assertTrue($output['passed']);
        $report = $output['report'];
        $this->assertSame(7, $report['deliveries']['total']);
        $this->assertSame(['notifications' => 3, 'extra_sends' => 3, 'max_sends_per_notification' => 2,
            'from_distinct_jobs' => 2, 'from_retry_only' => 1, 'overlapping_pairs' => 1,
            'overlapping_pairs_across_workers' => 1], $report['duplicates']);

        // A sobreposição só enxerga a race da primeira janela; o intervalo
        // entre envios consecutivos mostra também a da segunda.
        $consecutive = $report['consecutive_sends'];
        $this->assertSame(2, $consecutive['distinct_job_pairs']);
        $this->assertSame(['overlap' => 1, '0-1ms' => 1, '1-10ms' => 0, '10-100ms' => 0, '100ms-1s' => 0, '1s+' => 0],
            $consecutive['distinct_job_pairs_by_gap']);
        $this->assertSame(1, $consecutive['same_job_pairs']);
        $gaps = collect($consecutive['pairs'])->mapWithKeys(fn (array $pair): array => [$pair['notification_id'] => $pair]);
        $this->assertEquals(-50.0, $gaps[$race]['gap_ms']);
        $this->assertEquals(0.4, $gaps[$secondWindow]['gap_ms']);
        $this->assertFalse($gaps[$secondWindow]['same_worker']);
        $this->assertEquals(89900.0, $gaps[$retry]['gap_ms']);
        $this->assertTrue($gaps[$retry]['same_job']);
        $this->assertSame([1, 2], [$gaps[$retry]['first']['attempt'], $gaps[$retry]['second']['attempt']]);
        $this->assertSame(1, $report['notifications']['sent_without_delivery']);
        $this->assertSame('2026-12-14 10:00:00.000000', $report['timing']['first_started_at']);
        $this->assertSame('2026-12-14 10:01:31.250000', $report['timing']['last_finished_at']);
        $this->assertEquals(91250.0, $report['timing']['duration_ms']);
    }

    public function test_report_fails_when_a_delivery_used_another_strategy(): void
    {
        [$a, $b] = $this->finishedRoundWith(2);
        NotificationDelivery::create($this->delivery($a, 'job-1', '10:00:00.000000', '10:00:00.100000'));
        NotificationDelivery::create([
            ...$this->delivery($b, 'job-2', '10:00:00.000000', '10:00:00.100000'),
            'strategy' => ReadThenWrite::NAME,
        ]);

        [$exitCode, $output] = $this->report();

        $this->assertSame(1, $exitCode);
        $this->assertFalse($this->check($output, 'Todos os envios usaram a estratégia esperada'));
    }

    public function test_report_fails_when_a_worker_wrote_another_run_id(): void
    {
        [$a, $b] = $this->finishedRoundWith(2);
        NotificationDelivery::create($this->delivery($a, 'job-1', '10:00:00.000000', '10:00:00.100000'));
        NotificationDelivery::create([
            ...$this->delivery($b, 'job-2', '10:00:00.000000', '10:00:00.100000'),
            'run_id' => '006-C-spread-r1',
        ]);

        [$exitCode, $output] = $this->report();

        $this->assertSame(1, $exitCode);
        $this->assertFalse($this->check($output, 'Nenhum envio da rodada gravado com outro run_id'));
    }

    public function test_report_fails_while_jobs_remain(): void
    {
        $id = $this->createNotification();
        NotificationDelivery::create($this->delivery($id, 'job-1', '10:00:00.000000', '10:00:00.100000'));

        [$exitCode, $output] = $this->report();

        $this->assertSame(1, $exitCode);
        $this->assertFalse($this->check($output, 'Fila vazia (rodada terminou)'));
    }

    public function test_report_fails_without_deliveries_for_the_run(): void
    {
        $this->finishedRoundWith(1);

        [$exitCode, $output] = $this->report();

        $this->assertSame(1, $exitCode);
        $this->assertFalse($this->check($output, 'Há envios com este run_id'));
    }

    public function test_report_renders_a_table_without_json(): void
    {
        [$a, $b, $c] = $this->finishedRoundWith(3);
        NotificationDelivery::create([...$this->delivery($a, 'job-1', '10:00:00.000000', '10:00:00.100000'), 'latency_ms' => 100]);
        NotificationDelivery::create([...$this->delivery($b, 'job-2', '10:00:00.000000', '10:00:00.200000'), 'latency_ms' => 120]);
        NotificationDelivery::create([...$this->delivery($c, 'job-3', '10:00:00.000000', '10:00:00.300000'), 'latency_ms' => 380]);

        // Média (200) diferente do máximo (380): a ordem dos valores precisa seguir o rótulo.
        $this->artisan('lab:report', ['--run' => self::RUN, '--strategy' => ClaimThenSend::NAME])
            ->expectsOutputToContain('100 / 200 / 380')
            ->expectsOutputToContain('Notificações duplicadas')
            ->expectsOutputToContain('Conferência OK')
            ->assertSuccessful();
    }

    // Apoio

    private function prepareRun(array $options = []): mixed
    {
        return $this->artisan('lab:prepare-run', [
            '--run' => self::RUN,
            '--strategy' => ClaimThenSend::NAME,
            '--spacing' => 'adjacent',
            '--orders' => 2,
            '--url' => 'http://order-service.test',
            ...$options,
        ]);
    }

    /**
     * Encaminha o POST ao serviço real, que grava o pedido e enfileira o job
     * original como o endpoint faria.
     */
    private function fakeOrdersApi(): void
    {
        Http::fake(['*/api/orders' => fn (Request $request) => Http::response([
            'order_id' => app(CreateOrderService::class)->create($request->data())->id,
        ], 201)]);
    }

    private function createNotification(): int
    {
        $order = app(CreateOrderService::class)->create([
            'customer_id' => 1,
            'items' => [['product_id' => 101, 'quantity' => 1]],
        ]);

        return $order->notification->id;
    }

    /**
     * Notificações de uma rodada terminada: fila vazia.
     *
     * @return list<int>
     */
    private function finishedRoundWith(int $notifications): array
    {
        $ids = array_map(fn (): int => $this->createNotification(), range(1, $notifications));
        DB::table('jobs')->delete();

        return $ids;
    }

    private function delivery(int $notificationId, string $jobUuid, string $start, string $end, int $pid = 100, int $attempt = 1): array
    {
        return [
            'run_id' => self::RUN,
            'notification_id' => $notificationId,
            'strategy' => ClaimThenSend::NAME,
            'worker_pid' => $pid,
            'job_uuid' => $jobUuid,
            'attempt' => $attempt,
            'latency_ms' => 200,
            'started_at' => "2026-12-14 {$start}",
            'finished_at' => "2026-12-14 {$end}",
        ];
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function report(): array
    {
        $exitCode = Artisan::call('lab:report', ['--run' => self::RUN, '--strategy' => ClaimThenSend::NAME, '--json' => true]);

        return [$exitCode, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)];
    }

    private function check(array $output, string $name): bool
    {
        return collect($output['checks'])->firstWhere('check', $name)['ok'];
    }
}
