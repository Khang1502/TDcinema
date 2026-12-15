<?php

/** Shared HTTP helpers for isolated MySQL QA race runners. */

use Symfony\Component\Process\Process;

function qaMysqlDatabaseOrRefuse(): string
{
    $connection = \Illuminate\Support\Facades\DB::connection();
    $database = $connection->getDatabaseName();
    $qaDataDir = realpath(base_path('storage/app/qa/mysql-ticket-race-data'));
    if ($connection->getDriverName() !== 'mysql'
        || ! preg_match('/^tdcinema_qa_[a-zA-Z0-9_]+$/', $database)
        || (string) $connection->getConfig('port') !== '3318'
        || ! in_array($connection->getConfig('host'), ['127.0.0.1', 'localhost'], true)
        || ! $qaDataDir) {
        fwrite(STDERR, "Refusing HTTP race outside the isolated MySQL QA server.\n");
        exit(2);
    }

    // Only after the connection settings pass do we query the server's physical datadir.
    $serverDataDir = realpath((string) $connection->selectOne('SELECT @@datadir AS path')->path);
    if ($serverDataDir !== $qaDataDir) {
        fwrite(STDERR, "Refusing HTTP race outside the isolated MySQL QA datadir.\n");
        exit(2);
    }

    return $database;
}

function qaLockWaiters(string $database, string $table, int $rowId): int
{
    return (int) \Illuminate\Support\Facades\DB::selectOne(
        'SELECT COUNT(DISTINCT waits.REQUESTING_ENGINE_TRANSACTION_ID) AS total
         FROM performance_schema.data_lock_waits AS waits
         INNER JOIN performance_schema.data_locks AS requested
           ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
         WHERE requested.OBJECT_SCHEMA = ? AND requested.OBJECT_NAME = ?
           AND requested.INDEX_NAME = ? AND requested.LOCK_DATA = ?',
        [$database, $table, 'PRIMARY', (string) $rowId]
    )->total;
}

function qaHttp(CurlHandle $handle, string $url, string $method = 'GET',
    array $form = [], array $headers = []): array
{
    curl_setopt($handle, CURLOPT_URL, $url);
    curl_setopt($handle, CURLOPT_HTTPHEADER, $headers);
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($form));
    } else {
        curl_setopt($handle, CURLOPT_HTTPGET, true);
    }
    $body = curl_exec($handle);
    if ($body === false) {
        throw new RuntimeException('HTTP request failed: '.curl_error($handle));
    }

    return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $body];
}

function qaCsrf(string $html): string
{
    if (! preg_match('/<meta name="csrf-token" content="([^"]+)"/', $html, $match)) {
        throw new RuntimeException('CSRF token missing from HTTP page.');
    }

    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

function qaSession(string $base, string $email, string $password,
    string $detailPath, string $marker): array
{
    $handle = curl_init();
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    [$status, $loginPage] = qaHttp($handle, $base.'/login');
    if ($status !== 200) {
        throw new RuntimeException('Login page HTTP '.$status);
    }
    [$status] = qaHttp($handle, $base.'/login', 'POST', [
        '_token' => qaCsrf($loginPage), 'email' => $email, 'password' => $password,
    ]);
    if ($status !== 302) {
        throw new RuntimeException('Staff login HTTP '.$status);
    }
    [$status, $detail] = qaHttp($handle, $base.$detailPath);
    if ($status !== 200 || ! str_contains($detail, $marker)) {
        throw new RuntimeException('Authenticated detail HTTP '.$status);
    }

    return [$handle, qaCsrf($detail)];
}

function qaWaitForServers(array $servers): void
{
    foreach ($servers as $port => $server) {
        $deadline = microtime(true) + 10;
        do {
            if (! $server->isRunning()) {
                throw new RuntimeException('HTTP server '.$port.' exited: '.$server->getErrorOutput());
            }
            $handle = curl_init('http://127.0.0.1:'.$port.'/up');
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 250, CURLOPT_TIMEOUT_MS => 500]);
            curl_exec($handle);
            $ready = curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200;
            curl_close($handle);
            if ($ready) {
                break;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        if (! $ready) {
            throw new RuntimeException('HTTP server '.$port.' did not become ready.');
        }
    }
}

function qaStartServers(array $ports, string $database, array $extraEnv = []): array
{
    $servers = [];
    try {
        foreach ($ports as $port) {
            $qaAppUrl = $extraEnv['APP_URL'] ?? 'http://127.0.0.1:'.$port;
            $env = array_merge($extraEnv, ['APP_ENV' => 'local', 'APP_DEBUG' => 'false',
                'APP_URL' => $qaAppUrl,
                'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3318',
                'DB_DATABASE' => $database, 'DB_URL' => '', 'DB_SOCKET' => '',
                'SESSION_DRIVER' => 'database',
                'CACHE_STORE' => 'file']);
            $server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port,
                '-t', 'public', 'tests/qa/http_guard_router.php'], base_path(), $env);
            $server->setTimeout(null);
            $server->start();
            $servers[$port] = $server;
        }
    } catch (Throwable $error) {
        foreach ($servers as $server) {
            if ($server->isRunning()) {
                $server->stop(1);
            }
        }
        throw $error;
    }

    return $servers;
}

function qaNotifications(string $html): array
{
    if (! preg_match('/<script type="application\/json" id="td-notification-data">(.*?)<\/script>/s',
        $html, $match)) {
        throw new RuntimeException('Notification payload missing from detail page.');
    }
    $notices = json_decode($match[1], true);
    if (! is_array($notices)) {
        throw new RuntimeException('Notification payload is not JSON.');
    }

    return $notices;
}
