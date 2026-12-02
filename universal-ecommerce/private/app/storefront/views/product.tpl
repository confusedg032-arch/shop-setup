<div class="container page-shell product-shell">
{{{ crumbs }}}
<div class="pdp">
<div class="pdp-gallery">
{{#if images}}
<div class="pdp-stage">
{{#each images}}{{#if @first}}<img class="pdp-main" id="pdp-main" src="{{ large }}" alt="{{ alt }}" width="{{ width }}" height="{{ height }}" fetchpriority="high" decoding="async">{{/if}}{{/each}}
</div>
{{#if has_gallery}}
<div class="pdp-thumbs">
{{#each images}}<button class="thumb{{#if @first}} is-active{{/if}}" type="button" data-plate-src="{{ large }}" data-alt="{{ alt }}" aria-label="{{ alt }}"{{#if @first}} aria-current="true"{{/if}}><img src="{{ thumb }}" alt="" width="120" height="120" loading="lazy" decoding="async"></button>{{/each}}
</div>
{{/if}}
{{else}}
<div class="pdp-stage"><span class="ph" data-tone="3" aria-hidden="true"><span class="ph-mark">{{ shop_short }}</span></span></div>
{{/if}}
<ul class="pdp-spec">
{{#if sku}}<li>Code {{ sku }}</li>{{/if}}
{{#if selected_variant_label}}<li>{{ selected_variant_label }}</li>{{/if}}
</ul>
</div>

<div class="pdp-buy">
{{#if category_name}}<p class="card-brand"><a href="{{ category_href }}">{{ category_name }}</a></p>{{/if}}
<h1 class="pdp-title">{{ name }}</h1>
<p class="pdp-price"><span class="now">{{ price_text }}</span>
{{#if on_sale}}<span class="was">{{ regular_price_text }}</span><span class="save">{{ save_text }}</span>{{/if}}
</p>
<p class="pdp-stock-note is-{{ stock_state }}">{{ stock_text }}</p>

{{#if has_variants}}
<div class="pdp-variants">
<span class="field-label" id="options-label">Options</span>
<div class="chips" role="group" aria-labelledby="options-label">
{{#each variant_links}}<a class="chip{{#if selected}} is-active{{/if}}{{#unless in_stock}} is-off{{/unless}}" href="{{ href }}" aria-current="{{#if selected}}true{{else}}false{{/if}}">{{ label }}{{#unless in_stock}} · out of stock{{/unless}}</a>{{/each}}
</div>
</div>
{{/if}}

{{#if sellable}}
<form id="buy-form" class="buy-form" method="post" action="{{ add_action }}">
{{{ csrf }}}
<input type="hidden" name="product_id" value="{{ product_id }}">
{{#if has_variants}}<input type="hidden" name="variant_id" value="{{ selected_variant_id }}">{{/if}}
<div class="pdp-field"><label class="field-label" for="qty">Quantity</label>
<div class="qty"><button type="button" data-step="-1" aria-label="One fewer">−</button>
<input id="qty" type="number" name="quantity" value="1" min="1" max="{{ max_qty }}" inputmode="numeric">
<button type="button" data-step="1" aria-label="One more">+</button></div></div>
<div class="pdp-cta"><button class="btn btn-primary btn-block" type="submit">Add to cart</button></div>
</form>
{{else}}
<p class="pdp-out">{{ stock_text }}</p>
{{/if}}

<p class="pdp-delivery-note">{{ delivery_note }}</p>
<ul class="pdp-facts"><li>Cash on delivery</li><li>Delivery across Bangladesh</li><li>Easy returns</li></ul>
</div>

<div class="pdp-detail">
<div class="tabs" role="tablist" aria-label="Product details">
<button role="tab" id="tab-desc" aria-controls="panel-desc" aria-selected="true" class="tab">Description</button>
<button role="tab" id="tab-spec" aria-controls="panel-spec" aria-selected="false" class="tab" tabindex="-1">Details</button>
</div>
<div class="tab-panel" id="panel-desc" role="tabpanel" aria-labelledby="tab-desc" tabindex="0">
{{#if short_description}}<p class="pdp-desc">{{ short_description }}</p>{{/if}}
<p class="pdp-desc">{{ description }}</p>
</div>
<div class="tab-panel" id="panel-spec" role="tabpanel" aria-labelledby="tab-spec" tabindex="0" hidden>
<dl class="spec-list">
{{#if sku}}<div><dt>Code</dt><dd>{{ sku }}</dd></div>{{/if}}
{{#if selected_variant_label}}<div><dt>Options</dt><dd>{{ selected_variant_label }}</dd></div>{{/if}}
<div><dt>Availability</dt><dd>{{ stock_text }}</dd></div>
</dl>
</div>
</div>
</div>

{{#if has_related}}
<section class="section section-related" aria-label="You may also like">
<div class="container"><div class="section-head"><div class="head-copy"><h2>You may also like</h2></div></div>
{{{ related }}}
</div>
</section>
{{/if}}
</div>
