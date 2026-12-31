<?php

return static function (PDO $pdo, Schema $schema): void {
    if (!$schema->tableExists('config')) {
        return;
    }
    $pdo->exec("DELETE FROM config WHERE scope = 'pay' AND name IN ('statusiranpay3', 'apiiranpay', 'chashbackiranpay3', 'helpiranpay3', 'minbalanceiranpay', 'maxbalanceiranpay')");
};
