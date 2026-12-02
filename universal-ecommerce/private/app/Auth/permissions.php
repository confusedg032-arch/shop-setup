<?php
// The one central permission map. Add new permission names here and nowhere else.
// Later tasks check these names with App\Auth\Guard (option 'permission').
return [
    'permissions' => [
        'dashboard.view',
        'products.manage',
        'orders.manage',
        'coupons.manage',
        'customers.view',
        'payments.settings',
        'notifications.settings',
        'chat.settings',
        'appearance.manage',
        'content.manage',
        'settings.manage',
        'users.manage',
    ],
    'roles' => [
        'owner' => ['*'], // everything
        'staff' => [
            'dashboard.view',
            'products.manage',
            'orders.manage',
            'coupons.manage',
            'customers.view',
        ],
    ],
    // Permissions a staff role must never hold (checked by the permission test).
    'never_for_staff' => [
        'payments.settings',
        'notifications.settings',
        'chat.settings',
        'appearance.manage',
        'settings.manage',
        'users.manage',
    ],
];
