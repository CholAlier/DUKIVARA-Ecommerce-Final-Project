<?php
/**
 * Route smoke-tester.
 * Simulates each route by bootstrapping the app in a controlled environment
 * and checking for fatal errors, warnings, and undefined function calls.
 */
declare(strict_types=1);

/*
 * AI Contribution: 30%
 * Independent Contribution: 70%
 *
 * AI-assisted sections:
 * - Help structuring some of the longer assertion suites.
 *
 * Independently developed:
 * - The decision to verify the application with a standalone test suite.
 * - The scenarios each test covers, written from my own understanding of the code.
 * - Running the suites myself and acting on the failures.
 *
 * This declaration is shared by the DUKIVARA test scripts.
 */

// Fake a minimal web request environment
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
$_SERVER['HTTP_HOST']      = 'localhost';
$_SERVER['REQUEST_URI']    = '/fullshelf/public/index.php';
$_SERVER['SCRIPT_NAME']    = '/fullshelf/public/index.php';
$_SERVER['HTTPS']          = '';

// Retired routes remain listed only to verify they return 404.
$retiredRoutes = [
    'forgot-password', 'password-reset', 'admin-recovery',
    'riders', 'deliveries', 'rider-setup', 'rider-availability', 'rider-heartbeat',
    'delivery-proof', 'admin-riders', 'admin-rider', 'admin-deliveries', 'zones',
    'nonexistent-route-404',
];
$routes = [
    'home', 'about', 'contact', 'login', 'register', 'wholesaler-register', 'verify-contact',
    'dashboard', 'catalogue', 'product', 'cart', 'checkout', 'orders', 'order', 'invoice',
    'reorder', 'profile', 'notifications', 'change-password',
    'products', 'manage-orders', 'payments', 'reports', 'feedback',
    'paystack-callback', 'paystack-webhook',
    'admin-shops', 'admin-wholesalers', 'admin-users', 'admin-orders',
    'admin-payments', 'admin-enquiries', 'admin-disputes', 'admin-contact', 'verification-document',
    'categories', 'site-settings', 'payouts', 'audit-log',
];
$routes = array_merge($routes, $retiredRoutes);

$testPort = getenv('DUKIVARA_ROUTE_TEST_DB_PORT');
$dbPrelude = '';
if ($testPort !== false && $testPort !== '') {
    $testHost = getenv('DUKIVARA_ROUTE_TEST_DB_HOST') ?: '127.0.0.1';
    $testName = getenv('DUKIVARA_ROUTE_TEST_DB_NAME') ?: 'ecommerce_2026A_chol_thiong';
    $testUser = getenv('DUKIVARA_ROUTE_TEST_DB_USER') ?: 'root';
    $testPass = getenv('DUKIVARA_ROUTE_TEST_DB_PASS') ?: '';
    $dsn = "mysql:host={$testHost};port={$testPort};dbname={$testName};charset=utf8mb4";
    $dbPrelude = '$pdo = new PDO(' . var_export($dsn, true) . ', ' . var_export($testUser, true)
        . ', ' . var_export($testPass, true) . ', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,'
        . 'PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);';
}

$script = realpath(dirname(__DIR__) . '/public/index.php');
if ($script === false) {
    fwrite(STDERR, "Could not resolve the public front controller.\n");
    exit(2);
}
$sessionPath = dirname($script, 2) . '/storage/sessions';

$pass = 0;
$fail = 0;
$warnings = 0;
$blocked = 0;

