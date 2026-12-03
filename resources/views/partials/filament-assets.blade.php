@php
    $defaultStyles = ['app', 'filament/filament'];
    $defaultScripts = ['app', 'aiarmada/commerce-support', 'filament/support', 'filament/schemas', 'filament/forms', 'filament/actions', 'filament/notifications'];

    /** @var list<string> $styles */
    $styles = $styles ?? ['filament/filament'];
    $stylePackages = array_values(array_diff(array_values(array_unique($styles)), $defaultStyles));

    /** @var list<string> $scripts */
    $scripts = $scripts ?? [];
    $scriptPackages = array_values(array_diff(array_values(array_unique($scripts)), $defaultScripts));
@endphp

@foreach ($stylePackages as $package)
    @pushOnce('head', 'filament-style-'.$package)
        @filamentStyles([$package])
    @endPushOnce
@endforeach

@foreach ($scriptPackages as $package)
    @pushOnce('scripts', 'filament-script-'.$package)
        @filamentScripts([$package])
    @endPushOnce
@endforeach
