@php
    $brand = app(\App\Services\WhiteLabel\BrandContext::class);
@endphp

@if ($brand->brand()?->favicon_path)
    <link rel="icon" href="{{ $brand->faviconUrl() }}" />
@else
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon/favicon.svg') }}" />
    <link rel="icon" type="image/png" href="{{ asset('favicon/favicon-96x96.png') }}" sizes="96x96" />
    <link rel="shortcut icon" href="{{ asset('favicon/favicon.ico') }}" />
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('favicon/apple-touch-icon.png') }}" />
    <link rel="manifest" href="{{ asset('favicon/site.webmanifest') }}" />
@endif
