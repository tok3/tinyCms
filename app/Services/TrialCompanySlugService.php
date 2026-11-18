<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Contract;
use Cviebrock\EloquentSluggable\Services\SlugService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TrialCompanySlugService
{
    public function canOffer(Company $company): bool
    {
        return $this->hasTrialSlug($company)
            && $company->source === 'wcag_tool' && $company->converted_at === null
            && ! $company->contracts()->withTrashed()->exists();
    }

    /** Capture consent against an owned company before any checkout side effects. */
    public function requestedChange(Request $request): ?array
    {
        if (! $request->boolean('rename_trial_slug')) {
            return null;
        }

        $request->validate(['company.name' => ['required', 'string', 'max:255']]);
        $companies = $request->user()?->companies();
        $company = $companies?->when($request->input('company_id'), fn ($query, $id) => $query->whereKey($id))->first();

        if (! $company || ! $this->canOffer($company)
            || preg_match('/^trial-\d+(?:-\d+)?$/i', trim($request->input('company.name')))) {
            throw ValidationException::withMessages([
                'rename_trial_slug' => 'Die Webadresse kann nur beim ersten Vertragsabschluss einer Trial-Firma mit neuem Firmennamen angepasst werden.',
            ]);
        }

        return ['company_id' => $company->id, 'old_slug' => $company->slug];
    }

    /** Called in the same transaction as contract creation; replays cannot rename twice. */
    public function apply(Contract $contract): void
    {
        $consent = data_get($contract->data, 'trial_slug_rename');
        if (! is_array($consent) || isset($consent['new_slug'])
            || (int) ($consent['company_id'] ?? 0) !== (int) $contract->contractable_id
            || $contract->contractable_type !== Company::class) {
            return;
        }

        $company = Company::whereKey($contract->contractable_id)->lockForUpdate()->first();
        if (! $company || ! $this->hasTrialSlug($company)
            || $company->slug !== ($consent['old_slug'] ?? null)
            || $company->source !== 'wcag_tool' || $company->converted_at !== null
            || $company->contracts()->withTrashed()->whereKeyNot($contract->id)->exists()
            || trim((string) $company->name) === ''
            || preg_match('/^trial-\d+(?:-\d+)?$/i', trim($company->name))) {
            return;
        }

        // Use the installed slugger's existing collision/suffix rules, scoped to this conversion.
        $company->slug = SlugService::createSlug($company, 'slug', $company->name, ['maxLength' => 255]);
        if ($this->hasTrialSlug($company) || $company->slug === '') {
            return;
        }
        $company->saveQuietly();

        $data = $contract->data;
        $data['trial_slug_rename'] = array_merge($consent, [
            'new_slug' => $company->slug,
            'changed_at' => now()->toIso8601String(),
        ]);
        $contract->data = $data;
        $contract->saveQuietly();
    }

    private function hasTrialSlug(Company $company): bool
    {
        return (bool) preg_match('/^trial-\d+(?:-\d+)?$/', (string) $company->slug);
    }
}
