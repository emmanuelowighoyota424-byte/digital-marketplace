<?php
/**
 * Small security helpers shared by the Logspanel pages.
 * CSRF tokens are per-session and constant-time compared.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function app_csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function app_csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(app_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function app_csrf_valid(): bool
{
    $sent = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : '';
    $known = isset($_SESSION['csrf_token']) ? (string) $_SESSION['csrf_token'] : '';
    return $sent !== '' && $known !== '' && hash_equals($known, $sent);
}

function app_require_csrf(): void
{
    if (!app_csrf_valid()) {
        http_response_code(419);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><body style="font-family:sans-serif;padding:2rem;">'
            . '<h1>Session expired</h1><p>Your form session expired. Go back, refresh the page and try again.</p>'
            . '</body></html>';
        exit;
    }
}

/** Escape output for HTML text/attributes. */
function app_request_token(): string
{
    return bin2hex(random_bytes(16));
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Generate a request token used to de-duplicate repeated checkout submissions. */

/** Simple per-session rate limiter for sensitive operations. */
function app_rate_limit(string $key, int $max, int $windowSeconds): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $now = time();
    if (!isset($_SESSION['rate_limits']) || !is_array($_SESSION['rate_limits'])) {
        $_SESSION['rate_limits'] = [];
    }
    $bucket = $_SESSION['rate_limits'][$key] ?? [];
    $bucket = array_values(array_filter($bucket, function ($ts) use ($now, $windowSeconds) {
        return is_int($ts) && ($now - $ts) < $windowSeconds;
    }));
    if (count($bucket) >= $max) {
        http_response_code(429);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><body style="font-family:sans-serif;padding:2rem;">'
            . '<h1>Too many requests</h1><p>Please wait a moment and try again.</p></body></html>';
        exit;
    }
    $bucket[] = $now;
    $_SESSION['rate_limits'][$key] = $bucket;
}
