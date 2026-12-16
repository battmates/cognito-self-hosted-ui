<div data-password-checklist @if($hideUntilInvalid ?? false) hidden @endif>
    <ul class="password-requirements" data-password-requirements aria-label="New password requirements">
        @foreach (['minimum_length' => 'At least '.$passwordRequirements['minimum_length'].' characters', 'uppercase' => 'An uppercase letter', 'lowercase' => 'A lowercase letter', 'numbers' => 'A number', 'symbols' => 'A symbol such as !, @ or #', 'no_edge_whitespace' => 'No whitespace at the start or end'] as $key => $label)
            @if ($passwordRequirements[$key] ?? false)
                <li data-requirement="{{ $key }}"><span aria-hidden="true">○</span><span>{{ $label }}</span></li>
            @endif
        @endforeach
    </ul>
</div>
