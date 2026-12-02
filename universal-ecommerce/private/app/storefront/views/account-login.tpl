<div class="container page-shell auth-shell">
<header class="page-head"><p class="kicker">{{ shop_name }}</p><h1>Sign in</h1>
<p class="page-lead">Sign in with the phone number you order with.</p></header>

{{#if error}}<div class="error-summary" role="alert"><p>{{ error }}</p></div>{{/if}}

<form class="auth-form" method="post" action="/account/login" novalidate>
{{{ csrf }}}
<label class="field"><span class="field-label">Phone number</span>
<input name="phone" type="tel" value="{{ phone }}" autocomplete="tel" inputmode="tel" placeholder="01712345678" required>
{{#if problems.phone}}<span class="field-error">{{ problems.phone }}</span>{{/if}}</label>
<label class="field"><span class="field-label">Password</span>
<input name="password" type="password" autocomplete="current-password" required>
{{#if problems.password}}<span class="field-error">{{ problems.password }}</span>{{/if}}</label>
<button class="btn btn-primary btn-block" type="submit">Sign in</button>
</form>

<p class="auth-alt">New here? <a href="/account/register">Create an account</a></p>
</div>
