@php
    $name = config('app.name');
    $img = fn (string $file) => asset("assets/images/landing/{$file}");
    $logins = \App\Support\DemoLogins::ALL;
    $people = [
        'customer' => ['Customer', 'Mia Turner orders on the website. She has a saved address, past orders and loyalty points.', 'Open as customer'],
        'cashier' => ['Cashier', 'Priya Patel runs the till at the Camden shop: sales, receipts, shifts and online orders.', 'Open as cashier'],
        'kitchen' => ['Kitchen', 'Kofi Mensah sees every Camden order on one screen, with the time it has been waiting.', 'Open as kitchen'],
        'driver' => ['Driver', 'Leo Grant has a phone page with addresses, a map link and a delivered button.', 'Open as driver'],
        'staff' => ['Staff', 'Sam Reid cleans at the Camden shop. Clocking in, shifts and tasks are in the attendance app.', 'Open as staff'],
        'manager' => ['Shop Admin, Camden', 'Aisha Khan manages the menu, recipes, stock and staff, and can open the till and kitchen too.', 'Open as Shop Admin'],
        'owner' => ['Super Admin', 'Olivia Owner runs both shops from head office: buying, VAT, reports and the website.', 'Open as Super Admin'],
        'manager-manchester' => ['Shop Admin, Manchester', 'Tom Hughes manages the second shop, which has its own menu, prices and stock.', 'Open as Shop Admin'],
        'cashier-manchester' => ['Cashier, Manchester', 'Jack Wilson runs the till at the second shop.', 'Open as cashier'],
    ];
@endphp
<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $name }} | Till, kitchen, online ordering and staff attendance for UK fast food shops</title>
    <meta name="description" content="{{ $name }} is a till, a kitchen screen, an ordering website, stock control and staff attendance in one system for UK fast food shops. Try the demo with one click.">
    <meta property="og:title" content="{{ $name }}: till, kitchen and online orders in one system">
    <meta property="og:image" content="{{ $img('pos-till.webp') }}">
    <meta name="theme-color" content="#0d5640">
    <link rel="icon" type="image/svg+xml" href="{{ $img('mark.svg') }}">
    <link rel="preload" as="font" type="font/woff2" href="{{ asset('assets/fonts/store/barlow-700.woff2') }}" crossorigin>
    <link rel="stylesheet" href="{{ asset('assets/css/landing/landing.css') }}?v={{ filemtime(public_path('assets/css/landing/landing.css')) }}">
</head>
<body>
<a class="skip" href="#main">Skip to the content</a>

<header class="top"><div class="wrap">
    <a class="brand" href="{{ url('/') }}"><img src="{{ $img('mark.svg') }}" alt="" width="34" height="34">{{ $name }}</a>
    <nav aria-label="Main">
        <a href="#till">Till</a>
        <a href="#service">Orders</a>
        <a href="#kiosk">Kiosk and TV</a>
        <a href="#websites">Website and app</a>
        <a href="#team">Team</a>
        <a href="#office">Head office</a>
        <a href="#guide">Demo guide</a>
    </nav>
    <a class="btn small" href="#demo">Try the demo</a>
</div></header>

