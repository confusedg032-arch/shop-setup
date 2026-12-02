<?php
declare(strict_types=1);

// Task 14 backend tests (no web server): php private/tests/content_test.php
// SQLite built from the real migration files (translated), see support/TestDb.php. It does NOT prove the SQL on real MySQL.
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/TestDb.php';
require __DIR__ . '/support/img.php';

use App\Auth\Guard;
use App\Auth\HttpResult;
use App\Catalog\ImageStore;
use App\Content\Admin\PagesController;
use App\Content\Admin\SectionsController;
use App\Content\Content;
use App\Content\ContentImages;
use App\Content\HomeSections;
use App\Content\Markup;
use App\Content\Pages;
use App\Content\SectionSchema;
use App\Core\{App, Logger, Migrator};
use App\Http\ApiException;
use App\Http\Request;

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS ' : '  FAIL ') . $name . ($ok || $extra === '' ? '' : " ($extra)") . "\n";
}
function api(callable $fn): ?ApiException
{
    try {
        $fn();
    } catch (ApiException $e) {
        return $e;
    }
    return null;
}
function section(string $s): void
{
    echo "\n$s\n";
}
function call(callable $fn): array
{
    try {
        $fn();
    } catch (HttpResult $r) {
        return [$r->status, $r->payload];
    }
    return [0, []];
}
/** After removing every allowed tag, no angle bracket may be left: all other text was escaped. */
function onlyAllowedTags(string $html): bool
{
    $rest = preg_replace([
        '~</?(?:p|h2|h3|ul|ol|li|strong|em)>~',
        '~<a href="[^"<>\']*"(?: rel="noopener noreferrer")?>~',
        '~</a>~',
        '~<img src="/uploads/[^"<>\']*" alt="[^"<>]*" width="\d+" height="\d+" loading="lazy">~',
    ], '', $html);
    return $rest !== null && !str_contains($rest, '<') && !str_contains($rest, '>');
}
function hrefs(string $html): array
{
    preg_match_all('~<a href="([^"]*)"~', $html, $m);
    return $m[1];
}

Logger::configure(sys_get_temp_dir() . '/shop-content-logs-' . bin2hex(random_bytes(3)));
date_default_timezone_set('UTC');
$pdo = TestDb::open(sys_get_temp_dir() . '/shop-content-' . bin2hex(random_bytes(4)) . '.sqlite');
App::useForTesting($pdo);
$uploads = sys_get_temp_dir() . '/shop-content-uploads-' . bin2hex(random_bytes(4));
mkdir($uploads);

