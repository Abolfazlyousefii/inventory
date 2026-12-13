@props(['name', 'label', 'type' => 'text', 'autocomplete' => null, 'value' => null, 'bag' => 'default', 'hint' => null, 'icon' => null, 'id' => null])
@php
    $fieldId = $id ?? $name;
    $messages = $errors->getBag($bag)->get($name);
    $describedBy = trim(($hint ? $fieldId.'-hint ' : '').($messages ? $fieldId.'-error' : ''));
@endphp
<div class="erp-auth-field">
    <label for="{{ $fieldId }}">{{ $label }}</label>
    <div class="erp-auth-input-wrap">
        @if($icon)<x-erp-auth-icon :name="$icon" class="erp-auth-field-icon" />@endif
        <input id="{{ $fieldId }}" name="{{ $name }}" type="{{ $type }}" dir="ltr"
            @if($type !== 'password' && $value !== null) value="{{ $value }}" @endif
            @if($autocomplete) autocomplete="{{ $autocomplete }}" @endif
            @if($messages) aria-invalid="true" @endif
            @if($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
            {{ $attributes->class(['erp-auth-input', 'erp-auth-input--icon' => $icon, 'erp-auth-input--password' => $type === 'password']) }}>
        @if($type === 'password')
            <button type="button" class="erp-auth-eye" data-erp-auth-toggle="{{ $fieldId }}" aria-controls="{{ $fieldId }}" aria-pressed="false" aria-label="نمایش رمز عبور" hidden><x-erp-auth-icon name="eye" /></button>
        @endif
    </div>
    @if($hint)<p class="erp-auth-hint" id="{{ $fieldId }}-hint">{{ $hint }}</p>@endif
    @if($messages)<p class="erp-auth-error" id="{{ $fieldId }}-error" role="alert">{{ implode(' ', $messages) }}</p>@endif
</div>
