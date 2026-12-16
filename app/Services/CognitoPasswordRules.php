<?php

namespace App\Services;

final class CognitoPasswordRules
{
    public static function forPolicy(array $policy): array
    {
        $rules = ['required', 'string', 'max:256', 'min:'.$policy['minimum_length'], 'not_regex:/\A\s|\s\z/u'];
        $patterns = [
            'uppercase' => '/[A-Z]/',
            'lowercase' => '/[a-z]/',
            'numbers' => '/[0-9]/',
            // Cognito's 32 ASCII punctuation characters. Allow Unicode elsewhere.
            'symbols' => '/[\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E]/',
        ];
        foreach ($patterns as $key => $pattern) {
            if ($policy[$key]) {
                $rules[] = 'regex:'.$pattern;
            }
        }

        return $rules;
    }
}
