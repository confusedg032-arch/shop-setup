<?php
// Appearance: the allowed fonts and the legal values for every style token. The ONE place to edit them.
// Add a font: put its latin woff2 file in public_html/assets/fonts/, keep its licence text next to it, add one line below.
// Nothing the owner types can reach the generated CSS except an id from these lists or a #rrggbb colour.
//
// Font:  label (what the owner sees), family (CSS name, written only from this list), file (in assets/fonts/), fallback (CSS stack).
// Choice lists: token value => label.

$sans = 'system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif';
$serif = 'Georgia, "Times New Roman", Times, serif';

return [
    'fonts' => [
        'dm-sans' => ['label' => 'DM Sans', 'family' => 'DM Sans', 'file' => 'dm-sans-latin-var.woff2', 'fallback' => $sans],
        'open-sans' => ['label' => 'Open Sans', 'family' => 'Open Sans', 'file' => 'open-sans-latin-var.woff2', 'fallback' => $sans],
        'source-sans-3' => ['label' => 'Source Sans 3', 'family' => 'Source Sans 3', 'file' => 'source-sans-3-latin-var.woff2', 'fallback' => $sans],
        'montserrat' => ['label' => 'Montserrat', 'family' => 'Montserrat', 'file' => 'montserrat-latin-var.woff2', 'fallback' => $sans],
        'lora' => ['label' => 'Lora (serif)', 'family' => 'Lora', 'file' => 'lora-latin-var.woff2', 'fallback' => $serif],
        'bitter' => ['label' => 'Bitter (serif)', 'family' => 'Bitter', 'file' => 'bitter-latin-var.woff2', 'fallback' => $serif],
    ],

    // Shown to the owner and used to validate packs and overrides.
    'choices' => [
        'radius' => ['sharp' => 'Sharp corners', 'soft' => 'Soft corners', 'round' => 'Round corners'],
        'density' => ['compact' => 'Compact spacing', 'comfortable' => 'Comfortable spacing', 'airy' => 'Airy spacing'],
        'shadow' => ['none' => 'No shadows', 'soft' => 'Soft shadows', 'lifted' => 'Lifted shadows'],
        'button_style' => ['solid' => 'Solid buttons', 'outline' => 'Outline buttons', 'pill' => 'Pill buttons'],
        'card_style' => ['flat' => 'Flat cards', 'bordered' => 'Bordered cards', 'raised' => 'Raised cards'],
        'header_style' => ['simple' => 'Simple header', 'centered' => 'Centered header', 'split' => 'Split header'],
    ],

    // Token value => the CSS it becomes (fixed text, never built from input).
    'css' => [
        'radius' => ['sharp' => ['0px', '2px', '4px'], 'soft' => ['4px', '8px', '12px'], 'round' => ['8px', '16px', '24px']], // sm, md, lg
        'density' => ['compact' => '0.75rem', 'comfortable' => '1rem', 'airy' => '1.5rem'],                                  // space unit
        'shadow' => [
            'none' => ['none', 'none'],
            'soft' => ['0 1px 3px rgba(0, 0, 0, 0.10)', '0 6px 18px rgba(0, 0, 0, 0.12)'],
            'lifted' => ['0 4px 14px rgba(0, 0, 0, 0.16)', '0 14px 34px rgba(0, 0, 0, 0.22)'],                              // card, pop-up
        ],
    ],

    // Colour tokens in a pack: key => CSS custom property.
    'colors' => [
        'background' => '--color-background',
        'surface' => '--color-surface',
        'text' => '--color-text',
        'muted' => '--color-muted',
        'primary' => '--color-primary',
        'on_primary' => '--color-on-primary',
        'accent' => '--color-accent',
        'border' => '--color-border',
        'success' => '--color-success',
        'warning' => '--color-warning',
        'danger' => '--color-danger',
    ],

    'min_contrast' => 4.5,
];
