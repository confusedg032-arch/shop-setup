{{#if items}}<section class="section section-service"><div class="container services">
{{#each items}}<div class="service">{{#if title}}<strong>{{ title }}</strong>{{/if}}<span>{{ text }}</span></div>{{/each}}
</div></section>{{/if}}
