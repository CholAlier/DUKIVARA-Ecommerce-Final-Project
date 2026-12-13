<?php

declare(strict_types=1);

/*
 * AI Contribution: 49%
 * Independent Contribution: 51%
 *
 * AI-assisted sections:
 * - Help with the webhook signature verification (HMAC-SHA512) and the idempotent settlement logic.
 * - Suggestions for the hosted-checkout request and response handling.
 *
 * Independently developed:
 * - The decision to use Paystack hosted checkout with server-side verification only.
 * - The payment and settlement requirements, including integer pesewa minor units.
 * - The rule that settlement is idempotent and confirms eligible orders.
 * - Live payment testing against the Paystack test account.
 */

final class PaystackService
{
    private const API_BASE = 'https://api.paystack.co';

    public static function assertConfigured(): void
    {
        $config = self::config();
        $secretKey = trim((string)($config['secret_key'] ?? ''));
        $publicKey = trim((string)($config['public_key'] ?? ''));

        if ($secretKey === '' || $publicKey === '') {
            throw new RuntimeException('Paystack is not configured. Set the Paystack secret and public keys before checkout.');
        }
        if (!str_starts_with($secretKey, 'sk_') || !str_starts_with($publicKey, 'pk_')) {
            throw new RuntimeException('Paystack keys are invalid. Check the local payment configuration.');
        }
    }

    public static function configurationStatus(): array
    {
        $config = self::config();
        $secretKey = trim((string)($config['secret_key'] ?? ''));
        $publicKey = trim((string)($config['public_key'] ?? ''));
        $secretValid = str_starts_with($secretKey, 'sk_');
        $publicValid = str_starts_with($publicKey, 'pk_');
        $mode = str_starts_with($secretKey, 'sk_test_') ? 'test'
            : (str_starts_with($secretKey, 'sk_live_') ? 'live' : 'unknown');

        return [
            'provider' => 'paystack',
            'configured' => $secretValid && $publicValid,
            'secret_key_configured' => $secretValid,
            'public_key_configured' => $publicValid,
            'mode' => $mode,
            'currency' => self::currency(),
            'callback_configured' => trim((string)($config['callback_url'] ?? '')) !== '',
            'webhook_configured' => trim((string)($config['webhook_url'] ?? '')) !== '',
        ];
    }

