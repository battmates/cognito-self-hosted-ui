export function passwordChecks(value, rules) {
    return {
        minimum_length: Array.from(value).length >= rules.minimum_length,
        uppercase: /[A-Z]/.test(value),
        lowercase: /[a-z]/.test(value),
        numbers: /[0-9]/.test(value),
        // Keep the ASCII punctuation ranges in sync with CognitoPasswordRules.
        symbols: /[\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E]/.test(value),
        no_edge_whitespace: value === value.trim(),
    };
}
