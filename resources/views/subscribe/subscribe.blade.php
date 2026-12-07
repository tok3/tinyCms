<x-page-layout>
    <x-slot:title>Newsletter</x-slot:title>

    <section class="container py-9 py-lg-12">
        <div class="row justify-content-center">
            <div class="col-lg-7 col-xl-6">
                <h1 class="display-5 mb-4">Newsletter</h1>

                @if (session('info'))
                    <div class="alert alert-info" role="status">
                        Falls deine E-Mail-Adresse noch offen ist, erhältst du einen Bestätigungslink. Schau bei Bedarf auch im Spam-Ordner nach.
                    </div>
                @elseif (session('success'))
                    <div class="alert alert-success" role="status">Deine Anmeldung ist bestätigt.</div>
                @elseif (session('unsubscribe_success'))
                    <div class="alert alert-success" role="status">Du wurdest vom Newsletter abgemeldet.</div>
                @else
                    <p class="lead mb-4">Erhalte Neuigkeiten und Angebote von {{ $company->fullname }} per E-Mail.</p>

                    @if (session('error'))
                        <div class="alert alert-danger" role="alert">{{ session('error') }}</div>
                    @endif

                    @if ($errors->any())
                        <div class="alert alert-danger" role="alert">
                            <ul class="mb-0">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <form method="POST" action="{{ route('subscribe.register', ['company_id' => $company->id]) }}">
                        @csrf
                        <div hidden>
                            <label for="newsletter-website">Website</label>
                            <input type="text" name="website" id="newsletter-website" tabindex="-1" autocomplete="off">
                        </div>

                        <div class="mb-3">
                            <label for="salutation" class="form-label">Anrede (optional)</label>
                            <select class="form-select" id="salutation" name="salutation" autocomplete="honorific-prefix">
                                <option value="">Keine Angabe</option>
                                @foreach (\App\Models\Subscriber::SALUTATIONS as $salutation)
                                    <option value="{{ $salutation }}" @selected(old('salutation') === $salutation)>{{ $salutation }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-sm-6">
                                <label for="first_name" class="form-label">Vorname (optional)</label>
                                <input type="text" class="form-control" id="first_name" name="first_name" autocomplete="given-name" maxlength="100" value="{{ old('first_name') }}">
                            </div>
                            <div class="col-sm-6">
                                <label for="last_name" class="form-label">Nachname (optional)</label>
                                <input type="text" class="form-control" id="last_name" name="last_name" autocomplete="family-name" maxlength="100" value="{{ old('last_name') }}">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="email" class="form-label">E-Mail-Adresse</label>
                            <input type="email" class="form-control" id="email" name="email" autocomplete="email" maxlength="254" value="{{ old('email') }}" required>
                        </div>

                        <div class="form-check mb-4">
                            <input type="checkbox" class="form-check-input" id="privacy" name="privacy" value="1" required @checked(old('privacy'))>
                            <label class="form-check-label" for="privacy">
                                Ich möchte den Newsletter von Aktion Barrierefrei per E-Mail erhalten. Ich kann mich jederzeit abmelden.
                                Hinweise zur Datenverarbeitung findest du in der <a href="{{ url('/privacy') }}">Datenschutzerklärung</a>.
                            </label>
                        </div>
                        <button type="submit" class="btn btn-primary">Abonnieren</button>
                    </form>
                @endif
            </div>
        </div>
    </section>
</x-page-layout>
