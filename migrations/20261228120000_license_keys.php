<?php

// Operator request 2026-12-28: software sold with a license key (VST3 plugins). license_sources says how a SKU's license is
// made (one SKU may have several: a bundle), licenses holds one row per bought unit and source, license_keys the stock of
// ready-made keys of a 'key_pool' source, license_counters the next license number of a signing profile.
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        $autoinc = $isSqlite ? '' : ' AUTO_INCREMENT';
        $short = MigrationSql::short($isSqlite);
        $text = MigrationSql::text($isSqlite);
        $datetime = MigrationSql::datetime($isSqlite);
        $hash = $isSqlite ? 'TEXT' : 'CHAR(64)';
        $created = $isSqlite ? "TEXT DEFAULT (datetime('now'))" : 'DATETIME DEFAULT CURRENT_TIMESTAMP';

        $db->exec("CREATE TABLE IF NOT EXISTS license_sources (
            id INTEGER PRIMARY KEY{$autoinc},
            sku {$short} NOT NULL,
            source_key {$short} NOT NULL DEFAULT 'default',
            label {$short} NOT NULL DEFAULT '',
            issuer {$short} NOT NULL,
            profile {$short} NOT NULL DEFAULT '',
            active INTEGER NOT NULL DEFAULT 1,
            created_at {$created},
            updated_at {$created},
            UNIQUE(sku, source_key)
        )");

        $db->exec("CREATE TABLE IF NOT EXISTS licenses (
            id INTEGER PRIMARY KEY{$autoinc},
            store_id {$short} NOT NULL DEFAULT 'default',
            order_id INTEGER NOT NULL,
            order_item_id INTEGER NOT NULL,
            source_id INTEGER NOT NULL,
            unit_no INTEGER NOT NULL,
            profile {$short} DEFAULT NULL,
            license_no BIGINT DEFAULT NULL,
            license_text {$text} NOT NULL,
            status {$short} NOT NULL DEFAULT 'active',
            delivered_at {$datetime} DEFAULT NULL,
            revoked_at {$datetime} DEFAULT NULL,
            revoked_reason {$short} DEFAULT NULL,
            created_at {$created},
            updated_at {$created},
            UNIQUE(order_item_id, source_id, unit_no),
            UNIQUE(profile, license_no),
            FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
            FOREIGN KEY (order_item_id) REFERENCES order_items(id) ON DELETE CASCADE,
            FOREIGN KEY (source_id) REFERENCES license_sources(id)
        )");
        MigrationSql::index($db, $isSqlite, 'licenses', 'idx_licenses_order', 'order_id');

        // license_id has no foreign key: a key handed out stays used when its order is deleted.
        $db->exec("CREATE TABLE IF NOT EXISTS license_keys (
            id INTEGER PRIMARY KEY{$autoinc},
            source_id INTEGER NOT NULL,
            key_text {$text} NOT NULL,
            key_hash {$hash} NOT NULL,
            license_id INTEGER DEFAULT NULL,
            created_at {$created},
            UNIQUE(source_id, key_hash),
            FOREIGN KEY (source_id) REFERENCES license_sources(id)
        )");
        MigrationSql::index($db, $isSqlite, 'license_keys', 'idx_license_keys_free', 'source_id, license_id');

        $db->exec("CREATE TABLE IF NOT EXISTS license_counters (
            profile {$short} NOT NULL PRIMARY KEY,
            next_no BIGINT NOT NULL
        )");
    }
};
