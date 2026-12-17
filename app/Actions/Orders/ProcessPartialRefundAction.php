<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\CreditLedgerService;
use App\Services\DiscountAllocationService;
use App\Services\IdempotencyService;
use App\Services\WarehouseStockService;
use DomainException;

class ProcessPartialRefundAction
{
    public function __construct(
        private readonly DiscountAllocationService $discountService,
        private readonly CreditLedgerService $creditLedgerService,
        private readonly WarehouseStockService $warehouseStockService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    /**
     * Proses partial refund untuk item yang sudah dikirim.
     *
     * @param  array<int, array{order_item_id: int, qty: int}>  $items
     */
    public function execute(Order $order, array $items, ?string $idempotencyKey = null, ?int $userId = null): Order
    {
        return $this->idempotencyService->run(
            idempotencyKey: $idempotencyKey,
            endpoint: "orders/{$order->id}/refund",
            callback: function () use ($order, $items, $userId): array {
                $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();

                if (! in_array($lockedOrder->status, [OrderStatus::PARTIALLY_SHIPPED, OrderStatus::COMPLETED], true)) {
                    throw new DomainException(
                        "Order dengan status {$lockedOrder->status->value} tidak dapat diproses partial refund."
                    );
                }

                $allItems = OrderItem::where('order_id', $lockedOrder->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $qtyByItemId = [];
                $stockEntries = [];

                foreach ($items as $entry) {
                    $itemId = (int) $entry['order_item_id'];
                    $qty = (int) $entry['qty'];

                    $item = $allItems->get($itemId);
                    if (! $item instanceof OrderItem) {
                        throw new DomainException("Order item #{$itemId} tidak ditemukan pada order ini.");
                    }

                    if (isset($qtyByItemId[$itemId])) {
                        throw new DomainException("Duplikat order item #{$itemId} dalam satu permintaan refund.");
                    }

                    if ($qty <= 0 || $qty > $item->qtyRefundable()) {
                        throw new DomainException("Invalid refund qty for item #{$item->id}.");
                    }

                    $qtyByItemId[$itemId] = $qty;
                    $stockEntries[] = [
                        'warehouse_id' => $item->warehouse_id,
                        'product_id' => $item->product_id,
                        'qty' => $qty,
                    ];
                }

                $totalRefund = $this->discountService->calculateBatchSettlementAmount(
                    order: $lockedOrder,
                    allOrderItems: $allItems->values(),
                    qtyByItemId: $qtyByItemId,
                );

                $this->warehouseStockService->quarantineReturnedStock($stockEntries);

                foreach ($qtyByItemId as $itemId => $qty) {
                    $item = $allItems->get($itemId);
                    $item->qty_refunded += $qty;
                    $item->save();
                }

                $lockedOrder->refunded_amount += $totalRefund;
                $lockedOrder->save();

                if ($totalRefund > 0) {
                    $this->creditLedgerService->credit(
                        customer: $lockedOrder->customer,
                        amount: $totalRefund,
                        reference: $lockedOrder,
                        notes: "Partial refund for {$lockedOrder->invoice_no}",
                        userId: $userId,
                    );
                }

                $freshOrder = $lockedOrder->fresh(['customer', 'items.product', 'items.warehouse']);

                return [
                    'result' => $freshOrder,
                    'response_status' => 200,
                    'response_body' => [
                        'message' => 'Partial refund berhasil diproses.',
                        'data' => $freshOrder->toArray(),
                    ],
                ];
            },
            replayResolver: fn (): Order => $order->fresh(['customer', 'items.product', 'items.warehouse']),
        );
    }
}
