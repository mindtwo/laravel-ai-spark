<?php

namespace mindtwo\LaravelAiSpark\Support;

class RetryAfter
{
    public static function seconds(string $value): ?int
    {
        $value = trim($value);

        if (ctype_digit($value)) {
            return (int) $value;
        }

        if ($value === '') {
            return null;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : max(0, $timestamp - time());
    }
}
