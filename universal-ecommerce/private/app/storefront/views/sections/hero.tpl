<section class="section section-hero"><div class="container hero-inner">
<div class="hero-main">
<div class="hero-slides" data-slides>
{{#each slides}}<div class="hero-slide"{{#unless @first}} inert aria-hidden="true"{{/unless}}>
<div class="hero-copy">
{{#if @first}}<h1 class="hero-title">{{ headline }}</h1>{{else}}<h2 class="hero-title">{{ headline }}</h2>{{/if}}
{{#if subtitle}}<p class="hero-sub">{{ subtitle }}</p>{{/if}}
{{#if button_label}}<a class="btn btn-primary" href="{{ button_link }}">{{ button_label }}</a>{{/if}}
{{!-- the promises belong to the shop, so they print once; the script moves the row to the slide on show --}}
{{#if @first}}{{#if trust}}<ul class="hero-trust">{{#each trust}}<li>{{{ icon }}}<span>{{ text }}</span></li>{{/each}}</ul>{{/if}}{{/if}}
</div>
{{#if image}}<div class="hero-media"><img src="{{ image.src }}" alt="{{ image.alt }}" width="{{ image.width }}" height="{{ image.height }}" fetchpriority="high" decoding="async"></div>{{/if}}
</div>{{/each}}
</div>
<div class="hero-ctl">
<button type="button" class="hero-arrow" data-hero-prev aria-label="{{ prev_label }}">{{{ icon_prev }}}</button>
<div class="hero-dots" data-hero-dots></div>
<button type="button" class="hero-arrow" data-hero-next aria-label="{{ next_label }}">{{{ icon_next }}}</button>
<button type="button" class="hero-arrow hero-pause" data-hero-pause aria-pressed="false" aria-label="{{ pause_label }}" data-pause-label="{{ pause_label }}" data-play-label="{{ play_label }}">{{{ icon_pause }}}</button>
</div>
</div>
</div></section>
