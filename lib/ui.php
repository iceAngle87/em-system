<?php
// 页面框架

function nav_items(): array
{
    return [
        'dashboard' => ['看板', 'index.php?r=dashboard', 'dashboard'],
        'projects'  => ['项目', 'index.php?r=projects', 'projects'],
        'purchase'  => ['采购', 'index.php?r=purchase', 'purchase'],
        'stock'     => ['库存', 'index.php?r=stock', 'stock'],
        'reports'   => ['报表', 'index.php?r=reports', 'reports'],
        'master'    => ['基础数据', 'index.php?r=master', 'master'],
        'admin'     => ['用户与设置', 'index.php?r=admin', 'admin'],
    ];
}

function page_header(string $title, string $sub = '', string $active = ''): void
{
    $u = current_user();
    $company = cfg('company', '示例公司');
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">';
    echo '<title>' . e($title) . ' · ' . e($company) . '</title>';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    $v = file_exists(__DIR__ . '/../assets/app.css') ? filemtime(__DIR__ . '/../assets/app.css') : 0;
    echo '<link rel="stylesheet" href="assets/app.css?v=' . $v . '"></head><body>';
    echo '<div class="shell">';

    echo '<aside class="side">';
    echo '<div class="brand"><div class="brand-mark">弱</div><div><div class="brand-name">工程与库存</div>';
    echo '<div class="brand-sub">' . e($company) . '</div></div></div>';
    echo '<nav class="nav">';
    foreach (nav_items() as $key => $it) {
        if (!can($key)) continue;
        $cls = $active === $it[2] ? 'nav-item on' : 'nav-item';
        echo '<a class="' . $cls . '" href="' . $it[1] . '">' . e($it[0]) . '</a>';
    }
    echo '</nav>';
    echo '<div class="side-foot">';
    if ($u) {
        echo '<div class="who"><span class="dot"></span>' . e($u['real_name'] ?: $u['username']);
        echo '<span class="role">' . e(ROLE_NAMES[$u['role']] ?? $u['role']) . '</span></div>';
        echo '<a class="logout" href="index.php?r=logout">退出登录</a>';
    }
    echo '</div></aside>';

    echo '<main class="main">';
    echo '<div class="page-head"><div><h1>' . e($title) . '</h1>';
    if ($sub !== '') echo '<div class="sub">' . $sub . '</div>';
    echo '</div><div class="head-actions">';
    echo '<span class="ver">v' . APP_VER . '</span>';
    echo '</div></div>';
    echo flash_out();
}

function page_footer(): void
{
    echo '</main></div>';
    $v = file_exists(__DIR__ . '/../assets/app.js') ? filemtime(__DIR__ . '/../assets/app.js') : 0;
    echo '<script src="assets/app.js?v=' . $v . '"></script>';
    echo '</body></html>';
}

/** 表单下拉：项目；$tags 传 'onsite' 或 ['pending','onsite'] 时只列这些阶段的项目 */
function select_projects(?int $sel, string $name = 'project_id', string $cls = '', string|array|null $tags = null): void
{
    $tags = $tags === null ? null : (array)$tags;
    echo '<select name="' . $name . '" class="' . $cls . '">';
    if ($tags !== null) echo '<option value="">选择项目…</option>';
    $rows = $tags === null
        ? all("SELECT id, code, name, tag FROM projects ORDER BY id DESC")
        : all("SELECT id, code, name, tag FROM projects WHERE tag IN (" . implode(',', array_fill(0, count($tags), '?')) . ") ORDER BY id DESC", $tags);
    foreach ($rows as $p) {
        $v = tag_meta($p['tag'])[0];
        echo '<option value="' . $p['id'] . '"' . ($sel == $p['id'] ? ' selected' : '') . '>'
            . e($p['code'] . ' ' . $p['name'] . '（' . $v . '）') . '</option>';
    }
    echo '</select>';
}

/** 表单下拉：物料 */
function select_materials(?string $sel = null, string $name = 'material_id', string $cls = ''): void
{
    echo '<select name="' . $name . '" class="' . $cls . '">';
    echo '<option value="">选择物料…</option>';
    foreach (all("SELECT id, code, name, spec, unit FROM materials ORDER BY code") as $m) {
        echo '<option value="' . $m['id'] . '"' . ($sel == $m['id'] ? ' selected' : '') . '>'
            . e($m['code'] . '｜' . $m['name'] . ($m['spec'] ? ' ' . $m['spec'] : '') . '（' . $m['unit'] . '）') . '</option>';
    }
    echo '</select>';
}

/** 空状态 */
function empty_state(string $text): void
{
    echo '<div class="empty">' . e($text) . '</div>';
}
