@props(['panelPrimary' => null, 'panelBackground' => null, 'panelFont' => null])

<style>
    :root {
        --brand-primary: {{ $panelPrimary ?? \App\Support\Branding::PRIMARY }};
        --brand-solid: {{ \App\Support\Branding::solidColor($panelPrimary) }};
        --brand-bg: {{ \App\Support\Branding::BACKGROUND }};
    }

    @if ($panelBackground || $panelFont)
        :root:root {
            @if ($panelBackground)
                --panel-background: color-mix(in srgb, {{ $panelBackground }} 16%, #030712);
                --color-gray-950: var(--panel-background);
            @endif
            @if ($panelFont)
                --font-inter: {{ $panelFont }};
                --font-sans: {{ $panelFont }};
            @endif
        }
    @endif

    @if ($panelPrimary)
        /* Legacy green utilities inherit the empresa color, including hover, opacity and gradients. */
        :root:root {
            --brand-text: color-mix(in srgb, var(--brand-primary) 65%, white);
            --focus: var(--brand-text);
            @foreach (['green', 'emerald'] as $palette)
                --color-{{ $palette }}-50: color-mix(in srgb, var(--brand-primary) 5%, white);
                --color-{{ $palette }}-100: color-mix(in srgb, var(--brand-primary) 15%, white);
                --color-{{ $palette }}-200: color-mix(in srgb, var(--brand-primary) 30%, white);
                --color-{{ $palette }}-300: color-mix(in srgb, var(--brand-primary) 50%, white);
                --color-{{ $palette }}-400: var(--brand-text);
                --color-{{ $palette }}-500: var(--brand-primary);
                --color-{{ $palette }}-600: var(--brand-solid);
                --color-{{ $palette }}-700: color-mix(in srgb, var(--brand-solid) 85%, black);
                --color-{{ $palette }}-800: color-mix(in srgb, var(--brand-solid) 65%, black);
                --color-{{ $palette }}-900: color-mix(in srgb, var(--brand-solid) 45%, black);
                --color-{{ $palette }}-950: color-mix(in srgb, var(--brand-solid) 25%, black);
            @endforeach
        }    @endif

    .brand-link, .brand-accent { color: var(--brand-text, var(--brand-primary, #16a34a)); }
    .brand-pill-active { background-color: var(--brand-solid, #15803d); color: #ffffff; }
</style>
