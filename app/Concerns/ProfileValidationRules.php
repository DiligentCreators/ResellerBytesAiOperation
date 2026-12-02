<?php

namespace App\Concerns;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

trait ProfileValidationRules
{
    /**
     * Get the validation rules used to validate user profiles.
     *
     * @return array<string, array<int, Unique|ValidationRule|Closure|array<mixed>|string>>
     */
    protected function profileRules(?int $userId = null): array
    {
        return [
            'name' => $this->nameRules(),
            'email' => $this->emailRules($userId),
        ];
    }

    /**
     * Get the validation rules used to validate user names.
     *
     * @return array<int, Unique|ValidationRule|array<mixed>|string>
     */
    protected function nameRules(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * Get the validation rules used to validate user emails.
     *
     * Emails are normalized to lowercase; uniqueness is case-insensitive so
     * "Ada@Example.test" cannot collide with "ada@example.test".
     *
     * @return array<int, Unique|ValidationRule|Closure|array<mixed>|string>
     */
    protected function emailRules(?int $userId = null): array
    {
        return [
            'required',
            'string',
            'email',
            'max:255',
            function (string $attribute, mixed $value, Closure $fail) use ($userId): void {
                if (! is_string($value) || $value === '') {
                    return;
                }

                $normalized = Str::lower(trim($value));

                $query = User::query()->whereRaw('LOWER(email) = ?', [$normalized]);

                if ($userId !== null) {
                    $query->whereKeyNot($userId);
                }

                if ($query->exists()) {
                    $fail(__('validation.unique', ['attribute' => $attribute]));
                }
            },
            // Keep the standard unique rule as a secondary guard for exact matches.
            $userId === null
                ? Rule::unique(User::class)
                : Rule::unique(User::class)->ignore($userId),
        ];
    }
}
