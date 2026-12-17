<?php
declare(strict_types=1);

function database(): PDO
{
    $dataDir = getenv('DATA_DIR') ?: dirname(__DIR__) . '/data';
    if (!is_dir($dataDir) && !mkdir($dataDir, 0775, true) && !is_dir($dataDir)) {
        throw new RuntimeException("Unable to create data directory: {$dataDir}");
    }

    $db = new PDO('sqlite:' . $dataDir . '/collection.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA foreign_keys = ON');
    migrate_schema($db);

    return $db;
}

function migrate_schema(PDO $db): void
{
    $db->beginTransaction();
    try {
        $db->exec(
            'CREATE TABLE IF NOT EXISTS items (
                id INTEGER NOT NULL PRIMARY KEY,
                kind VARCHAR(10) NOT NULL,
                name VARCHAR(255) NOT NULL,
                platform VARCHAR(50),
                series VARCHAR(255),
                image_url VARCHAR(500),
                external_id VARCHAR(255) UNIQUE
            )'
        );
        $db->exec('CREATE INDEX IF NOT EXISTS ix_items_kind ON items (kind)');
        $db->exec('CREATE INDEX IF NOT EXISTS ix_items_name ON items (name)');
        $db->exec(
            'CREATE TABLE IF NOT EXISTS copies (
                id INTEGER NOT NULL PRIMARY KEY,
                item_id INTEGER NOT NULL REFERENCES items (id) ON DELETE CASCADE,
                status VARCHAR(10) NOT NULL,
                condition VARCHAR(10),
                price FLOAT,
                estimated_price FLOAT,
                purchase_date DATE,
                notes TEXT
            )'
        );
        $db->exec('CREATE INDEX IF NOT EXISTS ix_copies_item_id ON copies (item_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS ix_copies_status ON copies (status)');
        $columns = $db->query('PRAGMA table_info(copies)')->fetchAll();
        $hasEstimate = false;
        foreach ($columns as $column) {
            if ($column['name'] === 'estimated_price') {
                $hasEstimate = true;
                break;
            }
        }
        if (!$hasEstimate) {
            $db->exec('ALTER TABLE copies ADD COLUMN estimated_price FLOAT');
        }
        $db->exec(
            'CREATE TABLE IF NOT EXISTS compat (
                id INTEGER NOT NULL PRIMARY KEY,
                amiibo_id INTEGER NOT NULL REFERENCES items (id) ON DELETE CASCADE,
                game_id INTEGER NOT NULL REFERENCES items (id) ON DELETE CASCADE,
                usage TEXT,
                CONSTRAINT uq_compat_amiibo_game UNIQUE (amiibo_id, game_id)
            )'
        );
        $db->exec('CREATE INDEX IF NOT EXISTS ix_compat_amiibo_id ON compat (amiibo_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS ix_compat_game_id ON compat (game_id)');
        $db->exec(
            'CREATE TABLE IF NOT EXISTS admin_account (
                id INTEGER NOT NULL PRIMARY KEY CHECK (id = 1),
                username VARCHAR(32) NOT NULL UNIQUE CHECK (username = \'admin\'),
                password_hash TEXT NOT NULL
            )'
        );
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}
