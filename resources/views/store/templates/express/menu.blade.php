<x-store.layout :$s title="Menu" quiet body-class="is-menu">
    <div x-data="menuTabs">
        <h1 class="visually-hidden">Menu</h1>
        <x-store.tabs :$s />
        <x-store.empty :$s />
        <div class="wrap express-layout">
            <div>
                <label class="search"><span class="visually-hidden">Search the menu</span><i class="ri-search-line" aria-hidden="true"></i><input type="search" x-model="query" placeholder="Search the menu"></label>
                @foreach ($s->sections() as $category)
                    <section data-category="{{ $category['id'] }}" x-show="@if (isset($category['highlight'])) ! query @else @js($category['items']->pluck('name')).some((name) => matches(name)) @endif"><h2>{{ $category['name'] }}</h2>
                        <div class="list">@foreach ($category['items'] as $item) <div x-show="matches(@js($item['name']))"><x-store.card :$item :mark="! isset($category['highlight'])" /></div> @endforeach</div></section>
                @endforeach
                <p x-show="query && !@js($s->items()->pluck('name')).some((name) => matches(name))" x-cloak>Nothing on the menu matches that.</p>
            </div>
            <aside class="docked" aria-label="Your basket"><x-store.basket-content /></aside>
        </div>
    </div>
</x-store.layout>
