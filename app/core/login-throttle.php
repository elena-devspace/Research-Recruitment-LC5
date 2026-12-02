<?php
declare(strict_types=1);

const LOGIN_MAX_ACCOUNT_FAILURES = 5;
const LOGIN_MAX_IP_FAILURES = 20;

function loginThrottleAccountKey(string $email): string
{
    return hash('sha256', 'account:' . $email);
}

function loginThrottleIpKey(string $ip): string
{
    return hash('sha256', 'ip:' . $ip);
}

function loginThrottleBuckets(string $email): array
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

    return [
        loginThrottleAccountKey($email) => LOGIN_MAX_ACCOUNT_FAILURES,
        loginThrottleIpKey($ip) => LOGIN_MAX_IP_FAILURES
    ];
}

function loginIsThrottled(PDO $pdo, string $email): bool
{
    $check = $pdo->prepare(
        'SELECT 1 FROM auth_login_throttle
         WHERE rate_key = :rate_key
           AND failed_attempts >= :threshold
           AND window_expires_at > UTC_TIMESTAMP()
         LIMIT 1'
    );

    foreach (loginThrottleBuckets($email) as $key => $threshold) {
        $check->bindValue(':rate_key', $key, PDO::PARAM_STR);
        $check->bindValue(':threshold', $threshold, PDO::PARAM_INT);
        $check->execute();

        $limited = $check->fetchColumn() !== false;
        $check->closeCursor();

        if ($limited) {
            return true;
        }
    }

    return false;
}

function loginRecordFailure(PDO $pdo, string $email): void
{
    $record = $pdo->prepare(
        'INSERT INTO auth_login_throttle
            (rate_key, failed_attempts, window_expires_at)
         VALUES (:rate_key, 1, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE))
         ON DUPLICATE KEY UPDATE
            failed_attempts = IF(
                window_expires_at <= UTC_TIMESTAMP(),
                1,
                LEAST(failed_attempts + 1, 65535)
            ),
            window_expires_at = IF(
                window_expires_at <= UTC_TIMESTAMP(),
                DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE),
                window_expires_at
            )'
    );

    foreach (array_keys(loginThrottleBuckets($email)) as $key) {
        $record->execute([':rate_key' => $key]);
    }
}

function loginClearAccountFailures(PDO $pdo, string $email): void
{
    $clear = $pdo->prepare(
        'DELETE FROM auth_login_throttle WHERE rate_key = ?'
    );

    $clear->execute([loginThrottleAccountKey($email)]);
}
