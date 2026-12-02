<section class="section section-cats"><div class="container">
<div class="section-head"><div class="head-copy"><h2>{{ title }}</h2></div></div>
<div class="cat-strip">
{{#each categories}}<a class="cat-tile" href="{{ href }}">
{{#if image}}<img class="cat-img" src="{{ image }}" alt="" width="320" height="200" loading="lazy" decoding="async">{{else}}<span class="cat-swatch" aria-hidden="true"></span>{{/if}}
<span class="cat-name">{{ name }}</span><span class="cat-count">{{ count }}</span>
</a>{{/each}}
</div>
</div></section>
