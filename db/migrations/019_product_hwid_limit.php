<?php

return static function (PDO $pdo, Schema $schema): void {
    if (!$schema->tableExists('product')) {
        return;
    }

    // Idempotent: safe to run on every bootstrap and during fork synchronization.
    $schema->addColumn('product', 'hwid_limit', null, 'INT NULL DEFAULT NULL');
};
