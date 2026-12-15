<?php

namespace App\Http\Requests;

use App\Enums\PlanType;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePublicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth('api')->check();
    }

    protected function prepareForValidation(): void
    {
        /** @var User|null $user */
        $user = auth('api')->user();

        if ($this->filled('network_type')) {
            $rawNet = strtolower(str_replace(['_', '-'], '', (string) $this->input('network_type')));
            if (str_contains($rawNet, 'neuro')) {
                $this->merge(['network_type' => 'neuroscience']);
            } elseif (str_contains($rawNet, 'psych')) {
                $this->merge(['network_type' => 'psychology']);
            }
        }

        if ($this->filled('publication_type')) {
            $this->merge([
                'publication_type' => Publication::normalizePublicationTypeInput((string) $this->input('publication_type')),
            ]);
        } elseif ($user && $user->hasActiveSubscription(PlanType::INDUSTRY)) {
            // Backward-compatible default when legacy Industry Pro API callers omit publication_type
            $this->merge(['publication_type' => Publication::TYPE_PROFESSIONAL]);
        }

        if ($this->has('publication_focus') || $this->has('publication_focuses')) {
            $rawFocus = $this->has('publication_focuses')
                ? $this->input('publication_focuses')
                : $this->input('publication_focus');
            $this->merge([
                'publication_focus' => Publication::encodeFocusStorage($rawFocus),
            ]);
        }

        if ($this->has('website_url')) {
            $rawUrl = trim((string) $this->input('website_url', ''));
            if ($rawUrl === '') {
                $this->merge(['website_url' => null]);
            } elseif (preg_match('/^www\./i', $rawUrl)) {
                $this->merge(['website_url' => 'https://'.$rawUrl]);
            } else {
                $this->merge(['website_url' => $rawUrl]);
            }
        }

        if ($this->filled('status')) {
            $this->merge([
                'status' => Publication::normalizeStatusInput((string) $this->input('status')),
            ]);
        }
    }

    public function rules(): array
    {
        /** @var User|null $user */
        $user = auth('api')->user();
        $isIndustry = $user && $user->hasActiveSubscription(PlanType::INDUSTRY);

        return [
            'network_type' => ['required', 'string', 'in:psychology,neuroscience'],
            'publication_type' => $isIndustry
                ? ['nullable', 'string', Rule::in(Publication::ALLOWED_PUBLICATION_TYPES)]
                : ['required', 'string', Rule::in(Publication::ALLOWED_PUBLICATION_TYPES)],
            'publication_focus' => ['nullable', 'string', 'max:4000'],
            'title' => ['required', 'string', 'max:255'],
            'abstract' => ['required', 'string', 'max:5000'],
            'authors' => ['nullable'],
            'website_url' => ['nullable', 'string', 'url', 'max:1000'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:20480'],
            'information_confirmed' => ['required', 'accepted'],
            'status' => ['nullable', 'string', Rule::in(Publication::ALLOWED_STATUSES)],
        ];
    }

    public function messages(): array
    {
        return [
            'publication_type.in' => 'Please select a valid publication category.',
            'publication_type.required' => 'Please select a publication category.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            /** @var User|null $user */
            $user = auth('api')->user();

            if (! $user) {
                $validator->errors()->add('subscription', 'Authentication required.');

                return;
            }

            $hasIndustryPlan = $user->hasActiveSubscription(PlanType::INDUSTRY);
            $hasPremiumPlan = $user->hasActiveSubscription(PlanType::PREMIUM);

            if (! $hasIndustryPlan && ! $hasPremiumPlan) {
                $validator->errors()->add('subscription', 'You must have an active Industry Pro or Premium subscription plan to submit a publication.');

                return;
            }

            $pubType = $this->input('publication_type');

            if ($pubType === 'professional') {
                if (! $hasIndustryPlan) {
                    $validator->errors()->add('publication_type', 'The professional publications category is reserved exclusively for Industry Pro subscribers.');
                } elseif (! $user->industry) {
                    $validator->errors()->add('industry', 'Your account is not associated with any company profile. Please create a company profile first.');
                }
            } else {
                // Category is 'university', 'freelance', or 'other'
                if (! $hasPremiumPlan && ! $hasIndustryPlan) {
                    $validator->errors()->add('publication_type', 'You must have an active subscription to post in this category.');
                }
            }
        });
    }
}
