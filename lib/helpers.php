<?php
// 公共函数：格式化、鉴权、单号、项目汇总

function e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function money($n): string
{
    return number_format((float)$n, 2, '.', ',');
}

function qty($n): string
{
    $s = number_format((float)$n, 3, '.', '');
    if (str_contains($s, '.')) {
        $s = rtrim(rtrim($s, '0'), '.');
    }
    return $s === '' ? '0' : $s;
}

function today(): string
{
    return date('Y-m-d');
}

function now(): string
{
    return date('Y-m-d H:i');
}

function post(string $k, $d = null)
{
    $v = $_POST[$k] ?? null;
    if (is_array($v)) return $v;
    return ($v === null || $v === '') ? $d : trim((string)$v);
}

function get(string $k, $d = null)
{
    $v = $_GET[$k] ?? null;
    return ($v === null || $v === '') ? $d : trim((string)$v);
}

function fnum($v): float
{
    $s = str_replace([',', ' ', '￥', '¥'], '', (string)$v);
    return is_numeric($s) ? (float)$s : 0.0;
}

// ---------- 会话与消息 ----------

function flash(string $msg, string $type = 'ok'): void
{
    $_SESSION['flash'][] = ['msg' => $msg, 'type' => $type];
}

function flash_out(): string
{
    $out = '';
    foreach ($_SESSION['flash'] ?? [] as $f) {
        $cls = $f['type'] === 'err' ? 'flash err' : ($f['type'] === 'warn' ? 'flash warn' : 'flash ok');
        $out .= '<div class="' . $cls . '">' . e($f['msg']) . '</div>';
    }
    unset($_SESSION['flash']);
    return $out;
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

// ---------- CSRF ----------

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . csrf_token() . '">';
}

function csrf_check(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
    $t = $_POST['_token'] ?? '';
    if (!$t || !hash_equals($_SESSION['csrf'] ?? '', $t)) {
        http_response_code(419);
        exit('页面已过期，请返回重新提交（CSRF 校验失败）');
    }
}

// ---------- 用户与权限 ----------

const ROLE_NAMES = [
    'admin'   => '系统管理员',
    'pm'      => '项目经理',
    'dm'      => '部门经理',
    'buyer'   => '采购员',
    'keeper'  => '仓管员',
    'finance' => '财务',
];

// 每个角色可访问的模块及可写权限
// 部门经理（dm）：全模块只读 + 采购申请的部门经理审批权，任何业务数据都改不了
const ACL = [
    'admin'   => ['projects' => 'rw', 'purchase' => 'rw', 'stock' => 'rw', 'money' => 'rw',
                  'master' => 'rw', 'reports' => 'rw', 'admin' => 'rw', 'dashboard' => 'rw'],
    'pm'      => ['projects' => 'rw', 'purchase' => 'rw', 'stock' => 'r', 'money' => 'r',
                  'master' => 'r', 'reports' => 'rw', 'dashboard' => 'rw'],
    'dm'      => ['projects' => 'r', 'purchase' => 'r', 'stock' => 'r', 'money' => 'r',
                  'master' => 'r', 'reports' => 'r', 'dashboard' => 'rw'],
    'buyer'   => ['projects' => 'r', 'purchase' => 'rw', 'stock' => 'rw', 'master' => 'rw',
                  'reports' => 'r', 'dashboard' => 'rw'],
    'keeper'  => ['projects' => 'r', 'purchase' => 'r', 'stock' => 'rw', 'master' => 'rw',
                  'reports' => 'r', 'dashboard' => 'rw'],
    'finance' => ['projects' => 'r', 'purchase' => 'r', 'stock' => 'r', 'money' => 'rw',
                  'master' => 'r', 'reports' => 'rw', 'dashboard' => 'rw'],
];

// 采购申请状态：两级审批通过后才允许下单
const PR_STATUS = [
    'pending_cost' => ['待成本审批', 'amber'],
    'pending_mgr'  => ['待部门经理审批', 'blue'],
    'approved'     => ['已批准 · 可下单', 'green'],
    'rejected'     => ['已驳回', 'red'],
    'ordered'      => ['已下单', 'slate'],
    'closed'       => ['已关闭', 'gray'],
];

