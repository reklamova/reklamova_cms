<?php

declare(strict_types=1);

return new class {
    public function up(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS catalog_redirects (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                old_path VARCHAR(900) NOT NULL,
                new_path VARCHAR(900) NOT NULL,
                entity_type VARCHAR(30) NOT NULL DEFAULT "catalog",
                entity_id BIGINT UNSIGNED NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_catalog_redirects_old_path (old_path),
                KEY idx_catalog_redirects_new_path (new_path)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS catalog_redirects');
    }
};
