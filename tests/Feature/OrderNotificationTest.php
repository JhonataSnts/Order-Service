<?php

namespace Tests\Feature;

use App\Jobs\SendOrderNotification;
use App\Models\SentNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class OrderNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
    }

    public function test_order_and_pending_notification_are_committed_with_one_job(): void
    {
        $orderId = $this->postJson('/api/orders', $this->orderPayload())->assertCreated()->json('order_id');

        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'draft']);
        $this->assertDatabaseCount('sent_notifications', 1);
        $this->assertDatabaseHas('sent_notifications', ['order_id' => $orderId, 'status' => 'pending', 'sent_at' => null]);
        $this->assertDatabaseCount('jobs', 1);

        $this->artisan('queue:work database --once --sleep=0')->assertSuccessful();

        $notification = SentNotification::where('order_id', $orderId)->sole();
        $this->assertSame('sent', $notification->status);
        $this->assertNotNull($notification->sent_at);
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_queue_insert_failure_rolls_back_the_order_items_and_notification(): void
    {
        config(['queue.connections.database.table' => 'unavailable_jobs']);

        $this->postJson('/api/orders', $this->orderPayload())->assertInternalServerError();

        $this->assertDatabaseEmpty('orders');
        $this->assertDatabaseEmpty('order_items');
        $this->assertDatabaseEmpty('sent_notifications');
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_a_separate_database_queue_receives_the_job_only_after_commit(): void
    {
        config([
            'database.connections.queue_test' => config('database.connections.sqlite'),
            'queue.connections.database.connection' => 'queue_test',
        ]);
        $queueDatabase = DB::connection('queue_test');
        $jobsSchema = DB::table('sqlite_master')->where('name', 'jobs')->value('sql');
        $queueDatabase->statement($jobsSchema);

        DB::transaction(function () use ($queueDatabase): void {
            $this->postJson('/api/orders', $this->orderPayload())->assertCreated();
            $this->assertSame(0, $queueDatabase->table('jobs')->count());
        });

        $this->assertSame(1, $queueDatabase->table('jobs')->count());
    }

    public function test_a_notification_write_failure_rolls_back_the_order_and_its_items(): void
    {
        SentNotification::creating(function (): void {
            throw new RuntimeException('Simulated notification write failure.');
        });

        $this->postJson('/api/orders', $this->orderPayload())->assertInternalServerError();

        $this->assertDatabaseEmpty('orders');
        $this->assertDatabaseEmpty('order_items');
        $this->assertDatabaseEmpty('sent_notifications');
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_two_jobs_that_read_pending_only_complete_the_notification_once(): void
    {
        $this->postJson('/api/orders', $this->orderPayload())->assertCreated();
        $notification = SentNotification::sole();
        $secondJob = new SendOrderNotification($notification->fresh());
        Log::spy();

        (new SendOrderNotification($notification))->handle();
        $sentAt = $notification->fresh()->sent_at;
        $this->travel(1)->minute();
        $secondJob->handle();
        $secondJob->failed(new RuntimeException('Late failure from a duplicate delivery.'));

        $this->assertNotNull($sentAt);
        $this->assertDatabaseHas('sent_notifications', ['id' => $notification->id, 'status' => 'sent', 'sent_at' => $sentAt]);
        Log::shouldHaveReceived('info')->once();
    }

    public function test_a_transient_failure_can_succeed_on_the_next_attempt(): void
    {
        $this->postJson('/api/orders', $this->orderPayload())->assertCreated();
        $this->blockCompletion();
        $this->artisan('queue:work database --once --sleep=0')->assertSuccessful();
        $this->assertDatabaseHas('sent_notifications', ['status' => 'pending', 'sent_at' => null]);

        DB::statement('DROP TRIGGER reject_completion');
        $this->travel(10)->seconds();
        $this->artisan('queue:work database --once --sleep=0')->assertSuccessful();

        $this->assertDatabaseHas('sent_notifications', ['status' => 'sent']);
        $this->assertDatabaseEmpty('jobs');
        $this->assertDatabaseEmpty('failed_jobs');
    }

    public function test_exhausted_retries_record_failure_and_manual_retry_can_complete(): void
    {
        $this->freezeSecond();
        $this->postJson('/api/orders', $this->orderPayload())->assertCreated();
        $this->blockCompletion();
        $delays = [];
        Event::listen(JobReleasedAfterException::class, function () use (&$delays): void {
            $availableAt = (int) DB::table('jobs')->sole()->available_at;
            $delays[] = $availableAt - now()->timestamp;
            $this->travelTo(now()->setTimestamp($availableAt));
        });

        $this->artisan('queue:work database --stop-when-empty --sleep=0')->assertSuccessful();

        $this->assertSame([10, 30], $delays);
        $this->assertDatabaseHas('sent_notifications', ['status' => 'failed', 'sent_at' => null]);
        $this->assertDatabaseEmpty('jobs');
        $failedJob = DB::table('failed_jobs')->sole();

        DB::statement('DROP TRIGGER reject_completion');
        $this->artisan('queue:retry', ['id' => [$failedJob->uuid]])->assertSuccessful();
        $this->artisan('queue:work database --once --sleep=0')->assertSuccessful();

        $this->assertDatabaseHas('sent_notifications', ['status' => 'sent']);
        $this->assertDatabaseEmpty('failed_jobs');
        $this->assertDatabaseEmpty('jobs');
    }

    private function blockCompletion(): void
    {
        DB::statement(<<<'SQL'
            CREATE TEMP TRIGGER reject_completion BEFORE UPDATE OF status ON sent_notifications
            WHEN NEW.status = 'sent' BEGIN SELECT RAISE(ABORT, 'Simulated write failure'); END
            SQL);
    }

    private function orderPayload(): array
    {
        return ['customer_id' => 1, 'items' => [['product_id' => 101, 'quantity' => 1]]];
    }
}
