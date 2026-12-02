<?php

namespace App\Modules\POS\Rules;

use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class WholeQuantity implements ValidationRule
{
    public function __construct(private bool $allowZero = false) {}

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $text = (string) $value;
        if ((! is_int($value) && ! is_float($value) && ! is_string($value))
            || ! preg_match('/^(?:0|[1-9][0-9]*)(?:\.0{1,4})?$/D', $text)
            || (! $this->allowZero && BigDecimal::of($text)->isZero())) {
            $fail('pos.validation.whole_quantity')->translate();
        }
    }
}
