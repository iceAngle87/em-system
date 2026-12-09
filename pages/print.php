<?php
require_login();
require_perm('stock');

$type = (string)get('type', 'doc');
$id   = (int)get('id', 0);
$company = cfg('company');

function p_open(string $title, array $meta, string $company): void
{
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">';
    echo '<title>' . e($title) . '</title><link rel="stylesheet" href="assets/print.css"></head><body>';
    echo '<div class="no-print bar"><span>打印预览 · A4</span>';
    echo '<button onclick="window.print()">打印 / 另存 PDF</button>';
    echo '<a href="' . e($_SERVER['HTTP_REFERER'] ?? 'index.php') . '">返回</a></div>';
    echo '<div class="sheet">';
    echo '<div class="p-head"><div class="p-co">' . e($company) . '</div>';
    echo '<div class="p-title">' . e($title) . '</div>';
    echo '<table class="p-meta"><tr>';
    $i = 0;
    foreach ($meta as $k => $v) {
        echo '<td><b>' . e($k) . '</b>' . e($v) . '</td>';
        $i++;
        if ($i % 3 === 0 && $i < count($meta)) echo '</tr><tr>';
    }
    echo '</tr></table></div>';
}

function p_close(array $signs = ['制单', '审核', '仓管', '领用 / 供应商'], string $note = ''): void
{
    if ($note !== '') {
        echo '<div class="p-note">' . e($note) . '</div>';
    }
    echo '<div class="p-sign">';
    foreach ($signs as $s) {
        echo '<div>' . e($s) . '：<span class="line"></span></div>';
    }
    echo '</div>';
    echo '<div class="p-foot">打印时间：' . date('Y-m-d H:i') . '　　' . e(cfg('company')) . '</div>';
    echo '</div></body></html>';
}

