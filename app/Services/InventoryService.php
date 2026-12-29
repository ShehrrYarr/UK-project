<?php

namespace App\Services;

use App\Enums\PurchaseStatus;
use App\Enums\StockMovementType;
use App\Enums\TransferStatus;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidStockOperation;
use App\Models\Ingredient;
use App\Models\MenuItemRecipe;
use App\Models\Order;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\ShopStock;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Support\Decimal;
use App\Tenancy\ShopScope;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The only place that changes stock. Each change locks the stock row, updates the
 * balance and writes a ledger row in one transaction. Stock rows are always locked
 * in ingredient order so that two tills selling at once cannot deadlock.
 */
class InventoryService
{
    private const SCALE = 4;

    public function receivePurchase(Purchase $purchase, User $user): Purchase
    {
        return $this->transaction(function () use ($purchase, $user) {
            $purchase = Purchase::lockForUpdate()->findOrFail($purchase->id);
            $this->requireStatus($purchase->status === PurchaseStatus::Draft, 'Only a draft purchase can be received.');

            $items = $purchase->items()->orderBy('ingredient_id')->orderBy('id')->get();
            $this->requireStatus($items->isNotEmpty(), 'The purchase has no items.');

            foreach ($items as $item) {
                $this->requirePositive($item->quantity);
                $this->updateAverageCost($item->ingredient_id, $item->quantity, $item->unit_cost);
                $this->move(null, $item->ingredient_id, $item->quantity, StockMovementType::Purchase, $user, $purchase, unitCost: $item->unit_cost);
            }

            $purchase->update(['status' => PurchaseStatus::Received, 'received_at' => now()]);

            return $purchase;
        });
    }

    public function dispatchTransfer(StockTransfer $transfer, User $user): StockTransfer
    {
        return $this->transaction(function () use ($transfer, $user) {
            $transfer = $this->lockTransfer($transfer, TransferStatus::Pending, 'Only a pending transfer can be dispatched.');
            $items = $transfer->items()->orderBy('ingredient_id')->get();
            $this->requireStatus($items->isNotEmpty(), 'The transfer has no items.');

            $changes = [];
            foreach ($items as $item) {
                $this->requirePositive($item->quantity);
                $changes[$item->ingredient_id] = bcsub('0', $item->quantity, self::SCALE);
            }

            $this->requireAvailable(null, $changes);
            foreach ($changes as $ingredientId => $change) {
                $this->move(null, $ingredientId, $change, StockMovementType::TransferOut, $user, $transfer);
            }

            $transfer->update(['status' => TransferStatus::Dispatched, 'sent_by' => $user->id, 'dispatched_at' => now()]);

            return $transfer;
        });
    }

    /**
     * @param  array<int, string>  $received  quantity by transfer item id; items left out arrived in full
     */
    public function receiveTransfer(StockTransfer $transfer, User $user, array $received = []): StockTransfer
    {
        return $this->transaction(function () use ($transfer, $user, $received) {
            $transfer = $this->lockTransfer($transfer, TransferStatus::Dispatched, 'Only a dispatched transfer can be received.');
            $items = $transfer->items()->orderBy('ingredient_id')->get();

            if (array_diff(array_keys($received), $items->modelKeys()) !== []) {
                throw new InvalidStockOperation('A received quantity does not match any item on this transfer.');
            }

            foreach ($items as $item) {
                $quantity = Decimal::round($received[$item->id] ?? $item->quantity, self::SCALE);

                if (bccomp($quantity, '0', self::SCALE) < 0 || bccomp($quantity, $item->quantity, self::SCALE) > 0) {
                    throw new InvalidStockOperation('The received quantity must be between zero and the quantity sent.');
                }

                // A shortage stays visible as quantity minus received_quantity.
                $item->update(['received_quantity' => $quantity]);

                if (bccomp($quantity, '0', self::SCALE) > 0) {
                    $this->move($transfer->shop_id, $item->ingredient_id, $quantity, StockMovementType::TransferIn, $user, $transfer);
                }
            }

            $transfer->update(['status' => TransferStatus::Received, 'received_by' => $user->id, 'received_at' => now()]);

            return $transfer;
        });
    }

    /** Declines a pending request, or sends a dispatched delivery back to the warehouse. */
    public function rejectTransfer(StockTransfer $transfer, User $user, string $reason): StockTransfer
    {
        return $this->transaction(function () use ($transfer, $user, $reason) {
            $transfer = StockTransfer::lockForUpdate()->findOrFail($transfer->id);
            $this->requireStatus(
                in_array($transfer->status, [TransferStatus::Pending, TransferStatus::Dispatched], true),
                'This transfer is already closed.',
            );

            if ($transfer->status === TransferStatus::Dispatched) {
                foreach ($transfer->items()->orderBy('ingredient_id')->get() as $item) {
                    $this->move(null, $item->ingredient_id, $item->quantity, StockMovementType::TransferReturn, $user, $transfer, $reason);
                }
            }

            $transfer->update(['status' => TransferStatus::Rejected, 'rejected_at' => now(), 'rejection_reason' => $reason]);

            return $transfer;
        });
    }

