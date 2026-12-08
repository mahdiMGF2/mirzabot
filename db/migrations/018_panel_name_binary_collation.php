<?php

return static function (PDO $pdo, Schema $schema): void {
    $columns = [
        ['invoice', 'Service_location', 'ALTER TABLE `invoice` MODIFY `Service_location` VARCHAR(200) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL'],
        ['product', 'Location', 'ALTER TABLE `product` MODIFY `Location` VARCHAR(200) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL'],
    ];
    $columnInfo = $pdo->prepare("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    foreach ($columns as [$table, $column, $query]) {
        if (!$schema->tableExists($table)) {
            continue;
        }
        try {
            $columnInfo->execute([$table, $column]);
            $collation = $columnInfo->fetchColumn();
            if ($collation === false || $collation === 'utf8mb4_bin') {
                continue;
            }
            $pdo->exec($query);
        } catch (Throwable $e) {
            error_log("[db:migration:panel_name_collation:$table] " . $e->getMessage());
        }
    }
};
