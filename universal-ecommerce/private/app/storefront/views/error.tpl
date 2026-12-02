<div class="container page-shell error-page">
<p class="kicker">{{ code }}</p>
<h1>{{ title }}</h1>
<p class="page-lead">{{ note }}</p>
<div class="error-actions"><a class="btn btn-primary" href="{{ back_href }}">{{ back }}</a></div>
<form class="search search-error" role="search" action="{{ action }}" method="get">
<label class="sr-only" for="q-error">{{ search_label }}</label>
<input id="q-error" name="q" type="search" placeholder="{{ search_label }}">
<button type="submit" class="btn btn-primary">Search</button>
</form>
</div>
