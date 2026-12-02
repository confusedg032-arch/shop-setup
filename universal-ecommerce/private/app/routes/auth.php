<?php
declare(strict_types=1);

use App\Auth\AuthController;
use App\Auth\Bridge;
use App\Auth\Guard;
use App\Http\Router;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

return static function (Router $r): void {
    Bridge::useRouter($r);
    Guard::route('POST', '/api/v1/auth/login', ['public' => true], [AuthController::class, 'login']);
    Guard::route('POST', '/api/v1/auth/logout', ['allow_must_change' => true], [AuthController::class, 'logout']);
    Guard::route('GET', '/api/v1/auth/me', ['allow_must_change' => true], [AuthController::class, 'me']);
    Guard::route('POST', '/api/v1/auth/change-password', ['allow_must_change' => true], [AuthController::class, 'changePassword']);
};
