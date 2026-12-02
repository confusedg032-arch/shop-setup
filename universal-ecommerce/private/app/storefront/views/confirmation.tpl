<div class="container page-shell order-shell">
<p class="kicker">Order {{ number }}</p>
<h1>{{ title }}</h1>
<p class="page-lead">Thank you. Your order is in.</p>
{{#if result_text}}<p class="flash flash-{{#if is_paid}}ok{{else}}warn{{/if}}" role="status">{{ result_text }}</p>{{/if}}
{{#if payment_note}}<p class="order-payment-note">{{ payment_note }}</p>{{/if}}
{{#if can_pay}}<p><a class="btn btn-primary" href="{{ pay_href }}">Pay now</a></p>{{/if}}

<div class="order-grid">
<div class="order-main">
<table class="order-items">
<thead><tr><th>Item</th><th>Quantity</th><th>Total</th></tr></thead>
<tbody>
{{#each items}}<tr><td>{{ name }}{{#if variant}}<small>{{ variant }}</small>{{/if}}</td><td>{{ quantity }}</td><td>{{ line_total_text }}</td></tr>{{/each}}
</tbody>
</table>
<dl class="totals">
<div><dt>Subtotal</dt><dd>{{ subtotal_text }}</dd></div>
{{#if discount_text}}<div><dt>Discount</dt><dd>−{{ discount_text }}</dd></div>{{/if}}
<div><dt>Delivery</dt><dd>{{ delivery_text }}</dd></div>
<div class="totals-grand"><dt>Total</dt><dd>{{ total_text }}</dd></div>
</dl>
</div>
<aside class="order-side">
<h2>Delivering to</h2>
<p class="order-address">{{ customer_name }}<br>{{ address }}<br>{{ phone }}</p>
<p class="order-meta">Placed {{ placed }}</p>
<p class="order-meta">Status: {{ status }} · Payment: {{ payment_status }}</p>
<a class="btn btn-ghost" href="/shop">Continue shopping</a>
</aside>
</div>
</div>
