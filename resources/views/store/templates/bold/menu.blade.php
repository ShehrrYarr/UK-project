<x-store.layout :$s title="Menu" quiet body-class="is-menu">
    <div x-data="menuTabs">
        <h1 class="visually-hidden">Menu</h1>
        <x-store.tabs :$s />
        <x-store.empty :$s />
        @foreach ($s->sections() as $category)
            <section data-category="{{ $category['id'] }}" class="menu-block">
                <div class="wrap"><h2>{{ $category['name'] }}</h2>
                    <div class="menu-grid">@foreach ($category['items'] as $item) <x-store.card :$item :mark="! isset($category['highlight'])" /> @endforeach</div></div>
            </section>
        @endforeach
    </div>
</x-store.layout>