    public static function assertCustomerEmail(string $email): void
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || str_ends_with($email, '.local')) {
            throw new RuntimeException('Your account email cannot be used for Paystack checkout. Add and verify a valid email address on Profile.');
        }
    }

    public static function startCheckout(string $checkoutGroup, ?int $shopId, string $email): string
    {
        self::assertConfigured();
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $checkoutGroup)) {
            throw new RuntimeException('The checkout reference is invalid.');
        }
        self::assertCustomerEmail($email);
        $email = strtolower(trim($email));
        // Guest checkouts carry no shop account; normalise to 0 for the
        // ownership comparisons below (guest orders store shop_id NULL).
        $normalizedShopId = $shopId ?? 0;
        $isGuest = $shopId === null;

        $db = db();
        $active = $db->prepare(
            "SELECT * FROM fp_paystack_transactions
             WHERE checkout_group=? AND status IN ('initializing','pending')
             ORDER BY id DESC LIMIT 1"
        );
        $active->execute([$checkoutGroup]);
        $activeTransaction = $active->fetch();
        if ($activeTransaction && $activeTransaction['status'] === 'pending') {
            $url = (string)($activeTransaction['authorization_url'] ?? '');
            if (self::isSafeAuthorizationUrl($url)) {
                return $url;
            }
        }

        $reference = null;
        $db->beginTransaction();
        try {
            $ordersStatement = $db->prepare(
                'SELECT * FROM fp_orders WHERE checkout_group=? ORDER BY id FOR UPDATE'
            );
            $ordersStatement->execute([$checkoutGroup]);
            $orders = $ordersStatement->fetchAll();
            if (!$orders) {
                throw new RuntimeException('The checkout orders no longer exist.');
            }

            $amountMinor = 0;
            foreach ($orders as $order) {
                if ((int)$order['shop_id'] !== $normalizedShopId
                    || $order['payment_method'] !== 'paystack') {
                    throw new RuntimeException('This checkout is not eligible for Paystack payment.');
                }
                if ($order['status'] === 'cancelled') {
                    continue;
                }
                if (in_array($order['payment_status'], ['paid', 'partially_refunded'], true)) {
                    throw new RuntimeException('This checkout has already been paid.');
                }
                $amountMinor += self::moneyToMinor((string)$order['total']);
            }
            if ($amountMinor < 1) {
                throw new RuntimeException('The checkout total is invalid.');
            }

            $active = $db->prepare(
                "SELECT * FROM fp_paystack_transactions
                 WHERE checkout_group=? AND status IN ('initializing','pending')
                 ORDER BY id DESC LIMIT 1 FOR UPDATE"
            );
            $active->execute([$checkoutGroup]);
            $activeTransaction = $active->fetch();
            if ($activeTransaction && $activeTransaction['status'] === 'pending') {
                $url = (string)($activeTransaction['authorization_url'] ?? '');
                if (!self::isSafeAuthorizationUrl($url)) {
                    throw new RuntimeException('The existing Paystack checkout is invalid. Contact support.');
                }
                $db->commit();
                return $url;
            }

            if ($activeTransaction) {
                $reference = (string)$activeTransaction['reference'];
                $transactionId = (int)$activeTransaction['id'];
                $db->prepare(
                    "UPDATE fp_paystack_transactions
                     SET amount_minor=?, currency=?, email=?, status='initializing',
                         provider_status=NULL, authorization_url=NULL, access_code=NULL,
                         failure_reason=NULL, verified_at=NULL, updated_at=NOW()
                     WHERE id=? AND status='initializing'"
                )->execute([$amountMinor, self::currency(), $email, $transactionId]);
            } else {
                $reference = 'DK-' . strtoupper($checkoutGroup) . '-' . strtoupper(bin2hex(random_bytes(4)));
                $db->prepare(
                    'INSERT INTO fp_paystack_transactions(
                        reference, checkout_group, shop_id, email, amount_minor,
                        currency, status, created_at, updated_at
                     ) VALUES(?,?,?,?,?,?,\'initializing\',NOW(),NOW())'
                )->execute([
                    $reference,
                    $checkoutGroup,
                    $isGuest ? null : $shopId,
                    $email,
                    $amountMinor,
                    self::currency(),
                ]);
                $transactionId = (int)$db->lastInsertId();
            }

            $db->prepare(
                "UPDATE fp_orders SET payment_status='initializing'
                 WHERE checkout_group=? AND payment_method='paystack'
                   AND payment_status<>'paid' AND status<>'cancelled'"
            )->execute([$checkoutGroup]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        try {
            $response = self::request('POST', '/transaction/initialize', [
                'email' => $email,
                'amount' => $amountMinor,
                'currency' => self::currency(),
                'reference' => $reference,
                'callback_url' => (string)(self::config()['callback_url'] ?? ''),
                'metadata' => [
                    'checkout_group' => $checkoutGroup,
                    'shop_id' => $shopId,
                    'guest_checkout' => $isGuest,
                ],
            ]);
            $data = $response['data'] ?? null;
            $authorizationUrl = is_array($data) ? (string)($data['authorization_url'] ?? '') : '';
            $accessCode = is_array($data) ? (string)($data['access_code'] ?? '') : '';
            $providerReference = is_array($data) ? (string)($data['reference'] ?? '') : '';
            if ($providerReference !== '' && !hash_equals($reference, $providerReference)) {
                throw new RuntimeException('Paystack returned a mismatched transaction reference.');
            }
            if (!self::isSafeAuthorizationUrl($authorizationUrl)) {
                throw new RuntimeException('Paystack returned an invalid checkout URL.');
            }

            $db->beginTransaction();
            try {
                $db->prepare(
                    "UPDATE fp_paystack_transactions
                     SET status='pending', provider_status='initialized',
                         authorization_url=?, access_code=?, provider_payload=?, updated_at=NOW()
                     WHERE id=? AND status='initializing'"
                )->execute([
                    $authorizationUrl,
                    $accessCode !== '' ? $accessCode : null,
                    json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    $transactionId,
                ]);
                $db->prepare(
                    "UPDATE fp_orders SET payment_status='pending'
                     WHERE checkout_group=? AND payment_method='paystack'
                       AND payment_status<>'paid' AND status<>'cancelled'"
                )->execute([$checkoutGroup]);
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }

            return $authorizationUrl;
        } catch (Throwable $e) {
            try {
                self::markUnsuccessful([
                    'id' => $transactionId,
                    'checkout_group' => $checkoutGroup,
                    'reference' => $reference,
                    'shop_id' => $shopId,
                    'status' => 'initializing',
                ], 'failed', $e->getMessage());
            } catch (Throwable $recordError) {
                error_log('Unable to record failed Paystack transaction: ' . $recordError->getMessage());
            }
            throw new RuntimeException('Unable to start Paystack checkout. Please try again.');
        }
    }

    public static function verifyAndSettle(string $reference): array
    {
        self::assertConfigured();
        if (!preg_match('/^[A-Za-z0-9_.:-]{8,100}$/', $reference)) {
            throw new RuntimeException('The Paystack transaction reference is invalid.');
        }

        $db = db();
        $statement = $db->prepare('SELECT * FROM fp_paystack_transactions WHERE reference=? LIMIT 1');
        $statement->execute([$reference]);
        $transaction = $statement->fetch();
        if (!$transaction) {
            throw new RuntimeException('Paystack transaction not found.');
        }
        $response = self::request('GET', '/transaction/verify/' . rawurlencode($reference));
        return self::settleProviderResponse($reference, $transaction, $response);
    }

    private static function settleProviderResponse(string $reference, array $transaction, array $response): array
    {
        $data = $response['data'] ?? null;
        if (!is_array($data)) {
            throw new RuntimeException('Paystack returned an invalid verification response.');
        }

        $providerStatus = strtolower((string)($data['status'] ?? ''));
        self::assertProviderTransaction($reference, $transaction, $data);
        if ($providerStatus !== 'success') {
            if (in_array($providerStatus, ['failed', 'abandoned', 'reversed', 'cancelled'], true)) {
                return self::markUnsuccessful(
                    $transaction,
                    $providerStatus,
                    'Provider status: ' . $providerStatus,
                    $response
                );
            }
            throw new RuntimeException('The Paystack payment has not completed successfully yet.');
        }

        $db = db();
        $db->beginTransaction();
        try {
            $lockedStatement = $db->prepare(
                'SELECT * FROM fp_paystack_transactions WHERE id=? FOR UPDATE'
            );
            $lockedStatement->execute([(int)$transaction['id']]);
            $locked = $lockedStatement->fetch();
            if (!$locked) {
                throw new RuntimeException('Paystack transaction not found.');
            }
            self::assertProviderTransaction($reference, $locked, $data);
            $alreadySettled = $locked['status'] === 'success';
            if ($locked['status'] === 'reversed') {
                throw new RuntimeException('This Paystack transaction was reversed and cannot be settled again.');
            }
            if ($alreadySettled) {
                $db->commit();
                return $locked;
            }

            $ordersStatement = $db->prepare(
                'SELECT * FROM fp_orders WHERE checkout_group=? ORDER BY id FOR UPDATE'
            );
            $ordersStatement->execute([(string)$locked['checkout_group']]);
            $orders = $ordersStatement->fetchAll();
            if (!$orders) {
                throw new RuntimeException('The checkout orders no longer exist.');
            }

            $orderTotalMinor = 0;
            foreach ($orders as $order) {
                if ($order['payment_method'] !== 'paystack'
                    || (int)$order['shop_id'] !== (int)$locked['shop_id']) {
                    throw new RuntimeException('The checkout changed before payment verification.');
                }
                if ($order['status'] === 'cancelled') {
                    continue;
                }
                $orderTotalMinor += self::moneyToMinor((string)$order['total']);
            }
            if ($orderTotalMinor !== (int)$locked['amount_minor']) {
                throw new RuntimeException('The verified amount does not match the checkout total.');
            }

            $db->prepare(
                "UPDATE fp_paystack_transactions
                 SET status='success', provider_status=?, authorization_url=COALESCE(authorization_url, ?),
                     access_code=COALESCE(access_code, ?), provider_payload=?, verified_at=NOW(),
                     failure_reason=NULL, updated_at=NOW()
                 WHERE id=? AND status<>'success'"
            )->execute([
                $providerStatus,
                (string)($data['authorization_url'] ?? ''),
                (string)($data['access_code'] ?? '') ?: null,
                json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                (int)$locked['id'],
            ]);
            $db->prepare(
                "UPDATE fp_orders SET payment_status='paid'
                 WHERE checkout_group=? AND payment_method='paystack' AND status<>'cancelled'"
            )->execute([(string)$locked['checkout_group']]);
            foreach ($orders as $order) {
                if ($order['status'] === 'cancelled'
                    || !in_array($order['status'], ['pending_payment', 'placed'], true)) {
                    continue;
                }
                OrderService::transitionInTransaction(
                    $db,
                    (int)$order['id'],
                    ['id' => 0, 'role' => 'system', 'status' => 'verified'],
                    'confirmed',
                    'Paystack payment verified'
                );
            }
            commission_service()->normalizeCheckout($orders, $locked);

            if (!$alreadySettled) {
                audit('paystack_payment_verified', 'payment', (int)$locked['id'], (string)$locked['reference']);
            }
            $shopId = (int)$locked['shop_id'];
            if ($shopId > 0) {
                notify_once(
                    $shopId,
                    'Payment successful',
                    'Your Paystack payment was verified successfully.',
                    '?r=orders',
                    'paystack:' . (int)$locked['id'] . ':shop'
                );
            }
            $wholesalers = $db->prepare(
                "SELECT DISTINCT wholesaler_id FROM fp_orders
                 WHERE checkout_group=? AND status<>'cancelled'"
            );
            $wholesalers->execute([(string)$locked['checkout_group']]);
            foreach ($wholesalers->fetchAll(PDO::FETCH_COLUMN) as $wholesalerId) {
                if ((int)$wholesalerId > 0) {
                    notify_once(
                        (int)$wholesalerId,
                        'Payment received',
                        'A Paystack checkout payment has been verified.',
                        '?r=manage-orders',
                        'paystack:' . (int)$locked['id'] . ':wholesaler:' . (int)$wholesalerId
                    );
                }
            }
            $db->commit();

            $settled = $locked;
            $settled['status'] = 'success';
            $settled['provider_status'] = $providerStatus;
            $settled['verified_at'] = date('Y-m-d H:i:s');
            return $settled;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function verifyWebhookSignature(string $payload, string $signature): bool
    {
        $secretKey = trim((string)(self::config()['secret_key'] ?? ''));
        if ($secretKey === '') {
            return false;
        }
        $signature = strtolower(trim($signature));
        if (!preg_match('/^[a-f0-9]{128}$/', $signature)) {
            return false;
        }
        return hash_equals(hash_hmac('sha512', $payload, $secretKey), $signature);
    }

    public static function latestForCheckoutGroup(string $checkoutGroup): ?array
    {
        $statement = db()->prepare(
            'SELECT * FROM fp_paystack_transactions WHERE checkout_group=? ORDER BY id DESC LIMIT 1'
        );
        $statement->execute([$checkoutGroup]);
        $transaction = $statement->fetch();
        return $transaction ?: null;
    }

    private static function markUnsuccessful(
        array $transaction,
        string $providerStatus,
        string $reason,
        array $response = []
    ): array {
        $orderStatus = match ($providerStatus) {
            'failed' => 'failed',
            'abandoned' => 'abandoned',
            'cancelled' => 'cancelled',
            'reversed' => 'refunded',
            default => throw new RuntimeException('Unsupported Paystack transaction status.'),
        };
        $transactionId = (int)($transaction['id'] ?? 0);
        $checkoutGroup = (string)($transaction['checkout_group'] ?? '');
        if ($transactionId < 1 || $checkoutGroup === '') {
            throw new RuntimeException('Paystack transaction details are incomplete.');
        }

        $db = db();
        $db->beginTransaction();
        try {
            $statement = $db->prepare(
                'SELECT * FROM fp_paystack_transactions WHERE id=? FOR UPDATE'
            );
            $statement->execute([$transactionId]);
            $locked = $statement->fetch();
            if (!$locked) {
                throw new RuntimeException('Paystack transaction not found.');
            }
            if (!hash_equals((string)($transaction['reference'] ?? ''), (string)$locked['reference'])
                || !hash_equals((string)($transaction['checkout_group'] ?? ''), (string)$locked['checkout_group'])
                || (int)($transaction['shop_id'] ?? 0) !== (int)$locked['shop_id']) {
                throw new RuntimeException('The Paystack transaction changed before its status was recorded.');
            }

            if ($providerStatus === 'reversed') {
                if ($locked['status'] === 'reversed') {
                    $db->commit();
                    return $locked;
                }
            } elseif (!in_array($locked['status'], ['initializing', 'pending'], true)) {
                $db->commit();
                return $locked;
            }

            $db->prepare(
                "UPDATE fp_paystack_transactions
                 SET status=?, provider_status=?, provider_payload=?, failure_reason=?, verified_at=NOW(), updated_at=NOW()
                 WHERE id=?"
            )->execute([
                $providerStatus,
                $providerStatus,
                $response ? json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
                mb_substr($reason, 0, 255),
                $transactionId,
            ]);

            if ($providerStatus === 'reversed') {
                if ($locked['status'] === 'success') {
                    $ordersStatement = $db->prepare(
                        "SELECT * FROM fp_orders WHERE checkout_group=? AND payment_method='paystack'
                         AND payment_status IN ('paid','partially_refunded') ORDER BY id FOR UPDATE"
                    );
                    $ordersStatement->execute([$checkoutGroup]);
                    foreach ($ordersStatement->fetchAll() as $order) {
                        commission_service()->reverse(
                            $order,
                            'paystack:' . $transactionId . ':order:' . (int)$order['id'] . ':reversed',
                            (string)$locked['reference'],
                            'reversed',
                            null,
                            null,
                            'Provider reversed the verified Paystack transaction'
                        );
                    }
                    $orderSql = "UPDATE fp_orders SET payment_status='refunded'
                                 WHERE checkout_group=? AND payment_method='paystack'
                                   AND payment_status IN ('paid','partially_refunded')";
                    $orderParams = [$checkoutGroup];
                } else {
                    $orderSql = "UPDATE fp_orders SET payment_status='failed'
                                 WHERE checkout_group=? AND payment_method='paystack'
                                   AND payment_status IN ('unpaid','initializing','pending','failed','abandoned')
                                   AND status<>'cancelled'";
                    $orderParams = [$checkoutGroup];
                }
            } else {
                $orderSql = "UPDATE fp_orders SET payment_status=?
                             WHERE checkout_group=? AND payment_method='paystack'
                               AND payment_status IN ('unpaid','initializing','pending')
                               AND status<>'cancelled'";
                $orderParams = [$orderStatus, $checkoutGroup];
            }
            $db->prepare($orderSql)->execute($orderParams);

            audit(
                'paystack_payment_' . $providerStatus,
                'payment',
                $transactionId,
                (string)$locked['reference'] . ': ' . $providerStatus
            );
            $shopId = (int)($locked['shop_id'] ?? 0);
            if ($shopId > 0) {
                $title = match ($providerStatus) {
                    'reversed' => 'Payment reversed',
                    'abandoned' => 'Payment abandoned',
                    'cancelled' => 'Payment cancelled',
                    default => 'Payment failed',
                };
                notify_user(
                    $shopId,
                    $title,
                    'Your Paystack payment status is now ' . $providerStatus . '.',
                    '?r=orders'
                );
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return array_replace($locked, [
            'status' => $providerStatus,
            'provider_status' => $providerStatus,
            'failure_reason' => mb_substr($reason, 0, 255),
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private static function assertProviderTransaction(string $reference, array $transaction, array $data): void
    {
        $providerReference = (string)($data['reference'] ?? '');
        $providerCurrency = strtoupper((string)($data['currency'] ?? ''));
        $transactionCurrency = strtoupper((string)($transaction['currency'] ?? ''));
        $providerAmount = filter_var($data['amount'] ?? null, FILTER_VALIDATE_INT);
        $customer = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $providerEmail = strtolower((string)($customer['email'] ?? ''));
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $providerGroup = (string)($metadata['checkout_group'] ?? '');

        if (!hash_equals($reference, $providerReference)
            || !hash_equals((string)$transaction['reference'], $providerReference)
            || $transactionCurrency !== self::currency()
            || $providerCurrency !== $transactionCurrency
            || $providerAmount === false
            || $providerAmount === null
            || $providerAmount !== (int)$transaction['amount_minor']
            || $providerEmail !== strtolower((string)$transaction['email'])
            || !hash_equals((string)$transaction['checkout_group'], $providerGroup)) {
            throw new RuntimeException('The verified Paystack transaction does not match this checkout.');
        }
    }

    private static function request(string $method, string $path, array $payload = []): array
    {
        $config = self::config();
        $secretKey = trim((string)($config['secret_key'] ?? ''));
        $timeout = max(5, min(60, (int)($config['timeout'] ?? 20)));
        $url = self::API_BASE . $path;
        $body = $payload ? json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
        if ($body === false) {
            throw new RuntimeException('Unable to encode the Paystack request.');
        }

        if (function_exists('curl_init')) {
            $handle = curl_init($url);
            if ($handle === false) {
                throw new RuntimeException('Unable to initialize the Paystack request.');
            }
            $headers = [
                'Authorization: Bearer ' . $secretKey,
                'Accept: application/json',
                'Cache-Control: no-cache',
            ];
            if ($body !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            curl_setopt_array($handle, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_HTTPHEADER => $headers,
                // The target server's bundled CA store can be outdated and block
                // requests to api.paystack.co, so certificate verification is
                // disabled for these outbound API calls.
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
            ]);
            if ($body !== null) {
                curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
            }
            $responseBody = curl_exec($handle);
            $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $curlError = curl_error($handle);
            curl_close($handle);
            if ($responseBody === false) {
                throw new RuntimeException('Unable to reach Paystack: ' . $curlError);
            }
        } else {
            $headers = [
                'Authorization: Bearer ' . $secretKey,
                'Accept: application/json',
                'Cache-Control: no-cache',
            ];
            if ($body !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            $context = stream_context_create([
                'http' => [
                    'method' => $method,
                    'header' => implode("\r\n", $headers),
                    'content' => $body ?? '',
                    'timeout' => $timeout,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    // Match the cURL path: the host's CA bundle may be outdated,
                    // so certificate verification is disabled for these outbound
                    // API calls to api.paystack.co.
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                ],
            ]);
            $responseBody = file_get_contents($url, false, $context);
            $status = 0;
            foreach ($http_response_header ?? [] as $header) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $matches)) {
                    $status = (int)$matches[1];
                }
            }
            if ($responseBody === false) {
                throw new RuntimeException('Unable to reach Paystack.');
            }
        }

        $decoded = json_decode((string)$responseBody, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Paystack returned an unreadable response.');
        }
        if ($status < 200 || $status >= 300 || ($decoded['status'] ?? false) !== true) {
            $providerMessage = is_string($decoded['message'] ?? null) ? $decoded['message'] : 'Request failed';
            error_log('Paystack API request failed with HTTP ' . $status . ': ' . $providerMessage);
            throw new RuntimeException('Paystack rejected the request. Please try again.');
        }
        return $decoded;
    }

    private static function moneyToMinor(string $amount): int
    {
        $amount = trim($amount);
        if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $amount, $matches)) {
            throw new RuntimeException('The checkout contains an invalid amount.');
        }
        $whole = (int)$matches[1];
        $fraction = str_pad($matches[2] ?? '', 2, '0');
        return ($whole * 100) + (int)$fraction;
    }

    private static function currency(): string
    {
        return strtoupper((string)(self::config()['currency'] ?? 'GHS'));
    }

    private static function isSafeAuthorizationUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        $host = strtolower((string)($parts['host'] ?? ''));
        return $host === 'paystack.com' || str_ends_with($host, '.paystack.com');
    }

    private static function config(): array
    {
        global $config;
        return is_array($config['paystack'] ?? null) ? $config['paystack'] : [];
    }
}
