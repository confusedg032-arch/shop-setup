<?php
declare(strict_types=1);
// Used by coupons_test.php: places one order with a coupon, waiting for a "go" file so workers start together.
// Usage: php coupon_race_worker.php DBFILE PRODUCT_ID PHONE CODE GOFILE
require dirname(__DIR__, 2) . '/app/bootstrap.php';
use App\Orders\{DbCatalog, DbStock, OrderService, OrderSettings};
date_default_timezone_set('UTC');
[$_, $db, $pid, $phone, $code, $go] = $argv;
$pdo = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA busy_timeout = 15000');
\App\Core\Logger::configure(sys_get_temp_dir() . '/coupon-race-logs');
\App\Coupons\Wiring::register($pdo, true);
$svc = new OrderService($pdo, new DbCatalog($pdo), new DbStock($pdo), new OrderSettings(fn() => null));
while (!file_exists($go)) { usleep(1000); }
try {
    $r = $svc->create(['lines' => [['product_id' => (int) $pid, 'quantity' => 1]], 'customer_name' => 'Racer', 'phone' => $phone, 'coupon_code' => $code,
        'address_line' => 'x', 'area' => 'y', 'district' => 'z', 'payment_method' => 'cod', 'payment_mode' => 'none']);
    echo $r['ok'] ? 'OK' : 'FAIL ' . $r['problems'][0]['message'];
} catch (Throwable $e) {
    echo 'ERROR ' . get_class($e) . ': ' . $e->getMessage();
}