// 各审批环节由谁签：成本环节＝财务（成本），经理环节＝部门经理/项目经理，管理员可代签
const PR_STEP_ROLES = ['cost' => ['finance', 'admin'], 'mgr' => ['dm', 'pm', 'admin']];

function pr_step_can(string $step): bool
{
    $role = $_SESSION['role'] ?? '';
    return in_array($role, PR_STEP_ROLES[$step] ?? [], true);
}

function pr_pending_step(?string $status): ?string
{
    if ($status === 'pending_cost') return 'cost';
    if ($status === 'pending_mgr')  return 'mgr';
    return null;
}

function current_user(): ?array
{
    if (empty($_SESSION['uid'])) return null;
    static $u = null;
    if ($u && $u['id'] == $_SESSION['uid']) return $u;
    $u = one("SELECT * FROM users WHERE id=? AND active=1", [$_SESSION['uid']]);
    return $u ?: null;
}

function require_login(): void
{
    if (empty($_SESSION['uid'])) {
        redirect('index.php?r=login');
    }
}

function can(string $mod, string $level = 'r'): bool
{
    $role = $_SESSION['role'] ?? '';
    $acl  = ACL[$role] ?? [];
    $mine = $acl[$mod] ?? '';
    if ($mine === 'rw') return true;
    if ($mine === 'r') return $level === 'r';
    return false;
}

function require_perm(string $mod, string $level = 'r'): void
{
    require_login();
    if (!can($mod, $level)) {
        http_response_code(403);
        echo '<div style="padding:40px;font-family:sans-serif">没有访问该模块的权限，请用有权限的账号登录。</div>';
        exit;
    }
}

// ---------- 业务枚举 ----------

function tag_meta(string $tag): array
{
    return PROJECT_TAGS[$tag] ?? ['未知', 'gray'];
}

function tag_badge(string $tag): string
{
    [$name, $cls] = tag_meta($tag);
    return '<span class="tag ' . $cls . '">' . e($name) . '</span>';
}

/** 订单状态的顺序（意向 → 待进场 → 已进场 → 完工），只能沿这个顺序往前走 */
function project_tag_order(): array
{
    return array_keys(PROJECT_TAGS);
}

function project_tag_index(string $tag): int
{
    $i = array_search($tag, project_tag_order(), true);
    return $i === false ? -1 : (int)$i;
}

/** 下一段状态；已是完工返回 null */
function tag_next(string $tag): ?string
{
    $order = project_tag_order();
    $i = project_tag_index($tag);
    return ($i >= 0 && $i + 1 < count($order)) ? $order[$i + 1] : null;
}

/** 只允许前进一格：不跳级、不退回 */
function tag_can_advance(string $from, string $to): bool
{
    return project_tag_index($to) === project_tag_index($from) + 1;
}

/** 采购申请 / 采购订单只能挂在「已进场订单」上 */
function purchase_project_ok(int $pid): bool
{
    $p = one("SELECT tag FROM projects WHERE id=?", [$pid]);
    return $p && $p['tag'] === 'onsite';
}

function project_wh(int $projectId): int
{
    $wh = one("SELECT id FROM warehouses WHERE kind='project' AND project_id=?", [$projectId]);
    if ($wh) return (int)$wh['id'];

    $p = one("SELECT code, name, tag FROM projects WHERE id=?", [$projectId]);
    // 意向订单不建项目库：推进到待进场 / 已进场（或完工）时才自动开通
    if (!$p || !in_array((string)$p['tag'], ['pending', 'onsite', 'done'], true)) return 0;

    $code = 'P-' . ($p['code'] ?? ('X' . $projectId));
    db()->prepare("INSERT INTO warehouses(code,name,kind,project_id,keeper) VALUES(?,?,?,?,?)")
        ->execute([$code, '项目库（' . ($p['code'] ?? ('X' . $projectId)) . '）', 'project', $projectId, '']);
    return (int)db()->lastInsertId();
}

function project_wh_exists(int $projectId): bool
{
    $wh = one("SELECT id FROM warehouses WHERE kind='project' AND project_id=?", [$projectId]);
    return $wh ? true : false;
}

function hq_stock_qty(int $materialId): float
{
    $r = one("SELECT qty FROM stock WHERE wh_id=? AND material_id=?", [hq_wh(), $materialId]);
    return $r ? (float)$r['qty'] : 0.0;
}