// ---------------------------------------------------------------------------------------------------
section('1. Migrations');
$pdo->exec('CREATE TABLE schema_migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, migration TEXT NOT NULL UNIQUE, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$m = new Migrator($pdo, TestDb::translatedDir(dirname(__DIR__) . '/migrations'));
$m->run();
check('second run changes nothing (SQLite translation only; MySQL not run here)', $m->run() === []);
$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
foreach (['pages', 'home_sections', 'content_images'] as $t) {
    check("table $t exists", in_array($t, $tables, true));
}
$nums = [];
foreach (glob(dirname(__DIR__) . '/migrations/14*.sql') as $f) {
    $nums[] = (int) substr(basename($f), 0, 4);
    check(basename($f) . ' creates exactly one table', preg_match_all('/CREATE TABLE/i', (string) file_get_contents($f)) === 1);
}
check('task 14 migrations stay in 1400-1499', $nums !== [] && min($nums) >= 1400 && max($nums) <= 1499);

$images = new ContentImages($pdo, new ImageStore($uploads));
$pages = new Pages($pdo, $images);
$sections = new HomeSections($pdo, $images);
$cat1 = null;
$now = gmdate('Y-m-d H:i:s');
foreach (['Clothes', 'Shoes', 'Bags', 'Hats'] as $i => $n) {
    $pdo->prepare('INSERT INTO categories (name, slug, sort_order, is_visible, created_at, updated_at) VALUES (?, ?, ?, 1, ?, ?)')->execute([$n, strtolower($n), $i, $now, $now]);
}
$catIds = array_map('intval', $pdo->query('SELECT id FROM categories ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));

// ---------------------------------------------------------------------------------------------------
section('2. Markup: normal text');
$md = "## Title\n\nA paragraph with **bold**, *italic* and a [link](/delivery) and [out](https://example.com/a?b=1&c=2).\n\n### Small\n\n- one\n- two\n\n1. first\n2. second";
$html = Markup::render($md);
check('headings, paragraph, bold, italic, lists render', str_contains($html, '<h2>Title</h2>') && str_contains($html, '<h3>Small</h3>') && str_contains($html, '<strong>bold</strong>') && str_contains($html, '<em>italic</em>') && str_contains($html, '<ul><li>one</li><li>two</li></ul>') && str_contains($html, '<ol><li>first</li><li>second</li></ol>'));
check('relative link has no rel; https link gets rel; & is escaped', in_array('/delivery', hrefs($html), true) && str_contains($html, 'href="https://example.com/a?b=1&amp;c=2" rel="noopener noreferrer"'));
check('only allowed tags in normal output', onlyAllowedTags($html));
check('lines of one paragraph are joined', str_contains(Markup::render("one\ntwo"), '<p>one two</p>'));
check('a single # and ####+ are plain paragraphs, not headings', !str_contains(Markup::render("# one\n\n#### four"), '<h'));
$resolver = static fn(int $id): ?array => $id === 5 ? ['src' => '/uploads/content/' . str_repeat('a', 32) . '-800.webp', 'alt' => 'A "quoted" <b>alt</b>', 'width' => 800, 'height' => 600] : null;
$withImg = Markup::render("Before\n\n[image:5]\n\n[image:6]\n\nAfter", $resolver);
check('[image:N] becomes one img with escaped alt; a missing id is dropped', substr_count($withImg, '<img ') === 1 && str_contains($withImg, 'alt="A &quot;quoted&quot; &lt;b&gt;alt&lt;/b&gt;"') && onlyAllowedTags($withImg));
check('an image whose address is not one of ours is dropped', Markup::render('[image:5]', static fn(int $i) => ['src' => 'https://evil.example/x.png', 'alt' => '', 'width' => 1, 'height' => 1]) === '' && Markup::render('[image:5]', static fn(int $i) => ['src' => '/uploads/../../etc/passwd', 'alt' => '', 'width' => 1, 'height' => 1]) === '');
check('imageIds finds the ids once each', Markup::imageIds("[image:3]\n\n[image:3]\n\n[image:9]\n\ntext [image:4] inline") === [3, 9]);
check('blanks lists each [NEED: ...] once', Markup::blanks("[NEED: a] and [NEED: b]\n\n[NEED: a]") === ['[NEED: a]', '[NEED: b]']);

// ---------------------------------------------------------------------------------------------------
section('3. Markup: hostile input');
$hostile = [
    'script tag' => "<script>alert(1)</script>",
    'img onerror' => '<img src=x onerror=alert(1)>',
    'svg onload' => '<svg/onload=alert(1)>',
    'angle brackets' => 'a < b > c <<>> </p><p>',
    'event attribute in text' => '<a href="/x" onclick="alert(1)">x</a>',
    'javascript link' => '[click](javascript:alert(1))',
    'JaVaScRiPt link' => '[click](JaVaScRiPt:alert(1))',
    'data link' => '[x](data:text/html;base64,PHNjcmlwdD4=)',
    'vbscript link' => '[x](vbscript:msgbox(1))',
    'protocol-relative link' => '[x](//evil.example/x)',
    'http link' => '[x](http://evil.example/)',
    'file link' => '[x](file:///etc/passwd)',
    'link with quote break out' => '[x](/ok"onmouseover="alert(1))',
    'link with angle' => '[x](/ok<script>)',
    'link in label' => '[[a](/x)](/y)',
    'entity tricks' => '[x](&#106;avascript:alert(1))',
    'bold with tag' => '**<b>bold</b>** *<i>it</i>*',
    'heading with tag' => '## <script>x</script>',
    'list with tag' => "- <img src=x onerror=y>\n1. <iframe src=z>",
    'image marker junk' => "[image:abc]\n[image:0]\n[image:99999999999999999999]\n[image:",
    'unbalanced markers' => '**bold *italic [link](/x [a]( ** * [ ] ( )',
    'null and control bytes' => "a\x00b\x01c\x1f<script>\x7f",
    'invalid utf8' => "bad \xC3\x28 bytes \xFF\xFE <script>",
    'rtl and zero width' => "\u{202E}evil\u{200B}",
];
foreach ($hostile as $name => $src) {
    $out = Markup::render($src, $resolver);
    check("hostile: $name: only allowed tags", onlyAllowedTags($out), $out);
    $bad = false;
    foreach (hrefs($out) as $h) {
        $bad = $bad || !($h !== '' && ($h[0] === '/' && ($h[1] ?? '') !== '/' || str_starts_with($h, 'https://')));
    }
    check("hostile: $name: every link is relative or https", !$bad);
    $plain = Markup::plainText($src);
    check("hostile: $name: meta text is plain (no angle brackets, no markers)", !str_contains($plain, '<') && !str_contains($plain, '>') && !str_contains($plain, '*'));
}
check('the link label of a refused address keeps only its words', Markup::render('[hello](javascript:alert(1))') === '<p>hello</p>');
$sizes = [
    '1 MB of open markers' => str_repeat('**a *b [c](', 95000),
    '1 MB of stars' => str_repeat('*', 1048576),
    '1 MB of brackets' => str_repeat('[', 1048576),
    '1 MB of link starts' => str_repeat('[a](/b', 170000),
    '1 MB of list lines' => str_repeat("- **x\n", 170000),
    '1 MB of nested emphasis' => str_repeat('***', 350000),
    '1 MB of one long line' => str_repeat('word ', 210000),
];
foreach ($sizes as $name => $src) {
    $t = microtime(true);
    $out = Markup::render($src);
    $plain = Markup::plainText($src);
    $secs = microtime(true) - $t;
    check("big input: $name: finishes fast (under 3 s), only allowed tags", $secs < 3.0 && onlyAllowedTags($out), sprintf('%.2fs', $secs));
}
check('meta text is cut at a word end and kept short', mb_strlen(Markup::plainText(str_repeat('word ', 100), 160)) <= 161 && str_ends_with(Markup::plainText(str_repeat('word ', 100), 160), '…'));
check('plain text drops markers, links keep their words, images are skipped', Markup::plainText("## Hi\n\n**bold** and [link](/x)\n\n[image:1]\n\n- item") === 'Hi bold and link item');

// ---------------------------------------------------------------------------------------------------
section('4. Slugs');
foreach (Pages::RESERVED as $w) {
    check("reserved word refused: $w", Pages::slugProblem($w) !== null && api(fn() => $pages->create(['title' => 'X', 'slug' => $w, 'body' => 'x']))?->fields['slug'] !== null);
}
foreach (['About', 'about us', 'about_us', 'about--us', '-about', 'about-', 'ab/out', '', 'দাম', str_repeat('a', 101), 'about.html'] as $bad) {
    check('bad slug refused: "' . mb_substr($bad, 0, 20) . '"', Pages::slugProblem($bad) !== null);
}
check('good slugs accepted', Pages::slugProblem('about-us') === null && Pages::slugProblem('a1') === null && Pages::slugProblem('2024-sale') === null);
$p1 = $pages->create(['title' => 'About us', 'body' => 'Hello']);
check('slug is made from the title when none is given; status is draft', $p1['slug'] === 'about-us' && $p1['status'] === 'draft');
check('a duplicate slug is refused (422 on slug)', api(fn() => $pages->create(['title' => 'Other', 'slug' => 'about-us', 'body' => 'x']))?->fields['slug'] !== null);
check('a title with no English letters and no slug asks for a slug', api(fn() => $pages->create(['title' => 'আমাদের কথা', 'body' => 'x']))?->fields['slug'] !== null);
check('a Bangla title works with a typed slug', $pages->create(['title' => 'আমাদের কথা', 'slug' => 'about-bn', 'body' => 'x'])['slug'] === 'about-bn');
check('title is required; < > refused in title and SEO fields', api(fn() => $pages->create(['title' => '', 'slug' => 'zz', 'body' => 'x']))?->fields['title'] !== null && api(fn() => $pages->create(['title' => 'A<b>', 'slug' => 'zz', 'body' => 'x']))?->fields['title'] !== null && api(fn() => $pages->create(['title' => 'A', 'slug' => 'zz', 'body' => 'x', 'seo_title' => str_repeat('a', 71)]))?->fields['seo_title'] !== null && api(fn() => $pages->create(['title' => 'A', 'slug' => 'zz', 'body' => 'x', 'seo_description' => str_repeat('a', 161)]))?->fields['seo_description'] !== null);
check('a body over the limit is refused', api(fn() => $pages->create(['title' => 'A', 'slug' => 'zz', 'body' => str_repeat('a', Pages::MAX_BODY + 1)]))?->fields['body'] !== null);
check('a body naming a picture that does not exist is refused', api(fn() => $pages->create(['title' => 'A', 'slug' => 'zz', 'body' => "[image:999]"]))?->fields['body'] !== null);
check('a refused create saves nothing', (int) $pdo->query("SELECT COUNT(*) FROM pages WHERE slug = 'zz'")->fetchColumn() === 0);
$moved = $pages->update($p1['id'], ['slug' => 'about']);
check('a page can change its own slug; changing to a reserved or used one is refused', $moved['slug'] === 'about' && api(fn() => $pages->update($p1['id'], ['slug' => 'shop']))?->fields['slug'] !== null && api(fn() => $pages->update($p1['id'], ['slug' => 'about-bn']))?->fields['slug'] !== null);

// ---------------------------------------------------------------------------------------------------
section('5. Pages: drafts, publishing, blanks, delete');
check('a draft never comes out of the public function', Content::page('about') === null);
check('bad and unknown slugs are "not found"', Content::page('nope') === null && Content::page('../etc') === null && Content::page('') === null && Content::page(str_repeat('a', 200)) === null);
$blank = $pages->create(['title' => 'Delivery', 'slug' => 'delivery', 'body' => "We deliver to [NEED: areas]."]);
$e = api(fn() => $pages->setStatus($blank['id'], 'published'));
check('publishing a page with [NEED: is refused (409 needs_confirmation) and the page stays a draft', $e?->status === 409 && $e->errorCode === 'needs_confirmation' && $pages->get($blank['id'])['status'] === 'draft');
check('and it stays out of the public function', Content::page('delivery') === null);
check('with confirmation it publishes', $pages->setStatus($blank['id'], 'published', true)['status'] === 'published' && Content::page('delivery') !== null);
$e = api(fn() => $pages->update($blank['id'], ['body' => 'Still [NEED: more]']));
check('saving a live page with a blank needs confirmation too', $e?->errorCode === 'needs_confirmation' && $pages->update($blank['id'], ['body' => 'Still [NEED: more]', 'confirm_blanks' => true])['blank_count'] === 1);
check('an empty page cannot be published', api(fn() => $pages->setStatus($pages->create(['title' => 'Empty', 'slug' => 'empty', 'body' => ''])['id'], 'published'))?->fields['body'] !== null);
$e = api(fn() => $pages->update($p1['id'], ['body' => "[image:77]"]));
check('a picture id that does not exist is refused on update', $e?->fields['body'] !== null);
$pages->update($p1['id'], ['body' => "## Hello\n\nWe sell **things**. [Delivery](/delivery)"]);
$pages->setStatus($p1['id'], 'published');
$pg = Content::page('about');
check('a published page comes out with title, rendered body and SEO fields', $pg !== null && $pg['title'] === 'About us' && str_contains($pg['html'], '<h2>Hello</h2>') && onlyAllowedTags($pg['html']) && $pg['seo_title'] === 'About us' && $pg['seo_description'] === 'Hello We sell things. Delivery');
check('the public page holds no admin-only fields', array_keys($pg) === ['title', 'slug', 'html', 'seo_title', 'seo_description', 'show_in_footer']);
$pages->update($p1['id'], ['seo_title' => 'Custom title', 'seo_description' => 'Custom text']);
check('typed SEO fields win over the fallbacks', Content::page('about')['seo_title'] === 'Custom title' && Content::page('about')['seo_description'] === 'Custom text');
check('unpublish puts it back to draft and out of the public function', $pages->setStatus($p1['id'], 'draft')['status'] === 'draft' && Content::page('about') === null);
$pages->setStatus($p1['id'], 'published');
check('Content::pageExists is true only for published pages', Content::pageExists('about') && !Content::pageExists('about-bn') && !Content::pageExists('nope'));
$pages->delete($p1['id']);
check('after delete a published page is "not found" and cannot be read by id', Content::page('about') === null && api(fn() => $pages->get($p1['id']))?->status === 404);
check('delete frees the address for a new page', $pages->create(['title' => 'About again', 'slug' => 'about', 'body' => 'x'])['slug'] === 'about');
check('a soft-deleted row is still in the table', (int) $pdo->query("SELECT COUNT(*) FROM pages WHERE id = {$p1['id']} AND deleted_at IS NOT NULL")->fetchColumn() === 1);
$l = $pages->list([]);
check('list hides deleted pages and counts statuses', $l['total'] === count($l['items']) && $l['counts']['all'] === $l['counts']['draft'] + $l['counts']['published']);
check('list: status filter and search (wildcards are literal)', count($pages->list(['status' => 'published'])['items']) === $pages->list([])['counts']['published'] && count($pages->list(['search' => 'delive'])['items']) === 1 && $pages->list(['search' => '%'])['items'] === []);
$e = api(fn() => $pages->preview(['x']));
check('preview renders without saving and reports blanks', $pages->preview("## Hi\n\n[NEED: x]")['html'] === "<h2>Hi</h2>\n<p>[NEED: x]</p>" && $pages->preview('[NEED: x]')['blanks'] === ['[NEED: x]'] && $e?->fields['body'] !== null);

section('6. Starter pages');
$before = (int) $pdo->query('SELECT COUNT(*) FROM pages')->fetchColumn();
$res = $pages->seedStarters();
$bySlug = [];
foreach ($res['created'] as $c) {
    $bySlug[$c['slug']] = $c;
}
check('creates About, Delivery, Returns, Privacy and Terms (a taken address is skipped)', array_keys($bySlug) === ['about', 'returns', 'privacy', 'terms'] || count($res['created']) + count($res['skipped']) === 5, json_encode([array_keys($bySlug), $res['skipped']]));
$allDraft = true;
$allBlanks = true;
$noFacts = true;
foreach ($pdo->query('SELECT * FROM pages WHERE is_starter = 1 AND deleted_at IS NULL')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $allDraft = $allDraft && $r['status'] === 'draft';
    $allBlanks = $allBlanks && Markup::blanks((string) $r['body']) !== [];
    $noFacts = $noFacts && preg_match('/\d/', (string) $r['body']) === 0 && !preg_match('/Tk|BDT|taka|৳|\$/i', (string) $r['body']);
}
check('every starter page is a draft with [NEED: ...] blanks', $allDraft && $allBlanks);
check('starter text states no number, time, fee or currency (those are all blanks)', $noFacts);
check('starter pages stay out of the public function', Content::page('returns') === null && Content::page('privacy') === null);
$e = api(fn() => $pages->seedStarters());
check('the seed runs once: a second try is refused (409)', $e?->status === 409 && $e->errorCode === 'already_seeded');
$termsId = (int) $pdo->query("SELECT id FROM pages WHERE slug = 'terms'")->fetchColumn();
$e = api(fn() => $pages->setStatus($termsId, 'published'));
check('a starter page cannot be published while blanks remain (409), and stays a draft', $e?->errorCode === 'needs_confirmation' && $pages->get($termsId)['status'] === 'draft' && Content::page('terms') === null);
foreach ($pdo->query("SELECT id FROM pages WHERE is_starter = 1 AND deleted_at IS NULL")->fetchAll(PDO::FETCH_COLUMN) as $id) {
    $pages->delete((int) $id);
}
check('even after deleting them all, the seed does not run again', api(fn() => $pages->seedStarters())?->errorCode === 'already_seeded');

// ---------------------------------------------------------------------------------------------------
section('7. Homepage sections: validation per type');
$cats = static fn(array $ids): array => array_fill_keys(array_values(array_intersect($ids, $catIds)), true);
$none = static fn(array $ids): array => [];
$imgOk = static fn(array $ids): array => array_fill_keys($ids, true);
$chk = static fn(string $t, mixed $c, ?callable $im = null): array => SectionSchema::check($t, $c, $cats, $im ?? $none);
$err = static fn(string $t, mixed $c, string $key, ?callable $im = null): bool => isset($chk($t, $c, $im)[1][$key]);
$ok = static fn(string $t, mixed $c, ?callable $im = null): bool => $chk($t, $c, $im)[1] === [];

$hero = ['headline' => 'New season', 'subtitle' => 'Fresh arrivals', 'button_label' => 'Shop', 'button_link' => '/shop', 'image_id' => null];
check('hero: good config accepted and kept', $ok('hero', $hero) && $chk('hero', $hero)[0]['headline'] === 'New season');
check('hero: headline 60 ok, 61 refused', $ok('hero', ['headline' => str_repeat('a', 60)]) && $err('hero', ['headline' => str_repeat('a', 61)], 'config.headline'));
check('hero: headline is required', $err('hero', ['headline' => ''], 'config.headline') && $err('hero', [], 'config.headline'));
check('hero: sentence 120 ok, 121 refused', $ok('hero', ['headline' => 'a', 'subtitle' => str_repeat('a', 120)]) && $err('hero', ['headline' => 'a', 'subtitle' => str_repeat('a', 121)], 'config.subtitle'));
check('hero: unknown key refused', $err('hero', $hero + ['onclick' => 'x'], 'config.onclick'));
check('hero: < > refused in text', $err('hero', ['headline' => '<b>x</b>'], 'config.headline'));
check('hero: button needs both label and link', $err('hero', ['headline' => 'a', 'button_label' => 'Shop'], 'config.button_link') && $err('hero', ['headline' => 'a', 'button_link' => '/shop'], 'config.button_label'));
foreach (['javascript:alert(1)', 'data:text/html,x', 'http://x.com', '//x.com', 'ftp://x.com', '/a b', '/a"b', 'shop'] as $badLink) {
    check("hero: bad link refused: $badLink", $err('hero', ['headline' => 'a', 'button_label' => 'Go', 'button_link' => $badLink], 'config.button_link'));
}
check('hero: https and relative links accepted', $ok('hero', ['headline' => 'a', 'button_label' => 'Go', 'button_link' => 'https://example.com/x']) && $ok('hero', ['headline' => 'a', 'button_label' => 'Go', 'button_link' => '/category/shoes']));
check('hero: image id must exist', $err('hero', ['headline' => 'a', 'image_id' => 999], 'config.image_id') && $ok('hero', ['headline' => 'a', 'image_id' => 999], $imgOk) && $err('hero', ['headline' => 'a', 'image_id' => 'abc'], 'config.image_id', $imgOk));
check('hero: a config that is not an object is refused', isset($chk('hero', 'x')[1]['config']) && isset($chk('hero', [1, 2])[1]['config']));

$feat = ['title' => 'Featured', 'source' => 'featured', 'category_id' => null, 'count' => 8];
check('featured: good config accepted; count as digit string becomes a number', $ok('featured_products', $feat) && $chk('featured_products', ['title' => 'T', 'source' => 'newest', 'count' => '6'])[0]['count'] === 6);
check('featured: count 4 and 12 ok; 3 and 13 refused', $ok('featured_products', ['title' => 'T', 'source' => 'featured', 'count' => 4]) && $ok('featured_products', ['title' => 'T', 'source' => 'featured', 'count' => 12]) && $err('featured_products', ['title' => 'T', 'source' => 'featured', 'count' => 3], 'config.count') && $err('featured_products', ['title' => 'T', 'source' => 'featured', 'count' => 13], 'config.count'));
check('featured: source must be featured, newest or category', $err('featured_products', ['title' => 'T', 'source' => 'random', 'count' => 8], 'config.source'));
check('featured: category source needs an existing category', $err('featured_products', ['title' => 'T', 'source' => 'category', 'count' => 8], 'config.category_id') && $err('featured_products', ['title' => 'T', 'source' => 'category', 'category_id' => 99999, 'count' => 8], 'config.category_id') && $ok('featured_products', ['title' => 'T', 'source' => 'category', 'category_id' => $catIds[0], 'count' => 8]));
check('featured: a category with another source is refused', $err('featured_products', ['title' => 'T', 'source' => 'newest', 'category_id' => $catIds[0], 'count' => 8], 'config.category_id'));
check('featured: title required, 60 max', $err('featured_products', ['title' => '', 'source' => 'featured', 'count' => 8], 'config.title') && $err('featured_products', ['title' => str_repeat('a', 61), 'source' => 'featured', 'count' => 8], 'config.title'));

check('grid: 2 to 8 distinct existing categories', $ok('category_grid', ['category_ids' => [$catIds[0], $catIds[1]]]) && $err('category_grid', ['category_ids' => [$catIds[0]]], 'config.category_ids') && $err('category_grid', ['category_ids' => []], 'config.category_ids') && $err('category_grid', ['category_ids' => range(1, 9)], 'config.category_ids'));
check('grid: duplicates, missing ids and non-lists refused', $err('category_grid', ['category_ids' => [$catIds[0], $catIds[0]]], 'config.category_ids.1') && $err('category_grid', ['category_ids' => [$catIds[0], 99999]], 'config.category_ids.1') && $err('category_grid', ['category_ids' => 'x'], 'config.category_ids') && $err('category_grid', ['category_ids' => [$catIds[0], 'x']], 'config.category_ids.1'));
check('grid: title optional, 60 max, no < >', $ok('category_grid', ['title' => '', 'category_ids' => [$catIds[0], $catIds[1]]]) && $err('category_grid', ['title' => str_repeat('a', 61), 'category_ids' => [$catIds[0], $catIds[1]]], 'config.title'));

check('promo: good config accepted', $ok('promo_banner', ['text' => 'Free tote bag this week', 'link' => '/shop']));
check('promo: text 120 ok, 121 refused, required; link required and checked', $ok('promo_banner', ['text' => str_repeat('a', 120), 'link' => '/x']) && $err('promo_banner', ['text' => str_repeat('a', 121), 'link' => '/x'], 'config.text') && $err('promo_banner', ['link' => '/x'], 'config.text') && $err('promo_banner', ['text' => 'a'], 'config.link') && $err('promo_banner', ['text' => 'a', 'link' => 'javascript:x'], 'config.link'));
check('promo: image must exist; unknown keys refused', $err('promo_banner', ['text' => 'a', 'link' => '/x', 'image_id' => 5], 'config.image_id') && $err('promo_banner', ['text' => 'a', 'link' => '/x', 'html' => '<b>'], 'config.html'));

check('text block: good config accepted (markup allowed)', $ok('text_block', ['title' => 'Our story', 'body' => "We started small.\n\n- honest\n- simple"]));
check('text block: body required; 1000 ok, 1001 refused', $err('text_block', ['title' => 'a'], 'config.body') && $ok('text_block', ['body' => str_repeat('a', 1000)]) && $err('text_block', ['body' => str_repeat('a', 1001)], 'config.body'));
check('text block: a picture in the body must exist; title 80 max', $err('text_block', ['body' => '[image:9]'], 'config.body') && $ok('text_block', ['body' => '[image:9]'], $imgOk) && $err('text_block', ['title' => str_repeat('a', 81), 'body' => 'x'], 'config.title'));

$items = [['icon' => 'truck', 'text' => 'Delivery'], ['icon' => 'shield', 'text' => 'Safe']];
check('trust row: 1 to 4 items accepted', $ok('trust_row', ['items' => $items]) && $ok('trust_row', ['items' => [$items[0]]]) && $ok('trust_row', ['items' => array_merge($items, $items)]));
check('trust row: 0 and 5 items refused', $err('trust_row', ['items' => []], 'config.items') && $err('trust_row', ['items' => array_merge($items, $items, [$items[0]])], 'config.items'));
foreach (['truck', 'shield', 'refresh', 'phone', 'wallet', 'clock'] as $icon) {
    check("trust row: icon $icon accepted", $ok('trust_row', ['items' => [['icon' => $icon, 'text' => 'x']]]));
}
check('trust row: icons outside the list refused', $err('trust_row', ['items' => [['icon' => 'rocket', 'text' => 'x']]], 'config.items.0.icon') && $err('trust_row', ['items' => [['icon' => '<svg>', 'text' => 'x']]], 'config.items.0.icon') && $err('trust_row', ['items' => [['text' => 'x']]], 'config.items.0.icon'));
check('trust row: text 60 ok, 61 refused, required; unknown item keys refused', $ok('trust_row', ['items' => [['icon' => 'truck', 'text' => str_repeat('a', 60)]]]) && $err('trust_row', ['items' => [['icon' => 'truck', 'text' => str_repeat('a', 61)]]], 'config.items.0.text') && $err('trust_row', ['items' => [['icon' => 'truck', 'text' => '']]], 'config.items.0.text') && $err('trust_row', ['items' => [['icon' => 'truck', 'text' => 'x', 'claim' => 'y']]], 'config.items.0.claim'));
check('an unknown section type is refused', isset(SectionSchema::check('slider', [], $cats, $none)[1]['type']));
check('errors leave no clean config behind', SectionSchema::check('hero', ['headline' => ''], $cats, $none)[0] === []);

// ---------------------------------------------------------------------------------------------------
section('8. Homepage sections: saving, order, visibility');
check('the homepage starts with no sections', $sections->list() === []);
$mk = fn(array $cfg, string $type = 'hero', array $extra = []) => $sections->create(['type' => $type, 'config' => $cfg] + $extra);
$a = $mk(['headline' => 'One', 'subtitle' => 'Sub', 'button_label' => '', 'button_link' => '', 'image_id' => null]);
check('a new section is hidden by default and goes last', $a['is_visible'] === false && $a['sort_order'] === 1 && $a['type'] === 'hero');
$b = $mk(['title' => 'Row', 'source' => 'newest', 'count' => 6], 'featured_products');
$c = $mk(['text' => 'Sale', 'link' => '/shop'], 'promo_banner', ['is_visible' => true]);
check('create with is_visible true shows it', $c['is_visible'] === true && $c['sort_order'] === 3);
$e = api(fn() => $sections->create(['type' => 'hero', 'config' => ['headline' => '']]));
check('an invalid create saves nothing and names the field', $e?->fields['config.headline'] !== null && count($sections->list()) === 3);
check('a bad type or missing type is refused', api(fn() => $sections->create(['type' => 'slider', 'config' => []]))?->fields['type'] !== null && api(fn() => $sections->create(['config' => []]))?->fields['type'] !== null);
$before = json_encode($sections->find($a['id']));
$e = api(fn() => $sections->update($a['id'], ['config' => ['headline' => str_repeat('x', 61)], 'is_visible' => true]));
check('an invalid update changes nothing (not the text, not the visibility)', $e?->fields['config.headline'] !== null && json_encode($sections->find($a['id'])) === $before);
check('is_visible must be true or false', api(fn() => $sections->update($a['id'], ['is_visible' => 'yes']))?->fields['is_visible'] !== null);
$up = $sections->update($a['id'], ['config' => ['headline' => 'Updated', 'subtitle' => '', 'button_label' => '', 'button_link' => '']]);
check('a valid update replaces the settings', $up['config']['headline'] === 'Updated' && $up['config']['image_id'] === null);
check('the type cannot change', api(fn() => $sections->update($a['id'], ['type' => 'promo_banner']))?->fields['type'] !== null);
check('show and hide with a switch', $sections->update($a['id'], ['is_visible' => true])['is_visible'] === true && $sections->update($a['id'], ['is_visible' => false])['is_visible'] === false);
check('an unknown section is 404', api(fn() => $sections->update(99999, ['is_visible' => true]))?->status === 404 && api(fn() => $sections->delete(99999))?->status === 404);
$ids = array_column($sections->list(), 'id');
$sections->reorder([$ids[2], $ids[0], $ids[1]]);
check('reorder changes the order', array_column($sections->list(), 'id') === [$ids[2], $ids[0], $ids[1]]);
check('reorder must list every section exactly once', api(fn() => $sections->reorder([$ids[0], $ids[1]]))?->fields['ids'] !== null && api(fn() => $sections->reorder([$ids[0], $ids[0], $ids[1]]))?->fields['ids'] !== null && api(fn() => $sections->reorder([$ids[0], $ids[1], 99999]))?->fields['ids'] !== null && api(fn() => $sections->reorder('x'))?->fields['ids'] !== null && array_column($sections->list(), 'id') === [$ids[2], $ids[0], $ids[1]]);
$sections->delete($ids[1]);
check('delete removes the section', count($sections->list()) === 2 && $sections->find($ids[1]) === null);
for ($i = count($sections->list()); $i < SectionSchema::MAX_SECTIONS; $i++) {
    $mk(['text' => "Banner $i", 'link' => '/shop'], 'promo_banner');
}
check('up to 12 sections', count($sections->list()) === 12);
$e = api(fn() => $mk(['text' => 'One too many', 'link' => '/shop'], 'promo_banner'));
check('a 13th section is refused', $e?->fields['type'] !== null && count($sections->list()) === 12);
foreach ($sections->list() as $s) {
    $sections->delete($s['id']);
}

section('9. Starter sections and what the storefront can read');
$seed = $sections->seedStarter();
check('the starter homepage has a hero, featured products and a category grid, all hidden', array_column($seed, 'type') === ['hero', 'featured_products', 'category_grid'] && array_reduce($seed, fn($c, $s) => $c && $s['is_visible'] === false, true));
check('the starter hero holds [NEED: ...] blanks', $seed[0]['blanks'] !== []);
check('nothing comes out of Content::home while everything is hidden', Content::home() === []);
check('the starter hero cannot be switched on until it is edited', api(fn() => $sections->update($seed[0]['id'], ['is_visible' => true]))?->fields['is_visible'] !== null && api(fn() => $sections->update($seed[0]['id'], ['config' => $seed[0]['config'], 'is_visible' => true]))?->fields['is_visible'] !== null);
check('the starter category grid cannot be switched on before categories are chosen', api(fn() => $sections->update($seed[2]['id'], ['is_visible' => true]))?->fields['config.category_ids'] !== null);
check('the starter sections can be added only to an empty homepage', api(fn() => $sections->seedStarter())?->fields['type'] !== null);
$sections->update($seed[0]['id'], ['config' => ['headline' => 'Welcome', 'subtitle' => 'Take a look', 'button_label' => 'Shop', 'button_link' => '/shop'], 'is_visible' => true]);
$sections->update($seed[2]['id'], ['config' => ['title' => 'Browse', 'category_ids' => [$catIds[0], $catIds[1]]], 'is_visible' => true]);
$home = Content::home();
check('only visible sections come out, in order', array_column($home, 'type') === ['hero', 'category_grid']);
check('hero data: text kept, no raw image id, image is null without a picture', $home[0]['data']['headline'] === 'Welcome' && array_key_exists('image', $home[0]['data']) && $home[0]['data']['image'] === null && !array_key_exists('image_id', $home[0]['data']));
$pdo->prepare("INSERT INTO home_sections (type, config, sort_order, is_visible, created_at, updated_at) VALUES ('promo_banner', ?, 9, 1, ?, ?)")->execute([json_encode(['text' => '[NEED: promo text]', 'link' => '/shop']), $now, $now]);
check('defence in depth: a visible section that still holds a [NEED: blank is left out', count(Content::home()) === 2);
$pdo->exec("DELETE FROM home_sections WHERE sort_order = 9");

section('10. Pictures');
if (!function_exists('imagecreatetruecolor')) {
    check('GD is not installed here, so the picture checks were skipped', false, 'install php-gd to run them');
} else {
    $webp = ImageStore::webpAvailable();
    $ext = $webp ? 'webp' : 'jpg';
    $img = $images->add(Img::tmp(Img::photo(3000, 2000, 'jpeg'), 'big.jpg'), '  A red  chair ');
    check('a good photo is stored with three sizes and its dimensions', $img['width'] === 1600 && $img['height'] === 1067 && $img['alt_text'] === 'A red chair');
    $files = array_map(fn($u) => $uploads . substr($u, 8), $img['urls']);
    check('all three files exist; widths are 1600, 800 and 400', is_file($files['large']) && is_file($files['medium']) && is_file($files['thumb']) && getimagesize($files['large'])[0] === 1600 && getimagesize($files['medium'])[0] === 800 && getimagesize($files['thumb'])[0] === 400);
    check('stored under uploads/content/ with a random 32-hex name', preg_match('~^/uploads/content/[a-f0-9]{32}-1600\.' . $ext . '$~', $img['urls']['large']) === 1 && !str_contains(implode(' ', $img['urls']), 'big'));
    check('isStoredPath accepts content paths and refuses tricks', ImageStore::isStoredPath('content/' . str_repeat('a', 32) . '-800.webp') && !ImageStore::isStoredPath('content/../' . str_repeat('a', 32) . '-800.webp') && !ImageStore::isStoredPath('content/sub/' . str_repeat('a', 32) . '-800.webp') && !ImageStore::isStoredPath('content/' . str_repeat('a', 32) . '-800.php'));
    $small = $images->add(Img::tmp(Img::photo(300, 200, 'png'), 'small.png'), '');
    check('a small image is not enlarged', $small['width'] === 300 && $small['height'] === 200);
    $wp = Img::jpegWithComment(Img::photo(400, 300, 'jpeg'), '<?php system($_GET["x"]); ?> SECRETMARK');
    $hid = $images->add(Img::tmp($wp, 'c.jpg'), '');
    check('hidden data in the upload (comments, code) is gone after re-encoding', !str_contains((string) file_get_contents($uploads . substr($hid['urls']['large'], 8)), 'SECRETMARK') && !str_contains((string) file_get_contents($uploads . substr($hid['urls']['large'], 8)), '<?php'));
    $bad = [
        'a text file named .jpg' => Img::tmp('just some text', 'x.jpg'),
        'a PHP file named .jpg' => Img::tmp('<?php echo 1; ?>', 'x.jpg'),
        'an empty file' => Img::tmp('', 'x.jpg'),
        'an SVG' => Img::tmp('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'x.svg'),
        'a GIF' => Img::tmp(base64_decode('R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw=='), 'x.gif'),
        'a JPEG header with junk after it' => Img::tmp("\xFF\xD8\xFF\xE0" . random_bytes(50), 'x.jpg'),
    ];
    foreach ($bad as $name => $tmp) {
        $e = api(fn() => $images->add($tmp, ''));
        check("refused: $name", $e?->status === 422);
    }
    $tooBig = imagecreatetruecolor(6001, 10);
    ob_start();
    imagepng($tooBig);
    check('refused: over 6000 px on the longest side', api(fn() => $images->add(Img::tmp((string) ob_get_clean(), 'wide.png'), ''))?->status === 422);
    check('a refused upload leaves no row and no stray file', (int) $pdo->query('SELECT COUNT(*) FROM content_images')->fetchColumn() === 3 && count(glob($uploads . '/content/*')) === 9);
    check('alt text with < > is refused; a long one too', api(fn() => $images->setAlt($img['id'], '<b>x</b>'))?->fields['alt_text'] !== null && api(fn() => $images->setAlt($img['id'], str_repeat('a', 256)))?->fields['alt_text'] !== null && $images->setAlt($img['id'], 'New text')['alt_text'] === 'New text');
    check('existing() reports which ids exist', array_keys($images->existing([$img['id'], 99999])) === [$img['id']]);

    $pg2 = $pages->create(['title' => 'With picture', 'slug' => 'with-picture', 'body' => "Hello\n\n[image:{$img['id']}]"]);
    $e = api(fn() => $images->delete($img['id']));
    check('deleting a picture used by a page is refused with the reason (409)', $e?->status === 409 && $e->errorCode === 'image_in_use' && str_contains($e->getMessage(), 'With picture'));
    check('the files and the row are still there', is_file($files['large']) && $images->find($img['id']) !== null);
    $pages->setStatus($pg2['id'], 'published');
    $page = Content::page('with-picture');
    check('the public page renders the picture inside the safe tags', substr_count($page['html'], '<img ') === 1 && str_contains($page['html'], $img['urls']['medium']) && onlyAllowedTags($page['html']));
    $pages->update($pg2['id'], ['body' => 'Hello']);
    $sec = $sections->create(['type' => 'promo_banner', 'config' => ['text' => 'Sale', 'link' => '/shop', 'image_id' => $img['id']], 'is_visible' => true]);
    $e = api(fn() => $images->delete($img['id']));
    check('deleting a picture used by a homepage section is refused with the reason', $e?->errorCode === 'image_in_use' && str_contains($e->getMessage(), 'Promo banner'));
    $home = Content::home();
    $promo = array_values(array_filter($home, fn($s) => $s['type'] === 'promo_banner'))[0];
    check('Content::home gives the picture as src, alt and size (no id)', $promo['data']['image']['src'] === $img['urls']['medium'] && $promo['data']['image']['alt'] === 'New text' && $promo['data']['image']['width'] === 800 && !array_key_exists('image_id', $promo['data']));
    $sections->delete($sec['id']);
    $images->delete($img['id']);
    check('once nothing uses it, the picture and its three files are deleted', $images->find($img['id']) === null && !is_file($files['large']) && !is_file($files['medium']) && !is_file($files['thumb']));
    check('deleting an unknown picture is 404', api(fn() => $images->delete(99999))?->status === 404);
    $tb = $sections->create(['type' => 'text_block', 'config' => ['body' => "Hi\n\n[image:{$small['id']}]"]]);
    check('a text block that shows a picture also blocks its deletion', api(fn() => $images->delete($small['id']))?->errorCode === 'image_in_use');
    $sections->delete($tb['id']);
}

// ---------------------------------------------------------------------------------------------------
section('11. Routes: login, permission, CSRF');
$router = new \App\Http\Router();
(require dirname(__DIR__) . '/app/routes/admin_content.php')($router);
$reg = array_values(array_filter(Guard::registry(), fn($r) => str_starts_with($r['pattern'], '/api/v1/admin/content')));
check('19 content routes are registered', count($reg) === 19, (string) count($reg));
check('every one needs content.manage and a login', array_reduce($reg, fn($c, $r) => $c && $r['permission'] === 'content.manage' && !$r['public'], true));
check('every unsafe method needs the CSRF header', array_reduce($reg, fn($c, $r) => $c && ($r['method'] === 'GET' || $r['csrf'] === true), true));
check('staff has no content.manage (so 403 on every one); the owner has it', !Guard::roleAllowed('staff', 'content.manage') && Guard::roleAllowed('owner', 'content.manage'));
$all401 = true;
foreach ($reg as $r) {
    $path = preg_replace('/\{id:[^}]+\}/', '1', str_replace('/api/v1', '', $r['pattern']));
    $res = $router->dispatch(new Request($r['method'], $path));
    $all401 = $all401 && $res->status === 401;
}
check('with no login every route answers 401', $all401);
[$st, $pl] = call(fn() => PagesController::index([], ['user' => ['id' => 1, 'role' => 'owner']]));
check('the pages list answers through the controller', $st === 200 && isset($pl['data']['items'], $pl['data']['counts']));
[$st, $pl] = call(fn() => SectionsController::index([], ['user' => ['id' => 1, 'role' => 'owner']]));
check('the sections list also gives the six types with plain sentences, the limit and the icon list', $st === 200 && count($pl['data']['types']) === 6 && $pl['data']['max'] === 12 && $pl['data']['icons'] === SectionSchema::ICONS && !array_filter($pl['data']['types'], fn($t) => $t['help'] === ''));
check('menus: a published page shows in the page picker and resolves; a draft does not', (function () use ($pdo, $pages) {
    $live = $pages->create(['title' => 'Live page', 'slug' => 'live-page', 'body' => 'x']);
    $pages->setStatus($live['id'], 'published');
    $t = (new \App\Appearance\Menus($pdo))->targets()['pages'];
    return in_array(['slug' => 'live-page', 'title' => 'Live page'], $t, true) && !in_array('delivery-draft', array_column($t, 'slug'), true);
})());

echo "\n$pass passed, $fail failed\n";
echo "Not covered here: the SQL on real MySQL, the controllers' write paths (they read php://input), and anything in a browser.\n";
exit($fail === 0 ? 0 : 1);
