<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The phone number isn't used by another account. Archived accounts still own
 * their number (so their history stays attached), and say so: the fix is to
 * restore that account rather than register a new one.
 */
class PhoneAvailable implements ValidationRule
{
    public function __construct(private readonly ?string $ignoreUserId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $owner = User::withTrashed()
            ->where('phone_number', $value)
            ->when($this->ignoreUserId, fn ($q) => $q->where('id', '!=', $this->ignoreUserId))
            ->first();

        if (! $owner) {
            return;
        }

        $fail($owner->trashed()
            ? 'This phone number belongs to an archived account. Ask an administrator to restore it.'
            : 'This phone number is already registered.');
    }
}
