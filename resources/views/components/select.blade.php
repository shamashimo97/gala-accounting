@props(['name', 'label', 'options' => [], 'value' => null, 'placeholder' => null, 'help' => null])
@php
    $current = (string) old($name, $value instanceof \BackedEnum ? $value->value : (is_bool($value) ? (int) $value : $value));
@endphp
<div>
    <label class="label" for="{{ $name }}">{{ $label }}</label>
    <select class="input" id="{{ $name }}" name="{{ $name }}" {{ $attributes }}>
        @if ($placeholder !== null)<option value="">{{ $placeholder }}</option>@endif
        @foreach ($options as $optionValue => $optionLabel)
            <option value="{{ $optionValue }}" @selected($current === (string) $optionValue)>{{ $optionLabel }}</option>
        @endforeach
    </select>
    @if ($help)<p class="help">{{ $help }}</p>@endif
    @error($name)<p class="error">{{ $message }}</p>@enderror
</div>
