<?php

namespace App\Services;

use App\Enums\PurchaseStatus;
use App\Exceptions\InvalidStockOperation;
use App\Models\Ingredient;
use App\Models\IngredientPack;
use App\Models\Purchase;
use App\Models\User;
use App\Support\Decimal;
use App\Support\DocumentNumber;
use Illuminate\Support\Facades\DB;

class PurchaseService
{
    /**
     * @param  array{supplier_id: int, purchase_date: string, notes: ?string}  $data
     * @param  list<array{ingredient_id: int, pack_id: ?int, pack_quantity: string, pack_cost: string, vat_rate: string, batch_no: ?string, expiry_date: ?string}>  $lines
     */
    public function saveDraft(?Purchase $purchase, array $data, array $lines, User $user): Purchase
    {
        return DB::transaction(function () use ($purchase, $data, $lines, $user) {
            if ($purchase) {
                $purchase = Purchase::lockForUpdate()->findOrFail($purchase->id);
                if ($purchase->status !== PurchaseStatus::Draft) {
                    throw new InvalidStockOperation('Only a draft purchase can be changed.');
                }
                $purchase->update($data);
                $purchase->items()->delete();
            } else {
                $purchase = Purchase::create($data + [
                    'reference_no' => DocumentNumber::next(Purchase::class, 'reference_no', 'PO'),
                    'created_by' => $user->id,
                ]);
            }

            $subtotal = 0;
            $vat = 0;
            foreach ($lines as $line) {
                $ingredient = Ingredient::findOrFail($line['ingredient_id']);
                $pack = $line['pack_id'] ? IngredientPack::where('ingredient_id', $ingredient->id)->findOrFail($line['pack_id']) : null;
                $unitsPerPack = $pack->units_per_pack ?? '1';
                $total = Decimal::toPence(bcmul($line['pack_quantity'], $line['pack_cost'], 10));

                $purchase->items()->create([
                    'ingredient_id' => $ingredient->id,
                    'pack_name' => $pack?->name,
                    'pack_quantity' => $line['pack_quantity'],
                    'units_per_pack' => $unitsPerPack,
                    'pack_cost' => $line['pack_cost'],
                    'quantity' => Decimal::round(bcmul($line['pack_quantity'], $unitsPerPack, 10), 4),
                    'unit_cost' => Decimal::round(bcdiv($line['pack_cost'], $unitsPerPack, 10), 6),
                    'vat_rate' => $line['vat_rate'],
                    'line_total' => Decimal::fromPence($total),
                    'batch_no' => $line['batch_no'] ?: null,
                    'expiry_date' => $line['expiry_date'] ?: null,
                ]);

                $subtotal += $total;
                $vat += (int) Decimal::round(bcdiv(bcmul((string) $total, $line['vat_rate'], 10), '100', 10), 0);
            }

            $purchase->update([
                'subtotal' => Decimal::fromPence($subtotal),
                'vat_amount' => Decimal::fromPence($vat),
                'total_amount' => Decimal::fromPence($subtotal + $vat),
            ]);

            return $purchase->refresh();
        }, attempts: 3);
    }

    public function cancel(Purchase $purchase): void
    {
        DB::transaction(function () use ($purchase) {
            $purchase = Purchase::lockForUpdate()->findOrFail($purchase->id);
            if ($purchase->status !== PurchaseStatus::Draft) {
                throw new InvalidStockOperation('Only a draft purchase can be cancelled.');
            }
            $purchase->update(['status' => PurchaseStatus::Cancelled]);
        });
    }
}
