<x-store.layout :$s title="Menu" quiet body-class="is-menu">
    <div x-data="menuTabs" class="wrap aisle-layout">
        <x-store.tabs :$s class="side" />
        <div>
            <h1 class="visually-hidden">Menu</h1>
            <x-store.empty :$s />
            @foreach ($s->sections() as $category)
                <section data-category="{{ $category['id'] }}"><h2>{{ $category['name'] }}</h2>
                    <div class="rows">@foreach ($category['items'] as $item) <x-store.card :$item :mark="! isset($category['highlight'])" /> @endforeach</div></section>
            @endforeach
        </div>
    </div>
</x-store.layout>
