@props(['template', 'sheets' => false])
@php
    $standard = $template['standard'] ?? [];
    $find = mb_strtolower(implode(' ', [$template['title'], $template['summary'], $template['group'], implode(' ', $template['words'] ?? []), collect($template['sheets'])->pluck('name')->implode(' ')]));
@endphp
<li data-find="{{ $find }}">
    <button type="submit" name="template" value="{{ $template['key'] }}" formaction="{{ route('spreadsheets.from-template') }}" formnovalidate>
        <b>{{ $template['title'] }}</b>
        <span>{{ $template['summary'] }}</span>
        @if (filled($standard['notice'] ?? null))
            <span class="start-notice">{{ $standard['notice'] }}</span>
        @endif
        <small>{{ collect([\App\Services\TemplateCatalogue::JURISDICTIONS[$standard['jurisdiction'] ?? ''] ?? null, $sheets ? collect($template['sheets'])->pluck('name')->implode(', ') : null])->filter()->implode(' · ') }}</small>
    </button>
    <a class="start-peek" href="{{ route('spreadsheets.template-preview', $template['key']) }}" aria-label="Preview: {{ $template['title'] }}">Preview</a>
</li>
