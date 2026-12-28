<x-dot-layout title="Open in Dot.Sheet" description="Start a new workbook from a file in Dot.Files." page="open">
    <div class="parts">
        <section class="part">
            <div class="part-title">
                <h2>{{ $document['name'] ?? 'A file from Dot.Files' }}</h2>
                @if ($why)
                    <p data-open-refused>{{ $why }}</p>
                @else
                    <p>This starts a new workbook in {{ $team->name }} from the file. The file in Dot.Files stays as it is, and Dot.Files will show that this workbook uses it.</p>
                @endif
            </div>
            <div class="part-body">
                @if ($why === null)
                    <div class="entry">
                        <div>
                            <div class="strong">{{ $team->name }}</div>
                            <div class="soft">The business the new workbook belongs to. To use another, switch business first.</div>
                        </div>
                        <form method="POST" action="{{ route('open.files.store', ['uuid' => $uuid]) }}">
                            @csrf
                            <input type="hidden" name="company" value="{{ $team->infodot_team_uuid }}">
                            <button class="button" type="submit">Start the workbook</button>
                        </form>
                    </div>
                @endif
                <p class="hint"><a class="link" href="{{ route('dashboard') }}">Back to your workbooks</a></p>
            </div>
        </section>
    </div>
</x-dot-layout>
