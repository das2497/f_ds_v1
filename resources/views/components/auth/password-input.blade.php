@props([
    'id',
    'name' => null,
    'label',
    'autocomplete',
    'placeholder' => null,
    'hint' => null,
])

@php
    $name ??= $id;
    $hasError = $errors->has($name);
    $describedBy = collect([
        $hint ? $id.'-hint' : null,
        $id.'-caps',
        $hasError ? $id.'-error' : null,
    ])->filter()->implode(' ');
@endphp

<div {{ $attributes->merge(['class' => 'auth-field']) }}>
    <label for="{{ $id }}" class="form-label">{{ $label }}</label>
    <div class="auth-password @if ($hasError) is-invalid @endif">
        <input id="{{ $id }}" type="password" name="{{ $name }}"
               class="form-control @if ($hasError) is-invalid @endif"
               placeholder="{{ $placeholder }}"
               autocomplete="{{ $autocomplete }}"
               autocapitalize="none" spellcheck="false"
               required
               aria-describedby="{{ $describedBy }}"
               @if ($hasError) aria-invalid="true" @endif
               data-password-input>
        <button type="button" class="auth-password__toggle"
                aria-controls="{{ $id }}" aria-pressed="false"
                aria-label="Show password" data-password-toggle>
            <i class="bi bi-eye" aria-hidden="true"></i>
        </button>
    </div>
    @if ($hint)
        <div id="{{ $id }}-hint" class="auth-hint">{{ $hint }}</div>
    @endif
    <div id="{{ $id }}-caps" class="auth-hint auth-hint--warning" aria-live="polite" data-caps-warning hidden>
        <i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Caps Lock is on
    </div>
    @error($name)
        <div id="{{ $id }}-error" class="auth-error"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> {{ $message }}</div>
    @enderror
</div>