function material_name(int $materialId): string
{
    $m = one("SELECT name, spec FROM materials WHERE id=?", [$materialId]);
    return $m ? ((string)$m['name'] . ($m['spec'] ? '（' . $m['spec'] . '）' : '')) : ('物料#' . $materialId);
}

function hq_wh(): int
{
    static $id = null;
    if ($id) return $id;
    $w = one("SELECT id FROM warehouses WHERE kind='hq' ORDER BY id LIMIT 1");
    if ($w) return $id = (int)$w['id'];
    db()->prepare("INSERT INTO warehouses(code,name,kind,keeper) VALUES('HQ','公司本级库','hq','')")->execute();
    return $id = (int)db()->lastInsertId();
}

function wh_name(?int $id): string
{
    if (!$id) return '—';
    $w = one("SELECT name FROM warehouses WHERE id=?", [$id]);
    return $w['name'] ?? '—';
}

// ---------- 单号 ----------

function next_no(string $prefix, string $table = 'stock_docs', ?string $date = null): string
{
    $ym   = date('Ym', strtotime($date ?: today()));
    $like = $prefix . '-' . $ym . '-%';
    $last = one("SELECT no FROM {$table} WHERE no LIKE ? ORDER BY no DESC LIMIT 1", [$like]);
    $seq  = 1;
    if ($last) {
        $parts = explode('-', $last['no']);
        $seq   = (int)end($parts) + 1;
    }
    return sprintf('%s-%s-%04d', $prefix, $ym, $seq);
}

// ---------- 项目汇总 ----------

