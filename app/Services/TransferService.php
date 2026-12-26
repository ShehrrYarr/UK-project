<?php

namespace App\Services;

use App\Enums\TransferStatus;
use App\Exceptions\InvalidStockOperation;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\DocumentNumber;
use Illuminate\Support\Facades\DB;

/** Creates and edits pending transfers. Stock moves only in InventoryService. */
class TransferService
{
    /** @param  array<int, string>  $quantities  by ingredient id */
    public function save(?StockTransfer $transfer, Shop $shop, array $quantities, ?string $notes, User $user): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $shop, $quantities, $notes, $user) {
            if ($transfer) {
                $transfer = StockTransfer::lockForUpdate()->findOrFail($transfer->id);
                if ($transfer->status !== TransferStatus::Pending) {
                    throw new InvalidStockOperation('Only a pending transfer can be changed.');
                }
                $transfer->update(['shop_id' => $shop->id, 'notes' => $notes]);
                $transfer->items()->delete();
            } else {
                $transfer = StockTransfer::create([
                    'shop_id' => $shop->id,
                    'transfer_no' => DocumentNumber::next(StockTransfer::class, 'transfer_no', 'TR'),
                    'requested_by' => $user->id,
                    'notes' => $notes,
                ]);
            }

            foreach ($quantities as $ingredientId => $quantity) {
                $transfer->items()->create(['ingredient_id' => $ingredientId, 'quantity' => $quantity]);
            }

            return $transfer->refresh();
        }, attempts: 3);
    }
}
