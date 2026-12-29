<header class="ai-folio-header">
    <strong>{{ $fields['brand'] }}</strong>
    <nav aria-label="Основное меню">
        @foreach($fields['links'] as $entry)
            <a href="/{{ $entry['slug'] }}" @if($page && $page->url === '/'.$entry['slug']) aria-current="page" @endif>{{ $entry['label'] }}</a>
        @endforeach
    </nav>
</header>
