<?php

function db_query(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function db_fetch(PDO $pdo, string $sql, array $params = []): ?array
{
    return db_query($pdo, $sql, $params)->fetch() ?: null;
}

function db_fetchAll(PDO $pdo, string $sql, array $params = []): array
{
    return db_query($pdo, $sql, $params)->fetchAll();
}

function db_count(PDO $pdo, string $sql, array $params = []): int
{
    return (int) db_query($pdo, $sql, $params)->fetchColumn();
}

function move_display_order(PDO $pdo, string $table, int $id, int $position): void
{
    $current = $pdo->query("SELECT id, display_order FROM `$table` ORDER BY display_order, id FOR UPDATE")->fetchAll(PDO::FETCH_KEY_PAIR);
    $ids = array_keys($current);
    $from = array_search($id, $ids, true);
    $to = max(0, min(count($ids) - 1, $position - 1));
    if ($from === false || $from === $to) {
        return;
    }
    array_splice($ids, $from, 1);
    array_splice($ids, $to, 0, [$id]);
    $stmt = $pdo->prepare("UPDATE `$table` SET display_order = ? WHERE id = ?");
    foreach ($ids as $index => $rowId) {
        if ((int) $current[$rowId] !== $index + 1) {
            $stmt->execute([$index + 1, $rowId]);
        }
    }
}
