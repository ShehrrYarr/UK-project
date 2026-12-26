@php($money = fn (int $pence) => money(\App\Support\Decimal::fromPence($pence)))
<!DOCTYPE html>
<html lang="en-GB">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>{{ $order->headline() }}</title></head>
<body style="margin:0;padding:24px 12px;background:#f3f3f4;color:#17171a;font:16px/1.5 Arial,Helvetica,sans-serif">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:8px"><tr><td style="padding:28px">
    <p style="margin:0 0 20px;font-weight:bold">{{ $tenant->name }}</p>
    <h1 style="margin:0 0 8px;font-size:26px;line-height:1.2">{{ $order->headline() }}</h1>
    @if ($online->order) <p style="margin:0 0 8px;color:#5c5c66">Order {{ $online->order->order_no }}</p> @endif
    <p style="margin:0 0 24px">{{ $order->detail() }}</p>
    <p style="margin:0 0 28px"><a href="{{ $link }}" style="display:inline-block;padding:13px 22px;background:#17171a;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:bold">Follow your order</a></p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:15px">
        @foreach ($online->priced['lines'] as $line)
            @php($extras = [...array_column($line['modifiers'], 'name'), ...array_column($line['components'], 'name')])
            <tr><td style="padding:8px 0;border-top:1px solid #e4e4e7">{{ $line['quantity'] }} x {{ $line['name'] }}@if ($extras)<br><span style="color:#5c5c66;font-size:13px">{{ implode(', ', $extras) }}</span>@endif</td>
                <td align="right" valign="top" style="padding:8px 0;border-top:1px solid #e4e4e7">{{ $money($line['amount']) }}</td></tr>
        @endforeach
        @if ($online->priced['discount']) <tr><td style="padding:4px 0">{{ $online->priced['discount_name'] }}</td><td align="right">-{{ $money($online->priced['discount']) }}</td></tr> @endif
        @foreach ($online->priced['fees'] as $fee) <tr><td style="padding:4px 0">{{ $fee['name'] }}</td><td align="right">{{ $money($fee['gross']) }}</td></tr> @endforeach
        @if ($online->tip_amount !== '0.00') <tr><td style="padding:4px 0">Driver tip</td><td align="right">{{ money($online->tip_amount) }}</td></tr> @endif
        <tr><td style="padding:10px 0;border-top:2px solid #17171a;font-weight:bold">Total</td><td align="right" style="padding:10px 0;border-top:2px solid #17171a;font-weight:bold">{{ $money($online->chargePence()) }}</td></tr>
    </table>
    <p style="margin:4px 0 24px;color:#5c5c66;font-size:13px">{{ $order->payment() }}. Includes {{ $money($online->priced['vat']) }} VAT.@if ($tenant->vat_number) VAT number {{ $tenant->vat_number }}.@endif</p>
    <p style="margin:0;font-size:14px;color:#5c5c66">
        @if ($online->isDelivery()) Delivering to {{ $online->address() }}.<br>@endif
        {{ $online->shop->name }}, {{ $online->shop->address }} {{ $online->shop->postcode }}@if ($online->shop->phone)<br>Questions? Call {{ $online->shop->phone }}.@endif
    </p>
</td></tr></table>
</td></tr></table>
</body>
</html>
