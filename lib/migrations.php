<?php

function run_migrations(PDO $pdo, string $migrationsDir): void {
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS schema_migrations (
            version TEXT PRIMARY KEY,
            applied_at TEXT NOT NULL DEFAULT (datetime(\'now\'))
        )
    ');

    $files = glob(rtrim($migrationsDir, '/') . '/*.sql');
    if ($files === false) {
        throw new RuntimeException('Unable to read migrations directory.');
    }

    sort($files, SORT_STRING);

    $appliedStmt = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ?');
    $recordStmt = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');

    foreach ($files as $file) {
        $version = basename($file);
        $appliedStmt->execute([$version]);
        if ($appliedStmt->fetchColumn()) {
            continue;
        }

        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException('Unable to read migration: ' . $version);
        }

        $pdo->beginTransaction();
        try {
            $pdo->exec($sql);
            $recordStmt->execute([$version]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
