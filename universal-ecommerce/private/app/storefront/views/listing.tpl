<div class="container page-shell">
{{{ crumbs }}}
<header class="page-head"><p class="kicker">{{ kicker }}</p><h1>{{ title }}</h1><p class="page-lead">{{ note }}</p></header>

<div class="listing">
<details class="filter-panel" open>
<summary class="filter-summary">Filters</summary>
<form class="filter-form" method="get" action="{{ action }}">
{{#if is_search}}<input type="hidden" name="q" value="{{ q }}">{{/if}}
<fieldset class="filter-group"><legend>Price</legend><div class="price-row">
<label class="field"><span class="field-label">Lowest</span><input type="number" name="min" min="0" step="10" inputmode="numeric" value="{{ min }}"></label>
<label class="field"><span class="field-label">Highest</span><input type="number" name="max" min="0" step="10" inputmode="numeric" value="{{ max }}"></label>
</div></fieldset>
<fieldset class="filter-group"><legend>Availability</legend>
<label class="check"><input type="checkbox" name="in_stock" value="1"{{#if in_stock}} checked{{/if}}><span>In stock only</span></label>
</fieldset>
{{#if show_category_filter}}
<fieldset class="filter-group"><legend>Category</legend><label class="field"><span class="sr-only">Category</span><select name="cat"><option value="">Any</option>
{{#each categories}}<option value="{{ slug }}"{{#if selected}} selected{{/if}}>{{ name }}</option>{{/each}}
</select></label></fieldset>
{{/if}}
<fieldset class="filter-group"><legend>Sort by</legend><label class="field"><span class="sr-only">Sort by</span><select name="sort">
{{#each sorts}}<option value="{{ value }}"{{#if selected}} selected{{/if}}>{{ label }}</option>{{/each}}
</select></label></fieldset>
<div class="filter-actions"><button class="btn btn-primary" type="submit">Apply</button><a class="link-more" href="{{ clear_href }}">Clear all</a></div>
</form>
</details>

<div class="listing-main">
<div class="listing-bar"><p class="listing-count">{{ showing }}</p></div>
{{{ cards }}}
{{{ pager }}}
</div>
</div>
</div>
