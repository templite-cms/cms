<section class="ai-folio-content">
    <div>
        <p class="folio-section">{{ $fields['section'] }}</p>
        <h1>{{ $fields['heading'] }}</h1>
        <p class="folio-lead">{{ $fields['lead'] }}</p>
    </div>
    <div>
        @if(!empty($fields['image']))
            <img src="{{ $fields['image']->url }}" alt="{{ $fields['alt'] }}">
        @endif
        <p class="folio-details">{{ $fields['details'] }}</p>
    </div>
</section>
