<?php

// Operator request 2026-12-29: large digital files sent by the web server through temporary links (DownloadLinks). A row is one
// hard link below <shop>/download-links/<dir>/: in stock while expires_at is NULL, then handed to one entitlement.
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        $autoinc = $isSqlite ? '' : ' AUTO_INCREMENT';
        $short = MigrationSql::short($isSqlite);
        $hash = $isSqlite ? 'TEXT' : 'CHAR(64)';

        // No foreign keys: the worker deletes the file together with its row, also after the asset or the order is gone.
        $db->exec("CREATE TABLE IF NOT EXISTS digital_download_links (
            id INTEGER PRIMARY KEY{$autoinc},
            asset_id INTEGER NOT NULL,
            dir {$hash} NOT NULL,
            link_file {$short} NOT NULL,
            source {$hash} NOT NULL,
            entitlement_id INTEGER DEFAULT NULL,
            expires_at BIGINT DEFAULT NULL,
            created_at BIGINT NOT NULL,
            UNIQUE(dir),
            UNIQUE(entitlement_id)
        )");
        MigrationSql::index($db, $isSqlite, 'digital_download_links', 'idx_download_links_stock', 'asset_id, expires_at');
    }
};