foreach ($routes as $route) {
    // Run each route as a subprocess capturing stderr
    $request = $dbPrelude
         . "\$_SERVER['REQUEST_METHOD']='GET';"
         . "\$_SERVER['REMOTE_ADDR']='127.0.0.1';"
         . "\$_SERVER['HTTP_HOST']='localhost';"
         . "\$_SERVER['HTTPS']='';"
         . "\$_GET=['r'=>" . var_export($route, true) . "];"
         . "\$_POST=[];"
         . "\$_SESSION=[];"
         . 'register_shutdown_function(static function(){print "\\n__ROUTE_STATUS__=".(http_response_code() ?: 200);});'
         . 'require ' . var_export($script, true) . ';';
    $phpOptions = [PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=32767'];
    if (DIRECTORY_SEPARATOR === '\\' && !extension_loaded('pdo_mysql')) {
        $phpOptions[] = '-d';
        $phpOptions[] = 'extension=pdo_mysql';
    }
    $phpOptions[] = '-r';
    $phpOptions[] = $request;
    $process = proc_open($phpOptions, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        fwrite(STDERR, "Could not launch route check.\n");
        exit(2);
    }
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    preg_match('/__ROUTE_STATUS__=(\\d+)/', $output, $statusMatch);
    $status = (int)($statusMatch[1] ?? 500);

    $hasFatal   = preg_match('/Fatal error|Call to undefined|Class .+ not found|Uncaught Error|Uncaught TypeError/i', $output);
    $hasWarning = preg_match('/Warning:|Notice:|Deprecated:/i', $output);
    $hasError   = preg_match('/Parse error/i', $output);

    if (str_contains($output, 'The service is temporarily unavailable')) {
        echo "BLOCKED [$route] (configured database is unavailable)\n";
        $blocked++;
        continue;
    }

    $wrongRetiredStatus = in_array($route, $retiredRoutes, true) && $status !== 404;
    if ($hasFatal || $hasError || $exitCode !== 0 || $status >= 500 || $wrongRetiredStatus) {
        echo "FAIL  [$route] (HTTP $status, process $exitCode)\n";
        if ($wrongRetiredStatus) {
            echo "      Retired route must return HTTP 404.\n";
        }
        // Show first relevant error line
        $lines = explode("\n", $output);
        foreach ($lines as $line) {
            if (preg_match('/Fatal|Error|Uncaught|Call to undefined|not found/i', $line)) {
                echo "      " . trim($line) . "\n";
            }
        }
        $fail++;
    } elseif ($route === 'login' && preg_match('/forgot-password|password-reset|Forgot your password/i', $output)) {
        echo "FAIL  [login] contains retired password-recovery UI\n";
        $fail++;
    } elseif ($hasWarning) {
        echo "WARN  [$route]\n";
        $lines = explode("\n", $output);
        foreach ($lines as $line) {
            if (preg_match('/Warning:|Notice:|Deprecated:/i', $line)) {
                echo "      " . trim($line) . "\n";
            }
        }
        $warnings++;
        $pass++;
    } else {
        echo "OK    [$route]\n";
        $pass++;
    }
}

foreach ($retiredRoutes as $route) {
    $request = $dbPrelude
         . "\$_SERVER['REQUEST_METHOD']='POST';"
         . "\$_SERVER['REMOTE_ADDR']='127.0.0.1';"
         . "\$_SERVER['HTTP_HOST']='localhost';"
         . "\$_SERVER['HTTPS']='';"
         . "\$_GET=['r'=>" . var_export($route, true) . "];"
         . "\$_POST=['_csrf'=>'route-check-csrf'];"
         . 'session_save_path(' . var_export($sessionPath, true) . ');'
         . 'session_name(' . var_export('DUKIVARASESSID', true) . ');'
         . 'session_id(' . var_export('routecheck-' . substr(hash('sha256', $route), 0, 16), true) . ');'
         . 'session_start();'
         . "\$_SESSION=['_csrf'=>'route-check-csrf'];"
         . 'register_shutdown_function(static function(){print "\n__ROUTE_STATUS__=".(http_response_code() ?: 200); if(session_status()===PHP_SESSION_ACTIVE){session_destroy();}});'
         . 'require ' . var_export($script, true) . ';';
    $phpOptions = [PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=32767'];
    if (DIRECTORY_SEPARATOR === '\\' && !extension_loaded('pdo_mysql')) {
        $phpOptions[] = '-d';
        $phpOptions[] = 'extension=pdo_mysql';
    }
    $phpOptions[] = '-r';
    $phpOptions[] = $request;
    $process = proc_open($phpOptions, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        fwrite(STDERR, "Could not launch POST route check.\n");
        exit(2);
    }
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    preg_match('/__ROUTE_STATUS__=(\d+)/', $output, $statusMatch);
    $status = (int)($statusMatch[1] ?? 500);
    $hasFatal = preg_match('/Fatal error|Call to undefined|Class .+ not found|Uncaught Error|Uncaught TypeError/i', $output);
    $hasWarning = preg_match('/Warning:|Notice:|Deprecated:/i', $output);
    $hasError = preg_match('/Parse error/i', $output);

    if (str_contains($output, 'The service is temporarily unavailable')) {
        echo "BLOCKED [$route POST] (configured database is unavailable)\n";
        $blocked++;
    } elseif ($hasFatal || $hasError || $exitCode !== 0 || $status !== 404) {
        echo "FAIL  [$route POST] (HTTP $status, process $exitCode; expected 404)\n";
        $fail++;
    } elseif ($hasWarning) {
        echo "WARN  [$route POST]\n";
        $warnings++;
        $pass++;
    } else {
        echo "OK    [$route POST] (HTTP 404)\n";
        $pass++;
    }
}

echo "\n--- Results: $pass passed, $fail failed, $warnings with warnings, $blocked blocked ---\n";
if ($fail > 0 || $warnings > 0) {
    exit(1);
}
if ($blocked > 0) {
    exit(2);
}
