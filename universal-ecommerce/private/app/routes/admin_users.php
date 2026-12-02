<?php
declare(strict_types=1);

use App\Auth\Bridge;
use App\Auth\Guard;
use App\Auth\UsersController;
use App\Http\Router;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

return static function (Router $r): void {
    Bridge::useRouter($r);
    $perm = ['permission' => 'users.manage'];
    Guard::route('GET', '/api/v1/admin/users', $perm, [UsersController::class, 'index']);
    Guard::route('POST', '/api/v1/admin/users', $perm, [UsersController::class, 'create']);
    Guard::route('PATCH', '/api/v1/admin/users/{id}', $perm, [UsersController::class, 'update']);
    Guard::route('POST', '/api/v1/admin/users/{id}/reset-password', $perm, [UsersController::class, 'resetPassword']);
};
