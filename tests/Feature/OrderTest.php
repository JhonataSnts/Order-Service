<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A basic feature test example.
     */
    public function test_order_is_created_with_draft_status(): void
    {
        $order = new Order;
        $order->customer_id = 1;
        $order->save();

        $this->assertDatabaseHas('orders', [
            'status' => 'draft',
        ]);
    }

    public function test_order_is_created_with_items(): void
    {
        $response = $this->postJson('/api/orders', [
            'customer_id' => 1,
            'items' => [
                [
                    'product_id' => 101,
                    'quantity' => 2,
                ],

                [
                    'product_id' => 205,
                    'quantity' => 3,
                ],

                [
                    'product_id' => 310,
                    'quantity' => 1,
                ],
            ],
        ]);

        $response
            ->assertStatus(201)
            ->assertJson([
                'message' => 'Pedido criado com sucesso!',
            ]);

        $orderId = $response['order_id'];

        $this->assertDatabaseHas('orders', [
            'customer_id' => 1,
            'total' => 530,
        ]);

        $this->assertDatabaseCount('order_items', 3);

        $this->assertDatabaseHas('order_items', [
            'order_id' => $orderId,
            'product_id' => 101,
            'quantity' => 2,
            'unit_price' => 150.00,
        ]);

        $this->assertDatabaseHas('order_items', [
            'order_id' => $orderId,
            'product_id' => 205,
            'quantity' => 3,
            'unit_price' => 50.00,
        ]);

        $this->assertDatabaseHas('order_items', [
            'order_id' => $orderId,
            'product_id' => 310,
            'quantity' => 1,
            'unit_price' => 80.00,
        ]);
    }

    public function test_order_is_not_created_with_unknown_product(): void
    {
        $response = $this->postJson('/api/orders', [
            'customer_id' => 1,
            'items' => [
                [
                    'product_id' => 999,
                    'quantity' => 1,
                ],
            ],
        ]);

        $response
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.product_id']);

        $this->assertDatabaseCount('orders', 0);

        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_order_is_not_created_with_zero_quantity(): void
    {
        $response = $this->postJson('/api/orders', [
            'customer_id' => 1,
            'items' => [
                [
                    'product_id' => 101,
                    'quantity' => 0,
                ],
            ],
        ]);

        $response
            ->assertStatus(422);

        $this->assertDatabaseCount('orders', 0);

        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_order_is_not_created_with_empty_items(): void
    {
        $response = $this->postJson('/api/orders', [
            'customer_id' => 1,
            'items' => [],
        ]);

        $response
            ->assertStatus(422);

        $this->assertDatabaseCount('orders', 0);

        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_order_is_not_created_without_customer_id(): void
    {
        $response = $this->postJson('/api/orders', [
            'items' => [
                [
                    'product_id' => 101,
                    'quantity' => 2,
                ],
            ],
        ]);

        $response
            ->assertStatus(422);

        $this->assertDatabaseCount('orders', 0);

        $this->assertDatabaseCount('order_items', 0);

    }

    public function test_order_is_not_created_with_invalid_customer_id(): void
    {
        $response = $this->postJson('/api/orders', [
            'customer_id' => 0,
            'items' => [
                [
                    'product_id' => 101,
                    'quantity' => 2,
                ],
            ],
        ]);

        $response
            ->assertStatus(422);

        $this->assertDatabaseCount('orders', 0);

        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_order_is_not_created_without_items(): void
    {
        $response = $this->postJson('/api/orders', [
            'customer_id' => 1,
        ]);

        $response
            ->assertStatus(422);

        $this->assertDatabaseCount('orders', 0);

        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_largest_reachable_catalog_total_is_accepted(): void
    {
        $orderId = $this->postJson('/api/orders', [
            'customer_id' => 1,
            'items' => [
                ['product_id' => 205, 'quantity' => 1_999_995],
                ['product_id' => 310, 'quantity' => 3],
            ],
        ])->assertCreated()->json('order_id');

        $this->assertDatabaseHas('orders', ['id' => $orderId, 'total' => 99_999_990]);
    }

    #[DataProvider('invalidOrderItems')]
    public function test_invalid_items_return_422_without_creating_an_order_or_job(array $items, string $field): void
    {
        config(['queue.default' => 'database']);

        $this->postJson('/api/orders', ['customer_id' => 1, 'items' => $items])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);

        $this->assertDatabaseEmpty('orders');
        $this->assertDatabaseEmpty('order_items');
        $this->assertDatabaseEmpty('sent_notifications');
        $this->assertDatabaseEmpty('jobs');
    }

    public static function invalidOrderItems(): array
    {
        return [
            'missing product' => [[['quantity' => 1]], 'items.0.product_id'],
            'missing quantity' => [[['product_id' => 101]], 'items.0.quantity'],
            'client provided price' => [[['product_id' => 101, 'quantity' => 1, 'unit_price' => 1]], 'items.0'],
            'single line overflow' => [[['product_id' => 205, 'quantity' => 2_000_000]], 'items.0.quantity'],
            'combined overflow' => [[['product_id' => 205, 'quantity' => 1_999_999], ['product_id' => 310, 'quantity' => 1]], 'items.1.quantity'],
        ];
    }
}
