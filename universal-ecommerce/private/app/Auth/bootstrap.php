<?php
declare(strict_types=1);

// Loads every task 02 class. Route files and scripts require this one file.
foreach (['HttpResult', 'Bridge', 'Http', 'Permissions', 'Passwords', 'Audit', 'Throttle', 'Session', 'Users', 'Guard', 'AuthController', 'UsersController'] as $f) {
    require_once __DIR__ . '/' . $f . '.php';
}
