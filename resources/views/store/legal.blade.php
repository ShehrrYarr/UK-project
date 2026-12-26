<x-store.layout :$s :title="$page === 'privacy' ? 'Privacy' : 'Terms'" quiet>
    <article class="wrap prose">
        @if ($page === 'privacy')
            <h1>Privacy</h1>
            @if ($s->content['privacy'])
                {!! nl2br(e($s->content['privacy'])) !!}
            @else
                <p>{{ $s->tenant->name }} is responsible for the personal details you give us on this site.</p>
                <h2>What we use</h2>
                <p>To make and deliver your order we use your name, phone number, email address and, for deliveries, your address. We share them only with the people who need them to complete the order: the shop, its driver or courier, and our card payment and message providers.</p>
                <p>If you create an account, we also keep your login, saved addresses and loyalty points until you delete it. A review you send may be shown on this site with your first name and the first letter of your surname.</p>
                <h2>Card payments</h2>
                <p>Your card details go straight to Stripe. We never see or store them.</p>
                <h2>Your location</h2>
                <p>If you tap "Use my location", we use it once to find the nearest shop and do not keep it. Postcodes are checked with postcodes.io.</p>
                <h2>Cookies</h2>
                <p>We only use cookies and browser storage that the site needs to remember your shop, your basket and your login. We do not track you.</p>
                <h2>How long we keep it</h2>
                <p>We keep order and VAT records for six years because UK tax law asks for it. You can delete your account yourself at any time.</p>
                <h2>Your rights</h2>
                <p>You can ask to see, correct or delete your details{{ $s->tenant->email ? " by writing to {$s->tenant->email}" : ' by contacting us' }}. If you are unhappy with our answer you can complain to the Information Commissioner's Office at ico.org.uk.</p>
            @endif
        @else
            <h1>Terms</h1>
            @if ($s->content['terms'])
                {!! nl2br(e($s->content['terms'])) !!}
            @else
                <h2>Your order</h2>
                <p>Your order is agreed once the shop accepts it, and we email you when that happens. If the shop cannot take it, you are not charged.</p>
                <h2>Prices</h2>
                <p>All prices are in pounds and include VAT. Any delivery fee is shown before you pay.</p>
                <h2>Changes and refunds</h2>
                <p>Food is made to order, so contact the shop straight away if something needs to change. If anything is wrong with your order, tell us and we will put it right or refund you. This does not affect your legal rights.</p>
                <h2>Allergies</h2>
                <p>Allergens are listed on every dish. Our kitchens handle all of them, so we cannot promise that any dish is completely free of one. Talk to the shop before you order.</p>
            @endif
        @endif
    </article>
</x-store.layout>
