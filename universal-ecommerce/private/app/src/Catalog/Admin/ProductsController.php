<?php
declare(strict_types=1);

namespace App\Catalog\Admin;

use App\Auth\Audit;
use App\Auth\Http;
use App\Catalog\Products;
use App\Catalog\Stock;
use App\Catalog\Variants;

final class ProductsController
{
    public static function index(array $params, array $auth): void
    {
        [$page, $per] = Http::paging();
        $f = [];
        foreach (['search', 'status', 'stock', 'sort'] as $k) {
            if (isset($_GET[$k]) && is_string($_GET[$k]) && $_GET[$k] !== '') {
                $f[$k] = $_GET[$k];
            }
        }
        // The admin table sends its search box as q; the first products API used search. Accept both.
        if (!isset($f['search']) && isset($_GET['q']) && is_string($_GET['q']) && $_GET['q'] !== '') {
            $f['search'] = $_GET['q'];
        }
        if (isset($_GET['category_id']) && $_GET['category_id'] !== '') {
            $cid = Support::intOrNull($_GET['category_id']);
            if ($cid === null || $cid < 1) {
                Http::fail(422, 'validation_failed', 'Please fix the highlighted fields.', ['category_id' => 'Category must be a number.']);
            }
            $f['category_id'] = $cid;
        }
        Http::ok(Products::make()->list($f, $page, $per));
    }

    public static function show(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'product');
        Http::ok(Products::make()->get($id) ?? self::missing());
    }

    public static function create(array $params, array $auth): void
    {
        $p = Products::make()->create(Http::body(), Support::userId($auth));
        Audit::log(Audit::PRODUCT_CREATED, Support::userId($auth), 'id ' . $p['id'] . ' ' . Support::label($p['name']));
        Http::ok($p, 201);
    }

    public static function update(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'product');
        $body = Http::body();
        $p = Products::make()->update($id, $body);
        Audit::log(Audit::PRODUCT_CHANGED, Support::userId($auth), 'id ' . $id . ' fields ' . implode(',', array_slice(array_keys($body), 0, 10)));
        Http::ok($p);
    }

    public static function delete(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'product');
        $name = Products::make()->softDelete($id);
        Audit::log(Audit::PRODUCT_DELETED, Support::userId($auth), 'id ' . $id . ' ' . Support::label($name));
        Http::ok(['deleted' => true]);
    }

    public static function status(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'product');
        $body = Http::body();
        $p = Products::make()->setStatus($id, $body['status'] ?? null);
        Audit::log(Audit::PRODUCT_CHANGED, Support::userId($auth), 'id ' . $id . ' status ' . $p['status']);
        Http::ok($p);
    }

    public static function saveVariants(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'product');
        $body = Http::body();
        $p = Variants::make()->save($id, $body, Support::userId($auth));
        Audit::log(Audit::PRODUCT_CHANGED, Support::userId($auth), 'id ' . $id . ' options and variants (' . count($p['variants']) . ' variants)');
        Http::ok($p);
    }

    public static function adjustStock(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'product');
        $body = Http::body();
        $errors = [];
        $change = Support::intOrNull($body['change'] ?? null);
        if ($change === null || $change === 0) {
            $errors['change'] = 'Enter a whole number that is not zero (use a minus sign to remove stock).';
        }
        $reason = is_string($body['reason'] ?? null) ? $body['reason'] : '';
        if (!in_array($reason, Stock::ADJUST_REASONS, true)) {
            $errors['reason'] = 'Choose a reason.';
        }
        $note = is_string($body['note'] ?? null) ? trim($body['note']) : '';
        if ($note === '' || mb_strlen($note) > 255) {
            $errors['note'] = 'Write a short note (up to 255 characters).';
        }
        $variantId = null;
        if (isset($body['variant_id']) && $body['variant_id'] !== null && $body['variant_id'] !== '') {
            $variantId = Support::intOrNull($body['variant_id']);
            if ($variantId === null || $variantId < 1) {
                $errors['variant_id'] = 'Choose a variant.';
            }
        }
        if ($errors) {
            Http::fail(422, 'validation_failed', 'Please fix the highlighted fields.', $errors);
        }
        $products = Products::make();
        if ($products->row($id) === null) {
            Http::fail(404, 'not_found', 'That product does not exist.');
        }
        $res = Stock::make()->adjust($id, $variantId, (int) $change, $reason, $note, Support::userId($auth));
        if (!$res->ok) {
            $field = match ($res->code) {
                'not_enough_stock' => 'change',
                'not_found' => 'variant_id',
                default => 'change',
            };
            $msg = $res->code === 'not_enough_stock'
                ? 'Stock cannot go below zero. ' . ($res->available !== null ? "Only {$res->available} in stock." : '')
                : $res->message;
            Http::fail($res->code === 'not_found' ? 404 : 422, $res->code === 'not_found' ? 'not_found' : 'validation_failed', trim($msg), [$field => trim($msg)]);
        }
        Audit::log(Audit::STOCK_ADJUSTED, Support::userId($auth), 'product ' . $id . ($variantId ? ' variant ' . $variantId : '') . ' change ' . $change . ' ' . $reason);
        Http::ok(['quantity_after' => $res->available, 'product' => $products->get($id)]);
    }

    public static function lowStock(array $params, array $auth): void
    {
        [$page, $per] = Http::paging();
        Http::ok(Products::make()->lowStock($page, $per));
    }

    private static function missing(): never
    {
        Http::fail(404, 'not_found', 'That product does not exist.');
    }
}
