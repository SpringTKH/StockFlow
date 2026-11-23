<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class InventoryAvailabilityReader
{
    /**
     * @param  list<int|string>  $productIds
     * @return array<string, 'IN_STOCK'|'OUT_OF_STOCK'>
     */
    public function availabilityStatusesFor(array $productIds): array
    {
        $statuses = array_fill_keys(
            array_map('strval', $productIds),
            'OUT_OF_STOCK',
        );

        if ($productIds === []) {
            return $statuses;
        }

        $inventories = DB::table('inventories')
            ->whereIn('product_id', $productIds)
            ->get(['product_id', 'current_stock']);

        foreach ($inventories as $inventory) {
            $statuses[(string) $inventory->product_id] = (int) $inventory->current_stock > 0
                ? 'IN_STOCK'
                : 'OUT_OF_STOCK';
        }

        return $statuses;
    }
}
