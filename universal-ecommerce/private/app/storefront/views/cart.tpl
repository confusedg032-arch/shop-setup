<div class="container page-shell">
<header class="page-head"><p class="kicker">{{ shop_name }}</p><h1>Your cart</h1></header>

{{#if has_lines}}
<div class="cart-shell">
<div class="cart-lines">
{{#each lines}}
<article class="cart-line">
<a class="cart-media" href="/product/{{ slug }}" aria-label="{{ name }}">
{{#if image}}<img src="{{ image }}" alt="{{ alt }}" width="120" height="120" loading="lazy" decoding="async">{{else}}<span class="ph" data-tone="2" aria-hidden="true"></span>{{/if}}
</a>
<div class="cart-copy">
<h2 class="cart-name"><a href="/product/{{ slug }}">{{ name }}</a></h2>
{{#if option_label}}<p class="cart-option">{{ option_label }}</p>{{/if}}
<p class="cart-unit">{{ unit_price_text }}</p>
{{#if available}}<p class="cart-stock">In stock</p>{{/if}}
</div>
<div class="cart-controls">
<form method="post" action="/cart/update" class="cart-qty-form">
{{{ csrf }}}
<input type="hidden" name="key" value="{{ key }}">
<label class="sr-only" for="qty-{{ key }}">Quantity</label>
<div class="qty"><input id="qty-{{ key }}" type="number" name="quantity" value="{{ quantity }}" min="0" max="{{ available }}" inputmode="numeric">
<button class="btn btn-ghost" type="submit">Update</button></div>
</form>
<form method="post" action="/cart/remove">
{{{ csrf }}}
<input type="hidden" name="key" value="{{ key }}">
<button class="link-danger" type="submit">Remove</button>
</form>
</div>
<p class="cart-line-total">{{ line_total_text }}</p>
</article>
{{/each}}
</div>

<aside class="cart-summary">
<h2>Order summary</h2>
<form method="post" action="/cart/coupon" class="coupon-form">
{{{ csrf }}}
<label class="field-label" for="coupon">Discount code</label>
<div class="coupon-row"><input id="coupon" name="code" type="text" value="{{ coupon }}" autocomplete="off">
<button class="btn btn-ghost" type="submit">Apply</button></div>
</form>
{{#if coupon}}
<form method="post" action="/cart/coupon/remove" class="coupon-remove">
{{{ csrf }}}
<p class="coupon-on">{{ coupon }} · <button class="link-danger" type="submit">Remove code</button></p>
</form>
{{/if}}
{{#if coupon_message}}<p class="field-error">{{ coupon_message }}</p>{{/if}}
<dl class="totals">
<div><dt>Subtotal</dt><dd>{{ totals.subtotal_text }}</dd></div>
{{#if totals.discount}}<div><dt>Discount</dt><dd>−{{ totals.discount_text }}</dd></div>{{/if}}
<div><dt>Delivery</dt><dd>{{ totals.delivery_text }}</dd></div>
<div class="totals-grand"><dt>Total</dt><dd>{{ totals.total_text }}</dd></div>
</dl>
{{#if free_delivery}}<p class="cart-note">Free delivery on this order.</p>{{/if}}
<a class="btn btn-primary btn-block" href="/checkout">Continue to checkout</a>
<a class="link-more" href="/shop">Continue shopping</a>
</aside>
</div>
{{else}}
<div class="empty-state"><h2>{{ empty_title }}</h2><p>Add something you like and come back.</p>
<a class="btn btn-primary" href="/shop">Continue shopping</a></div>
{{/if}}
</div>
