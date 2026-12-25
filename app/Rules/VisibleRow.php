<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** The id is of a row this user may see (the model's own scopes: their office, their companies). «exists:» asks the table, so it says yes to another office's. */
class VisibleRow implements ValidationRule
{
    /** @param class-string<\Illuminate\Database\Eloquent\Model> $model */
    public function __construct(private string $model) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! $this->model::whereKey($value)->exists()) {
            $fail('validation.exists')->translate();
        }
    }
}
