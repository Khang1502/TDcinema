<?php

/** PHP built-in server router for isolated MySQL QA HTTP tests only. */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
require __DIR__.'/http_race_support.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// The physical server target is checked before request middleware, route
// binding, session access or any controller can mutate application data.
qaMysqlDatabaseOrRefuse();
$app->handleRequest(Request::capture());
