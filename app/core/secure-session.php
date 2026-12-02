<?php
declare(strict_types=1);

function startSecureSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $existing = session_get_cookie_params();

    session_set_cookie_params([
        'lifetime' => (int) $existing['lifetime'],
        'path' => (string) ($existing['path'] ?: '/'),
        'domain' => (string) $existing['domain'],
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    if (!session_start()) {
        throw new RuntimeException('Unable to start the session.');
    }
}
