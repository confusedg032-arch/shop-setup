<?php
// Storefront look catalogue: the eleven independent axes, the colour palettes and the starting points.
// One place to add a value. The matching CSS rule is keyed off the same data- attribute in
// public_html/assets/site/themes.css or site.css. Nothing here is computed from another axis.

$palette = static function (array $v): array {
    $base = [
        'primary' => '#1a4d8f', 'primary-ink' => '#ffffff', 'accent' => '#8fb3e0', 'sale' => '#c62828',
        'bg' => '#ffffff', 'surface' => '#ffffff', 'soft' => '#f4f6f9', 'band' => '#eef2f7',
        'ink' => '#141b24', 'muted' => '#5b6675', 'line' => '#e3e7ec', 'focus' => '#1a4d8f',
        'price' => '#141b24', 'nav' => '#ffffff', 'nav-ink' => '#141b24',
        'footer-bg' => '#141b24', 'footer-ink' => '#f4f6f9', 'slide' => '#141b24', 'slide-ink' => '#ffffff',
    ];
    return $v + $base;
};

return [
    'axes' => [
        'palette' => ['label' => 'Colours', 'attribute' => 'data-palette', 'help' => 'Sets the colour tokens only. Type, corners and layout are untouched.',
            'options' => ['atelier' => 'Atelier', 'ocean' => 'Ocean', 'graphite' => 'Graphite', 'sand' => 'Sand', 'crimson' => 'Crimson',
                'rose' => 'Rose', 'walnut' => 'Walnut', 'leaf' => 'Leaf', 'flare' => 'Flare', 'mono' => 'Mono', 'ivory' => 'Ivory']],
        'type' => ['label' => 'Type', 'attribute' => 'data-type', 'help' => 'The font pair and heading weight. Sizes stay the same.',
            'options' => ['serif' => 'Serif headings', 'sans' => 'Sans headings']],
        'radius' => ['label' => 'Corners', 'attribute' => 'data-radius', 'help' => 'Corner shape across cards, buttons, fields and dialogs.',
            'options' => ['sharp' => 'Sharp', 'soft' => 'Soft', 'round' => 'Round']],
        'nav' => ['label' => 'Navigation bar', 'attribute' => 'data-nav', 'help' => 'Where the category links sit and how the bar is built.',
            'options' => ['single' => 'Single row', 'double' => 'Utility row above', 'stacked' => 'Centred stack', 'rail' => 'Side rail', 'bottom' => 'Bottom bar']],
        'search' => ['label' => 'Search bar', 'attribute' => 'data-search', 'help' => 'The field, its shape and where it is placed.',
            'options' => ['inline' => 'Inline', 'pill-wide' => 'Wide pill', 'boxed-cta' => 'Boxed with button', 'underline' => 'Underline',
                'top-bar' => 'Full-width band on top', 'inset-soft' => 'Soft inset', 'icon-expand' => 'Icon expands']],
        'hero' => ['label' => 'Banner', 'attribute' => 'data-hero', 'help' => 'Boxed, edge to edge, or split beside the copy.',
            'options' => ['boxed' => 'Boxed', 'full-bleed' => 'Full bleed', 'split' => 'Split']],
        'card' => ['label' => 'Product card', 'attribute' => 'data-card', 'help' => 'One card markup. The option changes its frame, not its content.',
            'options' => ['bordered' => 'Bordered', 'borderless' => 'Borderless', 'elevated' => 'Raised', 'overlay' => 'Text over plate',
                'list' => 'Image left list', 'centered' => 'Centred', 'panel' => 'Panel']],
        'pdp' => ['label' => 'Product page', 'attribute' => 'data-pdp', 'help' => 'Where the gallery sits and how the buy column follows it.',
            'options' => ['gallery-left' => 'Gallery left', 'gallery-sticky' => 'Sticky gallery', 'gallery-wide' => 'Wide gallery',
                'gallery-right' => 'Gallery right', 'gallery-full' => 'Full-width gallery', 'stacked-narrow' => 'Single narrow column']],
        'ratio' => ['label' => 'Image shape', 'attribute' => 'data-ratio', 'help' => 'The crop of every product plate. Same plate, different shape.',
            'options' => ['square' => 'Square', 'portrait' => 'Portrait 4:5', 'book' => 'Book 2:3', 'landscape' => 'Landscape 4:3', 'wide' => 'Wide 16:9']],
        'density' => ['label' => 'Spacing', 'attribute' => 'data-density', 'help' => 'Section rhythm and card padding. The 4 px scale stays.',
            'options' => ['compact' => 'Compact', 'regular' => 'Regular', 'airy' => 'Airy']],
        'cols' => ['label' => 'Columns', 'attribute' => 'data-cols', 'help' => 'The grid on wide screens. The phone stays at two columns.',
            'options' => ['3' => 'Three', '4' => 'Four', '5' => 'Five', '6' => 'Six']],
    ],

    'defaults' => ['palette' => 'atelier', 'type' => 'serif', 'radius' => 'sharp', 'nav' => 'single', 'search' => 'inline',
        'hero' => 'boxed', 'card' => 'bordered', 'pdp' => 'gallery-left', 'ratio' => 'square', 'density' => 'regular', 'cols' => '4'],

    // Convenience only: a starting point fills every control once, then every control stays editable.
    'presets' => [
        'quiet-studio' => ['label' => 'Quiet studio', 'note' => 'Warm paper, serif headings, square plates.',
            'axes' => ['palette' => 'atelier', 'type' => 'serif', 'radius' => 'sharp', 'nav' => 'single', 'search' => 'inline', 'hero' => 'boxed',
                'card' => 'bordered', 'pdp' => 'gallery-left', 'ratio' => 'square', 'density' => 'regular', 'cols' => '4']],
        'market' => ['label' => 'Market', 'note' => 'Dense grid, orange accent, bottom bar on a phone.',
            'axes' => ['palette' => 'flare', 'type' => 'sans', 'radius' => 'soft', 'nav' => 'bottom', 'search' => 'boxed-cta', 'hero' => 'full-bleed',
                'card' => 'panel', 'pdp' => 'gallery-sticky', 'ratio' => 'landscape', 'density' => 'compact', 'cols' => '6']],
        'gallery' => ['label' => 'Gallery', 'note' => 'Bone and brass, wide plates, text over the image.',
            'axes' => ['palette' => 'ivory', 'type' => 'serif', 'radius' => 'sharp', 'nav' => 'double', 'search' => 'underline', 'hero' => 'split',
                'card' => 'overlay', 'pdp' => 'gallery-wide', 'ratio' => 'portrait', 'density' => 'airy', 'cols' => '3']],
        'department' => ['label' => 'Department store', 'note' => 'Blue, three columns, an icon that opens the search.',
            'axes' => ['palette' => 'ocean', 'type' => 'sans', 'radius' => 'soft', 'nav' => 'stacked', 'search' => 'icon-expand', 'hero' => 'boxed',
                'card' => 'list', 'pdp' => 'gallery-right', 'ratio' => 'square', 'density' => 'regular', 'cols' => '3']],
        'jewel' => ['label' => 'Jewel', 'note' => 'Rose, rounded, centred cards, a rail down the side.',
            'axes' => ['palette' => 'rose', 'type' => 'serif', 'radius' => 'round', 'nav' => 'rail', 'search' => 'pill-wide', 'hero' => 'boxed',
                'card' => 'centered', 'pdp' => 'stacked-narrow', 'ratio' => 'book', 'density' => 'airy', 'cols' => '3']],
        'print' => ['label' => 'Print', 'note' => 'Black on white, upper-case heads, no decoration.',
            'axes' => ['palette' => 'mono', 'type' => 'sans', 'radius' => 'sharp', 'nav' => 'single', 'search' => 'top-bar', 'hero' => 'full-bleed',
                'card' => 'borderless', 'pdp' => 'stacked-narrow', 'ratio' => 'wide', 'density' => 'regular', 'cols' => '4']],
    ],

    // Colour only. No palette sets a font, a radius or a layout value.
    'palettes' => [
        'atelier' => $palette(['primary' => '#1c1a16', 'primary-ink' => '#fbf9f3', 'accent' => '#a8875a', 'sale' => '#a63a26',
            'bg' => '#faf8f3', 'surface' => '#fffdf9', 'soft' => '#f1ece2', 'band' => '#eae4d7', 'ink' => '#1c1a16',
            'muted' => '#6f6759', 'line' => '#e0d9ca', 'focus' => '#1c1a16', 'price' => '#1c1a16', 'nav' => '#fffdf9',
            'nav-ink' => '#1c1a16', 'footer-bg' => '#1c1a16', 'footer-ink' => '#f1ece2', 'slide' => '#24211c', 'slide-ink' => '#fbf9f3']),
        'ocean' => $palette(['primary' => '#1299e8', 'primary-ink' => '#08243c', 'accent' => '#b464d9', 'sale' => '#d92a20',
            'ink' => '#16233a', 'muted' => '#5d6b82', 'line' => '#e0e8f2', 'focus' => '#1299e8', 'price' => '#16233a',
            'nav' => '#ffffff', 'nav-ink' => '#16233a', 'soft' => '#f2f6fb', 'band' => '#eaf3fd', 'footer-bg' => '#16233a',
            'footer-ink' => '#f2f6fb', 'slide' => '#0b5c86', 'slide-ink' => '#ffffff']),
        'graphite' => $palette(['primary' => '#14181f', 'primary-ink' => '#ffffff', 'accent' => '#c8102e', 'sale' => '#c8102e',
            'ink' => '#101418', 'muted' => '#61676f', 'line' => '#e2e3e6', 'focus' => '#c8102e', 'price' => '#101418',
            'soft' => '#f5f5f6', 'band' => '#ececee', 'footer-bg' => '#101418', 'footer-ink' => '#f5f5f6',
            'slide' => '#242a33', 'slide-ink' => '#ffffff']),
        'sand' => $palette(['primary' => '#7a4500', 'primary-ink' => '#fffbf6', 'accent' => '#d4a97a', 'sale' => '#c0392b',
            'bg' => '#fffbf6', 'surface' => '#ffffff', 'soft' => '#f8efe3', 'band' => '#f6ecdd', 'ink' => '#2a1b0a',
            'muted' => '#7b664e', 'line' => '#ecdfcc', 'focus' => '#7a4500', 'price' => '#7a4500', 'nav' => '#ffffff',
            'nav-ink' => '#2a1b0a', 'footer-bg' => '#2a1b0a', 'footer-ink' => '#fffbf6', 'slide' => '#6b4a22', 'slide-ink' => '#fffbf6']),
        'crimson' => $palette(['primary' => '#b02a30', 'primary-ink' => '#ffffff', 'accent' => '#f0a500', 'sale' => '#d63a2f',
            'ink' => '#232323', 'muted' => '#6a6a6a', 'line' => '#e4e4e4', 'focus' => '#b02a30', 'price' => '#b02a30',
            'soft' => '#f6f6f6', 'band' => '#f1f1f1', 'footer-bg' => '#232323', 'footer-ink' => '#f6f6f6',
            'slide' => '#7d1c21', 'slide-ink' => '#ffffff']),
        'rose' => $palette(['primary' => '#b03e63', 'primary-ink' => '#ffffff', 'accent' => '#e8b4c6', 'sale' => '#c2185b',
            'bg' => '#fffdfc', 'surface' => '#ffffff', 'soft' => '#fdf2f5', 'band' => '#fbebf0', 'ink' => '#2b1b21',
            'muted' => '#7a6570', 'line' => '#f0e1e6', 'focus' => '#b03e63', 'price' => '#2b1b21', 'nav' => '#ffffff',
            'nav-ink' => '#2b1b21', 'footer-bg' => '#2b1b21', 'footer-ink' => '#fdf2f5', 'slide' => '#6d4a56', 'slide-ink' => '#ffffff']),
        'walnut' => $palette(['primary' => '#6b4a2f', 'primary-ink' => '#fbf8f4', 'accent' => '#a8896a', 'sale' => '#a33a2a',
            'bg' => '#fbf8f4', 'surface' => '#ffffff', 'soft' => '#f3ece3', 'band' => '#f0e8df', 'ink' => '#241a12',
            'muted' => '#74655a', 'line' => '#e6dbcf', 'focus' => '#6b4a2f', 'price' => '#241a12', 'nav' => '#ffffff',
            'nav-ink' => '#241a12', 'footer-bg' => '#241a12', 'footer-ink' => '#fbf8f4', 'slide' => '#e9dfd3', 'slide-ink' => '#241a12']),
        'leaf' => $palette(['primary' => '#2e7d32', 'primary-ink' => '#ffffff', 'accent' => '#f9a825', 'sale' => '#b23a12',
            'ink' => '#1d2a1f', 'muted' => '#5f6f62', 'line' => '#e2ebe2', 'focus' => '#2e7d32', 'price' => '#1d2a1f',
            'nav' => '#2e7d32', 'nav-ink' => '#ffffff', 'soft' => '#f4f8f4', 'band' => '#eaf3ea', 'footer-bg' => '#1d2a1f',
            'footer-ink' => '#f4f8f4', 'slide' => '#1d2a1f', 'slide-ink' => '#ffffff']),
        'flare' => $palette(['primary' => '#f85606', 'primary-ink' => '#2a1105', 'accent' => '#c2fffa', 'sale' => '#c2410c',
            'ink' => '#212121', 'muted' => '#6b6b6b', 'line' => '#e6e6e6', 'focus' => '#f85606', 'price' => '#a83b06',
            'nav' => '#b83a06', 'nav-ink' => '#ffffff', 'soft' => '#f5f5f5', 'band' => '#f5f5f5', 'footer-bg' => '#212121',
            'footer-ink' => '#f5f5f5', 'slide' => '#b83a06', 'slide-ink' => '#ffffff']),
        'mono' => $palette(['primary' => '#111111', 'primary-ink' => '#ffffff', 'accent' => '#ffffff', 'sale' => '#b00020',
            'ink' => '#111111', 'muted' => '#656565', 'line' => '#e1e1e1', 'focus' => '#111111', 'price' => '#111111',
            'nav' => '#111111', 'nav-ink' => '#ffffff', 'soft' => '#f4f4f4', 'band' => '#efefef', 'footer-bg' => '#111111',
            'footer-ink' => '#f4f4f4', 'slide' => '#111111', 'slide-ink' => '#ffffff']),
        'ivory' => $palette(['primary' => '#8c6a3f', 'primary-ink' => '#fcfaf6', 'accent' => '#c9a86a', 'sale' => '#9b2c2c',
            'bg' => '#fcfaf6', 'surface' => '#ffffff', 'soft' => '#f6f1e8', 'band' => '#f1eade', 'ink' => '#1e1b18',
            'muted' => '#756d63', 'line' => '#e8ddcb', 'focus' => '#8c6a3f', 'price' => '#1e1b18', 'nav' => '#ffffff',
            'nav-ink' => '#1e1b18', 'footer-bg' => '#1e1b18', 'footer-ink' => '#fcfaf6', 'slide' => '#efe6d6', 'slide-ink' => '#1e1b18']),
    ],

    // Per-token overrides on top of the chosen palette. Only what differs.
    'overrides' => [
        'primary' => 'Buttons and links', 'primary-ink' => 'Text on buttons', 'accent' => 'Accent',
        'sale' => 'Sale price', 'bg' => 'Page background', 'surface' => 'Cards and panels',
        'soft' => 'Soft fill', 'band' => 'Band', 'ink' => 'Body text', 'muted' => 'Muted text',
        'line' => 'Borders', 'price' => 'Price text',
    ],

    'min_contrast' => 4.5,
];
