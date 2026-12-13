@php
    $standard = $template['standard'] ?? [];
    $place = \App\Services\TemplateCatalogue::JURISDICTIONS[$standard['jurisdiction'] ?? ''] ?? null;
    $reviewed = filled($standard['reviewed_on'] ?? null) ? \Illuminate\Support\Carbon::parse($standard['reviewed_on'])->format('j F Y') : null;
@endphp
<x-dot-layout :title="$template['title']" description="What this template makes, sheet by sheet, before anything is built." page="sheets">
    <article class="preview">
        <header class="preview-head">
            <p class="preview-kicker"><a class="link" href="{{ route('spreadsheets.create') }}#starts-title">Templates</a> · {{ $template['group'] }}</p>
            <p class="preview-summary">{{ $template['summary'] }}</p>
            @if (filled($standard['notice'] ?? null))
                <p class="start-notice">{{ $standard['notice'] }}</p>
            @endif
            <p class="preview-meta">{{ collect([$place, filled($standard['version'] ?? null) ? 'Version '.$standard['version'] : null, $reviewed ? 'Reviewed '.$reviewed : null])->filter()->implode(' · ') }}</p>
            <div class="deeds">
                <a class="button" href="{{ route('spreadsheets.create', ['template' => $template['key']]) }}#suggested-title">Start from it</a>
                <a class="button quiet" href="{{ route('spreadsheets.create') }}#starts-title">Back to the templates</a>
            </div>
            <p class="preview-note">This is what the new workbook starts with. Formulas are shown as they are written; the empty cells are for your own figures.</p>
        </header>

        @foreach ($sheets as $sheet)
            <section class="preview-sheet" aria-labelledby="preview-sheet-{{ $loop->index }}">
                <h2 id="preview-sheet-{{ $loop->index }}"><span class="sheet-dot {{ $sheet['color'] }}" aria-hidden="true"></span>{{ $sheet['name'] }}</h2>
                @if ($sheet['table_rows'] || $sheet['charts'] !== [])
                    <p class="preview-sheet-note">{{ collect([$sheet['table_rows'] ? $sheet['table_rows'].' rows ready for entries' : null, $sheet['charts'] !== [] ? 'Charts: '.implode(', ', $sheet['charts']) : null])->filter()->implode(' · ') }}</p>
                @endif
                <div class="preview-grid" role="region" aria-label="{{ $sheet['name'] }} sheet" tabindex="0">
                    <table>
                        <thead>
                            <tr>
                                <td></td>
                                @foreach ($sheet['letters'] as $letter)
                                    <th scope="col">{{ $letter }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sheet['rows'] as $row)
                                <tr>
                                    <th scope="row">{{ $row['number'] }}</th>
                                    @foreach ($row['cells'] as $cell)
                                        <td class="is-{{ $cell['kind'] }}" @if (mb_strlen($cell['text']) > 18) title="{{ $cell['text'] }}" @endif>{{ $cell['text'] }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($sheet['more_rows'] || $sheet['more_columns'])
                    <p class="preview-sheet-note">{{ collect([$sheet['more_rows'] ? 'and '.$sheet['more_rows'].' more '.Str::plural('row', $sheet['more_rows']) : null, $sheet['more_columns'] ? $sheet['more_columns'].' more '.Str::plural('column', $sheet['more_columns']) : null])->filter()->implode(', ') }} in the workbook</p>
                @endif
            </section>
        @endforeach
    </article>
</x-dot-layout>
