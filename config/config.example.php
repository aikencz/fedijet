<?php

declare(strict_types=1);

/**
 * Fedijet configuration. Only parameters required to connect to the database
 * belong here. All other configuration lives in the database (table "config").
 */

return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 5432,
        'dbname' => 'fedijet',
        'user' => 'postgres',
        'password' => 'CHANGE_ME',
        'options' => [],
    ],
];