    public function recordWastage(Shop $shop, Ingredient $ingredient, string $quantity, string $reason, User $user): StockMovement
    {
        $this->requirePositive($quantity);

        return $this->transaction(fn () => $this->move(
            $shop->id, $ingredient->id, bcsub('0', $quantity, self::SCALE), StockMovementType::Wastage, $user, notes: $reason,
        ));
    }

    /** Sets stock to a counted figure. Null shop = central warehouse. Returns null when nothing changed. */
    public function adjustTo(?Shop $shop, Ingredient $ingredient, string $countedQuantity, string $reason, User $user): ?StockMovement
    {
        return $this->transaction(function () use ($shop, $ingredient, $countedQuantity, $reason, $user) {
            $stock = $this->lockStock($shop?->id, $ingredient->id);
            $change = bcsub(Decimal::round($countedQuantity, self::SCALE), $stock->quantity, self::SCALE);

            return bccomp($change, '0', self::SCALE) === 0
                ? null
                : $this->move($shop?->id, $ingredient->id, $change, StockMovementType::Adjustment, $user, notes: $reason);
        });
    }

    /** Safe to call twice: a second call, such as a repeated offline sync, does nothing. */
    public function deductForOrder(Order $order, ?User $user = null, bool $sold = false): void
    {
        $this->transaction(function () use ($order, $user, $sold) {
            $order = Order::lockForUpdate()->findOrFail($order->id);

            if ($order->stock_deducted_at !== null) {
                return;
            }

            $changes = array_map(
                fn (string $quantity) => bcsub('0', $quantity, self::SCALE),
                $this->ingredientsFor($order),
            );

            // An offline sale, or one the card was charged for, has already happened, so it is recorded whatever the stock says.
            if (! $sold && $order->synced_at === null && $order->shop->block_out_of_stock) {
                $this->requireAvailable($order->shop_id, $changes);
            }

            foreach ($changes as $ingredientId => $change) {
                $this->move($order->shop_id, $ingredientId, $change, StockMovementType::SaleDeduction, $user, $order);
            }

            $order->update(['stock_deducted_at' => now()]);
        });
    }

    /**
     * Reverses the stock an order used, for all of it or for some order lines.
     * Food that was already made is then written off, so it shows up as wastage.
     *
     * @param  array<int, int>|null  $quantities  units by order line id; null = the whole order
     */
    public function returnForOrder(Order $order, User $user, string $reason, ?array $quantities = null, bool $wasted = false): void
    {
        $this->transaction(function () use ($order, $user, $reason, $quantities, $wasted) {
            $order = Order::lockForUpdate()->findOrFail($order->id);

            // Read from the ledger, not the recipe, which may have changed since the sale.
            $used = StockMovement::whereMorphedTo('reference', $order)
                ->where('shop_id', $order->shop_id)
                ->whereIn('type', [StockMovementType::SaleDeduction, StockMovementType::SaleReturn])
                ->groupBy('ingredient_id')->orderBy('ingredient_id')
                ->selectRaw('ingredient_id, sum(quantity_change) as total')
                ->toBase()->get();

            $wanted = $quantities === null ? null : $this->ingredientsFor($order, $quantities);

            foreach ($used as $row) {
                $left = bcsub('0', $row->total, self::SCALE);
                // Never more than the ledger says is still used, whatever today's recipe is.
                $amount = $wanted === null || bccomp($wanted[$row->ingredient_id] ?? '0', $left, self::SCALE) > 0
                    ? $left : ($wanted[$row->ingredient_id] ?? '0');

                if (bccomp($amount, '0', self::SCALE) > 0) {
                    $this->move($order->shop_id, $row->ingredient_id, $amount, StockMovementType::SaleReturn, $user, $order, $reason);
                    if ($wasted) {
                        $this->move($order->shop_id, $row->ingredient_id, bcsub('0', $amount, self::SCALE), StockMovementType::Wastage, $user, $order, $reason);
                    }
                }
            }
        });
    }

    /**
     * What an order uses, by ingredient id: recipes, plus added modifiers, minus removed ones.
     *
     * @param  array<int, int>|null  $quantities  units by top-level order line id; null = as ordered
     * @return array<int, string>
     */
    public function ingredientsFor(Order $order, ?array $quantities = null): array
    {
        $items = $order->items()->whereNotNull('menu_item_id')->get()->keyBy('id');
        $recipes = MenuItemRecipe::whereIn('menu_item_id', $items->pluck('menu_item_id')->unique())
            ->get()->groupBy('menu_item_id');

        $needed = [];
        foreach ($items as $item) {
            $units = $item->quantity;
            if ($quantities !== null) {
                $parent = $item->parent_id ? $items->get($item->parent_id) : $item;
                // A meal's items scale with the meal: two meals hold twice as many drinks.
                $units = intdiv($item->quantity, $parent->quantity) * ($quantities[$parent->id] ?? 0);
            }

            $perUnit = [];
            foreach ($recipes->get($item->menu_item_id, []) as $line) {
                $perUnit[$line->ingredient_id] = $line->quantity_required;
            }

            $modifiers = collect($item->modifiers_json ?? [])->whereNotNull('ingredient_id');

            foreach ($modifiers->where('action', 'remove') as $modifier) {
                unset($perUnit[$modifier['ingredient_id']]);
            }
            foreach ($modifiers->where('action', 'add') as $modifier) {
                $id = $modifier['ingredient_id'];
                $extra = bcmul((string) ($modifier['ingredient_qty'] ?? '0'), (string) ($modifier['quantity'] ?? 1), self::SCALE);
                $perUnit[$id] = bcadd($perUnit[$id] ?? '0', $extra, self::SCALE);
            }

            foreach ($perUnit as $id => $quantity) {
                $needed[$id] = bcadd($needed[$id] ?? '0', bcmul($quantity, (string) $units, self::SCALE), self::SCALE);
            }
        }

        $needed = array_filter($needed, fn (string $quantity) => bccomp($quantity, '0', self::SCALE) > 0);
        ksort($needed);

        return $needed;
    }

