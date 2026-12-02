<div class="container page-shell">
<header class="page-head"><p class="kicker">{{ shop_name }}</p><h1>Checkout</h1></header>

{{#if has_problems}}
<div class="error-summary" role="alert" tabindex="-1"><h2>Please check the marked fields.</h2><ul>
{{#each problems}}<li>{{ this }}</li>{{/each}}
</ul></div>
{{/if}}

<form class="checkout-form" method="post" action="/checkout" novalidate>
{{{ csrf }}}
<input type="hidden" name="idempotency" value="{{ idempotency }}">
<div class="hp-field" aria-hidden="true"><label for="website">Leave this field empty</label><input id="website" name="website" type="text" tabindex="-1" autocomplete="off"></div>

<div class="checkout-grid">
<div class="checkout-main">
<section class="checkout-block">
<h2>Your details</h2>
<div class="field-row">
<label class="field"><span class="field-label">Full name</span>
<input name="customer_name" type="text" value="{{ values.customer_name }}" autocomplete="name" required>
{{#if problems.customer_name}}<span class="field-error">{{ problems.customer_name }}</span>{{/if}}</label>
<label class="field"><span class="field-label">Mobile number</span>
<input name="phone" type="tel" value="{{ values.phone }}" autocomplete="tel" inputmode="tel" placeholder="01712345678" required>
{{#if problems.phone}}<span class="field-error">{{ problems.phone }}</span>{{/if}}</label>
</div>
<label class="field"><span class="field-label">Email (optional)</span>
<input name="email" type="email" value="{{ values.email }}" autocomplete="email">
{{#if problems.email}}<span class="field-error">{{ problems.email }}</span>{{/if}}</label>
<label class="field"><span class="field-label">Address</span>
<textarea name="address_line" rows="3" autocomplete="street-address" required>{{ values.address_line }}</textarea>
{{#if problems.address_line}}<span class="field-error">{{ problems.address_line }}</span>{{/if}}</label>
<label class="field"><span class="field-label">Delivery area</span>
<select name="area" required>
<option value="">Choose an area</option>
{{#each areas}}<option value="{{ key }}"{{#if selected}} selected{{/if}}>{{ label }} · {{ charge_text }}</option>{{/each}}
</select>
{{#if problems.area}}<span class="field-error">{{ problems.area }}</span>{{/if}}</label>
<label class="field"><span class="field-label">Order note (optional)</span>
<textarea name="customer_note" rows="2">{{ values.customer_note }}</textarea></label>
</section>

<section class="checkout-block">
<h2>Payment method</h2>
{{#if has_methods}}
<div class="pay-methods">
{{#each methods}}
<label class="pay-method">
<input type="radio" name="payment_method" value="{{ id }}"{{#if checked}} checked{{/if}}>
<span class="pay-method-body"><strong>{{ label }}</strong><small>{{ note }}</small></span>
</label>
{{#if needs_manual}}
<div class="pay-manual">
<label class="field"><span class="field-label">The number you sent from</span>
<input name="payment_sender" type="tel" value="{{ values.payment_sender }}" inputmode="tel">
{{#if problems.payment_sender}}<span class="field-error">{{ problems.payment_sender }}</span>{{/if}}</label>
<label class="field"><span class="field-label">Transaction ID</span>
<input name="payment_reference" type="text" value="{{ values.payment_reference }}" autocomplete="off">
{{#if problems.payment_reference}}<span class="field-error">{{ problems.payment_reference }}</span>{{/if}}</label>
</div>
{{/if}}
{{/each}}
</div>
{{else}}
<p class="field-error">No payment method is switched on. Contact the shop.</p>
{{/if}}
</section>
</div>

<aside class="checkout-summary">
<h2>Your order</h2>
<ul class="summary-lines">
{{#each lines}}<li><span>{{ quantity }} × {{ name }}{{#if option_label}} <small>{{ option_label }}</small>{{/if}}</span><span>{{ line_total_text }}</span></li>{{/each}}
</ul>
<dl class="totals">
<div><dt>Subtotal</dt><dd>{{ totals.subtotal_text }}</dd></div>
{{#if totals.discount}}<div><dt>Discount</dt><dd>−{{ totals.discount_text }}</dd></div>{{/if}}
<div><dt>Delivery</dt><dd>{{ totals.delivery_text }}</dd></div>
<div class="totals-grand"><dt>Total</dt><dd>{{ totals.total_text }}</dd></div>
</dl>
<button class="btn btn-primary btn-block" type="submit" data-busy="Placing your order…">Place order</button>
<p class="cart-note">Prices are worked out again on the server when the order is placed.</p>
</aside>
</div>
</form>
</div>
