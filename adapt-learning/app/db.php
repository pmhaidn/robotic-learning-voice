<?php
/**
 * Kết nối MySQL bằng PDO và các hàm truy vấn ngắn gọn.
 * Mọi truy vấn đều dùng tham số (prepared statement) để chống SQL injection.
 */
declare(strict_types=1);

function db(bool $reconnect = false): PDO
{
    static $pdo = null;
    if ($reconnect) $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $c = $GLOBALS['CONFIG']['db'];
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], (int)$c['port'], $c['name']);
    $pdo = new PDO($dsn, $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec("SET time_zone = '+07:00'");
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    try {
        $st = db()->prepare($sql);
        $st->execute($params);
        return $st;
    } catch (Throwable $e) {
        // Hosting miễn phí hay ngắt kết nối MySQL khi chờ lâu (vd. gọi AI): tự kết nối lại một lần
        if (!preg_match('/gone away|Lost connection|\b2006\b|\b2013\b/i', $e->getMessage())) throw $e;
        try { $inTx = db()->inTransaction(); } catch (Throwable $_) { $inTx = false; }
        if ($inTx) throw $e;
        $st = db(true)->prepare($sql);
        $st->execute($params);
        return $st;
    }
}

function row(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function rows(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function val(string $sql, array $params = [])
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

function insert(string $table, array $data): int
{
    $cols = array_keys($data);
    $sql = sprintf(
        'INSERT INTO %s (%s) VALUES (%s)',
        $table,
        implode(',', array_map(fn($c) => "`$c`", $cols)),
        implode(',', array_fill(0, count($cols), '?'))
    );
    q($sql, array_values($data));
    return (int)db()->lastInsertId();
}

function update(string $table, array $data, string $where, array $whereParams = []): int
{
    $set = implode(',', array_map(fn($c) => "`$c` = ?", array_keys($data)));
    return q("UPDATE $table SET $set WHERE $where", array_merge(array_values($data), $whereParams))->rowCount();
}

/** Tạo chuỗi "?,?,?" cho mệnh đề IN */
function in_list(array $values): string
{
    return implode(',', array_fill(0, max(1, count($values)), '?'));
}
