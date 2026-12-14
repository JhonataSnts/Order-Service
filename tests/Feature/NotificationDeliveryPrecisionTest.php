<?php

namespace Tests\Feature;

use App\Models\NotificationDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Verifica que started_at e finished_at preservam microssegundos no MySQL.
 *
 * O SQLite não serve: ele guarda a data como texto e devolve exatamente
 * a string recebida, então o teste passaria mesmo sem DATETIME(6).
 *
 * DB_CONNECTION=mysql DB_DATABASE=order_service_test php artisan test --group=mysql
 */
#[Group('mysql')]
class NotificationDeliveryPrecisionTest extends TestCase
{
    use RefreshDatabase;

    private const STARTED_AT = '2026-12-14 10:00:00.123456';

    private const FINISHED_AT = '2026-12-14 10:00:00.334567';

    /**
     * Roda antes do migrate:fresh do RefreshDatabase, evitando migrar um banco
     * que este teste não vai usar. A recusa de bancos não descartáveis fica
     * em Tests\TestCase e vale para toda a suíte.
     */
    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Teste de precisão exige MySQL. Veja o comando no topo do arquivo.');
        }
    }

    public function test_model_preserves_microseconds(): void
    {
        $delivery = NotificationDelivery::create($this->attributes([
            'started_at' => Carbon::parse(self::STARTED_AT),
            'finished_at' => Carbon::parse(self::FINISHED_AT),
        ]));

        $raw = DB::table('notification_deliveries')->where('id', $delivery->id)->first();

        $this->assertSame(self::STARTED_AT, $raw->started_at);
        $this->assertSame(self::FINISHED_AT, $raw->finished_at);

        $reloaded = $delivery->fresh();

        $this->assertSame('123456', $reloaded->started_at->format('u'));
        $this->assertSame('334567', $reloaded->finished_at->format('u'));
    }

    /**
     * Documenta a armadilha: um Carbon passado direto ao query builder é
     * formatado como 'Y-m-d H:i:s' e perde os microssegundos ainda no PHP.
     */
    public function test_query_builder_with_carbon_drops_microseconds(): void
    {
        DB::table('notification_deliveries')->insert($this->attributes([
            'started_at' => Carbon::parse(self::STARTED_AT),
            'finished_at' => Carbon::parse(self::FINISHED_AT),
        ]));

        $raw = DB::table('notification_deliveries')->first();

        $this->assertSame('2026-12-14 10:00:00.000000', $raw->started_at);
        $this->assertSame('2026-12-14 10:00:00.000000', $raw->finished_at);
    }

    private function attributes(array $overrides): array
    {
        return array_merge([
            'run_id' => 'test-precision',
            'notification_id' => 1,
            'strategy' => 'claim_then_send',
            'worker_pid' => 1234,
            'job_uuid' => (string) Str::uuid(),
            'attempt' => 1,
            'latency_ms' => 211,
        ], $overrides);
    }
}
