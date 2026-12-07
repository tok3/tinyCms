<x-page-layout>
    <x-slot:title>Newsletter-Anmeldung bestätigen</x-slot:title>

    <section class="container py-9 py-lg-12">
        <div class="row justify-content-center">
            <div class="col-lg-7 col-xl-6">
                <h1 class="display-5 mb-4">Newsletter-Anmeldung bestätigen</h1>
                <form method="POST" action="{{ route('subscribe.confirm.submit', ['company_id' => $subscriber->company_id, 'token' => $token]) }}">
                    @csrf
                    <button type="submit" class="btn btn-primary">Anmeldung bestätigen</button>
                </form>
            </div>
        </div>
    </section>
</x-page-layout>
