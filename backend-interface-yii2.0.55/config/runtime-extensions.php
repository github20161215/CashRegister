<?php

declare(strict_types=1);

return [
    'common' => [
        'json',
        'openssl',
        'sodium',
        'intl',
        'pdo_mysql',
        'mbstring',
        'gd',
        'curl',
        'zip',
        'fileinfo',
        'dom',
        'xml',
    ],
    'cloud' => [
        'opcache',
        'redis',
    ],
    'windows' => [
        'opcache',
    ],
];
