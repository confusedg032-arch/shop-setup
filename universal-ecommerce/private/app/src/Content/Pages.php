<?php
declare(strict_types=1);

namespace App\Content;

use App\Catalog\Like;
use App\Catalog\Slug;
use App\Catalog\V;
use App\Core\App;
use App\Http\ApiException;
use App\Orders\OrderRepository;
use PDO;

/** The shop's pages (About, Delivery, Returns, Privacy, Terms and any other). Soft delete; drafts are never public. */
final class Pages
{
    public const RESERVED = ['admin', 'api', 'shop', 'cart', 'checkout', 'account', 'order', 'search', 'category', 'product', 'assets', 'uploads', 'install'];
    public const MAX_BODY = 30000;
    public const SLUG_RE = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';

    public function __construct(private PDO $pdo, private ContentImages $images)
    {
    }

    public static function make(): self
    {
        return new self(App::db(), ContentImages::make());
    }

    /** @return string|null a message, or null when the slug is allowed (uniqueness is checked separately) */
    public static function slugProblem(string $slug): ?string
    {
        if ($slug === '' || strlen($slug) > 100 || preg_match(self::SLUG_RE, $slug) !== 1) {
            return 'Use lower-case English letters, digits and single hyphens (for example about-us), at most 100 characters.';
        }
        if (in_array($slug, self::RESERVED, true)) {
            return '"' . $slug . '" is used by the shop itself. Choose another address.';
        }
        return null;
    }

    // ---- reading (admin) -----------------------------------------------------------------------------------------

