<?php

namespace App\Http\Requests;

use App\Enums\PlanType;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePublicationRequest extends FormRequest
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
        return [
            'network_type' => ['sometimes', 'required', 'string', 'in:psychology,neuroscience'],
            'publication_type' => ['sometimes', 'required', 'string', Rule::in(Publication::ALLOWED_PUBLICATION_TYPES)],
            'publication_focus' => ['nullable', 'string', 'max:4000'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'abstract' => ['sometimes', 'required', 'string', 'max:5000'],
            'authors' => ['nullable'],
            'website_url' => ['nullable', 'string', 'url', 'max:1000'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:20480'],
            'status' => ['nullable', 'string', Rule::in(Publication::ALLOWED_STATUSES)],
        ];
    }

    public function messages(): array
    {
        return [
            'publication_type.in' => 'The professional publications category is reserved exclusively for Industry Pro subscribers. You can select university, freelance, or other.',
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

            if ($this->input('publication_type') === Publication::TYPE_PROFESSIONAL && ! $user->hasActiveSubscription(PlanType::INDUSTRY)) {
                $validator->errors()->add('publication_type', 'The professional publications category is reserved exclusively for Industry Pro subscribers.');
            }
        });
    }
}