function p_line_table(array $rows, array $cols, string $total = '', string $upper = '', string $cls = ''): void
{
    echo '<table class="p-tbl ' . $cls . '"><thead><tr>';
    foreach ($cols as $c) {
        echo '<th' . (($c[2] ?? '') === 'num' ? ' class="num"' : '') . '>' . e($c[0]) . '</th>';
    }
    echo '</tr></thead><tbody>';
    if (!$rows) {
        echo '<tr><td colspan="' . count($cols) . '" class="center">（无明细）</td></tr>';
    }
    foreach ($rows as $r) {
        echo '<tr>';
        foreach ($cols as $c) {
            $v = $r[$c[1]] ?? '';
            echo '<td' . (($c[2] ?? '') === 'num' ? ' class="num"' : '') . '>' . (($c[2] ?? '') === 'num' ? e(money($v)) : e($v)) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody>';
    if ($total !== '') {
        echo '<tfoot><tr><td colspan="' . (count($cols) - 2) . '" class="num">合计</td>';
        echo '<td class="num">' . e($total) . '</td><td></td></tr>';
        if ($upper !== '') {
            echo '<tr><td colspan="' . count($cols) . '" class="upper">金额大写：' . e($upper) . '</td></tr>';
        }
        echo '</tfoot>';
    }
    echo '</table>';
}

// ---------------- A4 三等分单据（210 × 99 mm） ----------------
function p_open_slip(string $title, string $company): void
{
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">';
    echo '<title>' . e($title) . '</title><link rel="stylesheet" href="assets/print.css">';
    echo '<style>@page{size:210mm 99mm;margin:3mm 4mm}</style></head><body>';
    echo '<div class="no-print bar"><span>打印预览 · A4 三等分（210 × 99 mm，每张单据一格）</span>';
    echo '<button onclick="window.print()">打印 / 另存 PDF</button>';
    echo '<a href="' . e($_SERVER['HTTP_REFERER'] ?? 'index.php') . '">返回</a></div>';
    echo '<div class="slips">';
}

function p_close_slip(): void
{
    echo '</div></body></html>';
}

/** 一张三等分单据的开头：公司名 + 单据名 + 单号（多页时带页码） */
function slip_head(string $title, string $company, string $no, int $page, int $pages): void
{
    echo '<div class="slip">';
    echo '<div class="s-head"><span class="s-co">' . e($company) . '</span>';
    echo '<span class="s-title">' . e($title) . '</span>';
    echo '<span class="s-no">No. ' . e($no) . ($pages > 1 ? '　第 ' . $page . '/' . $pages . ' 页' : '') . '</span></div>';
}

/** 紧凑表头信息，一行铺开 */
function slip_meta(array $pairs): void
{
    echo '<div class="s-meta">';
    foreach ($pairs as $k => $v) {
        echo '<span><i>' . e($k) . '</i>' . e((string)$v) . '</span>';
    }
    echo '</div>';
}

/** 单行合计 */
function slip_sum(string $label, string $amount, string $upper = ''): void
{
    echo '<div class="s-sum"><span>' . e($label) . '</span><b>' . e($amount) . '</b>'
        . ($upper !== '' ? '<em>大写：' . e($upper) . '</em>' : '') . '</div>';
}

/** 单据底部：在线确认信息 + 免责说明（不设手签栏） */
function slip_foot(array $items = [], string $note = ''): void
{
    if ($items) {
        echo '<div class="s-foot">';
        foreach ($items as $k => $v) {
            echo '<span><i>' . e($k) . '</i>' . e((string)$v) . '</span>';
        }
        echo '</div>';
    }
    if ($note !== '') echo '<div class="s-note">' . e($note) . '</div>';
    echo '<div class="s-print">系统生成 · 审批与过账均以对应账号在线确认，无需人工签字 · 打印 ' . date('Y-m-d H:i') . '</div>';
    echo '</div>';
}

/** 按每页行数切分明细 */
function slip_chunk(array $rows, int $per): array
{
    if (!$rows) return [[]];
    return array_chunk($rows, $per);
}
// ---------------- 出入库单（A4 三等分） ----------------
if ($type === 'doc') {
    $doc = one("SELECT * FROM stock_docs WHERE id=?", [$id]);
    if (!$doc) exit('单据不存在');
    $lines = doc_lines($id);
    $total = doc_total($id);
    $proj  = $doc['project_id'] ? one("SELECT * FROM projects WHERE id=?", [$doc['project_id']]) : null;
    $sup   = $doc['supplier_id'] ? one("SELECT * FROM suppliers WHERE id=?", [$doc['supplier_id']]) : null;

    $rows = [];
    $i = 0;
    foreach ($lines as $l) {
        $i++;
        $rows[] = ['no' => $i, 'code' => $l['mcode'], 'name' => $l['mname'] . ($l['spec'] ? ' / ' . $l['spec'] : ''),
                   'unit' => $l['unit'], 'qty' => $l['qty'], 'price' => $l['price'], 'amount' => $l['amount'], 'note' => $l['note']];
    }
    $pages  = slip_chunk($rows, 10);
    $nPage  = count($pages);
    $meta   = [
        '日期' => $doc['doc_date'],
        '项目' => $proj ? $proj['code'] . ' ' . $proj['name'] : '—',
        '仓'   => ($doc['from_wh'] ? wh_name((int)$doc['from_wh']) : '外部') . ' → ' . ($doc['to_wh'] ? wh_name((int)$doc['to_wh']) : '成本'),
        '供应商' => $sup ? $sup['name'] : '—',
        '状态' => $doc['status'] === 'posted' ? '已过账' : '草稿',
    ];
    $foot = [
        '制单' => $doc['operator'] ?: '—',
        '过账' => $doc['status'] === 'posted'
            ? (($doc['posted_by'] ?: '系统') . '　' . ($doc['posted_at'] ?: ''))
            : '未过账（草稿）',
    ];

    p_open_slip(doc_title($doc['type']), $company);
    foreach ($pages as $pi => $chunk) {
        $last = $pi === $nPage - 1;
        slip_head(doc_title($doc['type']), $company, (string)$doc['no'], $pi + 1, $nPage);
        slip_meta($meta);
        p_line_table($chunk, [
            ['序号', 'no'], ['物料编码', 'code'], ['名称 / 规格', 'name'], ['单位', 'unit'],
            ['数量', 'qty', 'num'], ['单价', 'price', 'num'], ['金额', 'amount', 'num'], ['备注', 'note'],
        ], '', '', 'doc8');
        if ($last) slip_sum('合计（' . count($rows) . ' 行）', money($total), rmb_upper($total));
        slip_foot($foot,
            ($doc['note'] ? '备注：' . $doc['note'] . '　' : '')
            . '本单过账后数量与金额即进入库存台账；审批与过账均以对应账号在线确认。');
    }
    p_close_slip();
    exit;
}

// ---------------- 采购申请（A4 三等分） ----------------
if ($type === 'pr') {
    $pr = one("SELECT r.*, p.code pcode, p.name pname FROM purchase_requests r JOIN projects p ON p.id=r.project_id WHERE r.id=?", [$id]);
    if (!$pr) exit('申请单不存在');
    $lines = all("SELECT l.*, m.code mcode, m.name mname, m.spec, m.unit FROM pr_lines l
                  JOIN materials m ON m.id=l.material_id WHERE l.pr_id=? ORDER BY l.id", [$id]);
    $rows = [];
    $i = 0;
    foreach ($lines as $l) {
        $i++;
        $rows[] = ['no' => $i, 'code' => $l['mcode'], 'name' => $l['mname'] . ($l['spec'] ? ' / ' . $l['spec'] : ''),
                   'unit' => $l['unit'], 'qty' => $l['qty'], 'note' => $l['note']];
    }

    // 在线审批留痕：成本、部门经理两环节，人 + 时间 + 结论
    $hist  = all("SELECT * FROM pr_approvals WHERE pr_id=? ORDER BY id", [$id]);
    $stage = ['cost' => '成本', 'mgr' => '经理'];
    $trail = [];
    foreach ($hist as $h) {
        $trail[] = ($stage[$h['step']] ?? $h['step']) . ' ' . $h['approver'] . ' '
            . ($h['decision'] === 'pass' ? '通过' : '驳回') . ' ' . $h['created_at'];
    }
    $approveTxt = $trail ? implode('；', $trail) : '尚未开始审批';

    $pages = slip_chunk($rows, 9);
    $nPage = count($pages);
    $meta  = [
        '项目'     => $pr['pcode'] . ' ' . $pr['pname'],
        '申请日期' => $pr['apply_date'],
        '需求日期' => $pr['need_date'] ?: '—',
        '申请人'   => $pr['applicant'],
        '状态'     => PR_STATUS[$pr['status']][0] ?? '',
        '明细'     => count($rows) . ' 行',
    ];
    p_open_slip('采购申请单', $company);
    foreach ($pages as $pi => $chunk) {
        $last = $pi === $nPage - 1;
        slip_head('采购申请单', $company, (string)$pr['no'], $pi + 1, $nPage);
        slip_meta($meta);
        p_line_table($chunk, [
            ['序号', 'no'], ['物料编码', 'code'], ['名称 / 规格', 'name'], ['单位', 'unit'],
            ['申请数量', 'qty', 'num'], ['用途 / 说明', 'note'],
        ]);
        if ($last) {
            slip_foot([
                '申请人' => $pr['applicant'] ?: '—',
                '成本审批' => $pr['cost_approver'] ? ($pr['cost_approver'] . '　' . $pr['cost_at']) : '待审批',
                '经理审批' => $pr['mgr_approver'] ? ($pr['mgr_approver'] . '　' . $pr['mgr_at']) : '待审批',
            ], '审批记录：' . $approveTxt . ($pr['note'] ? '　说明：' . $pr['note'] : '')
              . '　审批全部在线完成，以上述账号确认为准，无需人工签字。');
        } else {
            slip_foot([], '续页，审批与结论见末页。');
        }
    }
    p_close_slip();
    exit;
}

// ---------------- 采购订单 ----------------
if ($type === 'po') {
    $po = one("SELECT o.*, p.code pcode, p.name pname, s.name supname FROM purchase_orders o
               JOIN projects p ON p.id=o.project_id LEFT JOIN suppliers s ON s.id=o.supplier_id WHERE o.id=?", [$id]);
    if (!$po) exit('订单不存在');
    $lines = all("SELECT l.*, m.code mcode, m.name mname, m.spec, m.unit FROM po_lines l
                  JOIN materials m ON m.id=l.material_id WHERE l.po_id=? ORDER BY l.id", [$id]);
    $total = 0;
    $rows = [];
    $i = 0;
    foreach ($lines as $l) {
        $i++;
        $amt = (float)$l['qty'] * (float)$l['price'];
        $total += $amt;
        $rows[] = ['no' => $i, 'code' => $l['mcode'], 'name' => $l['mname'] . ($l['spec'] ? ' / ' . $l['spec'] : ''),
                   'unit' => $l['unit'], 'qty' => $l['qty'], 'price' => $l['price'], 'amount' => $amt,
                   'tax' => $l['tax_rate'] . '%'];
    }
    $pages = slip_chunk($rows, 9);
    $nPage = count($pages);
    $meta  = [
        '项目'     => $po['pcode'] . ' ' . $po['pname'],
        '供应商'   => $po['supname'] ?: '—',
        '下单日期' => $po['order_date'],
        '状态'     => ['open' => '待到货', 'received' => '已入库', 'closed' => '已关闭'][$po['status']] ?? '',
        '明细'     => count($rows) . ' 行',
    ];
    p_open_slip('采购订单', $company);
    foreach ($pages as $pi => $chunk) {
        $last = $pi === $nPage - 1;
        slip_head('采购订单', $company, (string)$po['no'], $pi + 1, $nPage);
        slip_meta($meta);
        p_line_table($chunk, [
            ['序号', 'no'], ['物料编码', 'code'], ['名称 / 规格', 'name'], ['单位', 'unit'],
            ['数量', 'qty', 'num'], ['含税单价', 'price', 'num'], ['金额', 'amount', 'num'], ['税率', 'tax'],
        ], '', '', 'doc8');
        if ($last) {
            slip_sum('合计（含税）', money($total), rmb_upper($total));
            slip_foot([
                '关联申请' => (string)(one("SELECT no FROM purchase_requests WHERE id=?", [(int)$po['pr_id']])['no'] ?? '—'),
            ], ($po['note'] ? '备注：' . $po['note'] . '　' : '')
              . '交货按项目进度分批送达；随货提供合格证与检测报告。订单经采购申请两级审批后生成，审批以对应账号在线确认为准，无需人工签字。');
        } else {
            slip_foot([], '续页，金额合计见末页。');
        }
    }
    p_close_slip();
    exit;
}

// ---------------- 产值单 ----------------
if ($type === 'progress') {
    $g = one("SELECT g.*, p.code pcode, p.name pname, p.customer FROM progress_reports g
              JOIN projects p ON p.id=g.project_id WHERE g.id=?", [$id]);
    if (!$g) exit('产值单不存在');
    $prev = (float)one("SELECT IFNULL(SUM(output_value),0) v FROM progress_reports
                        WHERE project_id=? AND (report_date < ? OR (report_date=? AND id<?))",
                       [$g['project_id'], $g['report_date'], $g['report_date'], $g['id']])['v'];
    $cum  = $prev + (float)$g['output_value'];
    $con  = project_contract((int)$g['project_id']);
    p_open('工程进度产值确认单', [
        '单号'     => $g['doc_no'],
        '项目'     => $g['pcode'] . ' ' . $g['pname'],
        '建设单位' => $g['customer'],
        '期间'     => $g['period'],
        '上报日期' => $g['report_date'],
        '形象进度' => $g['image_pct'] . '%',
    ], $company);
    echo '<table class="p-tbl"><tbody>';
    echo '<tr><td>合同金额（含变更）</td><td class="num">' . money($con) . '</td><td>本期完成产值</td><td class="num">' . money($g['output_value']) . '</td></tr>';
    echo '<tr><td>本期前累计产值</td><td class="num">' . money($prev) . '</td><td>本期累计产值</td><td class="num">' . money($cum) . '</td></tr>';
    echo '<tr><td>累计完成比例</td><td class="num">' . ($con > 0 ? round($cum / $con * 100, 2) : 0) . '%</td>';
    echo '<td>本期形象进度</td><td class="num">' . $g['image_pct'] . '%</td></tr>';
    echo '</tbody></table>';
    if ($g['note']) echo '<div class="p-note">形象进度说明：' . e($g['note']) . '</div>';
    echo '<div class="p-note">本期产值金额大写：' . e(rmb_upper($g['output_value'])) . '</div>';
    p_close(['施工单位填报', '项目经理', '监理 / 建设单位确认', '财务']);
    exit;
}

// ---------------- 项目对账单 ----------------
if ($type === 'statement') {
    $p = one("SELECT * FROM projects WHERE id=?", [$id]);
    if (!$p) exit('项目不存在');
    $con = project_contract($id);
    $mn  = project_money($id);
    $ret = project_retention($id);
    p_open('工程项目对账单', [
        '项目'     => $p['code'] . ' ' . $p['name'],
        '建设单位' => $p['customer'],
        '对账期间' => '截至 ' . today(),
        '项目经理' => $p['pm'],
        '项目标签' => tag_meta($p['tag'])[0],
        '合同编号' => (string)(one("SELECT no FROM contracts WHERE project_id=? ORDER BY id LIMIT 1", [$id])['no'] ?? '—'),
    ], $company);

    echo '<table class="p-tbl"><thead><tr><th>项目</th><th class="num">金额</th><th>说明</th></tr></thead><tbody>';
    $rows = [
        ['合同金额（含变更）', $con, '主合同 + 增补 − 减项'],
        ['累计完成产值', $mn['output'], '已上报并确认的产值'],
        ['已开票金额', $mn['invoiced'], '发票累计'],
        ['已收到金额', $mn['received'], '银行到账累计'],
        ['已开票未收款', $mn['receivable'], '应收余额'],
        ['已完未开票', $mn['to_invoice'], '待开票'],
        ['质保金（未释放）', $ret['hold'], '到期后释放'],
    ];
    foreach ($rows as $r) {
        echo '<tr><td>' . e($r[0]) . '</td><td class="num">' . money($r[1]) . '</td><td>' . e($r[2]) . '</td></tr>';
    }
    echo '</tbody></table>';

    echo '<h3 class="p-h3">开票与回款明细</h3>';
    $inv = all("SELECT * FROM invoices WHERE project_id=? ORDER BY issue_date", [$id]);
    echo '<table class="p-tbl"><thead><tr><th>发票号</th><th>开票日期</th><th class="num">金额</th><th class="num">税率</th></tr></thead><tbody>';
    if (!$inv) echo '<tr><td colspan="4" class="center">暂无开票</td></tr>';
    foreach ($inv as $v) {
        echo '<tr><td>' . e($v['no']) . '</td><td>' . e($v['issue_date']) . '</td><td class="num">' . money($v['amount']) . '</td><td class="num">' . $v['tax_rate'] . '%</td></tr>';
    }
    echo '</tbody></table>';

    $rec = all("SELECT * FROM receipts WHERE project_id=? ORDER BY receive_date", [$id]);
    echo '<table class="p-tbl"><thead><tr><th>到账日期</th><th>方式</th><th class="num">金额</th><th>备注</th></tr></thead><tbody>';
    if (!$rec) echo '<tr><td colspan="4" class="center">暂无回款</td></tr>';
    foreach ($rec as $v) {
        echo '<tr><td>' . e($v['receive_date']) . '</td><td>' . e($v['method']) . '</td><td class="num">' . money($v['amount']) . '</td><td>' . e($v['note']) . '</td></tr>';
    }
    echo '</tbody></table>';

    echo '<div class="p-note">双方确认：截至 ' . today() . '，本项目应收余额 ' . money($mn['receivable'])
        . ' 元（大写：' . rmb_upper($mn['receivable']) . '）。如无异议，请签字盖章确认。</div>';
    p_close(['施工单位（盖章）', '建设单位（盖章）', '经办人', '日期']);
    exit;
}

// ---------------- 合同台账 ----------------
if ($type === 'contract') {
    $p = one("SELECT * FROM projects WHERE id=?", [$id]);
    if (!$p) exit('项目不存在');
    $cs = all("SELECT * FROM contracts WHERE project_id=?", [$id]);
    $ch = all("SELECT * FROM contract_changes WHERE project_id=?", [$id]);
    p_open('合同与变更台账', [
        '项目' => $p['code'] . ' ' . $p['name'],
        '建设单位' => $p['customer'],
        '打印日期' => today(),
    ], $company);
    $rows = [];
    foreach ($cs as $c) $rows[] = ['kind' => '主合同', 'no' => $c['no'], 'date' => $c['sign_date'], 'amount' => $c['amount'], 'note' => $c['tax_rate'] . '% 税率'];
    foreach ($ch as $c) $rows[] = ['kind' => $c['kind'] === 'add' ? '增补' : '减项', 'no' => $c['no'],
        'date' => $c['sign_date'], 'amount' => $c['kind'] === 'add' ? $c['amount'] : -$c['amount'], 'note' => $c['reason']];
    p_line_table($rows, [
        ['类型', 'kind'], ['合同 / 变更单号', 'no'], ['签订日期', 'date'],
        ['金额（减项为负）', 'amount', 'num'], ['说明', 'note'],
    ]);
    echo '<div class="p-note">合同金额合计（含变更）：' . money(project_contract($id)) . ' 元，大写：'
        . e(rmb_upper(project_contract($id))) . '</div>';
    p_close(['合同管理员', '项目经理', '财务', '总经理']);
    exit;
}

// ---------------- 成本表 ----------------
if ($type === 'cost') {
    $p = one("SELECT * FROM projects WHERE id=?", [$id]);
    if (!$p) exit('项目不存在');
    $cost = project_cost($id);
    $con  = project_contract($id);
    p_open('项目成本分析表', [
        '项目' => $p['code'] . ' ' . $p['name'],
        '项目经理' => $p['pm'],
        '打印日期' => today(),
        '合同额' => money($con),
    ], $company);
    $rows = [];
    $ts = 0; $as = 0;
    foreach (COST_SUBJECTS as $s) {
        $t = $cost['target'][$s] ?? 0;
        $a = $cost['actual'][$s] ?? 0;
        $ts += $t; $as += $a;
        $rows[] = ['subject' => $s, 'target' => $t, 'actual' => $a, 'diff' => $t - $a,
                   'rate' => $t > 0 ? round(($t - $a) / $t * 100, 1) . '%' : '—'];
    }
    echo '<table class="p-tbl"><thead><tr><th>成本科目</th><th class="num">目标成本</th><th class="num">实际成本</th>'
        . '<th class="num">差异</th><th class="num">差异（剩余/超支）</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td>' . e($r['subject']) . '</td><td class="num">' . money($r['target']) . '</td><td class="num">' . money($r['actual'])
            . '</td><td class="num">' . money($r['diff']) . '</td><td class="num">' . e($r['rate']) . '</td></tr>';
    }
    echo '<tr class="strong"><td>合计</td><td class="num">' . money($ts) . '</td><td class="num">' . money($as)
        . '</td><td class="num">' . money($ts - $as) . '</td><td class="num">' . ($ts > 0 ? round(($ts - $as) / $ts * 100, 1) . '%' : '—') . '</td></tr>';
    echo '</tbody></table>';
    echo '<div class="p-note">合同额 ' . money($con) . '，实际成本 ' . money($as) . '，毛利 ' . money($con - $as)
        . '，毛利率 ' . ($con > 0 ? round(($con - $as) / $con * 100, 1) : 0) . '%。'
        . ((int)$cost['detail']['rows'] > 0 ? '材料费与劳务费按成本明细汇总。' : '材料费按领用出库归集、退料冲减。') . '</div>';

    // 成本明细（材料费 / 劳务费），按区域分组
    if ((int)$cost['detail']['rows'] > 0) {
        $det = $cost['detail'];
        echo '<div class="p-h3">成本明细：材料费 / 劳务费（' . e(cost_ver_name($det['ver'])) . '）</div>';
        echo '<table class="p-tbl cost-detail"><colgroup>'
            . '<col style="width:8.4%"><col style="width:10.2%"><col style="width:11.8%"><col style="width:4.7%">'
            . '<col style="width:4.7%"><col style="width:6.7%"><col style="width:7.1%"><col style="width:6.7%">'
            . '<col style="width:7.1%"><col style="width:7.4%"><col style="width:16%"><col style="width:8.6%"></colgroup>'
            . '<thead><tr><th>区域 / 楼栋</th><th>材料</th><th>参数</th><th>单位</th>'
            . '<th class="num">数量</th><th class="num">施工单价</th><th class="num">施工合价</th>'
            . '<th class="num">材料单价</th><th class="num">材料合价</th><th class="num">合价</th><th>报价来源<br>材料 / 劳务</th><th>备注</th></tr></thead><tbody>';
        $grouped = [];
        foreach ($det['items'] as $it) {
            $k = trim((string)$it['area']) !== '' ? $it['area'] : '未分区';
            $grouped[$k][] = $it;
        }
        $gMat = 0; $gLab = 0;
        foreach ($grouped as $area => $items) {
            $sMat = 0; $sLab = 0; $first = true;
            foreach ($items as $it) {
                $m = (float)$it['qty'] * (float)$it['material_price'];
                $l = (float)$it['qty'] * (float)$it['labor_price'];
                $sMat += $m; $sLab += $l;
                echo '<tr><td>' . ($first ? e($area) : '') . '</td><td>' . e($it['name']) . '</td>'
                    . '<td>' . e($it['spec'] ?? '') . '</td>'
                    . '<td>' . e($it['unit']) . '</td><td class="num">' . qty($it['qty']) . '</td>'
                    . '<td class="num">' . money($it['labor_price']) . '</td><td class="num">' . money($l) . '</td>'
                    . '<td class="num">' . money($it['material_price']) . '</td><td class="num">' . money($m) . '</td>'
                    . '<td class="num">' . money($m + $l) . '</td><td>' . e($it['source'] ?? '') . '<br>' . e($it['labor_source'] ?? '') . '</td><td>' . e($it['note']) . '</td></tr>';
                $first = false;
            }
            echo '<tr class="strong"><td colspan="6">' . e($area) . ' 小计</td><td class="num">' . money($sLab)
                . '</td><td></td><td class="num">' . money($sMat) . '</td><td class="num">' . money($sMat + $sLab) . '</td><td></td><td></td></tr>';
            $gMat += $sMat; $gLab += $sLab;
        }
        echo '<tr class="strong"><td colspan="6">合计</td><td class="num">' . money($gLab) . '</td><td></td>'
            . '<td class="num">' . money($gMat) . '</td><td class="num">' . money($gLab + $gMat) . '</td><td></td><td></td></tr>';
        echo '</tbody></table>';
        echo '<div class="p-note">材料合计 ' . money($gMat) . ' 元，劳务合计 ' . money($gLab) . ' 元，合计 '
            . money($gMat + $gLab) . ' 元（大写：' . e(rmb_upper($gMat + $gLab)) . '）。</div>';
    }
    p_close(['成本会计', '项目经理', '财务负责人', '总经理']);
    exit;
}

// ---------------- 质保金台账 ----------------
if ($type === 'retention') {
    $p = one("SELECT * FROM projects WHERE id=?", [$id]);
    if (!$p) exit('项目不存在');
    p_open('质保金台账', ['项目' => $p['code'] . ' ' . $p['name'], '打印日期' => today()], $company);
    $rows = all("SELECT * FROM retentions WHERE project_id=? ORDER BY id", [$id]);
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['base' => $r['base'], 'rate' => $r['rate'] . '%', 'amount' => $r['amount'],
                  'released' => $r['released_amount'], 'due' => $r['due_date'],
                  'note' => $r['note']];
    }
    echo '<table class="p-tbl"><thead><tr><th class="num">结算基数</th><th class="num">比例</th>'
        . '<th class="num">质保金</th><th class="num">已释放</th><th>到期日</th><th>说明</th></tr></thead><tbody>';
    if (!$out) echo '<tr><td colspan="6" class="center">暂无质保金</td></tr>';
    foreach ($out as $r) {
        echo '<tr><td class="num">' . money($r['base']) . '</td><td class="num">' . e($r['rate']) . '</td>'
            . '<td class="num">' . money($r['amount']) . '</td><td class="num">' . money($r['released']) . '</td>'
            . '<td>' . e($r['due']) . '</td><td>' . e($r['note']) . '</td></tr>';
    }
    echo '</tbody></table>';
    $ret = project_retention($id);
    echo '<div class="p-note">在库质保金合计：' . money($ret['hold']) . ' 元（大写：' . e(rmb_upper($ret['hold'])) . '）。</div>';
    p_close(['合同管理员', '财务', '项目经理']);
    exit;
}

exit('未知打印类型');
