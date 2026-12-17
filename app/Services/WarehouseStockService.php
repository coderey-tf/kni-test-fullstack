<?php

namespace App\Services;

use App\Models\WarehouseStock;
use DomainException;

class WarehouseStockService
{
    /**
     * Tambah stok karantina dari item yang diretur/refund dengan lock terurut.
     *
     * @param  array<int, array{warehouse_id: int, product_id: int, qty: int}>  $entries
     */
    public function quarantineReturnedStock(array $entries): void
    {
        $this->lockAndApply($entries, function (WarehouseStock $stock, int $qty): void {
            $stock->stock_quarantine += $qty;
            $stock->save();
        });
    }

    /**
     * Lepas stok reserved dari item unshipped yang dibatalkan dengan lock terurut.
     *
     * @param  array<int, array{warehouse_id: int, product_id: int, qty: int}>  $entries
     */
    public function releaseReservedStock(array $entries): void
    {
        $this->lockAndApply($entries, function (WarehouseStock $stock, int $qty): void {
            if ($stock->stock_reserved < $qty) {
                throw new DomainException(
                    "Stok reserved tidak mencukupi untuk gudang #{$stock->warehouse_id} produk #{$stock->product_id}."
                );
            }

            $stock->stock_reserved -= $qty;
            $stock->save();
        });
    }

    /**
     * Agregasi qty per (warehouse_id, product_id) dan kunci baris secara ascending untuk mencegah deadlock.
     *
     * @param  array<int, array{warehouse_id: int, product_id: int, qty: int}>  $entries
     * @param  callable(WarehouseStock, int): void  $mutator
     */
    private function lockAndApply(array $entries, callable $mutator): void
    {
        $grouped = [];

        foreach ($entries as $entry) {
            if ($entry['qty'] <= 0) {
                continue;
            }

            $key = "{$entry['warehouse_id']}:{$entry['product_id']}";
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'warehouse_id' => (int) $entry['warehouse_id'],
                    'product_id' => (int) $entry['product_id'],
                    'qty' => 0,
                ];
            }

            $grouped[$key]['qty'] += (int) $entry['qty'];
        }

        $sorted = array_values($grouped);
        usort($sorted, function (array $a, array $b): int {
            return [$a['warehouse_id'], $a['product_id']] <=> [$b['warehouse_id'], $b['product_id']];
        });

        foreach ($sorted as $target) {
            $stock = WarehouseStock::where('warehouse_id', $target['warehouse_id'])
                ->where('product_id', $target['product_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $mutator($stock, $target['qty']);
        }
    }
}
