<?php
session_start();
require __DIR__ . '/lib/config.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/helpers.php';
require __DIR__ . '/lib/stock.php';
require __DIR__ . '/lib/ui.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
}

// 首次运行灌入演示数据（可在“用户与设置”里清空重来）
if (cfg('seeded', '1') === '0') {
    require __DIR__ . '/lib/seed.php';
}

$routes = ['login', 'logout', 'dashboard', 'projects', 'project', 'purchase', 'stock', 'print', 'reports', 'master', 'admin'];
$r = (string)($_GET['r'] ?? 'dashboard');
if (!in_array($r, $routes, true)) $r = 'dashboard';

$file = __DIR__ . '/pages/' . $r . '.php';
if (!file_exists($file)) $file = __DIR__ . '/pages/dashboard.php';

if ($r !== 'login' && $r !== 'logout') {
    require_login();
}

require $file;
