<?php

declare(strict_types=1);

/*
 * AI Contribution: 33%
 * Independent Contribution: 67%
 *
 * AI-assisted sections:
 * - Help with the interactive command-line prompts.
 *
 * Independently developed:
 * - The decision to create the first administrator from the command line only.
 * - The rule that the script refuses to run over the web and hashes the password with the shared policy.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/dukivara_loader.php';

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$env = static function (string $name, string $default = ''): string {
    $value = getenv($name);
    if ($value === false || $value === '') {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? $default;
    }
    return (string) $value;
};

$updateExisting = in_array('--update', $argv ?? [], true);
$name = trim($env('DUKIVARA_ADMIN_NAME', 'DUKIVARA Administrator'));
$phoneInput = trim($env('DUKIVARA_ADMIN_PHONE', '+233500000000'));
$phone = PhoneNumber::normalizeRetailer($phoneInput);
$email = strtolower(trim($env('DUKIVARA_ADMIN_EMAIL')));

$problems = [];
if ($name === '' || strlen($name) > 120) {
    $problems[] = 'Administrator name must contain 1 to 120 characters.';
}
if (!PhoneNumber::isValidRetailer($phone)) {
    $problems[] = 'Administrator phone must be a valid Ghana or legacy South Sudan number.';
}
if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    $problems[] = 'Set DUKIVARA_ADMIN_EMAIL to a valid administrator email address.';
}
if ($problems !== []) {
    fwrite(STDERR, implode(PHP_EOL, $problems) . PHP_EOL);
    exit(1);
}

$resolvePasswordHash = static function () use ($env): string {
    $providedHash = trim($env('DUKIVARA_ADMIN_PASSWORD_HASH'));
    if ($providedHash !== '') {
        $info = password_get_info($providedHash);
        if (($info['algoName'] ?? null) !== 'bcrypt'
            || preg_match('/^\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}$/', $providedHash) !== 1) {
            throw new RuntimeException('DUKIVARA_ADMIN_PASSWORD_HASH must be a valid bcrypt hash.');
        }
        return $providedHash;
    }

    $password = $env('DUKIVARA_ADMIN_PASSWORD');
    if ($password === '') {
        throw new RuntimeException('Set DUKIVARA_ADMIN_PASSWORD or DUKIVARA_ADMIN_PASSWORD_HASH.');
    }
    $problem = PasswordPolicy::problem($password);
    if ($problem !== null) {
        throw new RuntimeException($problem);
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    if (!password_verify($password, $passwordHash)) {
        throw new RuntimeException('The generated administrator password hash failed verification.');
    }
    return $passwordHash;
};

$pdo = db();
$pdo->beginTransaction();
try {
    if ($updateExisting) {
        $administratorId = (int) $env('DUKIVARA_ADMIN_ID');
        if ($administratorId > 0) {
            $stmt = $pdo->prepare(
                "SELECT id,role,email,phone FROM fp_users WHERE id=? AND role='admin' LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([$administratorId]);
            $existing = $stmt->fetch();
            if (!$existing) {
                throw new RuntimeException('No administrator account was found for DUKIVARA_ADMIN_ID.');
            }
        } else {
            $stmt = $pdo->prepare(
                "SELECT id,role,email,phone FROM fp_users WHERE role='admin' ORDER BY id LIMIT 2 FOR UPDATE"
            );
            $stmt->execute();
            $administrators = $stmt->fetchAll();
            if ($administrators === []) {
                throw new RuntimeException('No administrator account was found to update.');
            }
            if (count($administrators) !== 1) {
                throw new RuntimeException('Multiple administrators exist; set DUKIVARA_ADMIN_ID to select one.');
            }
            $existing = $administrators[0];
            $administratorId = (int) $existing['id'];
        }

        $stmt = $pdo->prepare('SELECT id,role FROM fp_users WHERE id<>? AND email=? LIMIT 1');
        $stmt->execute([$administratorId, $email]);
        if ($stmt->fetch()) {
            throw new RuntimeException('The administrator email is already registered to another account.');
        }

        $passwordHash = $resolvePasswordHash();
        $stmt = $pdo->prepare(
            'UPDATE fp_users
             SET name=?,email=?,email_verified_at=NOW(),password_hash=?,status=\'verified\',
                 session_version=session_version+1
             WHERE id=? AND role=\'admin\''
        );
        $stmt->execute([$name, $email, $passwordHash, $administratorId]);
        $pdo->commit();

        echo 'Administrator updated: ID ' . $administratorId . ', email ' . $email . '.' . PHP_EOL;
        exit(0);
    }

    $stmt = $pdo->prepare(
        'SELECT id,role,email,phone FROM fp_users
         WHERE email=? OR phone IN (?,?) OR phone_e164=?
         ORDER BY id LIMIT 1 FOR UPDATE'
    );
    $stmt->execute([$email, $phone, $phoneInput, $phone]);
    $existing = $stmt->fetch();

    if ($existing) {
        $pdo->commit();
        if ($existing['role'] === 'admin') {
            echo 'Administrator already exists: ID ' . (int) $existing['id'] . '; no changes made.' . PHP_EOL;
            exit(0);
        }
        fwrite(STDERR, 'Cannot initialize administrator: the email or phone is already used by user ID '
            . (int) $existing['id'] . ' (' . $existing['role'] . ').' . PHP_EOL);
        exit(1);
    }

    $passwordHash = $resolvePasswordHash();
    $stmt = $pdo->prepare(
        'INSERT INTO fp_users
         (role,name,phone,phone_e164,email,email_verified_at,password_hash,status,commission_rate)
         VALUES (\'admin\',?,?,?,?,NOW(),?,\'verified\',0.00)'
    );
    $stmt->execute([$name, $phone, $phone, $email, $passwordHash]);
    $administratorId = (int) $pdo->lastInsertId();
    $pdo->commit();

    echo 'Administrator initialized: ID ' . $administratorId . ', email ' . $email . '.' . PHP_EOL;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
        fwrite(STDERR, 'Administrator credentials were not applied because the email or phone is already registered.' . PHP_EOL);
        exit(1);
    }
    error_log($e->getMessage());
    fwrite(STDERR, 'Administrator initialization failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
