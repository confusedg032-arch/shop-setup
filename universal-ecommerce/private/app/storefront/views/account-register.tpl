<div class="container page-shell auth-shell">
<header class="page-head"><p class="kicker">{{ shop_name }}</p><h1>Create an account</h1>
<p class="page-lead">An account keeps your orders in one place. You can still order as a guest.</p></header>

{{#if error}}<div class="error-summary" role="alert"><p>{{ error }}</p></div>{{/if}}

<form class="auth-form" method="post" action="/account/register" novalidate>
{{{ csrf }}}
<label class="field"><span class="field-label">Your name</span>
<input name="name" type="text" value="{{ values.name }}" autocomplete="name" required>
{{#if problems.name}}<span class="field-error">{{ problems.name }}</span>{{/if}}</label>
<div class="field-row">
<label class="field"><span class="field-label">Phone number</span>
<input name="phone" type="tel" value="{{ values.phone }}" autocomplete="tel" inputmode="tel" placeholder="01712345678" required>
{{#if problems.phone}}<span class="field-error">{{ problems.phone }}</span>{{/if}}</label>
<label class="field"><span class="field-label">Email (optional)</span>
<input name="email" type="email" value="{{ values.email }}" autocomplete="email">
{{#if problems.email}}<span class="field-error">{{ problems.email }}</span>{{/if}}</label>
</div>
<label class="field"><span class="field-label">Password</span>
<input name="password" type="password" autocomplete="new-password" required>
<span class="cart-note">At least 8 characters.</span>
{{#if problems.password}}<span class="field-error">{{ problems.password }}</span>{{/if}}</label>
<label class="field"><span class="field-label">Repeat the password</span>
<input name="password_confirm" type="password" autocomplete="new-password" required>
{{#if problems.password_confirm}}<span class="field-error">{{ problems.password_confirm }}</span>{{/if}}</label>
<button class="btn btn-primary btn-block" type="submit">Create account</button>
</form>

<p class="auth-alt">Already have an account? <a href="/account/login">Sign in</a></p>
</div>
