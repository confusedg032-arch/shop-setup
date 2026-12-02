<!doctype html>
<html lang="en" {{{ look_attrs }}}>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ title }}</title>
<meta name="description" content="{{ description }}">
<link rel="canonical" href="{{ canonical }}">
<meta name="robots" content="{{ robots }}">
<meta name="theme-color" content="{{ theme_color }}">
<meta property="og:type" content="{{ og_type }}">
<meta property="og:site_name" content="{{ shop_name }}">
<meta property="og:title" content="{{ title }}">
<meta property="og:description" content="{{ description }}">
<meta property="og:url" content="{{ canonical }}">
<meta property="og:locale" content="en_BD">
<meta name="twitter:card" content="summary">
<link rel="preload" href="{{ font_preload }}" as="font" type="font/woff2" crossorigin>
{{{ theme_link }}}
{{{ look_head }}}
<link rel="stylesheet" href="{{ site_css }}">
<link rel="stylesheet" href="{{ site_extra }}">
{{{ jsonld }}}
</head>
<body>
{{{ sprite }}}
{{{ header }}}
<main id="main">
{{{ flash }}}
{{{ content }}}
</main>
{{{ footer }}}
{{{ floats }}}
<script src="{{ site_js }}" defer></script>
</body>
</html>
