<section class="section section-hero"><div class="container hero-inner">
<div class="hero-main">
<div class="hero-copy">
<h1 class="hero-title">{{ headline }}</h1>
{{#if subtitle}}<p class="hero-sub">{{ subtitle }}</p>{{/if}}
{{#if button_label}}<a class="btn btn-primary" href="{{ button_link }}">{{ button_label }}</a>{{/if}}
</div>
{{#if image}}<div class="hero-media"><img src="{{ image.src }}" alt="{{ image.alt }}" width="{{ image.width }}" height="{{ image.height }}" fetchpriority="high" decoding="async"></div>{{/if}}
</div>
</div></section>
