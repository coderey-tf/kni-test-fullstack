<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderPartialRefundTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_fetch_orders(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'name' => 'PT Uji Coba',
            'email' => 'uji@example.com',
            'credit_limit' => 50_000_000,
            'credit_used' => 0,
        ]);

        Order::create([
            'invoice_no' => 'INV-TEST-001',
            'customer_id' => $customer->id,
            'status' => OrderStatus::PARTIALLY_SHIPPED,
            'subtotal' => 1_000_000,
            'discount_amount' => 0,
            'tax_amount' => 110_000,
            'grand_total' => 1_110_000,
            'refunded_amount' => 0,
            'max_refundable' => 1_110_000,
            'created_by' => $user->id,
        ]);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonFragment(['invoice_no' => 'INV-TEST-001']);
    }

    public function test_guest_cannot_access_orders(): void
    {
        $this->getJson('/api/orders')->assertUnauthorized();
    }

    public function test_partial_refund_rejects_excess_qty(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'name' => 'PT Uji Coba',
            'email' => 'uji2@example.com',
            'credit_limit' => 50_000_000,
            'credit_used' => 1_110_000,
        ]);

        $warehouse = Warehouse::create(['code' => 'WH-TST', 'name' => 'Gudang Test']);
        $product = Product::create(['sku' => 'SKU-TST', 'name' => 'Produk Test', 'price' => 1_000_000]);

        WarehouseStock::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'stock_on_hand' => 10,
            'stock_reserved' => 0,
            'stock_quarantine' => 0,
        ]);

        $order = Order::create([
            'invoice_no' => 'INV-TEST-002',
            'customer_id' => $customer->id,
            'status' => OrderStatus::PARTIALLY_SHIPPED,
            'subtotal' => 1_000_000,
            'discount_amount' => 0,
            'tax_amount' => 110_000,
            'grand_total' => 1_110_000,
            'refunded_amount' => 0,
            'max_refundable' => 1_110_000,
            'created_by' => $user->id,
        ]);

        $item = OrderItem::create([
            'order_id' => $order->id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'unit_price' => 1_000_000,
            'qty_ordered' => 1,
            'qty_shipped' => 1,
            'qty_cancelled' => 0,
            'qty_refunded' => 0,
            'allocated_discount' => 0,
        ]);

        $this->postJson("/api/orders/{$order->id}/refund", [
            'items' => [
                ['order_item_id' => $item->id, 'qty' => 2],
            ],
        ])->assertStatus(409);
    }

    public function test_partial_refund_allocates_proportional_discount_with_tax_and_quarantines_stock(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        // 3 x 4,500,000 = 13,500,000; allocated_discount = 278,351; DPP = 13,221,649; PPN 11% = 1,454,381; grand_total = 14,676,030
        $customer = Customer::create([
            'name' => 'PT Uji Diskon',
            'email' => 'diskon@example.com',
            'credit_limit' => 50_000_000,
            'credit_used' => 14_676_030,
        ]);

        $warehouse = Warehouse::create(['code' => 'WH-TST2', 'name' => 'Gudang Test 2']);
        $product = Product::create(['sku' => 'MON-TST', 'name' => 'Monitor Test', 'price' => 4_500_000]);

        $stock = WarehouseStock::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'stock_on_hand' => 10,
            'stock_reserved' => 0,
            'stock_quarantine' => 0,
        ]);

        $order = Order::create([
            'invoice_no' => 'INV-TEST-003',
            'customer_id' => $customer->id,
            'status' => OrderStatus::COMPLETED,
            'subtotal' => 13_500_000,
            'discount_amount' => 278_351,
            'tax_amount' => 1_454_381,
            'grand_total' => 14_676_030,
            'refunded_amount' => 0,
            'max_refundable' => 14_676_030,
            'created_by' => $user->id,
        ]);

        $item = OrderItem::create([
            'order_id' => $order->id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'unit_price' => 4_500_000,
            'qty_ordered' => 3,
            'qty_shipped' => 3,
            'qty_cancelled' => 0,
            'qty_refunded' => 0,
            'allocated_discount' => 278_351,
        ]);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson("/api/orders/{$order->id}/refund", [
                'items' => [
                    ['order_item_id' => $item->id, 'qty' => 1],
                ],
            ])->assertOk();
        }

        $order->refresh();
        $stock->refresh();
        $customer->refresh();

        $this->assertSame(14_676_030, (int) $order->refunded_amount);
        $this->assertSame(10, (int) $stock->stock_on_hand);
        $this->assertSame(3, (int) $stock->stock_quarantine);
        $this->assertSame(0, (int) $customer->credit_used);
        $this->assertDatabaseCount('credit_ledgers', 3);
    }

    public function test_partial_refund_is_idempotent_with_same_idempotency_key(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'name' => 'PT Idempotent',
            'email' => 'idem@example.com',
            'credit_limit' => 50_000_000,
            'credit_used' => 1_110_000,
        ]);

        $wh1 = Warehouse::create(['code' => 'WH-A', 'name' => 'Gudang A']);
        $wh2 = Warehouse::create(['code' => 'WH-B', 'name' => 'Gudang B']);
        $product = Product::create(['sku' => 'SKU-IDEM', 'name' => 'Produk Idem', 'price' => 500_000]);

        $stock1 = WarehouseStock::create([
            'warehouse_id' => $wh1->id,
            'product_id' => $product->id,
            'stock_on_hand' => 10,
            'stock_reserved' => 0,
            'stock_quarantine' => 0,
        ]);
        $stock2 = WarehouseStock::create([
            'warehouse_id' => $wh2->id,
            'product_id' => $product->id,
            'stock_on_hand' => 10,
            'stock_reserved' => 0,
            'stock_quarantine' => 0,
        ]);

        $order = Order::create([
            'invoice_no' => 'INV-TEST-004',
            'customer_id' => $customer->id,
            'status' => OrderStatus::PARTIALLY_SHIPPED,
            'subtotal' => 1_000_000,
            'discount_amount' => 0,
            'tax_amount' => 110_000,
            'grand_total' => 1_110_000,
            'refunded_amount' => 0,
            'max_refundable' => 1_110_000,
            'created_by' => $user->id,
        ]);

        $item2 = OrderItem::create([
            'order_id' => $order->id,
            'warehouse_id' => $wh2->id,
            'product_id' => $product->id,
            'unit_price' => 500_000,
            'qty_ordered' => 1,
            'qty_shipped' => 1,
            'qty_cancelled' => 0,
            'qty_refunded' => 0,
            'allocated_discount' => 0,
        ]);
        $item1 = OrderItem::create([
            'order_id' => $order->id,
            'warehouse_id' => $wh1->id,
            'product_id' => $product->id,
            'unit_price' => 500_000,
            'qty_ordered' => 1,
            'qty_shipped' => 1,
            'qty_cancelled' => 0,
            'qty_refunded' => 0,
            'allocated_discount' => 0,
        ]);

        $payload = [
            'idempotency_key' => 'refund-key-001',
            'items' => [
                ['order_item_id' => $item2->id, 'qty' => 1],
                ['order_item_id' => $item1->id, 'qty' => 1],
            ],
        ];

        $this->postJson("/api/orders/{$order->id}/refund", $payload)->assertOk();
        $this->postJson("/api/orders/{$order->id}/refund", $payload)->assertOk();

        $order->refresh();
        $stock1->refresh();
        $stock2->refresh();
        $customer->refresh();

        $this->assertSame(1_110_000, (int) $order->refunded_amount);
        $this->assertSame(1, (int) $stock1->stock_quarantine);
        $this->assertSame(1, (int) $stock2->stock_quarantine);
        $this->assertSame(0, (int) $customer->credit_used);
        $this->assertDatabaseCount('idempotency_keys', 1);
        $this->assertDatabaseCount('credit_ledgers', 1);
    }
}