    /** @return array{items:list<array>,total:int,counts:array{all:int,draft:int,published:int},seeded:bool} */
    public function list(array $q = []): array
    {
        $where = ['deleted_at IS NULL'];
        $args = [];
        $status = $q['status'] ?? '';
        if (is_string($status) && in_array($status, ['draft', 'published'], true)) {
            $where[] = 'status = ?';
            $args[] = $status;
        }
        $search = is_string($q['search'] ?? null) ? trim($q['search']) : '';
        if ($search !== '') {
            $where[] = "(title LIKE ? ESCAPE '" . Like::ESCAPE . "' OR slug LIKE ? ESCAPE '" . Like::ESCAPE . "')";
            $like = Like::contains($search);
            array_push($args, $like, $like);
        }
        $st = $this->pdo->prepare('SELECT * FROM pages WHERE ' . implode(' AND ', $where) . ' ORDER BY title, id LIMIT 500');
        $st->execute($args);
        $items = array_map(fn(array $r): array => $this->view($r, false), $st->fetchAll(PDO::FETCH_ASSOC));
        $c = $this->pdo->query("SELECT status, COUNT(*) AS n FROM pages WHERE deleted_at IS NULL GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
        $draft = (int) ($c['draft'] ?? 0);
        $pub = (int) ($c['published'] ?? 0);
        return [
            'items' => $items,
            'total' => count($items),
            'counts' => ['all' => $draft + $pub, 'draft' => $draft, 'published' => $pub],
            'seeded' => (int) $this->pdo->query('SELECT COUNT(*) FROM pages WHERE is_starter = 1')->fetchColumn() > 0,
        ];
    }

    public function get(int $id): array
    {
        return $this->view($this->row($id) ?? V::notFound('page'), true);
    }

    // ---- writing --------------------------------------------------------------------------------------------------

    public function create(array $in): array
    {
        $errors = [];
        $f = $this->fields($in, null, $errors);
        V::failIf($errors);
        $now = gmdate('Y-m-d H:i:s');
        try {
            $this->pdo->prepare('INSERT INTO pages (title, slug, body, status, seo_title, seo_description, show_in_footer, is_starter, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?)')
                ->execute([$f['title'], $f['slug'], $f['body'], 'draft', $f['seo_title'], $f['seo_description'], $f['show_in_footer'], $now, $now]);
        } catch (\PDOException $e) {
            if (V::isDuplicateKey($e)) {
                V::fail(['slug' => 'Another page already uses this address. Choose a different one.']);
            }
            throw $e;
        }
        return $this->get((int) $this->pdo->lastInsertId());
    }

    /**
     * Partial update. A published page cannot be saved with [NEED: ...] blanks in it unless "confirm_blanks" is true.
     */
    public function update(int $id, array $in): array
    {
        $cur = $this->row($id) ?? V::notFound('page');
        $errors = [];
        $f = $this->fields($in, $cur, $errors);
        V::failIf($errors);
        if ($cur['status'] === 'published' && ($blanks = Markup::blanks($f['body'])) && ($in['confirm_blanks'] ?? false) !== true) {
            throw new ApiException(409, 'needs_confirmation', 'This page is live and still has ' . count($blanks) . ' [NEED: ...] blank(s). Fill them in, or confirm to save anyway.', ['blanks' => implode(' | ', array_slice($blanks, 0, 5))]);
        }
        try {
            $this->pdo->prepare('UPDATE pages SET title = ?, slug = ?, body = ?, seo_title = ?, seo_description = ?, show_in_footer = ?, updated_at = ? WHERE id = ?')
                ->execute([$f['title'], $f['slug'], $f['body'], $f['seo_title'], $f['seo_description'], $f['show_in_footer'], gmdate('Y-m-d H:i:s'), $id]);
        } catch (\PDOException $e) {
            if (V::isDuplicateKey($e)) {
                V::fail(['slug' => 'Another page already uses this address. Choose a different one.']);
            }
            throw $e;
        }
        return $this->get($id);
    }

    /** Soft delete. The address is freed so another page can use it. */
    public function delete(int $id): array
    {
        $cur = $this->row($id) ?? V::notFound('page');
        $now = gmdate('Y-m-d H:i:s');
        $freed = substr((string) $cur['slug'], 0, 80) . '-deleted-' . $id;
        $this->pdo->prepare("UPDATE pages SET deleted_at = ?, slug = ?, status = 'draft', updated_at = ? WHERE id = ?")->execute([$now, $freed, $now, $id]);
        return $cur;
    }

    /**
     * Publish or unpublish. Publishing needs a title and some text, and is refused while [NEED: ...] blanks remain
     * unless $confirmBlanks is true.
     */
    public function setStatus(int $id, string $status, bool $confirmBlanks = false): array
    {
        $cur = $this->row($id) ?? V::notFound('page');
        if ($status === 'published') {
            if (trim((string) $cur['body']) === '') {
                V::fail(['body' => 'Write some text before publishing this page.']);
            }
            $blanks = Markup::blanks((string) $cur['body']);
            if ($blanks && !$confirmBlanks) {
                throw new ApiException(409, 'needs_confirmation', 'This page still has ' . count($blanks) . ' [NEED: ...] blank(s) to fill in. Publish anyway?', ['blanks' => implode(' | ', array_slice($blanks, 0, 5))]);
            }
        }
        $this->pdo->prepare('UPDATE pages SET status = ?, updated_at = ? WHERE id = ?')->execute([$status === 'published' ? 'published' : 'draft', gmdate('Y-m-d H:i:s'), $id]);
        return $this->get($id);
    }

    /**
     * The five starter pages, as DRAFTS, with outline text and [NEED: ...] blanks. Can be run once. Pages whose address is already taken are skipped.
     * @return array{created:list<array>,skipped:list<string>}
     */
    public function seedStarters(): array
    {
        if ((int) $this->pdo->query('SELECT COUNT(*) FROM pages WHERE is_starter = 1')->fetchColumn() > 0) {
            throw new ApiException(409, 'already_seeded', 'The starter pages were already created once.');
        }
        $created = [];
        $skipped = [];
        $now = gmdate('Y-m-d H:i:s');
        $ins = $this->pdo->prepare("INSERT INTO pages (title, slug, body, status, seo_title, seo_description, show_in_footer, is_starter, created_at, updated_at) VALUES (?, ?, ?, 'draft', '', '', 1, 1, ?, ?)");
        foreach (self::starters() as $slug => [$title, $body]) {
            $taken = $this->pdo->prepare('SELECT COUNT(*) FROM pages WHERE slug = ?');
            $taken->execute([$slug]);
            if ((int) $taken->fetchColumn() > 0) {
                $skipped[] = $slug;
                continue;
            }
            $ins->execute([$title, $slug, $body, $now, $now]);
            $created[] = $this->get((int) $this->pdo->lastInsertId());
        }
        if ($created === []) {
            // every address was taken: still record that the starters were handled so the button does not keep offering them
            $this->pdo->prepare("INSERT INTO pages (title, slug, body, status, seo_title, seo_description, show_in_footer, is_starter, created_at, updated_at, deleted_at) VALUES ('Starter pages', 'starter-pages-done', '', 'draft', '', '', 0, 1, ?, ?, ?)")->execute([$now, $now, $now]);
        }
        return ['created' => $created, 'skipped' => $skipped];
    }

    /** Render text without saving anything. */
    public function preview(mixed $body): array
    {
        if (!is_string($body)) {
            V::fail(['body' => 'Send the text as a string.']);
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            V::fail(['body' => 'The text is too long (at most ' . number_format(self::MAX_BODY) . ' characters).']);
        }
        return ['html' => Markup::render($body, $this->images->resolver()), 'plain' => Markup::plainText($body, 300), 'blanks' => Markup::blanks($body)];
    }

    /** A published page with this address exists (used by the menus to flag broken page links). */
    public function exists(string $slug): bool
    {
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM pages WHERE slug = ? AND status = 'published' AND deleted_at IS NULL");
        $st->execute([$slug]);
        return (int) $st->fetchColumn() > 0;
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    private function row(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM pages WHERE id = ? AND deleted_at IS NULL');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array{title:string,slug:string,body:string,seo_title:string,seo_description:string,show_in_footer:int} */
    private function fields(array $in, ?array $cur, array &$errors): array
    {
        $get = fn(string $k, mixed $default) => array_key_exists($k, $in) ? $in[$k] : $default;
        $title = $this->line($get('title', $cur['title'] ?? null), 160, true, 'title', 'The title', $errors);
        $slug = $get('slug', $cur['slug'] ?? '');
        if ((!is_string($slug) || trim($slug) === '') && $cur === null) {
            $slug = Slug::make($title);
        }
        $slug = is_string($slug) ? trim($slug) : '';
        if ($slug === '' && !isset($errors['title'])) {
            $errors['slug'] = 'Type an address for this page (English letters and digits, for example about-us).';
        } elseif ($slug !== '' && ($p = self::slugProblem($slug)) !== null) {
            $errors['slug'] = $p;
        } elseif ($slug !== '' && ($cur === null || $slug !== $cur['slug'])) {
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM pages WHERE slug = ? AND id <> ?');
            $st->execute([$slug, (int) ($cur['id'] ?? 0)]);
            if ((int) $st->fetchColumn() > 0) {
                $errors['slug'] = 'Another page already uses this address. Choose a different one.';
            }
        }
        $body = $get('body', $cur['body'] ?? '');
        if (!is_string($body)) {
            $errors['body'] = 'The text must be text.';
            $body = '';
        } else {
            $body = str_replace(["\r\n", "\r"], "\n", $body);
            if (mb_strlen($body) > self::MAX_BODY) {
                $errors['body'] = 'The text is too long (' . number_format(mb_strlen($body)) . ' characters; the limit is ' . number_format(self::MAX_BODY) . ').';
            } elseif (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body) === 1) {
                $errors['body'] = 'The text contains characters that are not allowed.';
            } elseif (!mb_check_encoding($body, 'UTF-8')) {
                $errors['body'] = 'The text is not valid UTF-8. Paste it again.';
            } else {
                $ids = Markup::imageIds($body);
                $have = $ids ? $this->images->existing($ids) : [];
                foreach ($ids as $imgId) {
                    if (!isset($have[$imgId])) {
                        $errors['body'] = 'The picture number ' . $imgId . ' does not exist. Remove the [image:' . $imgId . '] line or choose another picture.';
                        break;
                    }
                }
            }
        }
        $seoTitle = $this->line($get('seo_title', $cur['seo_title'] ?? ''), 70, false, 'seo_title', 'The search title', $errors);
        $seoDesc = $this->line($get('seo_description', $cur['seo_description'] ?? ''), 160, false, 'seo_description', 'The search description', $errors);
        $footer = $get('show_in_footer', (bool) ($cur['show_in_footer'] ?? false));
        if (!is_bool($footer)) {
            $errors['show_in_footer'] = 'Send true or false.';
            $footer = false;
        }
        return ['title' => $title, 'slug' => $slug, 'body' => $body, 'seo_title' => $seoTitle, 'seo_description' => $seoDesc, 'show_in_footer' => $footer ? 1 : 0];
    }

    private function line(mixed $v, int $max, bool $required, string $key, string $label, array &$errors): string
    {
        if ($v === null || $v === '') {
            if ($required) {
                $errors[$key] = "$label is required.";
            }
            return '';
        }
        if (!is_string($v)) {
            $errors[$key] = "$label must be text.";
            return '';
        }
        $v = trim($v);
        if (preg_match('/[\x00-\x1F\x7F<>]/', $v) === 1) {
            $errors[$key] = "$label must be plain text on one line (no < or > characters).";
            return '';
        }
        if ($v === '' && $required) {
            $errors[$key] = "$label is required.";
            return '';
        }
        if (mb_strlen($v) > $max) {
            $errors[$key] = "$label can be at most $max characters (now " . mb_strlen($v) . ').';
            return '';
        }
        return $v;
    }

    private function view(array $r, bool $withBody): array
    {
        $body = (string) $r['body'];
        $out = [
            'id' => (int) $r['id'],
            'title' => (string) $r['title'],
            'slug' => (string) $r['slug'],
            'status' => (string) $r['status'],
            'seo_title' => (string) $r['seo_title'],
            'seo_description' => (string) $r['seo_description'],
            'show_in_footer' => (int) $r['show_in_footer'] === 1,
            'blank_count' => count(Markup::blanks($body)),
            'created_at' => OrderRepository::iso((string) $r['created_at']),
            'updated_at' => OrderRepository::iso((string) $r['updated_at']),
        ];
        if ($withBody) {
            $out['body'] = $body;
            $out['blanks'] = Markup::blanks($body);
        }
        return $out;
    }

    /** Honest outlines. Nothing here states a fact about the shop: every fact is a blank the owner must fill in. @return array<string,array{0:string,1:string}> */
    private static function starters(): array
    {
        return [
            'about' => ['About us', "## About us\n\n[NEED: two or three sentences about who runs this shop and what you sell]\n\n## Why customers buy from us\n\n- [NEED: one honest reason]\n- [NEED: another honest reason]\n\n## Contact\n\n[NEED: how customers can reach you: phone, WhatsApp, email or address]"],
            'delivery' => ['Delivery', "## Delivery\n\n[NEED: the areas or districts you deliver to]\n\n## Delivery charges\n\n[NEED: your delivery charges for each area]\n\n## How long it takes\n\n[NEED: your real delivery times, or say they vary]\n\n## Tracking and problems\n\n[NEED: what a customer should do if the parcel is late or damaged]"],
            'returns' => ['Returns and refunds', "## Returns and refunds\n\n[NEED: whether you accept returns, and for how many days]\n\n## What can be returned\n\n[NEED: the condition an item must be in, and anything that cannot be returned]\n\n## How to return an item\n\n[NEED: the steps: whom to contact and how to send it back]\n\n## Refunds\n\n[NEED: how and when money is returned]"],
            'privacy' => ['Privacy policy', "## Privacy policy\n\n[NEED: the date this policy was last updated]\n\n## What we collect\n\n[NEED: the personal details you ask for at checkout, for example name, phone and address]\n\n## How we use it\n\n[NEED: the real reasons, for example to deliver orders]\n\n## Who we share it with\n\n[NEED: the courier or payment companies that receive customer details, or say none]\n\n## Your choices\n\n[NEED: how a customer can ask to see or delete their details]\n\n## Contact\n\n[NEED: who to write to about privacy]"],
            'terms' => ['Terms and conditions', "## Terms and conditions\n\n[NEED: the date these terms were last updated]\n\n## Orders\n\n[NEED: how an order is accepted and when it can be cancelled]\n\n## Prices and payment\n\n[NEED: the payment methods you accept and when payment is due]\n\n## Delivery and returns\n\n[NEED: say that delivery and returns follow your Delivery and Returns pages, if they do]\n\n## Contact\n\n[NEED: how to reach you about an order]"],
        ];
    }
}
