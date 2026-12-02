<?php
/**
 * Logspanel API integration schema.
 *
 * Idempotent: safe to run on every request (CREATE TABLE IF NOT EXISTS / additive ALTERs).
 * Called from init_db.php after the core tables are created.
 */

function logspanel_table_exists(PDO $pdo, string $table): bool
{
    try {
        $st = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?");
        $st->execute([$table]);
        return (bool) $st->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

function logspanel_install_schema(PDO $pdo): void
{
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS logspanel_parent_categories (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            description TEXT,
            image TEXT,
            available_categories_count INTEGER NOT NULL DEFAULT 0,
            synced_at TEXT DEFAULT CURRENT_TIMESTAMP
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS logspanel_categories (
            id INTEGER PRIMARY KEY,
            parent_category_id INTEGER,
            parent_category_name TEXT,
            name TEXT NOT NULL,
            description TEXT,
            image TEXT,
            price REAL NOT NULL DEFAULT 0,
            selling_price REAL,
            currency TEXT NOT NULL DEFAULT 'NGN',
            available_quantity INTEGER NOT NULL DEFAULT 0,
            is_available INTEGER NOT NULL DEFAULT 1,
            synced_at TEXT DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_logspanel_categories_parent ON logspanel_categories (parent_category_id)');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS logspanel_products (
            product_ref TEXT PRIMARY KEY,
            category_id INTEGER,
            name TEXT NOT NULL,
            description TEXT,
            selling_price REAL NOT NULL DEFAULT 0,
            currency TEXT NOT NULL DEFAULT 'NGN',
            available_quantity INTEGER NOT NULL DEFAULT 0,
            min_quantity INTEGER NOT NULL DEFAULT 1,
            max_quantity INTEGER NOT NULL DEFAULT 100,
            purchasable INTEGER NOT NULL DEFAULT 0,
            price_override REAL,
            is_available INTEGER NOT NULL DEFAULT 1,
            first_seen_at TEXT DEFAULT CURRENT_TIMESTAMP,
            synced_at TEXT DEFAULT CURRENT_TIMESTAMP,
            last_sync_id INTEGER
        )
    ");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_logspanel_products_available ON logspanel_products (is_available, purchasable)');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS logspanel_sync_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            status TEXT NOT NULL DEFAULT 'running',
            trigger_source TEXT NOT NULL DEFAULT 'manual',
            parent_categories INTEGER NOT NULL DEFAULT 0,
            categories INTEGER NOT NULL DEFAULT 0,
            products INTEGER NOT NULL DEFAULT 0,
            pages INTEGER NOT NULL DEFAULT 0,
            error_message TEXT,
            started_at TEXT DEFAULT CURRENT_TIMESTAMP,
            finished_at TEXT,
            duration_ms INTEGER
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS logspanel_orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            provider_order_id TEXT,
            product_ref TEXT,
            category_id INTEGER,
            product_name TEXT NOT NULL,
            quantity INTEGER NOT NULL,
            unit_price REAL NOT NULL DEFAULT 0,
            provider_cost REAL NOT NULL DEFAULT 0,
            customer_unit_price REAL NOT NULL DEFAULT 0,
            customer_total REAL NOT NULL DEFAULT 0,
            profit REAL NOT NULL DEFAULT 0,
            currency TEXT NOT NULL DEFAULT 'NGN',
            status TEXT NOT NULL DEFAULT 'pending',
            provider_status TEXT,
            idempotency_key TEXT NOT NULL UNIQUE,
            request_fingerprint TEXT,
            error_code TEXT,
            error_message TEXT,
            balance_after TEXT,
            items_json TEXT,
            refunded_at TEXT,
            refund_amount REAL,
            refund_reason TEXT,
            last_checked_at TEXT,
            next_check_at TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id)
        )
    ");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_logspanel_orders_user ON logspanel_orders (user_id, created_at DESC)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_logspanel_orders_status ON logspanel_orders (status, next_check_at)');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS logspanel_delivery_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            serial TEXT,
            details TEXT,
            video TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (order_id) REFERENCES logspanel_orders(id) ON DELETE CASCADE
        )
    ");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_logspanel_items_order ON logspanel_delivery_items (order_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_logspanel_items_user ON logspanel_delivery_items (user_id)');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS api_activity_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            provider TEXT NOT NULL DEFAULT 'logspanel',
            action TEXT NOT NULL,
            method TEXT NOT NULL,
            path TEXT NOT NULL,
            http_status INTEGER,
            api_code TEXT,
            message TEXT,
            request_id TEXT,
            duration_ms INTEGER,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_api_activity_created ON api_activity_logs (created_at DESC)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_api_activity_status ON api_activity_logs (http_status)');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS idempotency_records (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            request_token TEXT NOT NULL,
            idempotency_key TEXT NOT NULL,
            order_id INTEGER,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (user_id, request_token)
        )
    ");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_idempotency_key ON idempotency_records (idempotency_key)');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS logspanel_reconciliation (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER,
            provider_order_id TEXT,
            action TEXT NOT NULL,
            expected_provider_cost REAL,
            recorded_provider_cost REAL,
            customer_charge REAL,
            refund_amount REAL,
            note TEXT,
            status TEXT NOT NULL DEFAULT 'pending',
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            resolved_at TEXT,
            FOREIGN KEY (order_id) REFERENCES logspanel_orders(id) ON DELETE SET NULL
        )
    ");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_logspanel_recon_status ON logspanel_reconciliation (status, created_at DESC)');
}
