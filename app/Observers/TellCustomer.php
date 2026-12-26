<?php

namespace App\Observers;

use App\Enums\OrderSource;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Services\CustomerMessages;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;

/** Watches both halves of an online order, so every screen that moves one tells the customer. */
class TellCustomer implements ShouldHandleEventsAfterCommit
{
    public function __construct(private CustomerMessages $messages) {}

    public function updated(Model $model): void
    {
        if ($model instanceof OnlineOrder && $model->wasChanged('state')) {
            $this->messages->later($model->id);
        }
        if ($model instanceof Order && $model->order_source !== OrderSource::Pos && $model->wasChanged(['status', 'payment_status']) && $id = $model->online()->value('id')) {
            $this->messages->later($id);
        }
    }
}
