<?php

return static function (PDO $pdo, Schema $schema): void {
    if (!$schema->tableExists('config')) {
        return;
    }
    $pdo->exec("DELETE FROM config WHERE scope = 'pay' AND name IN ('apinowpayment', 'nowpaymentstatus', 'chashbackplisio', 'minbalanceplisio', 'maxbalanceplisio', 'helpplisio')");
};
