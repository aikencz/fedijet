<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use Fedijet\App;
use Fedijet\Config;
use Fedijet\Container;
use Fedijet\Http\Request;

(new App(new Container(Config::load(__DIR__ . '/../config/config.php'))))
    ->run(Request::fromGlobals())
    ->send();
