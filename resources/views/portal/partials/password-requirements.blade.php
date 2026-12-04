<div data-password-checklist @if($hideUntilInvalid ?? false) hidden @endif>
    <ul class="password-requirements" data-password-requirements aria-label="New password requirements">
        @foreach (['minimum_length' => 'At least '.$passwordRequirements['minimum_length'].' characters', 'uppercase' => 'An uppercase letter', 'lowercase' => 'A lowercase letter', 'numbers' => 'A number', 'symbols' => 'A symbol'] as $key => $label)
            @if ($passwordRequirements[$key])
                <li data-requirement="{{ $key }}"><span aria-hidden="true">○</span><span>{{ $label }}</span></li>
            @endif
        @endforeach
    </ul>
</div>
