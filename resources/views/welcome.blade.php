@php
    // Public sign-up here is closed: an account starts on InfoDot, and this app makes its side at the first sign-in.
    $open = \Laravel\Fortify\Features::enabled(\Laravel\Fortify\Features::registration());
    $join = \App\Support\CentralSignIn::register($open ? route('register') : config('ecosystem.signup_url'));
    $signIn = \App\Support\CentralSignIn::login();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth dot-roboto">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Dot.Sheet: spreadsheets your whole company can work in</title>
        <meta name="description" content="Spreadsheets with formulas, charts, pivot tables and comments, a history of every change, and control over who can see and edit each workbook.">
        <meta property="og:type" content="website">
        <meta property="og:site_name" content="Dot.Sheet">
        <meta property="og:title" content="Dot.Sheet: spreadsheets your whole company can work in">
        <meta property="og:description" content="Spreadsheets with formulas, charts, pivot tables and comments, a history of every change, and control over who can see and edit each workbook.">
        <meta property="og:url" content="{{ url('/') }}">
        @include('partials.share-image')

        <!-- Favicon -->
        <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicon-32x32.png') }}">
        <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('favicon-16x16.png') }}">
        <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('apple-touch-icon.png') }}">

        <link rel="preload" href="/dot-ui/fonts/roboto/roboto-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
        <link rel="stylesheet" href="/dot-ui/css/dot-roboto.min.css">
        <link rel="stylesheet" href="/dot-ui/css/dot-type.min.css">

        @vite(['resources/css/app.css', 'resources/js/app.js'])

        <!-- Livewire (bundles and starts Alpine.js, used by the nav below) -->
        @livewireStyles

        <style>
            :root {
                --ink: #12231f;
                --ink-soft: #1c332c;
                --gold: #e3ab1f;
                --gold-soft: #f1c657;
                --green: #2f9e46;
                --green-soft: #4fbb63;
                --paper: #faf7ec;
                --paper-soft: #f1ecdb;
                --slate: #4c5f58;
                --cream: #ece5cf;
                --line: rgba(18, 35, 31, 0.13);
                --line-dark: rgba(250, 247, 236, 0.16);
                --font-display: var(--dot-font-sans);
                --font-body: var(--dot-font-sans);
                --font-mono: var(--dot-font-mono);
                --ease-out: cubic-bezier(0.23, 1, 0.32, 1);
            }
            html { background: var(--paper); }
            body { font-family: var(--font-body); background: var(--paper); color: var(--ink); }
            .font-display { font-family: var(--font-display); }
            .font-mono { font-family: var(--font-mono); }

            .press { transition: transform 160ms var(--ease-out); }
            .press:active { transform: scale(0.97); }

            @media (prefers-reduced-motion: no-preference) {
                .reveal {
                    opacity: 0;
                    transform: translateY(14px);
                    transition: opacity 600ms var(--ease-out), transform 600ms var(--ease-out);
                }
                .reveal.is-visible { opacity: 1; transform: translateY(0); }
            }
            @media (prefers-reduced-motion: reduce) {
                .reveal { opacity: 1; transform: none; }
            }

            @media (hover: hover) and (pointer: fine) {
                .row-hover:hover { background: rgba(18, 35, 31, 0.035); }
                .link-underline { background-size: 0% 1px; }
                .link-underline:hover { background-size: 100% 1px; }
            }
            .link-underline {
                background-image: linear-gradient(currentColor, currentColor);
                background-position: 0 100%;
                background-origin: content-box;
                background-clip: content-box;
                background-repeat: no-repeat;
                transition: background-size 220ms var(--ease-out);
            }

            .nav-top a, .nav-top button { color: var(--paper); }
            .nav-top a.press { color: #1c1204; }
            .nav-top .nav-cream { color: rgba(250, 247, 236, 0.82); }
            .nav-scrolled a, .nav-scrolled button { color: var(--ink); }
            .nav-scrolled .nav-cream { color: var(--slate); }
            /* Scrolled bar: the paper tint at 95%, so page content shows faintly through the blur but never
               competes with the ink-coloured links. (The old `bg-[var(--paper)]/95` utility emitted nothing in
               Tailwind 3 and the bar was see-through.) The top state stays transparent over the dark hero. */
            .nav-scrolled { background-color: color-mix(in srgb, var(--paper) 95%, transparent); }
            /* Mobile menu panel is always solid paper, so its links need ink-family text in BOTH header states.
               `.nav-top a` (paper) would otherwise win and render paper-on-paper until hovered; this selector is
               more specific than both `.nav-top a` and `.nav-scrolled a`. */
            .nav-top .mobile-menu a, .nav-scrolled .mobile-menu a { color: var(--slate); }
            .nav-top .mobile-menu a:hover, .nav-scrolled .mobile-menu a:hover,
            .nav-top .mobile-menu a:focus-visible, .nav-scrolled .mobile-menu a:focus-visible { color: var(--ink); }
        </style>
    </head>
    <body class="antialiased">

        <!-- Nav -->
        <header
            x-data="{ scrolled: false, mobileMenuOpen: false }"
            @scroll.window="scrolled = window.pageYOffset > 24"
            :class="scrolled ? 'backdrop-blur-md border-b border-[var(--line)] nav-scrolled' : 'border-b border-transparent nav-top'"
            class="fixed top-0 left-0 right-0 z-50 transition-colors duration-300"
        >
            <nav class="max-w-[1400px] mx-auto px-5 sm:px-8 py-3 flex items-center justify-between">
                <a href="/" class="flex items-center gap-2.5 press">
                    <img src="{{ asset('dot_sheet.png') }}" alt="Dot.Sheet" class="h-16 sm:h-20 w-auto">
                </a>

                <div class="hidden md:flex items-center gap-8 font-mono text-[13px] tracking-wide uppercase nav-cream">
                    <a href="#capabilities" class="link-underline inline-flex items-center py-3">Product</a>
                    <a href="#features" class="link-underline inline-flex items-center py-3">Features</a>
                </div>

                @if (Route::has('login'))
                    <div class="flex items-center gap-3">
                        @auth
                            <a href="{{ url('/dashboard') }}" class="press flex items-center gap-2 min-h-[44px] px-5 py-2.5 bg-[var(--gold)] hover:bg-[var(--gold-soft)] text-[#1c1204] text-sm font-display font-semibold rounded-lg transition-colors">
                                Dashboard
                            </a>
                        @else
                            <a href="{{ $signIn }}" class="hidden sm:inline-flex items-center justify-center min-h-[44px] min-w-[44px] text-sm font-medium nav-cream transition-colors">
                                Sign in
                            </a>
                            <a href="{{ $join }}" class="press inline-flex items-center min-h-[44px] px-5 py-2.5 bg-[var(--gold)] hover:bg-[var(--gold-soft)] text-[#1c1204] text-sm font-display font-semibold rounded-lg transition-colors">
                                Create account
                            </a>
                        @endauth

                        <button @click="mobileMenuOpen = !mobileMenuOpen" class="md:hidden press inline-flex items-center justify-center min-h-[44px] min-w-[44px] -mr-2" aria-label="Toggle menu">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path x-show="!mobileMenuOpen" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4 7h16M4 12h16M4 17h16"></path>
                                <path x-show="mobileMenuOpen" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M6 18L18 6M6 6l12 12"></path>
                            </svg>
                        </button>
                    </div>
                @endif
            </nav>

            <div x-show="mobileMenuOpen"
                 x-transition:enter="transition ease-out duration-150"
                 x-transition:enter-start="opacity-0"
                 x-transition:enter-end="opacity-100"
                 x-transition:leave="transition ease-in duration-100"
                 x-transition:leave-start="opacity-100"
                 x-transition:leave-end="opacity-0"
                 class="mobile-menu md:hidden border-t border-[var(--line)] bg-[var(--paper)]"
                 style="display: none;">
                <div class="flex flex-col px-5 py-4 gap-1 font-mono text-sm uppercase tracking-wide">
                    <a href="#capabilities" class="px-3 py-2.5">Product</a>
                    <a href="#features" class="px-3 py-2.5">Features</a>
                    @guest
                        <a href="{{ $signIn }}" class="px-3 py-2.5">Sign in</a>
                    @endguest
                </div>
            </div>
        </header>

        <!-- Hero -->
        <section class="relative min-h-[100dvh] flex items-end overflow-hidden">
            <!-- Photo: laptop computer on glass-top table, by Carlos Muza (@kmuza), unsplash.com/photos/hpjSkU2UYSU -->
            <div class="absolute inset-0 bg-cover bg-center" style="background-image: url('https://images.unsplash.com/photo-1460925895917-afdab827c52f?q=80&w=2400&auto=format&fit=crop');"></div>
            <div class="absolute inset-0" style="background: linear-gradient(180deg, rgba(18,35,31,0.58) 0%, rgba(18,35,31,0.76) 45%, #12231f 92%);"></div>
            <div class="absolute inset-0" style="background: linear-gradient(90deg, #12231f 0%, rgba(18,35,31,0.55) 38%, transparent 68%);"></div>

            <!-- Signature element — line-art grid + active cell + calculator mark + arrow, echoing the real logo's circle/math-symbols and green chevron -->
            <svg class="hidden lg:block absolute right-[6%] bottom-[8%] h-[68%] w-auto opacity-[0.16] pointer-events-none" viewBox="0 0 220 320" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                <path d="M20 20H190M20 90H190M20 160H190M20 230H190M20 300H190" stroke="#faf7ec" stroke-width="1.5"/>
                <path d="M20 20V300M75 20V300M130 20V300M190 20V300" stroke="#faf7ec" stroke-width="1.5"/>
                <rect x="75" y="90" width="55" height="70" stroke="#faf7ec" stroke-width="3"/>
                <rect x="72" y="87" width="6" height="6" fill="#faf7ec"/>
                <rect x="127" y="87" width="6" height="6" fill="#faf7ec"/>
                <rect x="72" y="157" width="6" height="6" fill="#faf7ec"/>
                <rect x="127" y="157" width="6" height="6" fill="#faf7ec"/>
                <circle cx="190" cy="20" r="16" stroke="#faf7ec" stroke-width="3"/>
                <path d="M184 20H196M190 14V26" stroke="#faf7ec" stroke-width="2"/>
                <path d="M20 245L38 262L20 279" stroke="#faf7ec" stroke-width="3"/>
            </svg>

            <div class="relative z-10 max-w-[1400px] mx-auto px-5 sm:px-8 pt-32 pb-16 sm:pb-20 w-full">
                <div class="max-w-2xl reveal" data-reveal>
                    <p class="font-mono text-xs tracking-[0.18em] uppercase text-[var(--gold-soft)] mb-6">
                        Collaborative spreadsheets
                    </p>

                    <h1 class="font-display font-bold text-4xl sm:text-5xl lg:text-6xl leading-[1.05] sm:leading-none tracking-tight text-[var(--paper)] mb-6">
                        Row by row.<br>Together.
                    </h1>

                    <p class="text-lg text-[rgba(250,247,236,0.82)] leading-relaxed max-w-xl mb-10">
                        Dot.Sheet is a spreadsheet your whole company can work in: formulas, charts, pivot tables and comments, with a history you can go back to and control over who can see and edit each workbook.
                    </p>

                    @guest
                        <div class="flex flex-wrap items-center gap-4">
                            <a href="{{ $join }}" class="press px-7 py-3.5 bg-[var(--gold)] hover:bg-[var(--gold-soft)] text-[#1c1204] font-display font-semibold rounded-lg transition-colors">
                                Create account
                            </a>
                            <a href="#features" class="press flex items-center gap-2 px-7 py-3.5 text-[var(--paper)] font-medium rounded-lg border border-[var(--line-dark)] hover:border-[rgba(250,247,236,0.4)] transition-colors">
                                See what's on the grid
                            </a>
                        </div>
                        @unless($open)<p class="mt-4 text-sm text-[rgba(250,247,236,0.82)]">Accounts are made on InfoDot. @if (\App\Support\CentralSignIn::active())Sign in or create one there and you come straight back.@else Dot.Sheet opens from there.@endif</p>@endunless
                    @endguest
                </div>
            </div>

            <!-- Live data strip — instrumentation-styled, not a fabricated metric -->
            <div class="relative z-10 w-full border-t border-[var(--line-dark)] bg-[#12231f]/60 backdrop-blur-sm">
                <div class="max-w-[1400px] mx-auto px-5 sm:px-8 py-4 flex flex-wrap gap-x-8 gap-y-2 font-mono text-[11px] tracking-[0.14em] uppercase text-[rgba(250,247,236,0.75)]">
                    <span>Formulas</span>
                    <span class="text-[var(--gold-soft)]">·</span>
                    <span>Charts and pivot tables</span>
                    <span class="text-[var(--gold-soft)]">·</span>
                    <span>Shared workbooks</span>
                    <span class="text-[var(--gold-soft)]">·</span>
                    <span>Version history</span>
                </div>
            </div>
        </section>

        <!-- Features -->
        <section id="features" class="py-24 sm:py-28 px-5 sm:px-8 bg-[var(--paper)]">
            <div class="max-w-[1400px] mx-auto">
                <div class="max-w-xl mb-16 reveal" data-reveal>
                    <p class="font-mono text-xs tracking-[0.18em] uppercase text-[var(--green)] mb-4">What it does</p>
                    <h2 class="font-display font-semibold text-3xl sm:text-4xl text-[var(--ink)] leading-tight sm:leading-10">
                        Everything a spreadsheet needs, ready for a team
                    </h2>
                </div>

                <div class="grid md:grid-cols-2 border-t border-[var(--line)]">
                    @php
                        $features = [
                            ['tag' => 'Work', 'title' => 'A full spreadsheet', 'body' => 'Formulas, formatting, sorting, filters, charts and pivot tables, in a grid that stays quick on large sheets.'],
                            ['tag' => 'Formulas', 'title' => 'One answer for everyone', 'body' => 'Formulas are worked out in one place, so everyone in the workbook sees the same result.'],
                            ['tag' => 'Together', 'title' => 'See who else is in the sheet', 'body' => 'People with the workbook open are shown, and their changes arrive within a few seconds, without a reload. If two people change the same cell, the second is told instead of overwriting.'],
                            ['tag' => 'History', 'title' => 'Comments and version history', 'body' => 'Comment on a cell and mention a colleague. Keep versions of the workbook as you go, and go back to any of them.'],
                            ['tag' => 'Import and export', 'title' => 'Excel and CSV, in and out', 'body' => 'Bring in an Excel or CSV file and carry on working. Export or print when you need to send it on.'],
                            ['tag' => 'Help', 'title' => 'Help with formulas and data', 'body' => 'Broken formulas are explained and a fix is offered, and data checks find gaps, stray spaces, mixed spellings and figures far from the rest. Writing formulas from plain words and asking questions about a sheet need AI, which a business switches on.'],
                        ];
                    @endphp
                    @foreach ($features as $i => $f)
                        <div class="row-hover border-b border-[var(--line)] {{ $i % 2 === 0 ? 'md:border-r' : '' }} px-1 py-8 sm:py-10 transition-colors reveal" data-reveal>
                            <p class="font-mono text-[11px] tracking-[0.14em] uppercase text-[var(--green)] mb-3">{{ $f['tag'] }}</p>
                            <h3 class="font-display font-semibold text-xl text-[var(--ink)] mb-2.5">{{ $f['title'] }}</h3>
                            <p class="text-[var(--slate)] leading-relaxed max-w-md">{{ $f['body'] }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <!-- Capabilities -->
        <section id="capabilities" class="py-24 sm:py-28 px-5 sm:px-8 bg-[var(--paper-soft)] border-y border-[var(--line)]">
            <div class="max-w-[1400px] mx-auto">
                <div class="grid lg:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)] gap-12 lg:gap-20">
                    <div class="reveal" data-reveal>
                        <p class="font-mono text-xs tracking-[0.18em] uppercase text-[var(--green)] mb-4">Built for shared sheets</p>
                        <h2 class="font-display font-semibold text-3xl sm:text-4xl text-[var(--ink)] leading-tight sm:leading-10 mb-5">
                            Owned by one person, shared with as many as it takes
                        </h2>
                        <p class="text-[var(--slate)] leading-relaxed max-w-sm">
                            A workbook always has an owner. Sharing and public links are added on top, never in its place.
                        </p>
                    </div>

                    <div class="grid sm:grid-cols-2 gap-x-10">
                        @php
                            $capabilities = [
                                ['title' => 'Four levels of access', 'body' => 'View, comment, edit or manage. You choose the level for each person you share with.'],
                                ['title' => 'Yours, or your company\'s', 'body' => 'A workbook belongs to you, or to your company if you put it there. A company\'s workbooks stay with the company when people join or leave.'],
                                ['title' => 'Public read-only links', 'body' => 'Publish part of a sheet for anyone with the link to read. No account is needed to view it.'],
                                ['title' => 'Protected cells', 'body' => 'Lock the cells and sheets that must not change, so a shared workbook stays correct.'],
                                ['title' => 'Rules that act for you', 'body' => 'A rule can watch a column and act when a value crosses a limit, with every run kept on record.'],
                                ['title' => 'One sign-in, one ecosystem', 'body' => 'You sign in with your InfoDot account. Dot.Sheet keeps no password of its own for you.'],
                            ];
                        @endphp
                        @foreach ($capabilities as $c)
                            <div class="py-6 border-t border-[var(--line)] reveal" data-reveal>
                                <h3 class="font-display font-medium text-base text-[var(--ink)] mb-1.5">{{ $c['title'] }}</h3>
                                <p class="text-sm text-[var(--slate)] leading-relaxed">{{ $c['body'] }}</p>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>

        <!-- CTA -->
        <section class="relative py-28 sm:py-36 px-5 sm:px-8 overflow-hidden">
            <!-- Photo: person gesturing during meeting with laptop, by Headway (@headwayio), unsplash.com/photos/5QgIuuBxKwM -->
            <div class="absolute inset-0 bg-cover bg-center" style="background-image: url('https://images.unsplash.com/photo-1517245386807-bb43f82c33c4?q=80&w=2400&auto=format&fit=crop');"></div>
            <div class="absolute inset-0" style="background: linear-gradient(180deg, #12231f 0%, rgba(18,35,31,0.82) 50%, #12231f 100%);"></div>

            <div class="relative z-10 max-w-2xl mx-auto text-center reveal" data-reveal>
                <h2 class="font-display font-semibold text-3xl sm:text-4xl text-[var(--paper)] leading-tight sm:leading-10 mb-5">
                    Open a workbook and bring your team.
                </h2>
                <p class="text-[rgba(250,247,236,0.82)] leading-relaxed mb-10 max-w-lg mx-auto">
                    Formulas, comments and version history are ready. Bring your data and share it with the people who need it.
                </p>

                @guest
                    <div class="flex flex-wrap justify-center gap-4">
                        <a href="{{ $join }}" class="press px-8 py-3.5 bg-[var(--gold)] hover:bg-[var(--gold-soft)] text-[#1c1204] font-display font-semibold rounded-lg transition-colors">
                            Create account
                        </a>
                        <a href="{{ $signIn }}" class="press px-8 py-3.5 text-[var(--paper)] font-medium rounded-lg border border-[var(--line-dark)] hover:border-[rgba(250,247,236,0.4)] transition-colors">
                            Sign in
                        </a>
                    </div>
                @endguest
            </div>
        </section>

        <!-- Footer -->
        <footer class="py-14 px-5 sm:px-8 border-t border-[var(--line)] bg-[var(--paper)]">
            <div class="max-w-[1400px] mx-auto flex flex-col sm:flex-row items-center justify-between gap-6">
                <a href="/" class="flex items-center gap-2.5 min-w-[44px]">
                    <img src="{{ asset('dot_sheet.png') }}" alt="Dot.Sheet" class="h-11 w-auto opacity-90">
                </a>
                <div class="flex items-center gap-6 font-mono text-xs tracking-wide uppercase text-[var(--slate)]">
                    <a href="{{ route('policy.show') }}" class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] hover:text-[var(--ink)] transition-colors">Privacy</a>
                    <a href="{{ route('cookies') }}" class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] hover:text-[var(--ink)] transition-colors">Cookies</a>
                    <a href="{{ route('terms.show') }}" class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] hover:text-[var(--ink)] transition-colors">Terms</a>
                </div>
                <p class="font-mono text-xs tracking-wide text-[var(--slate)]">
                    &copy; {{ date('Y') }} Dot.Sheet. Collaborative spreadsheets for the Dot ecosystem.
                </p>
            </div>
        </footer>

        <script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
            if (window.matchMedia('(prefers-reduced-motion: no-preference)').matches && 'IntersectionObserver' in window) {
                const io = new IntersectionObserver((entries) => {
                    entries.forEach((entry) => {
                        if (entry.isIntersecting) {
                            entry.target.classList.add('is-visible');
                            io.unobserve(entry.target);
                        }
                    });
                }, { threshold: 0.15, rootMargin: '0px 0px -40px 0px' });
                document.querySelectorAll('[data-reveal]').forEach((el) => io.observe(el));
            } else {
                document.querySelectorAll('[data-reveal]').forEach((el) => el.classList.add('is-visible'));
            }
        </script>

        @livewireScripts
    </body>
</html>