    private function move(
        ?int $shopId,
        int $ingredientId,
        string $change,
        StockMovementType $type,
        ?User $user,
        ?Model $reference = null,
        ?string $notes = null,
        ?string $unitCost = null,
    ): StockMovement {
        // Tenant-scoped, so another tenant's ingredient is rejected here.
        $ingredient = Ingredient::findOrFail($ingredientId);
        $stock = $this->lockStock($shopId, $ingredientId, $ingredient);
        $stock->quantity = bcadd($stock->quantity, $change, self::SCALE);

        // Only a shop's stock may go below zero; the warehouse cannot send what it lacks.
        if ($shopId === null && bccomp($stock->quantity, '0', self::SCALE) < 0) {
            throw new InsufficientStockException([$ingredient->name]);
        }

        $stock->save();

        return StockMovement::create([
            'shop_id' => $shopId,
            'ingredient_id' => $ingredientId,
            'type' => $type,
            'quantity_change' => $change,
            'balance_after' => $stock->quantity,
            'unit_cost' => $unitCost ?? $ingredient->cost_per_unit,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'notes' => $notes,
            'created_by' => $user?->id,
        ]);
    }

    /** @param  array<int, string>  $changes  negative quantities by ingredient id */
    private function requireAvailable(?int $shopId, array $changes): void
    {
        $short = [];
        foreach ($changes as $ingredientId => $change) {
            if (bccomp(bcadd($this->lockStock($shopId, $ingredientId)->quantity, $change, self::SCALE), '0', self::SCALE) < 0) {
                $short[] = $ingredientId;
            }
        }

        if ($short !== []) {
            throw new InsufficientStockException(Ingredient::whereKey($short)->orderBy('name')->pluck('name')->all());
        }
    }

    private function lockStock(?int $shopId, int $ingredientId, ?Ingredient $ingredient = null): WarehouseStock|ShopStock
    {
        // findOrFail is tenant-scoped, so another tenant's ingredient is rejected here.
        $ingredient ??= Ingredient::findOrFail($ingredientId);
        $keys = ['ingredient_id' => $ingredientId] + ($shopId === null ? [] : ['shop_id' => $shopId]);
        $query = $shopId === null ? WarehouseStock::query() : ShopStock::query();

        $stock = (clone $query)->where($keys)->lockForUpdate()->first();

        if (! $stock) {
            // insertOrIgnore, because another till may create the same row first.
            $query->toBase()->insertOrIgnore($keys + [
                'tenant_id' => $ingredient->tenant_id, 'quantity' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $stock = (clone $query)->where($keys)->lockForUpdate()->firstOrFail();
        }

        return $stock;
    }

    /** Weighted average over all stock the brand holds, warehouse and shops together. */
    private function updateAverageCost(int $ingredientId, string $quantity, string $unitCost): void
    {
        // Stock row before ingredient row, the same order dispatches use.
        $held = $this->lockStock(null, $ingredientId)->quantity;
        $ingredient = Ingredient::lockForUpdate()->findOrFail($ingredientId);

        $inShops = ShopStock::withoutGlobalScope(ShopScope::class)
            ->where('ingredient_id', $ingredientId)->where('quantity', '>', 0)->sum('quantity');
        $held = bcadd($held, (string) $inShops, self::SCALE);

        $value = bcadd(bcmul($held, $ingredient->cost_per_unit, 10), bcmul($quantity, $unitCost, 10), 10);
        $ingredient->update(['cost_per_unit' => Decimal::round(bcdiv($value, bcadd($held, $quantity, self::SCALE), 10), 6)]);
    }

    private function lockTransfer(StockTransfer $transfer, TransferStatus $expected, string $message): StockTransfer
    {
        $transfer = StockTransfer::lockForUpdate()->findOrFail($transfer->id);
        $this->requireStatus($transfer->status === $expected, $message);

        return $transfer;
    }

    private function requireStatus(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new InvalidStockOperation($message);
        }
    }

    private function requirePositive(string $quantity): void
    {
        $this->requireStatus(bccomp($quantity, '0', self::SCALE) > 0, 'The quantity must be greater than zero.');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function transaction(Closure $callback): mixed
    {
        return DB::transaction($callback, attempts: 3);
    }
}
