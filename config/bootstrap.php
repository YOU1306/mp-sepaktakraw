<?php

return [
    'super_admin' => [
        'user_id' => env('SUPER_ADMIN_USER_ID', 'SA000001'),
        'name' => env('SUPER_ADMIN_NAME', 'Super Admin'),
        'email' => env('SUPER_ADMIN_EMAIL'),
        'password' => env('SUPER_ADMIN_PASSWORD'),
    ],
];
