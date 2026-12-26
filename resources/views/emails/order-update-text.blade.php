{!! $tenant->name !!}

{!! $order->headline() !!}{!! $online->order ? " (order {$online->order->order_no})" : '' !!}
{!! $order->detail() !!}

Follow your order: {!! $link !!}

@foreach ($online->priced['lines'] as $line)
{!! $line['quantity'] !!} x {!! $line['name'] !!}  {!! money(\App\Support\Decimal::fromPence($line['amount'])) !!}
@endforeach
Total {!! money(\App\Support\Decimal::fromPence($online->chargePence())) !!}. {!! $order->payment() !!}.

{!! $online->shop->name !!}{!! $online->shop->phone ? ", {$online->shop->phone}" : '' !!}
