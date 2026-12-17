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

class OrderCancelRemainingTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_cancel_remaining_unshipped_items_for_partially_shipped_order(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        // Laptop: 2 x 15,000,000 = 30,000,000, disc 618,557 (1 shipped, 1 unshipped)
        // Monitor: 3 x 4,500,000 = 13,500,000, disc 278,351 (2 shipped, 1 unshipped)
        // Subtotal 43,500,000, Disc 896,908, DPP 42,603,092, PPN 11% = 4,686,340, Grand Total = 47,289,432
        // Unshipped Laptop (1): 15,000,000 - 309,279 = 14,690,721 + PPN 1,615,979 = 16,306,700
        // Unshipped Monitor (1): 4,500,000 - 92,784 = 4,407,216 + PPN 484,794 = 4,892,010
        // Total cancel amount = 21,198,710
        $customer = Customer::create([
            'name' => 'PT Cancel Parsial',
            'email' => 'cancel-ok@example.com',
            'credit_limit' => 100_000_000,
            'credit_used' => 47_289_432,
        ]);

        $whJkt = Warehouse::create(['code' => 'WH-JKT', 'name' => 'Gudang Jakarta']);
        $whSby = Warehouse::create(['code' => 'WH-SBY', 'name' => 'Gudang Surabaya']);

        $laptop = Product::create(['sku' => 'LAP-01', 'name' => 'Laptop', 'price' => 15_000_000]);
        $monitor = Product::create(['sku' => 'MON-01', 'name' => 'Monitor', 'price' => 4_500_000]);

        $stockLaptop = WarehouseStock::create([
            'warehouse_id' => $whJkt->id,
            'product_id' => $laptop->id,
            'stock_on_hand' => 20,
            'stock_reserved' => 1,
            'stock_quarantine' => 0,
        ]);
        $stockMonitor = WarehouseStock::create([
            'warehouse_id' => $whSby->id,
            'product_id' => $monitor->id,
            'stock_on_hand' => 30,
            'stock_reserved' => 2,
            'stock_quarantine' => 0,
        ]);

        $order = Order::create([
            'invoice_no' => 'INV-CANCEL-001',
            'customer_id' => $customer->id,
            'status' => OrderStatus::PARTIALLY_SHIPPED,
            'subtotal' => 43_500_000,
            'discount_amount' => 896_908,
            'tax_amount' => 4_686_340,
            'grand_total' => 47_289_432,
            'refunded_amount' => 0,
            'max_refundable' => 47_289_432,
            'created_by' => $user->id,
        ]);

        $itemLaptop = OrderItem::create([
            'order_id' => $order->id,
            'warehouse_id' => $whJkt->id,
            'product_id' => $laptop->id,
            'unit_price' => 15_000_000,
            'qty_ordered' => 2,
            'qty_shipped' => 1,
            'qty_cancelled' => 0,
            'qty_refunded' => 0,
            'allocated_discount' => 618_557,
        ]);

        $itemMonitor = OrderItem::create([
            'order_id' => $order->id,
            'warehouse_id' => $whSby->id,
            'product_id' => $monitor->id,
            'unit_price' => 4_500_000,
            'qty_ordered' => 3,
            'qty_shipped' => 2,
            'qty_cancelled' => 0,
            'qty_refunded' => 0,
            'allocated_discount' => 278_351,
        ]);

        $payload = ['idempotency_key' => 'cancel-key-001'];

        $this->postJson("/api/orders/{$order->id}/cancel-remaining", $payload)
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::COMPLETED->value);

        // Replay dengan idempotency_key yang sama tidak boleh memproses dua kali
        $this->postJson("/api/orders/{$order->id}/cancel-remaining", $payload)
            ->assertOk();

        $order->refresh();
        $itemLaptop->refresh();
        $itemMonitor->refresh();
        $stockLaptop->refresh();
        $stockMonitor->refresh();
        $customer->refresh();

        $this->assertSame(OrderStatus::COMPLETED, $order->status);
        $this->assertSame(1, (int) $itemLaptop->qty_cancelled);
        $this->assertSame(1, (int) $itemMonitor->qty_cancelled);
        $this->assertSame(0, $itemLaptop->qtyUnshipped());
        $this->assertSame(0, $itemMonitor->qtyUnshipped());

        $this->assertSame(0, (int) $stockLaptop->stock_reserved);
        $this->assertSame(1, (int) $stockMonitor->stock_reserved);
        $this->assertSame(0, (int) $stockLaptop->stock_quarantine);
        $this->assertSame(0, (int) $stockMonitor->stock_quarantine);

        $expectedCancelledAmount = 21_198_710;
        $this->assertSame(47_289_432 - $expectedCancelledAmount, (int) $customer->credit_used);
        $this->assertSame(47_289_432 - $expectedCancelledAmount, (int) $order->max_refundable);

        $this->assertDatabaseHas('credit_ledgers', [
            'customer_id' => $customer->id,
            'type' => 'credit',
            'amount' => $expectedCancelledAmount,
            'reference_type' => Order::class,
            'reference_id' => $order->id,
        ]);
        $this->assertDatabaseCount('credit_ledgers', 1);
        $this->assertDatabaseCount('idempotency_keys', 1);
    }

    public function test_cannot_cancel_remaining_items_when_order_status_is_invalid(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'name' => 'PT Status Invalid',
            'email' => 'cancel-invalid@example.com',
            'credit_limit' => 50_000_000,
            'credit_used' => 9_990_000,
        ]);

        $warehouse = Warehouse::create(['code' => 'WH-INV', 'name' => 'Gudang Invalid']);
        $product = Product::create(['sku' => 'SKU-INV', 'name' => 'Produk Invalid', 'price' => 4_500_000]);

        $stock = WarehouseStock::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'stock_on_hand' => 20,
            'stock_reserved' => 2,
            'stock_quarantine' => 0,
        ]);

        foreach ([OrderStatus::CONFIRMED, OrderStatus::COMPLETED, OrderStatus::CANCELLED] as $index => $invalidStatus) {
            $order = Order::create([
                'invoice_no' => "INV-INVALID-{$index}",
                'customer_id' => $customer->id,
                'status' => $invalidStatus,
                'subtotal' => 9_000_000,
                'discount_amount' => 0,
                'tax_amount' => 990_000,
                'grand_total' => 9_990_000,
                'refunded_amount' => 0,
                'max_refundable' => 9_990_000,
                'created_by' => $user->id,
            ]);

            $item = OrderItem::create([
                'order_id' => $order->id,
                'warehouse_id' => $warehouse->id,
                'product_id' => $product->id,
                'unit_price' => 4_500_000,
                'qty_ordered' => 2,
                'qty_shipped' => $invalidStatus === OrderStatus::COMPLETED ? 2 : 0,
                'qty_cancelled' => 0,
                'qty_refunded' => 0,
                'allocated_discount' => 0,
            ]);

            $this->postJson("/api/orders/{$order->id}/cancel-remaining")
                ->assertStatus(409);

            $order->refresh();
            $item->refresh();
            $this->assertSame($invalidStatus, $order->status);
            $this->assertSame(0, (int) $item->qty_cancelled);
        }

        $stock->refresh();
        $customer->refresh();

        $this->assertSame(2, (int) $stock->stock_reserved);
        $this->assertSame(9_990_000, (int) $customer->credit_used);
        $this->assertDatabaseCount('credit_ledgers', 0);
    }
}
