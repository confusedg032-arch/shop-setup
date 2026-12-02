<?php
declare(strict_types=1);

namespace App\Orders;

/** What the order service needs from the product catalog (task 04). Prices always come from here, never from a request. */
interface CatalogPort
{
    /**
     * One cart line, read fresh from the database.
     * @return array{ok:true,product_id:int,variant_id:?int,name:string,variant_label:?string,sku:?string,unit_price:string,cost_cents:?int,thumbnail:?string}
     *       | array{ok:false,reason:string}   reason is a short message safe to show to the customer
     */
    public function line(int $productId, ?int $variantId): array;
}
