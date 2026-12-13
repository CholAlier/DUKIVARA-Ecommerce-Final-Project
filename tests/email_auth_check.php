<?php
/**
 * Email-and-password authentication lifecycle test.
 *
 * Verifies that every account type signs in with a registered email address and
 * password only, that phone numbers are rejected as a sign-in identifier, that
 * email addresses are validated and unique, that a new email becomes active
 * only after verification. Legacy rider accounts remain stored but cannot authenticate.
 *
 * The test inserts its own throwaway accounts and removes them again. It never
 * touches existing accounts, roles, relationships or passwords.
 */
declare(strict_types=1);

/*
 * AI Contribution: 13%
 * Independent Contribution: 87%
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

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
$_SERVER['HTTPS']          = '';
$_GET = ['r' => 'home'];
$_POST = [];
require dirname(__DIR__) . '/app/dukivara_loader.php';

final class EmailAuthTestTransport implements EmailTransport
{
    public array $messages = [];

    public function isConfigured(): bool
    {
        return true;
    }

    public function send(string $to, string $subject, string $textBody): void
    {
        $this->messages[] = ['to' => $to, 'subject' => $subject, 'body' => $textBody];
    }
}

$pass = 0;
$fail = 0;
function auth_check(string $description, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        echo "  PASS  {$description}\n";
        $pass++;
    } else {
        echo "  FAIL  {$description}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
        $fail++;
    }
}

$pdo           = db();
$emailTransport = new EmailAuthTestTransport();
$notifier      = new AuthNotifier(
    ['app' => ['base_url' => 'https://dukivara.test/public', 'environment' => 'local'], 'auth' => []],
    $emailTransport
);
$hashKey = str_repeat('a', 64);
$limiter  = new RateLimiter($pdo, $hashKey);
$accounts = new AccountService($pdo, $notifier);
$contactVerification = new ContactVerificationService($pdo, $notifier, $limiter, $hashKey);

$suffix = bin2hex(random_bytes(4));
$testIp = '10.' . random_int(1, 254) . '.' . random_int(1, 254) . '.' . random_int(1, 254);
$email  = static fn (string $role): string => "{$role}-{$suffix}@example.test";
$phoneBase = random_int(100000000, 899999999);
$phone  = [];
$i = 0;
foreach (['admin', 'wholesaler', 'rider', 'shop'] as $role) {
    $phone[$role] = '+233' . (string)($phoneBase + $i);
    $i++;
}
$currentPassword = 'AuthFixture!7pQ4vN9x';
$userId = [];

echo "=== SETUP ===\n";
$cleanup = static function () use ($pdo, $suffix, $hashKey, $testIp): void {
    $stmt = $pdo->prepare('SELECT id FROM fp_users WHERE email LIKE ?');
    $stmt->execute(["%-{$suffix}@example.test"]);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if ($ids !== []) {
        $in = implode(',', array_map('intval', $ids));
        $pdo->exec("DELETE FROM fp_auth_credentials WHERE user_id IN ({$in})");
        $hasRiderPresence = (int)$pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fp_rider_presence'"
        )->fetchColumn() > 0;
        if ($hasRiderPresence) {
            $pdo->exec("DELETE FROM fp_rider_presence WHERE rider_id IN ({$in})");
        }
        $pdo->exec("DELETE FROM fp_audit_logs WHERE user_id IN ({$in})
            OR (entity_type='user' AND entity_id IN ({$in}))");
        $pdo->exec("DELETE FROM fp_users WHERE id IN ({$in})");
    }

    $fixtureEmails = [
        "admin-{$suffix}@example.test",
        "wholesaler-{$suffix}@example.test",
        "rider-{$suffix}@example.test",
        "shop-{$suffix}@example.test",
        "changed-{$suffix}@example.test",
        "register-shop-{$suffix}@example.test",
        "register-wholesaler-{$suffix}@example.test",
        "weak-{$suffix}@example.test",
        "setup-success-{$suffix}@example.test",
        "setup-expired-{$suffix}@example.test",
        "setup-attempts-{$suffix}@example.test",
    ];
    $identifierHashes = [];
    foreach (array_unique([$hashKey, auth_hash_key()]) as $key) {
        foreach ($fixtureEmails as $fixtureEmail) {
            $identifierHashes[] = hash_hmac('sha256', $fixtureEmail, $key);
        }
    }
    $identifierHashes = array_values(array_unique($identifierHashes));
    $placeholders = implode(',', array_fill(0, count($identifierHashes), '?'));
    $stmt = $pdo->prepare(
        "DELETE FROM fp_login_attempts WHERE action='contact_verification_request'
         AND identifier_hash IN ({$placeholders})"
    );
    $stmt->execute($identifierHashes);
    $stmt = $pdo->prepare(
        "DELETE FROM fp_login_attempts WHERE ip_address=?
         AND action IN ('contact_verification_request','contact_verify')"
    );
    $stmt->execute([$testIp]);
};
$cleanup();
register_shutdown_function($cleanup);

$runFrontController = static function (string $route, array $post, array $session = []) use ($suffix, $testIp): array {
    $post = ['_csrf' => 'email-auth-csrf'] + $post;
    $script = realpath(dirname(__DIR__) . '/public/index.php');
    if ($script === false) {
        throw new RuntimeException('Could not resolve the public front controller.');
    }
    $sessionPath = dirname($script, 2) . '/storage/sessions';
    $session = ['_csrf' => 'email-auth-csrf'] + $session;
    $request = "\$_SERVER['REQUEST_METHOD']='POST';"
        . "\$_SERVER['REMOTE_ADDR']=" . var_export($testIp, true) . ";"
        . "\$_SERVER['HTTP_HOST']='localhost';"
        . "\$_SERVER['HTTPS']='';"
        . "\$_GET=['r'=>" . var_export($route, true) . "];"
        . "\$_POST=" . var_export($post, true) . ";"
        . 'session_save_path(' . var_export($sessionPath, true) . ');'
        . 'session_name(' . var_export('DUKIVARASESSID', true) . ');'
        . 'session_id(' . var_export('emailauth-' . substr(hash('sha256', $route . $suffix), 0, 16), true) . ');'
        . 'session_start();'
        . "\$_SESSION=" . var_export($session, true) . ";"
        . 'register_shutdown_function(static function(){if(session_status()===PHP_SESSION_ACTIVE){session_destroy();}});'
        . 'require ' . var_export($script, true) . ';';
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=32767', '-r', $request],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not launch the registration route check.');
    }
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['output' => $output, 'exit_code' => proc_close($process)];
};
$checkFrontControllerLogin = static function (
    string $label,
    int $expectedUserId,
    string $emailAddress,
    string $password
) use ($pdo, $runFrontController): void {
    $result = $runFrontController('login', [
        'email' => $emailAddress,
        'password' => $password,
    ]);
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM fp_audit_logs
         WHERE action='login' AND entity_type='user' AND entity_id=?"
    );
    $stmt->execute([$expectedUserId]);
    auth_check($label, (int)$stmt->fetchColumn() === 1, $result['output']);
};

$insert = $pdo->prepare(
    "INSERT INTO fp_users(role,wholesaler_id,name,phone,phone_e164,email,email_verified_at,password_hash,status)
     VALUES(?,NULL,?,?,?,?,NOW(),?,'verified')"
);
foreach (['admin', 'wholesaler', 'rider', 'shop'] as $role) {
    $insert->execute([$role, ucfirst($role) . ' Lifecycle', $phone[$role], $phone[$role], $email($role),
        password_hash($currentPassword, PASSWORD_DEFAULT)]);
    $userId[$role] = (int)$pdo->lastInsertId();
}
auth_check('Three active-role accounts and one legacy rider fixture created', count($userId) === 4);

echo "\n=== EMAIL SIGN-IN FOR ACTIVE ROLES ===\n";
foreach (['shop', 'wholesaler', 'admin'] as $role) {
    $user = $accounts->authenticate($email($role), $currentPassword);
    auth_check("{$role} signs in with its registered email and password",
        $user !== null && $user['role'] === $role, 'result: ' . ($user['role'] ?? 'null'));
}
auth_check('A legacy rider cannot authenticate with valid credentials',
    $accounts->authenticate($email('rider'), $currentPassword) === null);
$mixedCase = strtoupper($email('shop'));
auth_check('Email sign-in is case-insensitive',
    $accounts->authenticate($mixedCase, $currentPassword) !== null);
auth_check('A wrong password is rejected',
    $accounts->authenticate($email('shop'), 'WrongPass123!') === null);
auth_check('An unknown email is rejected',
    $accounts->authenticate("nobody-{$suffix}@example.test", $currentPassword) === null);
foreach (['shop', 'wholesaler', 'admin'] as $role) {
    $checkFrontControllerLogin(
        "{$role} signs in through the front controller",
        $userId[$role],
        $email($role),
        $currentPassword
    );
}
$riderLogin = $runFrontController('login', [
    'email' => $email('rider'),
    'password' => $currentPassword,
]);
$stmt = $pdo->prepare(
    "SELECT COUNT(*) FROM fp_audit_logs
     WHERE action='login' AND entity_type='user' AND entity_id=?"
);
$stmt->execute([$userId['rider']]);
auth_check('A legacy rider cannot sign in through the front controller',
    (int)$stmt->fetchColumn() === 0
        && str_contains($riderLogin['output'], 'Invalid credentials or account unavailable.'),
    $riderLogin['output']);

echo "\n=== PHONE NUMBERS ARE NOT A SIGN-IN IDENTIFIER ===\n";
foreach (['shop', 'wholesaler', 'admin'] as $role) {
    auth_check("{$role} cannot sign in with its phone number",
        $accounts->authenticate($phone[$role], $currentPassword) === null);
}
auth_check('findByEmail rejects a malformed email address', $accounts->findByEmail('not-an-email') === null);
auth_check('findByEmail resolves a valid email address', $accounts->findByEmail($email('admin')) !== null);

echo "\n=== EMAIL VALIDATION AND UNIQUENESS ===\n";
auth_check('A registered email is reported as in use', $accounts->emailInUse($email('wholesaler')));
auth_check('Email uniqueness is case-insensitive', $accounts->emailInUse(strtoupper($email('wholesaler'))));
auth_check('An unregistered email is free', !$accounts->emailInUse("free-{$suffix}@example.test"));
auth_check('The account itself is excluded from the in-use check',
    !$accounts->emailInUse($email('wholesaler'), $userId['wholesaler']));

$pdo->prepare("UPDATE fp_users SET status='disabled' WHERE id=?")->execute([$userId['shop']]);
auth_check('A disabled account cannot sign in', $accounts->authenticate($email('shop'), $currentPassword) === null);
$pdo->prepare("UPDATE fp_users SET status='verified' WHERE id=?")->execute([$userId['shop']]);

echo "\n=== VOLUNTARY PASSWORD CHANGE ===\n";
$changedPassword = 'ChangedPass456!';
$wrongCurrentPassword = $accounts->changePassword(
    $userId['shop'],
    'WrongCurrentPass1!',
    $changedPassword
);
auth_check('A password change rejects an incorrect current password',
    !$wrongCurrentPassword[0]
        && $accounts->authenticate($email('shop'), $currentPassword) !== null
        && $accounts->authenticate($email('shop'), $changedPassword) === null);
$weakPasswordChange = $accounts->changePassword($userId['shop'], $currentPassword, 'weak');
auth_check('A voluntary password change rejects a weak new password',
    !$weakPasswordChange[0]
        && $accounts->authenticate($email('shop'), $currentPassword) !== null);
$passwordChange = $accounts->changePassword(
    $userId['shop'],
    $currentPassword,
    $changedPassword
);
$changedShop = $accounts->findByEmail($email('shop'));
auth_check('A voluntary password change enforces policy and invalidates the old password',
    $passwordChange[0]
        && $changedShop !== null
        && (int)$changedShop['session_version'] > 1
        && $accounts->authenticate($email('shop'), $currentPassword) === null
        && $accounts->authenticate($email('shop'), $changedPassword) !== null);

echo "\n=== EMAIL CHANGE REQUIRES VERIFICATION ===\n";
$newEmail = "changed-{$suffix}@example.test";
$emailTransport->messages = [];
$request = $contactVerification->requestContactVerification($userId['shop'], $newEmail, $testIp);
auth_check('A verification request delivers a link to the new email',
    $request[0] && count($emailTransport->messages) === 1 && $emailTransport->messages[0]['to'] === $newEmail);
$vBody = $emailTransport->messages[0]['body'] ?? '';
preg_match('/token=([0-9a-f]{64})/', $vBody, $vm);
auth_check('The new email is not active before confirmation',
    $accounts->findByEmail($newEmail) === null);
$verified = $contactVerification->verifyEmailContact($userId['shop'], $vm[1] ?? '', $testIp);
auth_check('Confirming the link activates the new sign-in email',
    $verified[0] && $accounts->findByEmail($newEmail) !== null);
$conflict = $contactVerification->requestContactVerification($userId['shop'], $email('admin'), '10.0.0.4');
auth_check('An email already used by another account cannot be claimed', !$conflict[0]);

$newGhanaPhone = static function () use ($accounts): string {
    do {
        $phone = '+233' . (string) random_int(200000000, 899999999);
    } while ($accounts->phoneInUse($phone));
    return $phone;
};

echo "\n=== REGISTRATION & PASSWORD VALIDATION ===\n";
$registrationPassword = 'RegisteredPass1!';

$shopEmail = "register-shop-{$suffix}@example.test";
$shopPhone = $newGhanaPhone();
$shopRegistration = $runFrontController('register', [
    'name' => 'Registration Test Retailer',
    'phone' => $shopPhone,
    'email' => $shopEmail,
    'business_name' => 'Registration Test Shop',
    'business_type' => 'Retail shop',
    'state' => 'Greater Accra',
    'town' => 'Accra',
    'area' => 'Test Area',
    'landmark' => 'Test landmark',
    'password' => $registrationPassword,
    'password_confirm' => $registrationPassword,
]);
$registeredShop = $accounts->findByEmail($shopEmail);
auth_check('Retailer registration creates a pending account with a hashed password',
    $registeredShop !== null
    && $registeredShop['role'] === 'shop'
    && $registeredShop['status'] === 'pending'
    && $registeredShop['phone_e164'] === $shopPhone
    && password_verify($registrationPassword, $registeredShop['password_hash']),
    $shopRegistration['output']);
auth_check('A newly registered retailer can sign in with email and password',
    $accounts->authenticate($shopEmail, $registrationPassword) !== null);
$checkFrontControllerLogin(
    'A newly registered retailer signs in through the front controller',
    (int)($registeredShop['id'] ?? 0),
    $shopEmail,
    $registrationPassword
);

$wholesalerEmail = "register-wholesaler-{$suffix}@example.test";
$wholesalerPhone = $newGhanaPhone();
$wholesalerRegistration = $runFrontController('wholesaler-register', [
    'application_token' => 'registration-test-application',
    'name' => 'Registration Test Wholesaler',
    'phone' => $wholesalerPhone,
    'email' => $wholesalerEmail,
    'business_name' => 'Registration Test Wholesale',
    'state' => 'Greater Accra',
    'town' => 'Accra',
    'area' => 'Test Area',
    'landmark' => 'Test landmark',
    'password' => $registrationPassword,
    'consent' => '1',
], ['wholesaler_application_token' => 'registration-test-application']);
$registeredWholesaler = $accounts->findByEmail($wholesalerEmail);
auth_check('Wholesaler registration creates a pending account with a hashed password',
    $registeredWholesaler !== null
    && $registeredWholesaler['role'] === 'wholesaler'
    && $registeredWholesaler['status'] === 'pending'
    && $registeredWholesaler['phone_e164'] === $wholesalerPhone
    && password_verify($registrationPassword, $registeredWholesaler['password_hash']),
    $wholesalerRegistration['output']);
auth_check('A newly registered wholesaler can sign in with email and password',
    $accounts->authenticate($wholesalerEmail, $registrationPassword) !== null);

$wholesalerApproval = $runFrontController('admin-wholesalers', [
    'user_id' => (int)($registeredWholesaler['id'] ?? 0),
    'status' => 'verified',
], [
    'user' => ['id' => $userId['admin']],
    'auth_version' => 1,
]);
$approvedWholesaler = $accounts->findByEmail($wholesalerEmail);
auth_check('Administrator approval preserves the wholesaler password and activates the account',
    $approvedWholesaler !== null
        && $approvedWholesaler['status'] === 'verified'
        && (int)$approvedWholesaler['session_version'] > 1
        && $accounts->authenticate($wholesalerEmail, $registrationPassword) !== null,
    $wholesalerApproval['output']);
$checkFrontControllerLogin(
    'An approved newly registered wholesaler signs in through the front controller',
    (int)($approvedWholesaler['id'] ?? 0),
    $wholesalerEmail,
    $registrationPassword
);

$weakEmail = "weak-{$suffix}@example.test";
$weakPhone = $newGhanaPhone();
$weakRegistration = $runFrontController('register', [
    'name' => 'Weak Password Retailer',
    'phone' => $weakPhone,
    'email' => $weakEmail,
    'business_name' => 'Weak Password Shop',
    'business_type' => 'Retail shop',
    'state' => 'Greater Accra',
    'town' => 'Accra',
    'area' => 'Test Area',
    'password' => 'weak',
    'password_confirm' => 'weak',
]);
auth_check('Registration rejects a weak password before creating an account',
    $accounts->findByEmail($weakEmail) === null
        && !$accounts->phoneInUse($weakPhone)
        && !str_contains($weakRegistration['output'], 'session token expired'),
    $weakRegistration['output']);

$cleanup();
echo "\n=== RESULTS ===\n";
echo "  Passed: {$pass} / " . ($pass + $fail) . "\n";
echo "  Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
