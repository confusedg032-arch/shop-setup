<?php
declare(strict_types=1);

use App\Auth\Bridge;
use App\Auth\Guard;
use App\Catalog\Admin\CategoriesController as Cat;
use App\Catalog\Admin\ImagesController as Img;
use App\Catalog\Admin\ProductsController as Prod;
use App\Http\Router;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

// Task 04: categories, products, variants, stock, photos. Every route needs login and products.manage; unsafe methods also need the CSRF header.
return static function (Router $r): void {
    Bridge::useRouter($r);
    $perm = ['permission' => 'products.manage'];
    $b = '/api/v1/admin';

    Guard::route('GET', "$b/categories", $perm, [Cat::class, 'index']);
    Guard::route('POST', "$b/categories", $perm, [Cat::class, 'create']);
    Guard::route('POST', "$b/categories/reorder", $perm, [Cat::class, 'reorder']);
    Guard::route('PATCH', "$b/categories/{id:\\d+}", $perm, [Cat::class, 'update']);
    Guard::route('DELETE', "$b/categories/{id:\\d+}", $perm, [Cat::class, 'delete']);

    Guard::route('GET', "$b/products", $perm, [Prod::class, 'index']);
    Guard::route('POST', "$b/products", $perm, [Prod::class, 'create']);
    Guard::route('GET', "$b/products/{id:\\d+}", $perm, [Prod::class, 'show']);
    Guard::route('PATCH', "$b/products/{id:\\d+}", $perm, [Prod::class, 'update']);
    Guard::route('DELETE', "$b/products/{id:\\d+}", $perm, [Prod::class, 'delete']);
    Guard::route('POST', "$b/products/{id:\\d+}/status", $perm, [Prod::class, 'status']);
    Guard::route('PUT', "$b/products/{id:\\d+}/variants", $perm, [Prod::class, 'saveVariants']);
    Guard::route('POST', "$b/products/{id:\\d+}/stock", $perm, [Prod::class, 'adjustStock']);
    Guard::route('GET', "$b/stock/low", $perm, [Prod::class, 'lowStock']);

    Guard::route('POST', "$b/products/{id:\\d+}/images", $perm, [Img::class, 'upload']);
    Guard::route('POST', "$b/products/{id:\\d+}/images/reorder", $perm, [Img::class, 'reorder']);
    Guard::route('PATCH', "$b/products/{id:\\d+}/images/{imageId:\\d+}", $perm, [Img::class, 'update']);
    Guard::route('POST', "$b/products/{id:\\d+}/images/{imageId:\\d+}/primary", $perm, [Img::class, 'primary']);
    Guard::route('DELETE', "$b/products/{id:\\d+}/images/{imageId:\\d+}", $perm, [Img::class, 'delete']);
};
