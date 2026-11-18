<?php

// Código de ejemplo

declare(strict_types=1);

return [
    'database' => [
        'server'   => $_ENV['DB_HOST'],
        'database' => $_ENV['DB_NAME'],
        'username' => $_ENV['DB_USER'],
        'password' => $_ENV['DB_PASSWORD'],
    ]
];
