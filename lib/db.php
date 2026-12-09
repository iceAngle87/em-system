<?php
// 数据库连接与初始化

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    $file = DATA_DIR . '/app.db';
    $isNew = !file_exists($file);

    $pdo = new PDO('sqlite:' . $file, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');

    if ($isNew || !db_table_exists('users')) {
        db_install($pdo);
    }
    db_migrate($pdo);
    return $pdo;
}

function db_table_exists(string $name): bool
{
    try {
        $st = db()->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
        $st->execute([$name]);
        return (bool)$st->fetch();
    } catch (Throwable $e) {
        return false;
    }
}

function db_install(PDO $pdo): void
{
    $sql = file_get_contents(__DIR__ . '/schema.sql');
    $pdo->exec($sql);
    $pdo->exec("INSERT OR IGNORE INTO config(k,v) VALUES('company','唐山示例弱电工程有限公司')");
    $pdo->exec("INSERT OR IGNORE INTO config(k,v) VALUES('company_short','示例弱电')");
    $pdo->exec("INSERT OR IGNORE INTO config(k,v) VALUES('schema_ver','1')");
    $pdo->exec("INSERT OR IGNORE INTO config(k,v) VALUES('seeded','0')");
}

/** 增量升级：已有库也能补上后续版本的表与字段（幂等，可反复执行） */
function db_migrate(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    $ver = (int)($pdo->query("SELECT v FROM config WHERE k='schema_ver'")->fetchColumn() ?: 1);

    if ($ver < 2) {
        // 采购申请：两级审批字段
        $cols = [];
        foreach ($pdo->query("PRAGMA table_info(purchase_requests)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[$c['name']] = true;
        }
        $add = [
            'cost_approver' => 'TEXT', 'cost_at' => 'TEXT', 'cost_note' => 'TEXT',
            'mgr_approver'  => 'TEXT', 'mgr_at'  => 'TEXT', 'mgr_note'  => 'TEXT',
        ];
        foreach ($add as $name => $type) {
            if (!isset($cols[$name])) {
                $pdo->exec("ALTER TABLE purchase_requests ADD COLUMN $name $type");
            }
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS pr_approvals(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            pr_id INTEGER NOT NULL REFERENCES purchase_requests(id) ON DELETE CASCADE,
            step TEXT NOT NULL, decision TEXT NOT NULL, approver TEXT, role TEXT,
            note TEXT, created_at TEXT)");
        $pdo->exec("UPDATE purchase_requests SET status='pending_cost' WHERE status='draft'");
        $pdo->exec("INSERT INTO config(k,v) VALUES('schema_ver','2')
                    ON CONFLICT(k) DO UPDATE SET v='2'");
        $ver = 2;
    }

    if ($ver < 3) {
        // 成本明细（按楼栋登记材料费/劳务费）与版本
        $pdo->exec("CREATE TABLE IF NOT EXISTS cost_versions(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
            ver INTEGER NOT NULL, title TEXT, note TEXT,
            created_by TEXT, created_at TEXT, is_current INTEGER DEFAULT 0)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS cost_items(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
            version_id INTEGER NOT NULL REFERENCES cost_versions(id) ON DELETE CASCADE,
            area TEXT, name TEXT, unit TEXT,
            qty REAL DEFAULT 0, labor_price REAL DEFAULT 0, material_price REAL DEFAULT 0,
            note TEXT, sort INTEGER DEFAULT 0)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_cost_items_ver ON cost_items(version_id)");
        $pdo->exec("INSERT INTO config(k,v) VALUES('schema_ver','3')
                    ON CONFLICT(k) DO UPDATE SET v='3'");
        $ver = 3;
    }

    if ($ver < 4) {
        // 成本明细：报价来源（这条材料价依据哪份报价/哪家供应商）
        $cols = [];
        foreach ($pdo->query("PRAGMA table_info(cost_items)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[$c['name']] = true;
        }
        if (!isset($cols['source'])) {
            $pdo->exec("ALTER TABLE cost_items ADD COLUMN source TEXT DEFAULT ''");
        }
        $pdo->exec("INSERT INTO config(k,v) VALUES('schema_ver','4')
                    ON CONFLICT(k) DO UPDATE SET v='4'");
        $ver = 4;
    }

    if ($ver < 5) {
        // 报价来源拆两列：source=材料报价来源，labor_source=劳务报价来源
        $cols = [];
        foreach ($pdo->query("PRAGMA table_info(cost_items)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[$c['name']] = true;
        }
        if (!isset($cols['labor_source'])) {
            $pdo->exec("ALTER TABLE cost_items ADD COLUMN labor_source TEXT DEFAULT ''");
        }
        $pdo->exec("INSERT INTO config(k,v) VALUES('schema_ver','5')
                    ON CONFLICT(k) DO UPDATE SET v='5'");
        $ver = 5;
    }

    if ($ver < 6) {
        // 成本明细：参数（规格型号，如 42U、800×600、20kVA）
        $cols = [];
        foreach ($pdo->query("PRAGMA table_info(cost_items)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[$c['name']] = true;
        }
        if (!isset($cols['spec'])) {
            $pdo->exec("ALTER TABLE cost_items ADD COLUMN spec TEXT DEFAULT ''");
        }
        $pdo->exec("INSERT INTO config(k,v) VALUES('schema_ver','6')
                    ON CONFLICT(k) DO UPDATE SET v='6'");
        $ver = 6;
    }

    if ($ver < 7) {
        // 过账留痕：谁点的过账、什么时候（在线确认，不再要人工签字）
        $cols = [];
        foreach ($pdo->query("PRAGMA table_info(stock_docs)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[$c['name']] = true;
        }
        if (!isset($cols['posted_by'])) {
            $pdo->exec("ALTER TABLE stock_docs ADD COLUMN posted_by TEXT");
        }
        if (!isset($cols['posted_at'])) {
            $pdo->exec("ALTER TABLE stock_docs ADD COLUMN posted_at TEXT");
        }
        $pdo->exec("INSERT INTO config(k,v) VALUES('schema_ver','7')
                    ON CONFLICT(k) DO UPDATE SET v='7'");
    }
}

/** 常用查询快捷方式 */
function q(string $sql, array $args = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}

function one(string $sql, array $args = [])
{
    return q($sql, $args)->fetch();
}

function all(string $sql, array $args = []): array
{
    return q($sql, $args)->fetchAll();
}

/** 配置读取 */
function cfg(string $key, string $default = ''): string
{
    static $cache = [];
    if (!array_key_exists($key, $cache)) {
        $row = one("SELECT v FROM config WHERE k=?", [$key]);
        $cache[$key] = $row['v'] ?? $default;
    }
    return (string)$cache[$key];
}

function cfg_set(string $key, string $value): void
{
    q("INSERT INTO config(k,v) VALUES(?,?)
       ON CONFLICT(k) DO UPDATE SET v=excluded.v", [$key, $value]);
}