function project_contract(int $pid): float
{
    $a = one("SELECT IFNULL(SUM(amount),0) v FROM contracts WHERE project_id=?", [$pid]);
    $b = one("SELECT IFNULL(SUM(CASE WHEN kind='cut' THEN -amount ELSE amount END),0) v
              FROM contract_changes WHERE project_id=?", [$pid]);
    return (float)$a['v'] + (float)$b['v'];
}

function project_material_cost(int $pid): float
{
    // 领用出库计入材料费，退料/完工回退冲减
    $out = one("SELECT IFNULL(SUM(l.amount),0) v
                FROM stock_docs d JOIN stock_lines l ON l.doc_id=d.id
                WHERE d.project_id=? AND d.status='posted' AND d.type='out'", [$pid]);
    $ret = one("SELECT IFNULL(SUM(l.amount),0) v
                FROM stock_docs d JOIN stock_lines l ON l.doc_id=d.id
                WHERE d.project_id=? AND d.status='posted' AND d.type='return'", [$pid]);
    return (float)$out['v'] - (float)$ret['v'];
}

function project_expense_cost(int $pid): array
{
    $rows = all("SELECT subject, IFNULL(SUM(amount),0) v FROM expenses
                 WHERE project_id=? GROUP BY subject", [$pid]);
    $map = [];
    foreach ($rows as $r) $map[$r['subject']] = (float)$r['v'];
    return $map;
}

// ---------- 成本明细（材料费 / 劳务费，按区域逐行登记，可多版本） ----------

function cost_versions(int $pid): array
{
    return all("SELECT * FROM cost_versions WHERE project_id=? ORDER BY ver DESC", [$pid]);
}

function cost_current_ver(int $pid): ?array
{
    $v = one("SELECT * FROM cost_versions WHERE project_id=? AND is_current=1 ORDER BY ver DESC", [$pid]);
    if ($v) return $v;
    $v = one("SELECT * FROM cost_versions WHERE project_id=? ORDER BY ver DESC", [$pid]);
    return $v ?: null;
}

function cost_items_of(int $vid): array
{
    return all("SELECT * FROM cost_items WHERE version_id=? ORDER BY sort, id", [$vid]);
}

/** 某个版本的合计：材料合价、施工（劳务）合价、总合价 */
function cost_sums_of(int $vid): array
{
    $rows = cost_items_of($vid);
    $mat = 0.0; $labor = 0.0;
    foreach ($rows as $r) {
        $q = (float)$r['qty'];
        $mat   += $q * (float)$r['material_price'];
        $labor += $q * (float)$r['labor_price'];
    }
    return ['mat' => $mat, 'labor' => $labor, 'total' => $mat + $labor, 'rows' => count($rows), 'items' => $rows];
}

/** 项目当前成本明细（version 为空取当前版本） */
function cost_detail(int $pid, ?int $vid = null): array
{
    $ver = null;
    if ($vid) $ver = one("SELECT * FROM cost_versions WHERE id=? AND project_id=?", [$vid, $pid]);
    if (!$ver) $ver = cost_current_ver($pid);
    if (!$ver) return ['ver' => null, 'mat' => 0.0, 'labor' => 0.0, 'total' => 0.0, 'rows' => 0, 'items' => []];
    $s = cost_sums_of((int)$ver['id']);
    return ['ver' => $ver, 'mat' => $s['mat'], 'labor' => $s['labor'],
            'total' => $s['total'], 'rows' => $s['rows'], 'items' => $s['items']];
}

/** 只有意向订单、待进场订单允许改成本 */
function cost_editable(array $project): bool
{
    return in_array($project['tag'], ['intent', 'pending'], true) && can('projects', 'w');
}

/**
 * 成本清单里的材料自动建入物料主数据。
 * 同名同规格已存在则复用（规格为空时按名称匹配），否则自动取 WL-### 编码建档。
 * 返回 ['id'=>物料id, 'code'=>编码, 'new'=>是否本次新建]，名称空时 id=0。
 */
function material_ensure(string $name, string $spec = '', string $unit = ''): array
{
    $name = trim($name);
    $spec = trim($spec);
    $unit = trim($unit);
    if ($name === '') {
        return ['id' => 0, 'code' => '', 'new' => false];
    }
    $pdo = db();
    $hit = null;
    if ($spec !== '') {
        $hit = one("SELECT id, code FROM materials
                    WHERE lower(trim(name)) = lower(?) AND lower(trim(IFNULL(spec, ''))) = lower(?)
                    ORDER BY code LIMIT 1", [$name, $spec]);
    }
    if (!$hit) {
        $hit = one("SELECT id, code FROM materials WHERE lower(trim(name)) = lower(?) ORDER BY code LIMIT 1", [$name]);
    }
    if ($hit) {
        return ['id' => (int)$hit['id'], 'code' => (string)$hit['code'], 'new' => false];
    }
    $max = 0;
    foreach (all("SELECT code FROM materials WHERE code LIKE 'WL-%'") as $r) {
        if (preg_match('/^WL-(\d+)$/', (string)$r['code'], $m)) {
            $max = max($max, (int)$m[1]);
        }
    }
    do {
        $max++;
        $code = 'WL-' . str_pad((string)$max, 3, '0', STR_PAD_LEFT);
    } while (one("SELECT id FROM materials WHERE code=?", [$code]));
    $pdo->prepare("INSERT INTO materials(code,name,spec,unit,category,note) VALUES(?,?,?,?,'','成本清单自动建档')")
        ->execute([$code, $name, $spec, $unit !== '' ? $unit : '个']);
    return ['id' => (int)$pdo->lastInsertId(), 'code' => $code, 'new' => true];
}

/**
 * 新建一个成本版本并置为当前。
 * 名称默认按保存时间生成（2026-12-08 17:05:30），$copyFrom 传当前版本 id 时把旧行复制过来。
 * 返回新版本 ['id'=>, 'ver'=>, 'title'=>]
 */
function cost_next_version(int $pid, string $by = '', string $note = '', ?int $copyFrom = null): array
{
    $pdo = db();
    $max = (int)(one("SELECT IFNULL(MAX(ver),0) v FROM cost_versions WHERE project_id=?", [$pid])['v']);
    $title = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE cost_versions SET is_current=0 WHERE project_id=?")->execute([$pid]);
    $pdo->prepare("INSERT INTO cost_versions(project_id,ver,title,note,created_by,created_at,is_current)
                   VALUES(?,?,?,?,?,?,1)")
        ->execute([$pid, $max + 1, $title, $note, $by, now()]);
    $id = (int)$pdo->lastInsertId();
    if ($copyFrom) {
        foreach (cost_items_of($copyFrom) as $it) {
            $pdo->prepare("INSERT INTO cost_items(project_id,version_id,area,name,spec,unit,qty,labor_price,material_price,source,labor_source,note,sort)
                           VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$pid, $id, $it['area'], $it['name'], $it['spec'] ?? '', $it['unit'], $it['qty'],
                           $it['labor_price'], $it['material_price'], $it['source'] ?? '',
                           $it['labor_source'] ?? '', $it['note'], $it['sort']]);
        }
    }
    return ['id' => $id, 'ver' => $max + 1, 'title' => $title];
}

/** 版本显示名：V3 · 2026-12-08 17:05:30（用户自己填的名称原样显示） */
function cost_ver_name(array $v): string
{
    $t = trim((string)($v['title'] ?? ''));
    if ($t === '') return 'V' . $v['ver'];
    if (preg_match('/^V\d/i', $t)) return $t;   // 老数据自带 V1/V2 前缀，不重复拼
    return 'V' . $v['ver'] . ' · ' . $t;
}

/**
 * 两个成本版本对比：按「区域 + 材料 + 参数」配对，算出新增 / 删除 / 数量与单价变化。
 * 返回 groups（按区域）、合计、以及各类行数统计。
 */
function cost_diff(int $pid, int $oldVid, int $newVid): array
{
    $oldV = one("SELECT * FROM cost_versions WHERE id=? AND project_id=?", [$oldVid, $pid]);
    $newV = one("SELECT * FROM cost_versions WHERE id=? AND project_id=?", [$newVid, $pid]);

    $mk = function (array $items): array {
        $map = [];
        foreach ($items as $it) {
            $k = trim((string)$it['area']) . '|' . trim((string)$it['name']) . '|' . trim((string)($it['spec'] ?? ''));
            $i = 1;
            $base = $k;
            while (isset($map[$k])) { $k = $base . '#' . (++$i); }
            $map[$k] = $it;
        }
        return $map;
    };
    $a = $mk($oldV ? cost_items_of((int)$oldV['id']) : []);
    $b = $mk($newV ? cost_items_of((int)$newV['id']) : []);

    $rows = [];
    foreach ($b as $k => $it) {
        $o = $a[$k] ?? null;
        $q  = (float)$it['qty'];
        $lq = (float)$it['labor_price'];
        $mq = (float)$it['material_price'];
        $os = $o ? (float)$o['qty'] * ((float)$o['labor_price'] + (float)$o['material_price']) : 0.0;
        $ns = $q * ($lq + $mq);
        $status = !$o ? 'new' : (abs($os - $ns) < 0.005 ? 'same' : 'chg');
        $rows[] = [
            'status' => $status,
            'area' => trim((string)$it['area']), 'name' => $it['name'], 'spec' => $it['spec'] ?? '',
            'unit' => $it['unit'], 'note' => $it['note'] ?? '',
            'oqty' => $o ? (float)$o['qty'] : null, 'nqty' => $q,
            'olabor' => $o ? (float)$o['labor_price'] : null, 'nlabor' => $lq,
            'omat' => $o ? (float)$o['material_price'] : null, 'nmat' => $mq,
            'osum' => $os, 'nsum' => $ns, 'delta' => $ns - $os,
        ];
        unset($a[$k]);
    }
    foreach ($a as $it) {
        $q = (float)$it['qty'];
        $os = $q * ((float)$it['labor_price'] + (float)$it['material_price']);
        $rows[] = [
            'status' => 'del',
            'area' => trim((string)$it['area']), 'name' => $it['name'], 'spec' => $it['spec'] ?? '',
            'unit' => $it['unit'], 'note' => $it['note'] ?? '',
            'oqty' => $q, 'nqty' => null,
            'olabor' => (float)$it['labor_price'], 'nlabor' => null,
            'omat' => (float)$it['material_price'], 'nmat' => null,
            'osum' => $os, 'nsum' => 0.0, 'delta' => -$os,
        ];
    }

    $order = ['new' => 0, 'chg' => 1, 'del' => 2, 'same' => 3];
    usort($rows, function ($x, $y) use ($order) {
        return [$x['area'], $order[$x['status']], $x['name']] <=> [$y['area'], $order[$y['status']], $y['name']];
    });

    $groups = []; $cnt = ['new' => 0, 'del' => 0, 'chg' => 0, 'same' => 0];
    foreach ($rows as $r) {
        $g = $r['area'] !== '' ? $r['area'] : '未分区';
        $groups[$g][] = $r;
        $cnt[$r['status']]++;
    }
    $sa = $oldV ? cost_sums_of((int)$oldV['id']) : ['mat' => 0, 'labor' => 0, 'total' => 0, 'rows' => 0];
    $sb = $newV ? cost_sums_of((int)$newV['id']) : ['mat' => 0, 'labor' => 0, 'total' => 0, 'rows' => 0];
    return ['old' => $oldV, 'new' => $newV, 'groups' => $groups, 'cnt' => $cnt,
            'a' => $sa, 'b' => $sb, 'dmat' => $sb['mat'] - $sa['mat'],
            'dlabor' => $sb['labor'] - $sa['labor'], 'dtotal' => $sb['total'] - $sa['total']];
}

/** 成本明细导入模板的列（中文表头 => 字段名），导入/导出共用 */
function cost_csv_cols(): array
{
    return [
        '区域/楼栋'        => 'area',
        '材料'            => 'name',
        '参数'            => 'spec',
        '单位'            => 'unit',
        '数量'            => 'qty',
        '施工单价'         => 'labor_price',
        '材料单价'         => 'material_price',
        '材料报价来源'      => 'source',
        '劳务报价来源'      => 'labor_source',
        '备注'            => 'note',
    ];
}

/** 表头别名归一（兼容旧模板、Excel 里手改过的表头） */
function cost_csv_key(string $h): ?string
{
    $h = str_replace([' ', "\t", '　'], '', trim($h));
    $h = rtrim($h, '*');
    $map = [
        '区域' => 'area', '区域/楼栋' => 'area', '楼栋' => 'area', '区域楼栋' => 'area',
        '材料' => 'name', '材料/设备' => 'name', '材料设备' => 'name', '名称' => 'name',
        '参数' => 'spec', '规格' => 'spec', '型号' => 'spec', '规格型号' => 'spec', '参数/规格' => 'spec',
        '单位' => 'unit',
        '数量' => 'qty',
        '施工单价' => 'labor_price', '劳务单价' => 'labor_price',
        '材料单价' => 'material_price',
        '材料报价来源' => 'source', '报价来源' => 'source', '材料来源' => 'source',
        '劳务报价来源' => 'labor_source', '劳务来源' => 'labor_source',
        '备注' => 'note',
    ];
    return $map[$h] ?? null;
}

/** 解析上传的 CSV（UTF-8/GBK 自动识别，逗号/制表符/分号自适应） */
function cost_parse_csv(string $path): array
{
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') return [];
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'GBK');
    }
    $first = strtok($raw, "\r\n");
    $cand = [',' => substr_count((string)$first, ','), "\t" => substr_count((string)$first, "\t"),
             ';' => substr_count((string)$first, ';')];
    arsort($cand);
    $delim = (string)array_key_first($cand);

    $fh = fopen('php://temp', 'r+');
    fwrite($fh, $raw);
    rewind($fh);
    $rows = []; $map = null;
    while (($line = fgetcsv($fh, 0, $delim)) !== false) {
        if ($line === [null] || (count($line) === 1 && trim((string)$line[0]) === '')) continue;
        if ($map === null) {
            $map = [];
            foreach ($line as $i => $h) {
                $k = cost_csv_key((string)$h);
                if ($k) $map[$i] = $k;
            }
            if (!$map) { fclose($fh); return []; }
            continue;
        }
        $rec = [];
        foreach ($map as $i => $k) $rec[$k] = trim((string)($line[$i] ?? ''));
        $rows[] = $rec;
    }
    fclose($fh);
    return $rows;
}

function project_cost(int $pid): array
{
    $map = project_expense_cost($pid);
    $det = cost_detail($pid);
    if ($det['rows'] > 0) {
        // 有成本明细时，材料费与劳务费以明细为准，费用支出里这两个科目不再重复计入
        $map['材料费'] = $det['mat'];
        $map['劳务与分包费'] = $det['labor'];
    } else {
        $map['材料费'] = project_material_cost($pid);
        $map['劳务与分包费'] = $map['劳务与分包费'] ?? 0;
    }
    $total = array_sum($map);
    $target = [];
    foreach (all("SELECT subject, amount FROM target_costs WHERE project_id=?", [$pid]) as $r) {
        $target[$r['subject']] = (float)$r['amount'];
    }
    return ['actual' => $map, 'target' => $target, 'total' => $total,
            'detail' => $det, 'stock_material' => project_material_cost($pid)];
}

function project_output(int $pid): float
{
    $r = one("SELECT IFNULL(SUM(output_value),0) v FROM progress_reports WHERE project_id=?", [$pid]);
    return (float)$r['v'];
}

function project_money(int $pid): array
{
    $inv = (float)one("SELECT IFNULL(SUM(amount),0) v FROM invoices WHERE project_id=?", [$pid])['v'];
    $rec = (float)one("SELECT IFNULL(SUM(amount),0) v FROM receipts WHERE project_id=?", [$pid])['v'];
    $out = project_output($pid);
    $con = project_contract($pid);
    return [
        'contract'  => $con,
        'output'    => $out,
        'to_invoice'=> $out - $inv,          // 已完未开票
        'invoiced'  => $inv,
        'received'  => $rec,
        'receivable'=> $inv - $rec,          // 已开票未收款
        'unbilled'  => $con - $out,          // 未产值部分
    ];
}

function project_retention(int $pid): array
{
    $amt = (float)one("SELECT IFNULL(SUM(amount),0) v FROM retentions WHERE project_id=?", [$pid])['v'];
    $rel = (float)one("SELECT IFNULL(SUM(released_amount),0) v FROM retentions WHERE project_id=?", [$pid])['v'];
    return ['amount' => $amt, 'released' => $rel, 'hold' => $amt - $rel];
}

/** 库存余额（单仓 + 物料） */
function stock_balance(int $whId, int $matId): array
{
    $r = one("SELECT qty, amount FROM stock WHERE wh_id=? AND material_id=?", [$whId, $matId]);
    return ['qty' => (float)($r['qty'] ?? 0), 'amount' => (float)($r['amount'] ?? 0)];
}

function stock_avg_price(int $whId, int $matId): float
{
    $b = stock_balance($whId, $matId);
    return $b['qty'] > 0 ? $b['amount'] / $b['qty'] : 0.0;
}

/** 某仓的结存均价表（material_id => 移动加权均价），出库/调拨/退料录单时直接带出 */
function stock_avg_prices(int $whId): array
{
    $rows = all("SELECT material_id, qty, amount FROM stock WHERE wh_id=? AND qty > 0", [$whId]);
    $map = [];
    foreach ($rows as $r) {
        $map[(int)$r['material_id']] = round((float)$r['amount'] / (float)$r['qty'], 4);
    }
    return $map;
}

// ---------- 金额大写 ----------

function rmb_upper($amount): string
{
    $amount = round((float)$amount, 2);
    $neg    = $amount < 0;
    $amount = abs($amount);
    $int    = (int)floor($amount + 0.00001);
    $dec    = (int)round(($amount - $int) * 100);
    if ($dec === 100) { $dec = 0; $int++; }

    $cn  = ['零', '壹', '贰', '叁', '肆', '伍', '陆', '柒', '捌', '玖'];
    $u1  = ['', '拾', '佰', '仟'];
    $u2  = ['', '万', '亿', '万亿', '亿亿'];

    if ($int === 0) {
        $intPart = '零';
    } else {
        $s      = (string)$int;
        $groups = [];
        while (strlen($s) > 0) {
            $take     = strlen($s) % 4 ?: 4;
            $groups[] = substr($s, 0, $take);
            $s        = substr($s, $take);
        }
        $count   = count($groups);
        $intPart = '';
        $needZero = false;
        foreach ($groups as $idx => $g) {
            $level = $count - $idx - 1;
            $glen  = strlen($g);
            $gs    = '';
            $gz    = false;
            for ($i = 0; $i < $glen; $i++) {
                $d = (int)$g[$i];
                $p = $glen - $i - 1;
                if ($d === 0) {
                    $gz = true;
                } else {
                    if ($gz && $gs !== '') $gs .= '零';
                    $gz = false;
                    $gs .= $cn[$d] . $u1[$p];
                }
            }
            if ($gs === '') { $needZero = true; continue; }
            if ($needZero && $intPart !== '') $intPart .= '零';
            $needZero = false;
            $intPart  .= $gs . $u2[$level];
        }
    }

    $res = ($neg ? '负' : '') . $intPart . '元';
    if ($dec === 0) {
        $res .= '整';
    } else {
        $jiao = intdiv($dec, 10);
        $fen  = $dec % 10;
        if ($jiao > 0) $res .= $cn[$jiao] . '角';
        elseif ($fen > 0) $res .= '零';
        if ($fen > 0) $res .= $cn[$fen] . '分';
    }
    return $res;
}
