<x-dot-layout title="New spreadsheet" description="Name a new spreadsheet and choose who it belongs to." page="sheets" :heading="false">
    <form class="make" action="{{ route('spreadsheets.store') }}" method="POST" enctype="multipart/form-data">
        @csrf
        <label class="sr" for="name">Name</label>
        <input class="title" type="text" id="name" name="name" @error('name') aria-invalid="true" aria-describedby="error-name" @enderror value="{{ old('name') }}" required maxlength="255" autofocus autocomplete="off" placeholder="Give it a name">
        @error('name')<p class="error" id="error-name">{{ $message }}</p>@enderror

        <div class="rows form">
            <div>
                <label for="team_id">Belongs to</label>
                <div>
                    <select id="team_id" name="team_id" @error('team_id') aria-invalid="true" aria-describedby="error-team-id" @enderror>
                        <option value="">You</option>
                        @foreach (auth()->user()->allTeams() as $team)
                            <option value="{{ $team->id }}" @selected($belongsTo === $team->id)>{{ $team->name }}</option>
                        @endforeach
                    </select>
                    @error('team_id')<p class="error" id="error-team-id">{{ $message }}</p>@enderror
                </div>
            </div>
            @if ($cards !== [])
                <div class="company-card" data-company-card @if ($belongsTo === null || ! isset($cards[$belongsTo])) hidden @endif>
                    <span>Business details</span>
                    <div>
                        <label class="tick">
                            <input type="checkbox" name="fill_from_infodot" value="1" aria-describedby="company-card-note" @checked(! session()->hasOldInput() || old('fill_from_infodot'))>
                            Fill in my business details from InfoDot
                        </label>
                        @foreach ($cards as $teamId => $card)
                            <input type="hidden" name="seen[{{ $teamId }}]" value="{{ \App\Services\InfoDot\CompanyCard::fingerprint($card) }}">
                            <dl data-card-for="{{ $teamId }}" @if ($belongsTo !== $teamId) hidden @endif>
                                @foreach (\App\Services\InfoDot\CompanyCard::LABELS as $field => $label)
                                    @if (filled($card[$field] ?? null))
                                        <div><dt>{{ $label }}</dt><dd>{{ $card[$field] }}</dd></div>
                                    @endif
                                @endforeach
                            </dl>
                        @endforeach
                        <p id="company-card-note">Templates put these in the places left for them. Anything missing shows as a placeholder, such as [VAT number].</p>
                    </div>
                </div>
                <script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
                    (() => {
                        const team = document.getElementById('team_id');
                        const card = document.querySelector('[data-company-card]');
                        const show = () => {
                            const lists = card.querySelectorAll('[data-card-for]');
                            let found = false;
                            lists.forEach((list) => { list.hidden = list.dataset.cardFor !== team.value; found ||= ! list.hidden; });
                            card.hidden = ! found;
                        };
                        team.addEventListener('change', show);
                    })();
                </script>
            @endif
        </div>

        <div class="deeds">
            <button class="button" type="submit">Create spreadsheet</button>
            <a class="button quiet" href="{{ route('dashboard') }}">Cancel</a>
        </div>

        @if ($suggested)
            <section class="starts" aria-labelledby="suggested-title">
                <h2 id="suggested-title">Start from the suggested template</h2>
                <p>The process step you came from suggests this one. It belongs to whoever is chosen above.</p>
                <ul>
                    <x-template-start :template="$suggested" />
                </ul>
            </section>
        @endif

        @if ($journey)
            <section class="starts" aria-labelledby="for-you-title">
                <h2 id="for-you-title">For your business</h2>
                <p>{{ $journey['company'] }} is in the {{ $journey['stage_name'] }} stage on InfoDot{{ $journey['level'] && $journey['level_name'] ? ', level '.$journey['level'].': '.$journey['level_name'] : '' }}. These templates are made for {{ Str::lcfirst(rtrim(App\Services\InfoDot\CompanyJourney::STAGES[$journey['stage']], '.')) }}.</p>
                <ul>
                    @foreach ($forYou as $template)
                        <x-template-start :template="$template" />
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($recent !== [])
            <section class="starts" aria-labelledby="recent-title">
                <h2 id="recent-title">Recently used</h2>
                <p>The templates you last started from. Each makes a new workbook; the template stays as it is.</p>
                <ul>
                    @foreach ($recent as $use)
                        @if ($use['blueprint'])
                            <x-template-start :template="$use['blueprint']" />
                        @else
                            <li>
                                <button type="submit" name="source" value="{{ $use['workbook']->id }}" formaction="{{ route('spreadsheets.from-team-template') }}" formnovalidate>
                                    <b>{{ $use['workbook']->name }}</b>
                                    <span>{{ $use['workbook']->team?->name }}'s template</span>
                                </button>
                            </li>
                        @endif
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="starts" aria-labelledby="idea-title">
            <h2 id="idea-title">Start from an idea</h2>
            <p>Say what it is for, such as a weekly fuel log for six trucks.</p>
            <div class="start-line">
                <label class="sr" for="idea">What the spreadsheet is for</label>
                <input id="idea" name="idea" @error('idea') aria-invalid="true" aria-describedby="error-idea" @enderror maxlength="500" value="{{ old('idea') }}" autocomplete="off">
                <button class="button" type="submit" formaction="{{ route('spreadsheets.from-idea') }}" formnovalidate>Find a start</button>
            </div>
            @error('idea')<p class="error" id="error-idea">{{ $message }}</p>@enderror
            @if ($ideaSaid)
                <p class="start-said">{{ $ideaSaid }}</p>
                @if ($closest === [])
                    <p class="start-said">None of them is close. Start with a name above, or look through the list below.</p>
                @endif
                <ul>
                    @foreach ($closest as $template)
                        <x-template-start :template="$template" />
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="starts" aria-labelledby="file-title">
            <h2 id="file-title">Start from a file</h2>
            <p>An Excel, ODS, CSV or TSV file up to 10 MB. Every sheet comes across, and you will be told about anything that could not.</p>
            <div class="start-line">
                <label class="sr" for="file">The file to start from</label>
                <input id="file" type="file" name="file" @error('file') aria-invalid="true" aria-describedby="error-file" @enderror accept=".csv,.tsv,.xlsx,.xls,.ods">
                <button class="button" type="submit" formaction="{{ route('spreadsheets.from-file') }}" formnovalidate>Import it</button>
            </div>
            @error('file')<p class="error" id="error-file">{{ $message }}</p>@enderror
        </section>

        @if ($ours->isNotEmpty())
            <section class="starts" aria-labelledby="ours-title">
                <h2 id="ours-title">Start from your team's templates</h2>
                <p>A new workbook with everything in the template. The template itself stays as it is.</p>
                <ul>
                    @foreach ($ours as $template)
                        <li>
                            <button type="submit" name="source" value="{{ $template->id }}" formaction="{{ route('spreadsheets.from-team-template') }}" formnovalidate>
                                <b>{{ $template->name }}</b>
                                <span>{{ $template->team?->name }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="starts" aria-labelledby="starts-title">
            <h2 id="starts-title">Or start from a template</h2>
            <p>Working formulas, allowed values and summaries, ready for your figures. Nothing in them is made up.</p>
            <div class="start-line start-find" data-template-find hidden>
                <label class="sr" for="template-find">Find a template</label>
                <input id="template-find" type="search" class="dsr-filter" maxlength="80" autocomplete="off" placeholder="Find a template, such as stock or leave" aria-describedby="template-find-said">
            </div>
            <p class="start-said" id="template-find-said" role="status" aria-live="polite"></p>
            @foreach ($groups as $group => $templates)
                <h3 data-template-group>{{ $group }}</h3>
                <ul data-template-list>
                    @foreach ($templates as $template)
                        <x-template-start :template="$template" sheets />
                    @endforeach
                </ul>
            @endforeach
        </section>
    </form>
    <script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
        (() => {
            // Find a template: narrows the list by words in a template's name, summary, group or sheets. Every word
            // must match. Without scripts the whole list shows, as before.
            const line = document.querySelector('[data-template-find]');
            if (! line) return;
            const input = line.querySelector('input');
            const said = document.getElementById('template-find-said');
            const lists = [...document.querySelectorAll('[data-template-list]')];
            line.hidden = false;
            const run = () => {
                const words = input.value.toLowerCase().split(/\s+/).filter(Boolean);
                let shown = 0;
                lists.forEach((list) => {
                    let inList = 0;
                    list.querySelectorAll('li[data-find]').forEach((item) => {
                        const match = words.every((word) => item.dataset.find.includes(word));
                        item.hidden = ! match;
                        inList += match ? 1 : 0;
                    });
                    list.hidden = inList === 0;
                    list.previousElementSibling.hidden = inList === 0;
                    shown += inList;
                });
                said.textContent = words.length === 0 ? '' : (shown === 0
                    ? `No template matches “${input.value.trim()}”. Try another word, or describe it under Start from an idea.`
                    : `${shown} ${shown === 1 ? 'template matches' : 'templates match'}.`);
            };
            input.addEventListener('input', run);
            // Enter would send the page's form; here it only finds.
            input.addEventListener('keydown', (event) => { if (event.key === 'Enter') event.preventDefault(); });
        })();
    </script>
</x-dot-layout>
