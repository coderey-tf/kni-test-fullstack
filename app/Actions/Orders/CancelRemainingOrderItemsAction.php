<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\CreditLedgerService;
use App\Services\DiscountAllocationService;
use App\Services\IdempotencyService;
use App\Services\OrderStateMachine;
use App\Services\WarehouseStockService;
use DomainException;

class CancelRemainingOrderItemsAction
{
    public function __construct(
        private readonly DiscountAllocationService $discountService,
        private readonly CreditLedgerService $creditLedgerService,
        private readonly OrderStateMachine $stateMachine,
        private readonly WarehouseStockService $warehouseStockService,
        private readonly IdempotencyService $idempotencyService,
    ) {}

    /**
     * Batalkan seluruh sisa item yang belum dikirim pada order berstatus partially_shipped.
     */
    public function execute(Order $order, ?string $idempotencyKey = null, ?int $userId = null): Order
    {
        return $this->idempotencyService->run(
            idempotencyKey: $idempotencyKey,
            endpoint: "orders/{$order->id}/cancel-remaining",
            callback: function () use ($order, $userId): array {
                $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();

                if ($lockedOrder->status !== OrderStatus::PARTIALLY_SHIPPED) {
                    throw new DomainException(
                        "Order dengan status {$lockedOrder->status->value} tidak dapat membatalkan sisa item."
                    );
                }

                $allItems = OrderItem::where('order_id', $lockedOrder->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $qtyByItemId = [];
                $stockEntries = [];

                foreach ($allItems as $item) {
                    $unshippedQty = $item->qtyUnshipped();
                    if ($unshippedQty <= 0) {
                        continue;
                    }

                    $qtyByItemId[$item->id] = $unshippedQty;
                    $stockEntries[] = [
                        'warehouse_id' => $item->warehouse_id,
                        'product_id' => $item->product_id,
                        'qty' => $unshippedQty,
                    ];
                }

                if ($qtyByItemId === []) {
                    throw new DomainException('Tidak ada sisa item yang belum dikirim pada order ini.');
                }

                $cancelAmount = $this->discountService->calculateBatchSettlementAmount(
                    order: $lockedOrder,
                    allOrderItems: $allItems,
                    qtyByItemId: $qtyByItemId,
                );

                $this->warehouseStockService->releaseReservedStock($stockEntries);

                foreach ($allItems as $item) {
                    $unshippedQty = $qtyByItemId[$item->id] ?? 0;
                    if ($unshippedQty > 0) {
                        $item->qty_cancelled += $unshippedQty;
                        $item->save();
                    }
                }

                $lockedOrder->max_refundable = max(
                    $lockedOrder->refunded_amount,
                    $lockedOrder->max_refundable - $cancelAmount
                );
                $lockedOrder->save();

                $this->stateMachine->transition($lockedOrder, OrderStatus::COMPLETED);

                if ($cancelAmount > 0) {
                    $this->creditLedgerService->credit(
                        customer: $lockedOrder->customer,
                        amount: $cancelAmount,
                        reference: $lockedOrder,
                        notes: "Cancel remaining unshipped items for {$lockedOrder->invoice_no}",
                        userId: $userId,
                    );
                }

                $freshOrder = $lockedOrder->fresh(['customer', 'items.product', 'items.warehouse']);

                return [
                    'result' => $freshOrder,
                    'response_status' => 200,
                    'response_body' => [
                        'message' => 'Sisa item yang belum dikirim berhasil dibatalkan.',
                        'data' => $freshOrder->toArray(),
                    ],
                ];
            },
            replayResolver: fn (): Order => $order->fresh(['customer', 'items.product', 'items.warehouse']),
        );
    }
}
