<div class="container page-shell">
<header class="page-head"><p class="kicker">{{ shop_name }}</p><h1>Your account</h1></header>

<div class="checkout-grid">
<section class="checkout-block">
<h2>{{ name }}</h2>
<p class="order-meta">{{ phone }}{{#if email}} · {{ email }}{{/if}}</p>
<p class="order-meta">Signed in with this phone number. Orders placed as a guest with the same number appear here too.</p>
<form method="post" action="/account/logout">
{{{ csrf }}}
<button class="btn btn-ghost" type="submit">Sign out</button>
</form>
</section>

<section class="checkout-block">
<h2>Your orders</h2>
{{#if has_orders}}
<ul class="order-history">
{{#each orders}}
<li class="order-history-line">
<span><a href="/order/{{ public_token }}">Order {{ order_number }}</a><small> · {{ date_text }}</small></span>
<span>{{ total_text }} · {{ status_text }}</span>
</li>
{{/each}}
</ul>
{{else}}
<p class="order-meta">You have not ordered yet.</p>
<p><a class="btn btn-primary" href="/shop">Browse the shop</a></p>
{{/if}}
</section>
</div>
</div>
