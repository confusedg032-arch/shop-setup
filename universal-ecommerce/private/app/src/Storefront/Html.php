<?php
declare(strict_types=1);

namespace App\Storefront;

/**
 * The storefront markup helpers: escaping, icons, header, footer, product card, pager, breadcrumbs.
 * The kit's class names are used unchanged, so every layout axis in site.css keeps working.
 * No SQL here and no visible English: labels come from Storefront\Strings.
 */
final class Html
{
    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) (is_scalar($value) ? $value : ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function url(string $path = '/'): string
    {
        return $path === '/' ? '/' : '/' . ltrim($path, '/');
    }

    /** A versioned asset link: /assets/site/site.css?v=<hash of the file>. */
    public static function asset(string $path): string
    {
        $base = dirname(PRIVATE_PATH);
        $root = basename($base) === 'public_html' ? $base : $base . '/public_html';
        $file = $root . '/assets/' . ltrim($path, '/');
        $version = is_file($file) ? substr((string) (sha1_file($file) ?: '0'), 0, 8) : '0';
        return self::url('assets/' . ltrim($path, '/')) . '?v=' . $version;
    }

    public static function absolute(string $path = '/'): string
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $host = preg_replace('/[^a-z0-9.:\[\]-]/i', '', $host) ?: 'localhost';
        $https = Session::isHttps();
        return ($https ? 'https' : 'http') . '://' . $host . self::url($path);
    }

    public static function icon(string $name, string $class = 'icon'): string
    {
        if (!isset(self::ICONS[$name]) && !in_array($name, ['search', 'user', 'cart', 'menu', 'chev', 'chev-l', 'chev-r', 'phone', 'arrow',
            'truck', 'shield', 'return', 'home', 'tag', 'minus', 'plus', 'package', 'quote', 'map-pin', 'badge-check',
            'message-circle', 'wallet', 'pause', 'play', 'x', 'check', 'lock'], true)) {
            return '';
        }
        return '<svg class="' . self::e($class) . '" aria-hidden="true" focusable="false"><use href="#i-' . self::e($name) . '"/></svg>';
    }

    /** Lucide (ISC) as one inline sprite: no icon is fetched at runtime. */
    public static function sprite(): string
    {
        $out = '<svg class="sprite" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">';
        foreach (self::ICONS as $id => $body) {
            $out .= '<symbol id="i-' . $id . '" viewBox="0 0 24 24">' . $body . '</symbol>';
        }
        return $out . '</svg>';
    }

    private const ICONS = [
        'search' => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
        'user' => '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'cart' => '<circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/>',
        'menu' => '<path d="M4 6h16"/><path d="M4 12h16"/><path d="M4 18h16"/>',
        'chev' => '<path d="m6 9 6 6 6-6"/>',
        'chev-l' => '<path d="m15 18-6-6 6-6"/>',
        'chev-r' => '<path d="m9 18 6-6-6-6"/>',
        'phone' => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>',
        'arrow' => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
        'truck' => '<path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.62l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/>',
        'shield' => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/>',
        'return' => '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/>',
        'home' => '<path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M9 22V12h6v10"/>',
        'tag' => '<path d="M12.59 2.59A2 2 0 0 0 11.17 2H4a2 2 0 0 0-2 2v7.17a2 2 0 0 0 .59 1.42l8.7 8.7a2.43 2.43 0 0 0 3.42 0l6.58-6.58a2.43 2.43 0 0 0 0-3.42z"/><circle cx="7.5" cy="7.5" r=".5" fill="currentColor"/>',
        'minus' => '<path d="M5 12h14"/>',
        'plus' => '<path d="M12 5v14"/><path d="M5 12h14"/>',
        'package' => '<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
        'quote' => '<path d="M16 3a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2 1 1 0 0 1 1 1v1a2 2 0 0 1-2 2 1 1 0 0 0-1 1v2a1 1 0 0 0 1 1 6 6 0 0 0 6-6V5a2 2 0 0 0-2-2z"/><path d="M5 3a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2 1 1 0 0 1 1 1v1a2 2 0 0 1-2 2 1 1 0 0 0-1 1v2a1 1 0 0 0 1 1 6 6 0 0 0 6-6V5a2 2 0 0 0-2-2z"/>',
        'map-pin' => '<path d="M20 10c0 4.993-5.539 10.193-7.399 11.799a1 1 0 0 1-1.202 0C9.539 20.193 4 14.993 4 10a8 8 0 0 1 16 0"/><circle cx="12" cy="10" r="3"/>',
        'badge-check' => '<path d="M3.85 8.62a4 4 0 0 1 4.78-4.77 4 4 0 0 1 6.74 0 4 4 0 0 1 4.78 4.78 4 4 0 0 1 0 6.74 4 4 0 0 1-4.77 4.78 4 4 0 0 1-6.75 0 4 4 0 0 1-4.78-4.77 4 4 0 0 1 0-6.76Z"/><path d="m9 12 2 2 4-4"/>',
        'message-circle' => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',
        'wallet' => '<path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/>',
        'pause' => '<rect x="14" y="4" width="4" height="16" rx="1"/><rect x="6" y="4" width="4" height="16" rx="1"/>',
        'play' => '<polygon points="6 3 20 12 6 21 6 3"/>',
        'x' => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
        'check' => '<path d="M20 6 9 17l-5-5"/>',
        'lock' => '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'heart' => '<path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>',
        'sliders' => '<line x1="21" x2="14" y1="4" y2="4"/><line x1="10" x2="3" y1="4" y2="4"/><line x1="21" x2="12" y1="12" y2="12"/><line x1="8" x2="3" y1="12" y2="12"/><line x1="21" x2="16" y1="20" y2="20"/><line x1="12" x2="3" y1="20" y2="20"/><line x1="14" x2="14" y1="2" y2="6"/><line x1="8" x2="8" y1="10" y2="14"/><line x1="16" x2="16" y1="18" y2="22"/>',
    ];

    /**
     * @param array{shop_name:string,phone:string,phone_href:string,hours:string,categories:array,cart_count:int,
     *   active:string,announcement:array,social:array,footer:array,menus:array,search_href:string,query:string} $c
     */
    public static function header(array $c): string
    {
        $name = $c['shop_name'];
        $active = $c['active'];
        $navLink = static function (string $href, string $label, string $key) use ($active): string {
            $on = $active === $key;
            return '<a href="' . self::e(self::url($href)) . '"' . ($on ? ' class="is-active" aria-current="page"' : '') . '>' . self::e($label) . '</a>';
        };
        $categories = $c['categories'];
        $search = static function (string $id, bool $withCategory) use ($categories, $c): string {
            $html = '<form class="search" role="search" action="' . self::e(self::url('search')) . '" method="get">';
            if ($withCategory) {
                $html .= '<div class="search-cat"><label class="sr-only" for="' . self::e($id) . '-cat">' . self::e(Strings::get('nav.categories')) . '</label>'
                    . '<select id="' . self::e($id) . '-cat" name="cat" class="search-cat-btn"><option value="">' . self::e(Strings::get('nav.categories')) . '</option>';
                foreach ($categories as $category) {
                    $html .= '<option value="' . self::e($category['slug']) . '">' . self::e($category['name']) . '</option>';
                }
                $html .= '</select></div>';
            }
            $html .= '<label class="sr-only" for="' . self::e($id) . '">' . self::e(Strings::get('search.label')) . '</label>'
                . '<input id="' . self::e($id) . '" name="q" type="search" value="' . self::e($c['query']) . '" placeholder="' . self::e(Strings::get('search.placeholder')) . '" autocomplete="off">'
                . '<button type="submit" class="search-submit" aria-label="' . self::e(Strings::get('search.submit')) . '">' . self::icon('search')
                . '<span class="search-submit-text">' . self::e(Strings::get('search.submit')) . '</span></button></form>';
            return $html;
        };

        $html = '<a class="skip-link" href="#main">' . self::e(Strings::get('nav.skip')) . '</a>';
        if (($c['announcement']['enabled'] ?? false) === true) {
            $text = (string) ($c['announcement']['text'] ?? '');
            $link = (string) ($c['announcement']['link'] ?? '');
            $html .= '<div class="announce" role="note">';
            $html .= $link !== '' ? '<a href="' . self::e(self::url($link)) . '">' . self::e($text) . '</a>' : self::e($text);
            $html .= '</div>';
        }
        $html .= '<header class="site-header">';
        $html .= '<div class="band band-search-top"><div class="container">' . $search('q-top', false) . '</div></div>';
        $html .= '<div class="band band-utility"><div class="container util"><p class="util-note">' . self::icon('phone') . ' '
            . ($c['phone'] !== '' ? '<a href="tel:' . self::e($c['phone_href']) . '">' . self::e($c['phone']) . '</a>' : self::e($c['hours']))
            . '</p><nav class="util-links" aria-label="' . self::e(Strings::get('footer.help')) . '">'
            . '<a href="' . self::e(self::url('new')) . '">' . self::e(Strings::get('nav.new')) . '</a>'
            . '<a href="' . self::e(self::url('sale')) . '">' . self::e(Strings::get('nav.sale')) . '</a>'
            . '<a href="' . self::e(self::url('page/contact')) . '">' . self::e(Strings::get('footer.contact')) . '</a></nav></div></div>';
        $html .= '<div class="band band-main"><div class="container masthead">'
            . '<a class="logo" href="' . self::e(self::url('/')) . '" aria-label="' . self::e($name) . '">'
            . '<span class="logo-mark" aria-hidden="true">' . self::e(mb_substr($name, 0, 1)) . '</span>'
            . '<span class="logo-word">' . self::e($name) . '</span></a>'
            . $search('q-main', true)
            . '<div class="actions"><a class="action" href="' . self::e(self::url('page/contact')) . '">' . self::icon('phone')
            . '<span class="action-label">' . self::e(Strings::get('footer.contact')) . '</span></a>'
            . '<a class="action action-account" href="' . self::e(self::url('account')) . '">' . self::icon('user')
            . '<span class="action-label">' . self::e((string) (($c['account_name'] ?? '') !== '' ? (string) $c['account_name'] : Strings::get('nav.signin'))) . '</span></a>'
            . '<a class="action action-cart" href="' . self::e(self::url('cart')) . '">' . self::icon('cart')
            . '<span class="action-label">' . self::e(Strings::get('nav.cart')) . '</span>'
            . '<span class="count" aria-live="polite">' . ($c['cart_count'] > 0 ? (string) $c['cart_count'] : '') . '</span></a></div></div></div>';
        $html .= '<div class="band band-nav"><div class="container navrow"><a class="cat-btn" href="' . self::e(self::url('shop')) . '">'
            . self::icon('menu') . '<span class="cat-btn-text">' . self::e(Strings::get('nav.menu')) . '</span></a>'
            . '<nav class="main-nav" aria-label="' . self::e(Strings::get('nav.main')) . '">'
            . $navLink('/new', Strings::get('nav.new'), 'new')
            . $navLink('/sale', Strings::get('nav.sale'), 'sale')
            . $navLink('/shop', Strings::get('nav.all'), 'shop');
        foreach (array_slice($categories, 0, 3) as $category) {
            $html .= $navLink('category/' . $category['slug'], (string) $category['name'], 'c:' . $category['slug']);
        }
        $html .= '</nav><p class="nav-aside">' . self::e(Strings::get('service.cod')) . '</p></div></div></header>';

        $html .= '<nav class="bottom-nav" aria-label="' . self::e(Strings::get('nav.main')) . '">';
        foreach ([['/', 'home', Strings::get('nav.home'), 'home'], ['shop', 'shop', Strings::get('nav.all'), 'menu'],
                     ['sale', 'sale', Strings::get('nav.sale'), 'tag'], ['cart', 'cart', Strings::get('nav.cart'), 'cart']] as [$path, $key, $label, $glyph]) {
            $on = $active === $key;
            $html .= '<a class="bnav-item' . ($on ? ' is-active' : '') . '" href="' . self::e(self::url($path)) . '"' . ($on ? ' aria-current="page"' : '') . '>'
                . self::icon($glyph) . '<span>' . self::e($label) . '</span></a>';
        }
        $html .= '<a class="bnav-item" href="' . self::e(self::url('page/contact')) . '">' . self::icon('phone') . '<span>' . self::e(Strings::get('footer.contact')) . '</span></a></nav>';
        return $html;
    }

    /** @param array{categories:array,footer:array,social:array,shop_name:string,phone:string,phone_href:string} $c */
    public static function footer(array $c): string
    {
        $html = '<footer class="site-footer"><div class="container footer-grid">';
        $html .= '<div class="footer-brand"><span class="logo-word">' . self::e($c['shop_name']) . '</span>'
            . '<p class="footer-note">' . self::e((string) ($c['footer']['about'] ?? '') ?: Strings::get('footer.note')) . '</p>'
            . '<p class="footer-contact">' . ($c['phone'] !== '' ? '<a href="tel:' . self::e($c['phone_href']) . '">' . self::e($c['phone']) . '</a>' : '')
            . '</p></div>';
        $html .= '<nav class="footer-col" aria-label="' . self::e(Strings::get('footer.shop')) . '"><h2>' . self::e(Strings::get('footer.shop')) . '</h2>'
            . '<a href="' . self::e(self::url('new')) . '">' . self::e(Strings::get('footer.new')) . '</a>'
            . '<a href="' . self::e(self::url('sale')) . '">' . self::e(Strings::get('footer.sale')) . '</a>'
            . '<a href="' . self::e(self::url('shop')) . '">' . self::e(Strings::get('nav.all')) . '</a></nav>';
        $html .= '<nav class="footer-col" aria-label="' . self::e(Strings::get('nav.categories')) . '"><h2>' . self::e(Strings::get('nav.categories')) . '</h2>';
        foreach (array_slice($c['categories'], 0, 4) as $category) {
            $html .= '<a href="' . self::e(self::url('category/' . $category['slug'])) . '">' . self::e((string) $category['name']) . '</a>';
        }
        $html .= '</nav><div class="footer-col"><h2>' . self::e(Strings::get('footer.help')) . '</h2>'
            . '<a href="' . self::e(self::url('page/about')) . '">' . self::e(Strings::get('footer.about')) . '</a>'
            . '<a href="' . self::e(self::url('page/delivery')) . '">' . self::e(Strings::get('footer.delivery')) . '</a>'
            . '<a href="' . self::e(self::url('page/returns')) . '">' . self::e(Strings::get('footer.returns')) . '</a>'
            . '<a href="' . self::e(self::url('page/privacy')) . '">' . self::e(Strings::get('footer.privacy')) . '</a></div></div>';
        $html .= '<div class="container footer-pay"><span class="pay-label">' . self::icon('wallet') . self::e(Strings::get('footer.payments')) . '</span>'
            . '<ul class="pay-marks"><li class="pay-mark">bKash</li><li class="pay-mark">Nagad</li><li class="pay-mark">' . self::e(Strings::get('service.cod')) . '</li></ul></div>';
        $copyright = trim((string) ($c['footer']['copyright'] ?? ''));
        $html .= '<div class="container footer-bottom"><p>' . self::e($copyright !== '' ? $copyright : '© ' . date('Y') . ' ' . $c['shop_name'] . '. ' . Strings::get('footer.rights')) . '</p>'
            . '<p>' . self::e(Strings::get('footer.note')) . '</p></div>';
        $html .= '<p class="footer-word" aria-hidden="true">' . self::e($c['shop_name']) . '</p></footer>';
        return $html;
    }

    /** Fixed call and message buttons. Nothing renders while the shop has no phone number. */
    public static function floats(array $c): string
    {
        $phone = trim((string) ($c['phone_href'] ?? ''));
        if ($phone === '') {
            return '';
        }
        $digits = (string) preg_replace('/\D+/', '', $phone);
        $wa = str_starts_with($digits, '0') ? '880' . substr($digits, 1) : $digits;
        $html = '<div class="float-actions">';
        $html .= '<a class="float-btn float-call" href="tel:' . self::e($phone) . '" aria-label="' . self::e(Strings::get('float.call')) . '">' . self::icon('phone') . '</a>';
        if ($wa !== '') {
            $html .= '<a class="float-btn float-wa" href="https://wa.me/' . self::e($wa) . '" rel="noopener" target="_blank" aria-label="' . self::e(Strings::get('float.message')) . '">' . self::icon('message-circle') . '</a>';
        }
        return $html . '</div>';
    }

    /** One card markup. The card axis changes its frame; the content and the element order never change. */
    public static function card(array $p): string
    {
        $href = self::url('product/' . $p['slug']);
        $name = (string) $p['name'];
        $image = $p['image']['medium'] ?? null;
        $alt = (string) ($p['image']['alt'] ?? '') ?: $name;
        $onSale = (bool) $p['on_sale'];
        $stock = (string) $p['stock_state'];
        $html = '<article class="card">';
        $html .= '<div class="card-media"><a class="card-hit" href="' . self::e($href) . '" aria-label="' . self::e(Strings::t('product.view_named', [$name])) . '"></a>';
        if (is_string($image) && $image !== '') {
            $html .= '<img class="card-img" src="' . self::e($image) . '" alt="' . self::e($alt) . '" width="800" height="800" loading="lazy" decoding="async">';
        } else {
            $html .= '<span class="ph" data-tone="' . (1 + ((int) $p['id'] % 6)) . '" aria-hidden="true"><span class="ph-mark">' . self::e(mb_substr((string) Strings::get('shop.short'), 0, 2)) . '</span></span>';
        }
        if ($onSale && (string) $p['regular_price'] !== (string) $p['price']) {
            $html .= '<span class="ribbon badged"><span class="sr-only">' . self::e(Strings::get('product.off')) . '</span><span aria-hidden="true">' . self::e(Strings::get('product.sale')) . '</span></span>';
        }
        // shortcut: a heart is saved in this browser only, add it to the account when orders need a shared list
        $html .= '<button type="button" class="wish" data-wish="' . (int) $p['id'] . '" data-save-label="' . self::e(Strings::t('wish.save', [$name]))
            . '" data-saved-label="' . self::e(Strings::t('wish.saved', [$name])) . '" aria-pressed="false" aria-label="' . self::e(Strings::t('wish.save', [$name]))
            . '">' . self::icon('heart') . '</button>';
        if (!$p['has_variants'] && $p['in_stock']) {
            $html .= '<form method="post" action="' . self::e(self::url('cart/add')) . '" class="quick-form">' . Session::csrfField()
                . '<input type="hidden" name="product_id" value="' . (int) $p['id'] . '"><input type="hidden" name="quantity" value="1">'
                . '<button type="submit" class="quick" aria-label="' . self::e(Strings::t('product.quick_add', [$name])) . '">' . self::e(Strings::get('product.quick_add_label')) . '</button></form>';
        } elseif ($p['has_variants']) {
            $html .= '<a class="quick" href="' . self::e($href) . '">' . self::e(Strings::get('product.choose_options')) . '</a>';
        }
        $html .= '</div><div class="card-body">';
        $html .= '<p class="card-brand">' . self::e(Strings::get('shop.short')) . '</p>';
        $html .= '<h3 class="card-title"><a href="' . self::e($href) . '">' . self::e($name) . '</a></h3>';
        $sub = Format::excerpt((string) ($p['short_description'] ?? ''), 60);
        if ($sub !== '') {
            $html .= '<p class="card-meta">' . self::e($sub) . '</p>';
        }
        $html .= '<p class="card-price"><span class="now">' . self::e(Format::money($p['price'])) . '</span>';
        if ($onSale) {
            $html .= '<span class="was">' . self::e(Format::money($p['regular_price'])) . '</span>';
        }
        if ($p['price_is_from']) {
            $html .= '<span class="from">' . self::e(Strings::get('product.from')) . '</span>';
        }
        $html .= '</p>';
        $html .= $stock === 'out'
            ? '<p class="card-stock out">' . self::e(Strings::get('product.out')) . '</p>'
            : '<p class="card-stock in">' . self::e(Strings::get('product.in_stock')) . '</p>';
        $html .= '</div></article>';
        return $html;
    }

    /** Cards for a list of products, or the kit's empty state. */
    public static function cards(array $products, string $emptyTitle = ''): string
    {
        if ($products === []) {
            return '<div class="empty-state"><h2>' . self::e($emptyTitle !== '' ? $emptyTitle : Strings::get('listing.empty')) . '</h2>'
                . '<p>' . self::e(Strings::get('listing.empty_hint')) . '</p></div>';
        }
        $html = '<div class="grid">';
        foreach ($products as $product) {
            $html .= self::card($product);
        }
        return $html . '</div>';
    }

    public static function breadcrumbs(array $items, string $label = ''): string
    {
        if ($items === []) {
            return '';
        }
        $html = '<nav class="breadcrumb" aria-label="' . self::e($label !== '' ? $label : Strings::get('product.breadcrumb')) . '">';
        $last = count($items) - 1;
        foreach ($items as $i => $item) {
            if ($i > 0) {
                $html .= '<span aria-hidden="true">/</span>';
            }
            if ($i === $last || empty($item['href'])) {
                $html .= '<span aria-current="page">' . self::e((string) $item['label']) . '</span>';
            } else {
                $html .= '<a href="' . self::e(self::url((string) $item['href'])) . '">' . self::e((string) $item['label']) . '</a>';
            }
        }
        return $html . '</nav>';
    }

    /** Paging with real links. Page 1 never carries ?page. */
    public static function pager(array $pagination, string $base, array $query = []): string
    {
        $pages = (int) ($pagination['total_pages'] ?? 1);
        $page = (int) ($pagination['page'] ?? 1);
        if ($pages < 2) {
            return '';
        }
        $link = static function (int $n) use ($base, $query): string {
            $q = $query;
            if ($n > 1) {
                $q['page'] = $n;
            } else {
                unset($q['page']);
            }
            return self::url($base) . ($q === [] ? '' : '?' . http_build_query($q));
        };
        $html = '<nav class="pager" aria-label="' . self::e(Strings::get('listing.pagination')) . '">';
        $html .= $page > 1
            ? '<a class="pager-step" href="' . self::e($link($page - 1)) . '" rel="prev">' . self::icon('chev-l') . self::e(Strings::get('listing.previous')) . '</a>'
            : '<span class="pager-step is-off">' . self::icon('chev-l') . self::e(Strings::get('listing.previous')) . '</span>';
        $html .= '<ol class="pager-list">';
        for ($i = 1; $i <= $pages; $i++) {
            if ($pages > 7 && $i > 2 && $i < $pages - 1 && abs($i - $page) > 1) {
                if ($i === 3) {
                    $html .= '<li class="pager-gap" aria-hidden="true">…</li>';
                }
                continue;
            }
            $html .= '<li>' . ($i === $page
                ? '<span class="pager-num is-current" aria-current="page">' . $i . '</span>'
                : '<a class="pager-num" href="' . self::e($link($i)) . '">' . $i . '</a>') . '</li>';
        }
        $html .= '</ol>';
        $html .= $page < $pages
            ? '<a class="pager-step" href="' . self::e($link($page + 1)) . '" rel="next">' . self::e(Strings::get('listing.next')) . self::icon('chev-r') . '</a>'
            : '<span class="pager-step is-off">' . self::e(Strings::get('listing.next')) . self::icon('chev-r') . '</span>';
        return $html . '</nav>';
    }

    public static function flash(): string
    {
        $messages = Session::takeFlash();
        if ($messages === []) {
            return '';
        }
        $html = '<div class="container flash-wrap" role="status">';
        foreach ($messages as $message) {
            $html .= '<p class="flash flash-' . self::e($message['type']) . '">' . self::e($message['text']) . '</p>';
        }
        return $html . '</div>';
    }

    public static function sectionHead(string $title, string $note = '', string $href = '', string $label = ''): string
    {
        $html = '<div class="section-head"><div class="head-copy"><h2>' . self::e($title) . '</h2>';
        if ($note !== '') {
            $html .= '<p class="section-sub">' . self::e($note) . '</p>';
        }
        $html .= '</div>';
        if ($href !== '' && $label !== '') {
            $html .= '<a class="link-more" href="' . self::e(self::url($href)) . '">' . self::e($label) . self::icon('arrow') . '</a>';
        }
        return $html . '</div>';
    }

    public static function jsonLd(array $blocks): string
    {
        if ($blocks === []) {
            return '';
        }
        $payload = count($blocks) === 1 ? $blocks[0] : ['@context' => 'https://schema.org', '@graph' => $blocks];
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return $json === false ? '' : '<script type="application/ld+json">' . $json . '</script>';
    }

    public static function breadcrumbJsonLd(array $items): array
    {
        $list = [];
        foreach ($items as $i => $item) {
            $entry = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => (string) $item['label']];
            if (!empty($item['href'])) {
                $entry['item'] = self::absolute((string) $item['href']);
            }
            $list[] = $entry;
        }
        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $list];
    }
}
