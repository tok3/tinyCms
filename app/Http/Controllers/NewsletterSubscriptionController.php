<?php

namespace App\Http\Controllers;

use App\Mail\ConfirmSubscription;
use App\Models\Code;
use App\Models\Company;
use App\Models\QRLog;
use App\Models\Subscriber;
use App\Rules\PermanentEmailAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class NewsletterSubscriptionController extends Controller
{
    public function showForm($company_id, Request $request)
    {
        $company = $this->resolveCompany($company_id);
        $code = Code::where('company_id', $company->id)->where('type', 'newsletter.subscribe')->first();

        if ($code) {
            QRLog::logAccess($company->id, $code->id, $code->type, $request->header('referer'), $_SERVER);
        }

        return view('subscribe.subscribe', compact('company'));
    }

    public function register(Request $request, $company_id)
    {
        $company = $this->resolveCompany($company_id);
        $redirect = redirect()->route('subscribe.show', $company->id);

        if ($request->input('website') !== null && $request->input('website') !== '') {
            return $redirect->with('info', true);
        }

        $data = $request->validate([
            'email' => ['bail', 'required', 'string', 'email', 'max:254', app(PermanentEmailAddress::class)],
            'salutation' => ['nullable', Rule::in(Subscriber::SALUTATIONS)],
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'privacy' => ['accepted'],
        ], [
            'privacy.accepted' => 'Bitte bestätige, dass du den Newsletter von Aktion Barrierefrei per E-Mail erhalten möchtest.',
        ]);

        $subscriber = Subscriber::firstOrCreate([
            'company_id' => $company->id,
            'email' => Str::lower($data['email']),
        ], [
            'salutation' => $data['salutation'] ?? null,
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
            'activation_code' => bin2hex(random_bytes(32)),
            'unsubscribe_token' => bin2hex(random_bytes(32)),
        ]);

        $limitKey = 'newsletter-confirmation:'.$subscriber->id;

        try {
            Cache::lock($limitKey.':send', 60)->get(function () use ($subscriber, $limitKey): void {
                $subscriber = $subscriber->fresh();
                if (! $subscriber || $subscriber->activated_at !== null || RateLimiter::tooManyAttempts($limitKey, 1)) {
                    return;
                }

                Mail::to($subscriber->email)->send(new ConfirmSubscription($subscriber));
                RateLimiter::hit($limitKey, 300);
            });
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return $redirect->withErrors(['email' => 'Die Bestätigungsmail konnte nicht versendet werden. Bitte versuche es erneut.'])
                ->withInput($request->only(['email', 'salutation', 'first_name', 'last_name', 'privacy']));
        }

        return $redirect->with('info', true);
    }

    public function showConfirmation($company_id, string $token)
    {
        $subscriber = $this->pendingConfirmation($company_id, $token)->first();

        if (! $subscriber) {
            return redirect()->route('subscribe.show', $company_id)->with('error', 'Dieser Bestätigungslink ist ungültig oder wurde bereits verwendet.');
        }

        return response()->view('subscribe.confirm', ['subscriber' => $subscriber, 'token' => $token])
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store');
    }

    public function confirm(Request $request, $company_id, string $token)
    {
        $confirmed = $this->pendingConfirmation($company_id, $token)->update([
            'activation_code' => null,
            'activated_at' => now(),
            'activated_ip' => $request->ip(),
        ]);

        return $confirmed
            ? redirect()->route('subscribe.show', $company_id)->with('success', true)
            : redirect()->route('subscribe.show', $company_id)->with('error', 'Dieser Bestätigungslink ist ungültig oder wurde bereits verwendet.');
    }

    public function showUnsubscribe(string $token)
    {
        Subscriber::where('unsubscribe_token', $token)->firstOrFail();

        return response()->view('subscribe.unsubscribe', compact('token'))
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store');
    }

    public function unsubscribe(string $token)
    {
        $subscriber = Subscriber::where('unsubscribe_token', $token)->firstOrFail();
        $subscriber->delete();

        return redirect()->route('subscribe.show', $subscriber->company_id)->with('unsubscribe_success', true);
    }

    private function pendingConfirmation($companyId, string $token)
    {
        return Subscriber::where('company_id', $companyId)
            ->where('activation_code', $token)
            ->whereNull('activated_at');
    }

    private function resolveCompany($identifier): Company
    {
        $company = is_numeric($identifier)
            ? Company::findOrFail($identifier)
            : Company::where('slug', $identifier)->firstOrFail();

        abort_unless($company->slug === 'camindu-gmbh' || Code::where([
            'company_id' => $company->id,
            'type' => 'newsletter.subscribe',
        ])->exists(), 404);

        return $company;
    }
}
