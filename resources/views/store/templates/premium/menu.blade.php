<x-store.layout :$s title="Menu" quiet body-class="is-menu">
    <div x-data="menuTabs">
        <h1 class="visually-hidden">Menu</h1>
        <x-store.tabs :$s />
        <x-store.empty :$s />
        @foreach ($s->sections() as $category)
            <section data-category="{{ $category['id'] }}" class="chapter wrap">
                <div class="chapter-head"><h2>{{ $category['name'] }}</h2>
                    @if ($lead = $category['items']->firstWhere('image')) <img src="{{ $lead['image'] }}" alt="" loading="lazy"> @endif</div>
                <div class="courses">@foreach ($category['items'] as $item) <x-store.card :$item :photo="false" :mark="! isset($category['highlight'])" /> @endforeach</div>
            </section>
        @endforeach
    </div>
</x-store.layout>