<main id="main">
    <section class="hero">
        <div class="wrap">
            <div class="hero-text">
                <h1>Till, kitchen and online orders in one system</h1>
                <div>
                    <p class="lead">{{ $name }} runs UK fast food shops, from a single counter to a whole chain.</p>
                    <div class="actions">
                        <a class="btn" href="#demo">Try the demo</a>
                        @if ($whatsapp) <a class="btn outline" href="{{ $whatsapp }}" target="_blank" rel="noopener">Ask on WhatsApp</a> @endif
                    </div>
                </div>
            </div>
            <div class="stage">
                <div class="screen"><img src="{{ $img('pos-till.webp') }}" width="1689" height="1005" alt="The Fryline POS app on a tablet, with an order and its total on the left and the menu on the right" fetchpriority="high"></div>
                <div class="phone"><img src="{{ $img('menu.webp') }}" width="780" height="1600" alt="The same menu on a customer's phone"></div>
            </div>
        </div>
    </section>

    <section class="band" id="till"><div class="wrap">
        <div class="row">
            <div class="words">
                <h2>The till is an app on a tablet</h2>
                <p class="lead">Fryline POS runs on Android tablets. Type a PIN, tap the dishes, take the money.</p>
                <p>Choices, extras and notes go straight to the kitchen, and every receipt shows the VAT. Refunds and cancelled orders carry the name of the person who made them.</p>
                <p class="muted">There is also a till for the browser. That is the one you can try in the demo.</p>
            </div>
            <div class="screen"><img src="{{ $img('pos-pay.webp') }}" width="1080" height="790" loading="lazy" alt="Paying with cash in the till app: £22.90 to pay, £30 received, £7.10 change"></div>
        </div>
    </div></section>

    <section class="band chips" id="offline"><div class="wrap"><div class="row">
        <div class="words">
            <h2>The internet drops. The till keeps selling.</h2>
            <p class="lead">Cashiers carry on taking orders and printing receipts and kitchen tickets. Sales wait on the till and send themselves when the connection is back.</p>
        </div>
        <div class="swipe" tabindex="0" role="group" aria-label="Picture of the till without a connection"><div class="screen"><img src="{{ $img('pos-offline.webp') }}" width="1689" height="1005" loading="lazy" alt="The Fryline POS app marked offline, with a sale waiting to be sent"></div></div></div></div></section>

    <section class="band" id="service"><div class="wrap">
        <div class="band-head">
            <h2>One order, from the phone to the front door</h2>
            <p class="lead">Every screen works from the same order, so nobody types it in twice.</p>
        </div>
        <div class="row">
            <div class="words">
                <h3>Online orders come straight to the shop</h3>
                <p>The till rings. Staff see the food, the address and whether it is paid, and accept it with a time. If they reject it, the card payment is released.</p>
                <p>A shop can also accept every order automatically.</p>
            </div>
            <div class="swipe" tabindex="0" role="group" aria-label="Picture of the online orders page on the till"><div class="screen"><img src="{{ $img('pos-online.webp') }}" width="1689" height="695" loading="lazy" alt="Three new online orders in the Fryline POS app, each counting down until it is accepted"></div></div>
        </div>
        <div class="row flip">
            <div class="words">
                <h3>The kitchen cooks from one screen</h3>
                <p>Fryline Kitchen is an app for a tablet on the wall. Counter, takeaway and online orders share one queue. The clock on each ticket changes colour as it waits, and allergens are listed under every dish.</p>
            </div>
            <div class="swipe" tabindex="0" role="group" aria-label="Picture of the kitchen screen"><div class="screen"><img src="{{ $img('kitchen.webp') }}" width="1689" height="1035" loading="lazy" alt="The kitchen screen, with orders in columns for new, preparing, ready and served"></div></div>
        </div>
        <div class="row">
            <div class="words">
                <h3>The driver and the customer both know where it is</h3>
                <p>Your own drivers get a phone page with the address, a map link and the customer's number. The customer follows the order live on a tracking page.</p>
                <p>If you would rather use a courier, a brand can connect its own Uber Direct account.</p>
            </div>
            <div class="pair">
                <div class="phone"><img src="{{ $img('driver.webp') }}" width="780" height="960" loading="lazy" alt="The driver's page, with the address and buttons for the map and a call"></div>
                <div class="phone"><img src="{{ $img('track.webp') }}" width="780" height="1600" loading="lazy" alt="The customer's tracking page, which says the food is being made"></div>
            </div>
        </div>
    </div></section>

    <section class="band mist" id="kiosk"><div class="wrap">
        <div class="row flip">
            <div class="words">
                <h2>Customers order for themselves</h2>
                <p class="lead">Fryline Kiosk turns an upright Android tablet into a place to order, with big photos and your own colours.</p>
                <p>Customers pick Eat In or Takeaway, add extras or leave things out, and can mark their allergens to be warned.</p>
                <p>They get an order number and pay at the counter. The kitchen starts as soon as the till has the money.</p>
            </div>
            <div class="pair">
                <div class="phone kiosk"><img src="{{ $img('kiosk-menu.webp') }}" width="900" height="1440" loading="lazy" alt="The kiosk app, with categories, dish photos and the basket"></div>
                <div class="phone kiosk"><img src="{{ $img('kiosk-second.webp') }}" width="900" height="1440" loading="lazy" alt="A burger on the kiosk, with extra cheese and no onions chosen and its allergens listed"></div>
            </div>
        </div>
    </div></section>

    <section class="band" id="tv"><div class="wrap">
        <div class="row">
            <div class="words">
                <h2>Your menu on the TVs above the counter</h2>
                <p class="lead">Fryline TV Menu is made for Android TV. It shows your dishes, prices and posters.</p>
                <p>Change a price once, and the till, the website and the TVs all follow. Give each TV its own part of the menu, lying wide or standing upright.</p>
                <p>To connect a TV, scan the code it shows. If the internet drops, it keeps the last menu.</p>
            </div>
            <div class="screens">
                <div class="screen"><img src="{{ $img('tv-menu.webp') }}" width="1600" height="900" loading="lazy" alt="A menu board on a TV, with dish photos and large prices"></div>
                <div class="screen"><img src="{{ $img('tv-second.webp') }}" width="1600" height="900" loading="lazy" alt="A second menu board with the six most liked dishes, each with an eat in and a takeaway price"></div>
            </div>
        </div>
    </div></section>

    <section class="band mist" id="websites"><div class="wrap">
        <div class="band-head">
            <h2>Your own ordering website, in seven styles</h2>
            <p class="lead">Pick a style, then add your logo, colours, photos and offers. Customers find their nearest shop by postcode, map or location, and card payments go to your own Stripe account.</p>
        </div>
        <ul class="templates">
            @foreach (\App\Support\StoreTemplates::ALL as $key => $template)
                <li><img src="{{ asset("assets/images/store/templates/{$key}.jpg") }}" width="560" height="400" loading="lazy" alt="Front page in the {{ $template['name'] }} style"><b>{{ $template['name'] }}</b><span>{{ $template['about'] }}</span></li>
            @endforeach
        </ul>
        <div class="row" id="app">
            <div class="words">
                <h3>And your own app on their phones</h3>
                <p>Every brand gets its own Android app, with its own name, icon and colours. The one shown here belongs to Burger Craft, our made-up brand.</p>
                <p>Customers order for delivery or pickup, pay by card, follow the order and collect points. It uses the same menu, prices and account as your website.</p>
            </div>
            <div class="pair">
                <div class="phone"><img src="{{ $img('user-home.webp') }}" width="780" height="1694" loading="lazy" alt="The home screen of the Burger Craft app, with a banner and two offers"></div>
                <div class="phone"><img src="{{ $img('user-second.webp') }}" width="780" height="1694" loading="lazy" alt="An order in the Burger Craft app, being cooked and ready around 18:40"></div>
            </div>
        </div>
    </div></section>

    <section class="band" id="team"><div class="wrap">
        <div class="band-head">
            <h2>Your team clocks in on their own phone</h2>
            <p class="lead">Staff scan the QR code by the door or tap an NFC sticker. The app knows who they are and which branch they are at, so there is no clocking machine to buy.</p>
        </div>
        <div class="row">
            <div class="words">
                <h3>Shifts, hours and tasks in one app</h3>
                <p>Fryline Attendance is an Android app for your whole team. Staff see their next shift, start a break, ask for time off and tick off jobs like cleaning the fryers.</p>
                <p>Managers use the same app with their own login. They see who is in, who is late and what needs an answer.</p>
            </div>
            <div class="pair">
                <div class="phone"><img src="{{ $img('team-home.webp') }}" width="780" height="1726" loading="lazy" alt="The attendance app during a shift, with the time worked and buttons for a break and clocking out"></div>
                <div class="phone"><img src="{{ $img('team-shifts.webp') }}" width="780" height="1726" loading="lazy" alt="The app's list of shifts for the week, with the days already worked marked as done"></div>
            </div>
        </div>
        <div class="row flip">
            <div class="words">
                <h3>Plan the week, then approve the hours</h3>
                <p>Copy last week, change what is different and publish it. Staff see their shifts at once, and you see who came late, left early or did not come.</p>
                <p>At the end of the week, approve the hours and download them for Excel or your payroll program.</p>
            </div>
            <div class="swipe" tabindex="0" role="group" aria-label="Picture of the weekly plan"><div class="screen"><img src="{{ $img('plan.webp') }}" width="1689" height="864" loading="lazy" alt="The weekly plan, with the shifts of five people from Monday to Sunday and their hours"></div></div>
        </div>
        <dl class="facts">
            <div><dt>Only at the branch</dt><dd>The app checks the phone's location. A time from anywhere else waits for a manager to accept or reject it.</dd></div>
            <div><dt>One phone for each person</dt><dd>A new phone needs a manager's yes. If two people clock in on one phone, a manager is asked to check it.</dd></div>
            <div><dt>Forgotten times get fixed</dt><dd>Staff send the right time with a reason, and a manager decides. Every change shows who made it and when.</dd></div>
        </dl>
    </div></section>

    <section class="band mist" id="office"><div class="wrap">
        <div class="row flip">
            <div class="words">
                <h2>Head office sees every shop</h2>
                <p class="lead">Sales, VAT, payments, buying and wastage, for one shop or all of them, over any dates.</p>
            </div>
            <div class="swipe" tabindex="0" role="group" aria-label="Picture of the reports page"><div class="screen"><img src="{{ $img('reports.webp') }}" width="1689" height="864" loading="lazy" alt="The reports page, with sales, VAT due and purchases for two shops"></div></div>
        </div>
        <dl class="facts">
            <div><dt>Stock that follows the recipes</dt><dd>Each sale takes its ingredients off the shelf, down to the gram. “No onions” leaves the onions where they are.</dd></div>
            <div><dt>One warehouse for all shops</dt><dd>Head office buys from suppliers and sends stock out. Shops ask for what they need and confirm what arrived.</dd></div>
            <div><dt>The 14 UK allergens</dt><dd>Tick them once on each ingredient. Dishes, tickets and the website work out the rest.</dd></div>
            <div><dt>VAT on every receipt</dt><dd>Prices with or without VAT, several rates, and service fees that are automatic or optional.</dd></div>
            <div><dt>Staff who see only their job</dt><dd>Separate logins for each role, quick PINs at the till, and a name on every refund.</dd></div>
            <div><dt>Reasons to order again</dt><dd>Promo codes, loyalty points across all shops, and reviews from real orders.</dd></div>
        </dl>
    </div></section>

    @if ($whatsapp)
        <section class="quote"><div class="wrap"><div class="panel">
            <div>
                <h2>Get a price for your shops</h2>
                <p class="lead">Tell us how many shops you have and what you use today. We will reply with a price.</p>
            </div>
            <a class="btn" href="{{ $whatsapp }}" target="_blank" rel="noopener">@include('landing.whatsapp-icon') Ask on WhatsApp</a>
        </div></div></section>
    @endif

    <section class="band" id="demo"><div class="wrap">
        <div class="band-head">
            <h2>Log in and try it</h2>
            <p class="lead">Burger Craft UK is a made-up brand with two shops. Pick a person and you are in. Each one opens in a new tab.</p>
        </div>
        @if (session('demo-problem')) <p class="problem" role="alert">{{ session('demo-problem') }}</p> @endif
        @if ($demo)
            <table class="logins">
                <thead><tr><th>Person</th><th>Email</th><th>Password</th><th>Till PIN</th><th><span class="skip">Log in</span></th></tr></thead>
                <tbody>
                    @foreach ($people as $role => [$title, $about, $button])
                        <tr>
                            <td><b>{{ $title }}</b> <span class="who">{{ $about }}</span></td>
                            <td data-label="Email"><code>{!! str_replace('@', '<wbr>@', e($logins[$role]['email'])) !!}</code></td>
                            <td data-label="Password"><code>{{ \App\Support\DemoLogins::PASSWORD }}</code></td>
                            <td @if ($logins[$role]['pin']) data-label="Till PIN" @endif>@if ($logins[$role]['pin'])<code>{{ $logins[$role]['pin'] }}</code>@endif</td>
                            <td><x-landing.open :role="$role" :label="$button" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="notes">
                <div><h3>To watch two screens at once</h3><p class="muted">A browser holds one staff login at a time, so opening another replaces it. Use a phone or a private window for the second person. The customer login is separate and can stay open.</p></div>
                <div><h3>Everyone shares this demo</h3><p class="muted">Other visitors see what you type, so use made-up names and addresses. No card is charged and no emails or texts are sent.</p></div>
                <div class="addresses"><h3>Logging in by hand</h3><p class="muted">Staff: <a href="{{ url("{$demo->slug}/login") }}"><code>{{ url("{$demo->slug}/login") }}</code></a><br>Customers: <a href="{{ url("{$demo->slug}/account/login") }}"><code>{{ url("{$demo->slug}/account/login") }}</code></a></p></div>
            </div>
        @else
            <p class="problem">The demo is being set up. Please come back soon{{ $whatsapp ? ', or message us on WhatsApp and we will show you around' : '' }}.</p>
        @endif
    </div></section>

    @if ($demo)
        <section class="band mist" id="guide"><div class="wrap">
            <div class="guide">
                <div>
                    <h2>Follow one order through the shop</h2>
                    <p>Do these in order. You will place an order as a customer, cook it and deliver it.</p>
                    <p class="muted">Keep the customer's tracking page open. It changes by itself as you go.</p>
                </div>
                <ol class="steps">
                    <li><div>
                        <h3>Order as a customer</h3>
                        <p>Add two burgers, open the basket and go to checkout. Choose <b>Delivery</b>: Mia's address is already filled in. Pay now by card: it is a test payment, so no card is needed.</p>
                        <x-landing.open role="customer" label="Open as customer" />
                    </div></li>
                    <li><div>
                        <h3>Accept it in the shop</h3>
                        <p>The order pops up and rings within a few seconds, whatever page is open. Drag it out of the way if you like, change the minutes, then press Accept.</p>
                        <x-landing.open role="manager" label="Open as Shop Admin" />
                    </div></li>
                    <li><div>
                        <h3>Cook it</h3>
                        <p>In the same tab, open <b>Kitchen</b>. Press Start on your order, then Ready.</p>
                    </div></li>
                    <li><div>
                        <h3>Give it to the driver</h3>
                        <p>Go back to <b>Online orders</b>. Next to your order, choose Leo Grant as the driver.</p>
                    </div></li>
                    <li><div>
                        <h3>Deliver it</h3>
                        <p>Log in as Leo, on your phone if you can. Press “I have the food”, then Delivered. The tracking page now asks the customer for a review.</p>
                        <x-landing.open role="driver" label="Open as driver" />
                    </div></li>
                </ol>
            </div>

            <div class="guide">
                <div>
                    <h2>Follow a can of cola through the stock</h2>
                    <p>The demo shop has a week of buying, deliveries and sales behind it, and cola is running low everywhere.</p>
                    <p class="muted">Every dish works like this, down to the lettuce in a burger.</p>
                </div>
                <ol class="steps">
                    <li><div>
                        <h3>Receive the delivery in Camden</h3>
                        <p>The dashboard lists <b>Cola Can</b> under Low stock, and a delivery is on its way. Press Receive stock, then Receive. Check the amounts and press Receive stock.</p>
                        <x-landing.open role="manager" label="Open as Shop Admin" />
                    </div></li>
                    <li><div>
                        <h3>Sell one</h3>
                        <p>Open <b>POS</b> in the same tab, choose a till and sell a Soft Drink Can. In <b>Shop stock</b>, the History tab now shows the delivery and the sale.</p>
                    </div></li>
                    <li><div>
                        <h3>Send some to Manchester</h3>
                        <p>As the Super Admin, open <b>Transfers</b>. Manchester has asked for cola too. Open the request and press Dispatch, and the cans leave the warehouse.</p>
                        <x-landing.open role="owner" label="Open as Super Admin" />
                    </div></li>
                    <li><div>
                        <h3>Buy more</h3>
                        <p>Open <b>Purchases</b>. The draft for Refresh Drinks Wholesale is ready, with its packs, prices and VAT. Press Receive stock, and the warehouse fills up again.</p>
                    </div></li>
                </ol>
            </div>

            <div class="guide">
                <div>
                    <h2>Then try the rest</h2>
                    <p>These stand on their own, so do them in any order.</p>
                </div>
                <ul class="steps plain">
                    <li><div>
                        <h3>Sell at the till</h3>
                        <p>Choose Front counter. If it asks, enter the cash in the drawer, such as 100, and open the shift. Tap a few dishes, press Pay and take cash. The receipt shows the VAT.</p>
                        <x-landing.open role="cashier" label="Open as cashier" />
                    </div></li>
                    <li><div>
                        <h3>Pull the plug</h3>
                        <p>With the till open, turn off your Wi-Fi and make a sale. The till says Offline and counts the sales waiting. Turn the Wi-Fi back on and they send themselves.</p>
                    </div></li>
                    <li><div>
                        <h3>Refund an order</h3>
                        <p>On the till, press Orders and then Refund. Give a reason and type Priya's PIN, <b>1001</b>.</p>
                    </div></li>
                    <li><div>
                        <h3>Change the website</h3>
                        <p>Open <b>Settings</b>, pick another template and watch the preview. Press Publish and the customer's page changes too.</p>
                        <x-landing.open role="owner" label="Open as Super Admin" />
                    </div></li>
                    <li><div>
                        <h3>Plan a shift</h3>
                        <p>As the Camden Shop Admin, open <b>Weekly plan</b> and press New shift. Choose Priya and a time, save it, then press Publish this week. <b>Attendance</b> shows who should be in today.</p>
                        <x-landing.open role="manager" label="Open as Shop Admin" />
                    </div></li>
                    <li><div>
                        <h3>See what a burger costs</h3>
                        <p>As the Camden Shop Admin, open <b>Menu items</b> and edit a burger. The recipe shows its food cost and allergens. <b>Shop stock</b> shows what your orders have used.</p>
                        <x-landing.open role="manager" label="Open as Shop Admin" />
                    </div></li>
                </ul>
            </div>
        </div></section>
    @endif
</main>

<footer><div class="wrap">
    <div>
        <a class="brand" href="{{ url('/') }}"><img src="{{ $img('mark.svg') }}" alt="" width="34" height="34">{{ $name }}</a>
        <p>Till, kitchen, website, stock and staff attendance for UK fast food shops. This page uses cookies only to keep you logged in to the demo.</p>
    </div>
    <nav aria-label="Footer">
        <a href="#till">Till</a>
        <a href="#service">Orders</a>
        <a href="#kiosk">Kiosk and TV</a>
        <a href="#websites">Website and app</a>
        <a href="#team">Team</a>
        <a href="#office">Head office</a>
        <a href="#demo">Demo logins</a>
        @if ($demo) <a href="#guide">Demo guide</a> @endif
        @if ($whatsapp) <a href="{{ $whatsapp }}" target="_blank" rel="noopener">WhatsApp</a> @endif
    </nav>
</div></footer>

@if ($whatsapp)
    <a class="whatsapp" href="{{ $whatsapp }}" target="_blank" rel="noopener" aria-label="Chat with us on WhatsApp">@include('landing.whatsapp-icon')</a>
@endif
</body>
</html>
