<?php
// 备份数据库：VACUUM INTO 生成一致性快照，服务运行中也能安全备份
require __DIR__ . '/../lib/config.php';

$src = DATA_DIR . '/app.db';
if (!file_exists($src)) {
    fwrite(STDERR, "数据库不存在：{$src}\n");
    exit(1);
}
$dir = BASE_DIR . '/backup';
if (!is_dir($dir)) mkdir($dir, 0777, true);

$target = $dir . '/app-' . date('Ymd-Hi') . '.db';
try {
    $pdo = new PDO('sqlite:' . $src, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec("VACUUM INTO '" . str_replace("'", "''", $target) . "'");
    $size = filesize($target);
    printf("备份完成：%s（%.1f KB）\n", $target, $size / 1024);
} catch (Throwable $e) {
    fwrite(STDERR, '备份失败：' . $e->getMessage() . "\n");
    exit(1);
}
