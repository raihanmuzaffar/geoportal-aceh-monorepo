<?php

return [
    'admin_account' => [
        'admin' => [
            'name' => env('ADMIN_NAME', 'Administrator Geoportal'),
            'email' => env('ADMIN_EMAIL', 'admin@geoportal-aceh.local'),
            'password' => env('ADMIN_PASSWORD'),
            'role' => 'admin',
        ],
        'admin_ml' => [
            'name' => env('ADMIN_ML_NAME', 'Administrator ML'),
            'email' => env('ADMIN_ML_EMAIL', 'admin.ml@geoportal-aceh.local'),
            'password' => env('ADMIN_ML_PASSWORD'),
            'role' => 'admin_ml',
        ],
    ],
    'admin' => [
        'name' => env('SEED_ADMIN_NAME', 'Geoportal Admin'),
        'email' => env('SEED_ADMIN_EMAIL', 'admin@example.invalid'),
        'password' => env('SEED_ADMIN_PASSWORD'),
    ],
    'admin_ml' => [
        'name' => env('SEED_ADMIN_ML_NAME', 'Geoportal Admin ML'),
        'email' => env('SEED_ADMIN_ML_EMAIL', 'admin-ml@example.invalid'),
        'password' => env('SEED_ADMIN_ML_PASSWORD'),
    ],
    'user' => [
        'name' => env('SEED_USER_NAME', 'Geoportal User'),
        'email' => env('SEED_USER_EMAIL', 'user@example.invalid'),
        'password' => env('SEED_USER_PASSWORD'),
    ],
    'qa_accounts' => [
        'admin' => [
            'name' => env('QA_ADMIN_NAME'),
            'email' => env('QA_ADMIN_EMAIL'),
            'password' => env('QA_ADMIN_PASSWORD'),
            'role' => 'admin',
        ],
        'admin_ml' => [
            'name' => env('QA_ADMIN_ML_NAME'),
            'email' => env('QA_ADMIN_ML_EMAIL'),
            'password' => env('QA_ADMIN_ML_PASSWORD'),
            'role' => 'admin_ml',
        ],
        'admin_ml_reviewer' => [
            'name' => env('QA_ADMIN_ML_REVIEWER_NAME'),
            'email' => env('QA_ADMIN_ML_REVIEWER_EMAIL'),
            'password' => env('QA_ADMIN_ML_REVIEWER_PASSWORD'),
            'role' => 'admin_ml',
        ],
        'operator' => [
            'name' => env('QA_OPERATOR_NAME'),
            'email' => env('QA_OPERATOR_EMAIL'),
            'password' => env('QA_OPERATOR_PASSWORD'),
            'role' => 'operator',
        ],
        'analis' => [
            'name' => env('QA_ANALIS_NAME'),
            'email' => env('QA_ANALIS_EMAIL'),
            'password' => env('QA_ANALIS_PASSWORD'),
            'role' => 'analis',
        ],
        'user' => [
            'name' => env('QA_USER_NAME'),
            'email' => env('QA_USER_EMAIL'),
            'password' => env('QA_USER_PASSWORD'),
            'role' => 'user',
        ],
    ],
];
