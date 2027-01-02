<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Services\Notifications\NotificationPreferences;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateNotificationPreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'preferences' => ['required', 'array', 'min:1', 'max:100'],
            'preferences.*.category' => ['required', 'string', 'max:50'],
            'preferences.*.channel' => ['required', 'string', 'in:'.implode(',', NotificationPreferences::CHANNELS)],
            'preferences.*.enabled' => ['required', 'boolean'],
        ];
    }

    /**
     * Locked, hidden and unknown categories, and channels a category does not send on,
     * cannot be changed.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $preferences = app(NotificationPreferences::class);

                foreach ($this->input('preferences', []) as $index => $choice) {
                    if (! $preferences->isEditable((string) $choice['category'], (string) $choice['channel'])) {
                        $validator->errors()->add(
                            "preferences.$index",
                            'This notification setting cannot be changed.'
                        );
                    }
                }
            },
        ];
    }
}
