<x-page-layout>
    <x-slot:title>Vom Newsletter abmelden</x-slot:title>

    <section class="container py-9 py-lg-12">
        <div class="row justify-content-center">
            <div class="col-lg-7 col-xl-6">
                <h1 class="display-5 mb-4">Vom Newsletter abmelden</h1>
                <form method="POST" action="{{ route('subscribe.delete.submit', ['token' => $token]) }}">
                    @csrf
                    <button type="submit" class="btn btn-primary">Abmeldung bestätigen</button>
                </form>
            </div>
        </div>
    </section>
</x-page-layout>
