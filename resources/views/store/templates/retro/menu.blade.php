<x-store.layout :$s title="Menu" quiet body-class="is-menu">
    <div x-data="menuTabs">
        <x-store.tabs :$s />
        <x-store.empty :$s />
        <div class="wrap menu-card">
            <h1>{{ $s->tenant->name }}</h1>
            <div class="checks" aria-hidden="true"></div>
            @foreach ($s->sections() as $category)
                <section data-category="{{ $category['id'] }}"><h2>{{ $category['name'] }}</h2>
                    <div class="lines">@foreach ($category['items'] as $item) <x-store.card :$item :mark="! isset($category['highlight'])" /> @endforeach</div></section>
            @endforeach
        </div>
    </div>
</x-store.layout>
