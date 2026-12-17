<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Collection;

class DiscountAllocationService
{
    private const TAX_RATE = 0.11;

    /**
     * Hitung nominal refund/settlement untuk item tertentu (termasuk diskon proporsional & PPN 11%).
     */
    public function calculateItemRefundAmount(Order $order, OrderItem $item, int $refundQty): int
    {
        if ($refundQty <= 0 || $item->qty_ordered <= 0) {
            return 0;
        }

        $processedBefore = min($item->qty_ordered, $item->qty_refunded + $item->qty_cancelled);
        $processedAfter = min($item->qty_ordered, $processedBefore + $refundQty);

        $discountBefore = (int) round($item->allocated_discount * ($processedBefore / $item->qty_ordered));
        $discountAfter = (int) round($item->allocated_discount * ($processedAfter / $item->qty_ordered));
        $proportionalDiscount = max(0, $discountAfter - $discountBefore);

        $grossAmount = $item->unit_price * $refundQty;
        $netAmount = max(0, $grossAmount - $proportionalDiscount);
        $taxAmount = $order->tax_amount > 0 ? (int) round($netAmount * self::TAX_RATE) : 0;

        return $netAmount + $taxAmount;
    }

    /**
     * Hitung total nominal batch item dengan pembatasan max_refundable dan penyerapan selisih pembulatan.
     *
     * @param  Collection<int, OrderItem>  $allOrderItems
     * @param  array<int, int>  $qtyByItemId
     */
    public function calculateBatchSettlementAmount(Order $order, Collection $allOrderItems, array $qtyByItemId): int
    {
        $totalAmount = 0;

        foreach ($allOrderItems as $item) {
            $qty = $qtyByItemId[$item->id] ?? 0;
            if ($qty > 0) {
                $totalAmount += $this->calculateItemRefundAmount($order, $item, $qty);
            }
        }

        $remainingRefundable = $order->remainingRefundable();
        if ($totalAmount >= $remainingRefundable) {
            return $remainingRefundable;
        }

        $allItemsSettled = $allOrderItems->every(function (OrderItem $item) use ($qtyByItemId): bool {
            $delta = $qtyByItemId[$item->id] ?? 0;
            $unsettled = $item->qty_ordered - $item->qty_cancelled - $item->qty_refunded - $delta;

            return $unsettled <= 0;
        });

        $roundingTolerance = max(10, $allOrderItems->count() * 2);
        if ($allItemsSettled && ($remainingRefundable - $totalAmount) <= $roundingTolerance) {
            return $remainingRefundable;
        }

        return $totalAmount;
    }
}
