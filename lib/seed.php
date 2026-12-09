<?php
// 首次运行演示数据：一份能跑通全流程的样例

if (cfg('seeded') === '1' || (int)one("SELECT COUNT(*) c FROM projects")['c'] > 0) {
    return;
}

$pdo = db();
$now = date('Y-m-d H:i:s');

// ---------- 用户 ----------
$users = [
    ['admin',  'admin123', '管理员', 'admin'],
    ['zhangwei', '123456', '张伟', 'pm'],
    ['liuqiang', '123456', '刘强', 'dm'],
    ['lina',   '123456', '李娜', 'buyer'],
    ['wangqiang', '123456', '王强', 'keeper'],
    ['zhaomin', '123456', '赵敏', 'finance'],
];
foreach ($users as $u) {
    $pdo->prepare("INSERT OR IGNORE INTO users(username,pass,real_name,role,active,created_at) VALUES(?,?,?,?,1,?)")
        ->execute([$u[0], password_hash($u[1], PASSWORD_DEFAULT), $u[2], $u[3], $now]);
}

// ---------- 本级库 ----------
hq_wh();
$pdo->exec("UPDATE warehouses SET code='HQ', name='公司本级库', keeper='王强' WHERE kind='hq'");

// ---------- 物料 ----------
$mats = [
    ['WL-001', '网络摄像机', '200万 POE 筒型', '台', '视频监控', 10],
    ['WL-002', '网络摄像机', '400万 半球', '台', '视频监控', 10],
    ['WL-003', 'POE交换机', '8口百兆', '台', '网络设备', 5],
    ['WL-004', 'POE交换机', '16口千兆', '台', '网络设备', 5],
    ['WL-005', '六类网线', 'UTP 305m/箱', '箱', '线缆', 8],
    ['WL-006', '单模光缆', '12芯', '米', '线缆', 500],
    ['WL-007', '光模块', '千兆单模', '个', '网络设备', 10],
    ['WL-008', '光纤收发器', '千兆 一对', '对', '网络设备', 5],
    ['WL-009', '网络配线架', '24口', '个', '综合布线', 5],
    ['WL-010', '理线架', '1U', '个', '综合布线', 10],
    ['WL-011', '桥架', '200*100 热镀锌', '米', '管路桥架', 100],
    ['WL-012', '门禁控制器', '四门', '台', '门禁', 3],
    ['WL-013', '读卡器', 'IC 刷卡', '台', '门禁', 5],
    ['WL-014', '电插锁', '280kg', '把', '门禁', 5],
    ['WL-015', '出门按钮', '86型', '个', '门禁', 20],
    ['WL-016', '机柜', '42U 标准', '台', '机房设备', 2],
    ['WL-017', 'UPS', '3KVA 在线式', '台', '机房设备', 1],
    ['WL-018', '电源线', 'RVV 2*1.0', '米', '线缆', 300],
    ['WL-019', '水晶头', '六类 RJ45', '个', '综合布线', 500],
    ['WL-020', '监控立杆', '3.5m 含基础', '根', '辅材', 5],
    ['WL-021', '监控硬盘', '4T 监控级', '块', '视频监控', 6],
    ['WL-022', '报警主机', '总线式', '台', '报警', 2],
];
foreach ($mats as $m) {
    $pdo->prepare("INSERT OR IGNORE INTO materials(code,name,spec,unit,category,safety_qty) VALUES(?,?,?,?,?,?)")
        ->execute($m);
}

// ---------- 供应商 ----------
$sups = [
    ['唐山华信弱电设备有限公司', '刘经理', '0315-288xxxx', '主设备与线缆'],
    ['河北中安电子科技有限公司', '陈工', '0311-8765xxxx', '监控与门禁'],
    ['京津线缆销售部', '马经理', '010-6789xxxx', '线缆辅材'],
];
foreach ($sups as $s) {
    $pdo->prepare("INSERT OR IGNORE INTO suppliers(name,contact,phone,note) VALUES(?,?,?,?)")->execute($s);
}
$sup1 = (int)one("SELECT id FROM suppliers WHERE name LIKE '唐山华信%'")['id'];
$sup2 = (int)one("SELECT id FROM suppliers WHERE name LIKE '河北中安%'")['id'];

// ---------- 项目 ----------
$projects = [
    ['P2026-001', '唐山丰南智汇中心弱电工程', '唐山丰南智汇置业有限公司', '丰南区惠丰湖东侧', '张伟', 'onsite', 1860000, '2026-08-01', '2026-12-30', '含视频监控、门禁、综合布线、机房配套'],
    ['P2026-002', '曹妃甸港区监控系统改造', '曹妃甸港务集团有限公司', '曹妃甸港区 3 号泊位', '刘建', 'done', 920000, '2026-05-10', '2026-10-20', '旧系统拆除、新建 86 路高清监控'],
    ['P2026-003', '路北区实验小学智能化', '唐山市路北区教育局', '路北区光明路 12 号', '张伟', 'pending', 1350000, '2026-12-15', '2027-03-30', '校园监控、广播、门禁一卡通'],
    ['P2026-004', '高新区数据中心机房配套', '唐山高新技术产业开发区管委会', '高新区建设北路', '刘建', 'intent', 2600000, null, null, '意向阶段，方案与报价中'],
];
foreach ($projects as $p) {
    $pdo->prepare("INSERT INTO projects(code,name,customer,location,pm,tag,contract_amount,start_date,end_date,note,created_at)
                   VALUES(?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$p[0], $p[1], $p[2], $p[3], $p[4], $p[5], $p[6], $p[7], $p[8], $p[9], $now]);
}
$P1 = (int)one("SELECT id FROM projects WHERE code='P2026-001'")['id'];
$P2 = (int)one("SELECT id FROM projects WHERE code='P2026-002'")['id'];
$P3 = (int)one("SELECT id FROM projects WHERE code='P2026-003'")['id'];
$P4 = (int)one("SELECT id FROM projects WHERE code='P2026-004'")['id'];

foreach ([$P1 => 'P2026-001', $P2 => 'P2026-002', $P3 => 'P2026-003'] as $pid => $code) {
    project_wh($pid);
}

// ---------- 成本明细演示：意向订单两个版本（材料费 / 劳务费按楼栋登记） ----------
$costVers = [
    // [ver, title, 说明, 是否当前, 行：区域, 材料, 参数, 单位, 数量, 施工单价, 材料单价, 材料报价来源, 劳务报价来源, 备注]
    [1, '2026-11-11 10:12:40', '初版方案：按初步点位估算，机柜 4 台', 0, [
        ['主机房', '网络机柜', '42U 600×1000', '台', 4, 120, 1650, '图腾报价单 2026-11-04', '自有班组', '含风扇与理线'],
        ['主机房', '理线架', '1U 19英寸', '套', 8, 15, 45, '图腾报价单 2026-11-04', '自有班组', ''],
        ['主机房', '光纤跳线', 'LC-LC 3m 双芯', '条', 24, 5, 18, '长飞光纤报价 2026-11-05', '自有班组', '主干互联'],
        ['配电间', '配电柜', '800×600×2000', '台', 2, 300, 3200, '本地配电柜厂询价 11-06', '张师傅施工队', '双路市电'],
        ['配电间', 'UPS', '20kVA / 18kW', '台', 1, 500, 12800, '科华代理商报价 2026-11-06', '张师傅施工队', '后备 30 分钟'],
        ['运维办公区', '六类网线', 'UTP 305m/箱', '箱', 2, 0, 620, '普天线缆集采框架价', '含在综合布线人工', ''],
    ]],
    [2, '2026-11-12 15:36:18', '增补备件库、机柜数量，报甲方审定版', 1, [
        ['主机房', '网络机柜', '42U 600×1000', '台', 6, 120, 1650, '图腾报价单 2026-11-04', '自有班组', '含风扇与理线'],
        ['主机房', '理线架', '1U 19英寸', '套', 12, 15, 45, '图腾报价单 2026-11-04', '自有班组', ''],
        ['主机房', '光纤跳线', 'LC-LC 3m 双芯', '条', 36, 5, 18, '长飞光纤报价 2026-11-05', '自有班组', '主干互联'],
        ['主机房', 'PDU', '8位 16A 机柜式', '个', 6, 20, 260, '图腾报价单 2026-11-04', '自有班组', '机柜配电'],
        ['配电间', '配电柜', '800×600×2000', '台', 2, 300, 3200, '本地配电柜厂询价 11-06', '张师傅施工队', '双路市电'],
        ['配电间', 'UPS', '20kVA / 18kW', '台', 2, 500, 12800, '科华代理商报价 2026-11-12 更新', '唐山路通劳务', '后备 30 分钟'],
        ['运维办公区', '六类网线', 'UTP 305m/箱', '箱', 3, 0, 620, '普天线缆集采框架价', '含在综合布线人工', ''],
        ['备件库', '备件货架', '2000×600×2000 四层', '组', 4, 60, 480, '唐山货架厂现货价 11-10', '自有班组', '常用备件存放'],
    ]],
];
foreach ($costVers as $cv) {
    [$ver, $title, $note, $cur, $rows] = $cv;
    $pdo->prepare("INSERT INTO cost_versions(project_id,ver,title,note,created_by,created_at,is_current)
                   VALUES(?,?,?,?,?,?,?)")
        ->execute([$P4, $ver, $title, $note, '刘建', $title, $cur]);
    $vid = (int)$pdo->lastInsertId();
    foreach ($rows as $i => $r) {
        $pdo->prepare("INSERT INTO cost_items(project_id,version_id,area,name,spec,unit,qty,labor_price,material_price,source,labor_source,note,sort)
                       VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$P4, $vid, $r[0], $r[1], $r[2], $r[3], $r[4], $r[5], $r[6], $r[7], $r[8], $r[9], $i * 10]);
    }
}

// ---------- 合同与变更 ----------
$contracts = [
    [$P1, 'HT-2026-018', '2026-07-28', 1860000, 9],
    [$P2, 'HT-2026-009', '2026-05-06', 920000, 9],
    [$P3, 'HT-2026-041', '2026-12-05', 1350000, 9],
];
foreach ($contracts as $c) {
    $pdo->prepare("INSERT INTO contracts(project_id,no,sign_date,amount,tax_rate,kind,note)
                   VALUES(?,?,?,?,?,'main','')")->execute($c);
}
$pdo->prepare("INSERT INTO contract_changes(project_id,no,kind,amount,sign_date,reason,created_at) VALUES(?,?,?,?,?,?,?)")
    ->execute([$P1, 'BG-2026-006', 'add', 85000, '2026-10-12', '新增东区 12 个点位及配套桥架', $now]);

// ---------- 目标成本 ----------
$targets = [
    [$P1, '材料费', 980000], [$P1, '劳务与分包费', 420000], [$P1, '机械与机具费', 45000],
    [$P1, '其他直接费', 60000], [$P1, '项目管理费', 55000],
    [$P2, '材料费', 480000], [$P2, '劳务与分包费', 230000], [$P2, '机械与机具费', 20000],
    [$P2, '其他直接费', 30000], [$P2, '项目管理费', 28000],
];
foreach ($targets as $t) {
    $pdo->prepare("INSERT OR REPLACE INTO target_costs(project_id,subject,amount) VALUES(?,?,?)")->execute($t);
}

// ---------- 进度产值 ----------
$prog = [
    [$P1, '2026-09', '2026-09-30', 620000, 40, '首期管线敷设与前端安装完成'],
    [$P1, '2026-11', '2026-11-25', 780000, 72, '设备安装完成，进入调试'],
    [$P2, '2026-09', '2026-09-30', 880000, 100, '全部完工并通过初验'],
];
foreach ($prog as $g) {
    $pdo->prepare("INSERT INTO progress_reports(project_id,doc_no,period,report_date,output_value,image_pct,note)
                   VALUES(?,?,?,?,?,?,?)")
        ->execute([$g[0], 'CY-' . str_replace('-', '', $g[1]) . '-001', $g[1], $g[2], $g[3], $g[4], $g[5]]);
}

// ---------- 开票与回款 ----------
$pdo->prepare("INSERT INTO invoices(project_id,no,issue_date,amount,tax_rate,note) VALUES(?,?,?,?,?,?)")
    ->execute([$P1, 'FP-2026-0921', '2026-09-28', 620000, 9, '首期进度款发票']);
$pdo->prepare("INSERT INTO invoices(project_id,no,issue_date,amount,tax_rate,note) VALUES(?,?,?,?,?,?)")
    ->execute([$P1, 'FP-2026-1136', '2026-11-28', 500000, 9, '二期进度款发票']);
$pdo->prepare("INSERT INTO invoices(project_id,no,issue_date,amount,tax_rate,note) VALUES(?,?,?,?,?,?)")
    ->execute([$P2, 'FP-2026-1044', '2026-10-08', 880000, 9, '完工结算发票']);

$pdo->prepare("INSERT INTO receipts(project_id,receive_date,amount,method,note) VALUES(?,?,?,?,?)")
    ->execute([$P1, '2026-10-15', 500000, '银行转账', '首期进度款']);
$pdo->prepare("INSERT INTO receipts(project_id,receive_date,amount,method,note) VALUES(?,?,?,?,?)")
    ->execute([$P1, '2026-12-02', 400000, '银行转账', '二期进度款']);
$pdo->prepare("INSERT INTO receipts(project_id,receive_date,amount,method,note) VALUES(?,?,?,?,?)")
    ->execute([$P2, '2026-10-25', 800000, '银行转账', '结算款（留质保金）']);

// ---------- 质保金 ----------
$pdo->prepare("INSERT INTO retentions(project_id,base,rate,amount,due_date,note) VALUES(?,?,?,?,?,?)")
    ->execute([$P1, 1860000, 5, 93000, '2027-12-30', '质保期 1 年，到期前 60 天提醒']);
$pdo->prepare("INSERT INTO retentions(project_id,base,rate,amount,due_date,note) VALUES(?,?,?,?,?,?)")
    ->execute([$P2, 920000, 5, 46000, '2027-10-20', '质保期 1 年']);

// ---------- 费用支出 ----------
$exp = [
    [$P1, '劳务与分包费', 320000, '2026-09-20', '唐山宏远劳务分包', '管线敷设与设备安装分包'],
    [$P1, '机械与机具费', 28000, '2026-09-15', '唐山合力租赁', '高空作业车与升降平台'],
    [$P1, '其他直接费', 35000, '2026-10-08', '丰南智汇物业', '临时用电、垃圾清运'],
    [$P1, '项目管理费', 42000, '2026-11-30', '公司本部', '项目管理与技术支持分摊'],
    [$P2, '劳务与分包费', 200000, '2026-08-26', '唐山宏远劳务分包', '旧系统拆除与新装分包'],
    [$P2, '机械与机具费', 15000, '2026-08-18', '唐山合力租赁', '吊车台班'],
    [$P2, '其他直接费', 22000, '2026-09-10', '曹妃甸港务后勤', '进场手续、临时设施'],
    [$P2, '项目管理费', 20000, '2026-10-20', '公司本部', '项目管理分摊'],
];
foreach ($exp as $x) {
    $pdo->prepare("INSERT INTO expenses(project_id,subject,amount,happen_date,payee,note,doc_no)
                   VALUES(?,?,?,?,?,?,?)")->execute(array_merge($x, ['FY-' . date('Ym', strtotime($x[3])) . '-001']));
}

// ---------- 采购申请与订单 ----------
// 第一单：两级审批都已通过并已下单（演示完整链路）
$prNo = 'PR-' . date('Ym') . '-0001';
$pdo->prepare("INSERT INTO purchase_requests(no,project_id,apply_date,applicant,need_date,status,note,
               cost_approver,cost_at,cost_note,mgr_approver,mgr_at,mgr_note)
               VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)")
    ->execute([$prNo, $P1, '2026-08-06', '张伟', '2026-08-20', 'ordered', '首批设备与线缆备料',
               '赵敏', '2026-08-06 15:20', '预算内，单价按上次采购价核对', '张伟', '2026-08-07 09:05', '同意按计划采购']);
$prId = (int)$pdo->lastInsertId();
$prLines = [['WL-002', 60], ['WL-004', 8], ['WL-005', 40], ['WL-019', 2000], ['WL-011', 300]];
foreach ($prLines as $l) {
    $mid = (int)one("SELECT id FROM materials WHERE code=?", [$l[0]])['id'];
    $pdo->prepare("INSERT INTO pr_lines(pr_id,material_id,qty,note) VALUES(?,?,?,'')")->execute([$prId, $mid, $l[1]]);
}
foreach ([['cost', '赵敏', '财务', '2026-08-06 15:20', '预算内，单价按上次采购价核对'],
          ['mgr', '张伟', '项目经理', '2026-08-07 09:05', '同意按计划采购']] as $a) {
    $pdo->prepare("INSERT INTO pr_approvals(pr_id,step,decision,approver,role,note,created_at) VALUES(?,?,?,?,?,?,?)")
        ->execute([$prId, $a[0], 'pass', $a[1], $a[2], $a[4], $a[3]]);
}

$poNo = 'PO-' . date('Ym') . '-0001';
$pdo->prepare("INSERT INTO purchase_orders(no,pr_id,project_id,supplier_id,order_date,status,note)
               VALUES(?,?,?,?,?,?,?)")
    ->execute([$poNo, $prId, $P1, $sup1, '2026-08-08', 'received', '首批采购，含税 13%']);
$poId = (int)$pdo->lastInsertId();
$poLines = [['WL-002', 60, 520], ['WL-004', 8, 1680], ['WL-005', 40, 780], ['WL-019', 2000, 1.2], ['WL-011', 300, 38]];
foreach ($poLines as $l) {
    $mid = (int)one("SELECT id FROM materials WHERE code=?", [$l[0]])['id'];
    $pdo->prepare("INSERT INTO po_lines(po_id,material_id,qty,price,tax_rate) VALUES(?,?,?,?,13)")
        ->execute([$poId, $mid, $l[1], $l[2]]);
}

// 另几张处于不同审批阶段的申请，用来演示流程
$morePr = [
    ['PR-' . date('Ym') . '-0002', $P3, '张伟', '待进场备料：摄像机与交换机', 'pending_cost', null, null, null, null, null, null,
     [['WL-002', 12], ['WL-004', 2]]],
    ['PR-' . date('Ym') . '-0003', $P1, '张伟', '增补点位补料，已核过预算', 'approved', '赵敏', '2026-11-20 10:40', '成本合规，可按申请下单',
     '张伟', '2026-11-21 08:55', '同意', [['WL-019', 300], ['WL-015', 6]]],
    ['PR-' . date('Ym') . '-0004', $P2, '王强', '现场零星补料', 'rejected', '赵敏', '2026-10-12 16:10', '现场已自采入库，避免重复采购',
     null, null, null, [['WL-018', 50]]],
];
foreach ($morePr as $m) {
    [$no, $pid, $who, $note, $st, $ca, $cat, $cn, $ma, $mat, $mn, $lines] = $m;
    $pdo->prepare("INSERT INTO purchase_requests(no,project_id,apply_date,applicant,need_date,status,note,
                   cost_approver,cost_at,cost_note,mgr_approver,mgr_at,mgr_note)
                   VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$no, $pid, '2026-11-18', $who, '2026-12-05', $st, $note, $ca, $cat, $cn, $ma, $mat, $mn]);
    $rid = (int)$pdo->lastInsertId();
    foreach ($lines as $l) {
        $mid = (int)one("SELECT id FROM materials WHERE code=?", [$l[0]])['id'];
        $pdo->prepare("INSERT INTO pr_lines(pr_id,material_id,qty,note) VALUES(?,?,?,'')")->execute([$rid, $mid, $l[1]]);
    }
    if ($ca) {
        $pdo->prepare("INSERT INTO pr_approvals(pr_id,step,decision,approver,role,note,created_at) VALUES(?,?,?,?,?,?,?)")
            ->execute([$rid, 'cost', $st === 'rejected' ? 'reject' : 'pass', $ca, '财务', $cn, $cat]);
    }
    if ($ma) {
        $pdo->prepare("INSERT INTO pr_approvals(pr_id,step,decision,approver,role,note,created_at) VALUES(?,?,?,?,?,?,?)")
            ->execute([$rid, 'mgr', 'pass', $ma, '项目经理', $mn, $mat]);
    }
}

// ---------- 库存单据（走真实过账逻辑） ----------
function seed_doc(string $type, string $date, ?int $projectId, ?int $supId, array $lines, string $note = '', ?int $poId = null): int
{
    global $pdo;
    $from = null;
    $to   = null;
    if ($type === 'in') {
        $to = hq_wh();
    } elseif (in_array($type, ['in_direct', 'in_self'], true)) {
        $to = project_wh((int)$projectId);
    } elseif ($type === 'out') {
        $from = project_wh((int)$projectId);
    } elseif ($type === 'transfer') {
        $from = hq_wh();
        $to   = project_wh((int)$projectId);
    } elseif ($type === 'return') {
        $from = project_wh((int)$projectId);
        $to   = hq_wh();
    }

    $no = next_no(doc_code($type), 'stock_docs', $date);
    $pdo->prepare("INSERT INTO stock_docs(no,type,doc_date,project_id,from_wh,to_wh,supplier_id,po_id,operator,status,note,created_at)
                   VALUES(?,?,?,?,?,?,?,?,?, 'draft', ?, ?)")
        ->execute([$no, $type, $date, $projectId, $from, $to, $supId, $poId, '王强', $note, date('Y-m-d H:i:s')]);
    $id = (int)$pdo->lastInsertId();

    foreach ($lines as $l) {
        $mid = (int)one("SELECT id FROM materials WHERE code=?", [$l[0]])['id'];
        $q   = (float)$l[1];
        $p   = (float)($l[2] ?? 0);
        $pdo->prepare("INSERT INTO stock_lines(doc_id,material_id,qty,price,amount,note) VALUES(?,?,?,?,?,?)")
            ->execute([$id, $mid, $q, $p, round($q * $p, 2), $l[3] ?? '']);
    }
    $res = stock_post($id);
    if (!$res[0]) {
        throw new RuntimeException('演示单据过账失败：' . $res[1] . '（' . $no . '）');
    }
    // 演示数据：补上过账留痕（谁点的过账、什么时候）
    q("UPDATE stock_docs SET posted_by='王强', posted_at=created_at WHERE id=?", [$id]);
    return $id;
}

// 1) 采购入库 → 本级库（首批设备）
seed_doc('in', '2026-08-14', $P1, $sup1, [
    ['WL-002', 60, 520, '首批前端'],
    ['WL-004', 8, 1680],
    ['WL-005', 40, 780],
    ['WL-019', 2000, 1.2],
    ['WL-011', 300, 38],
], '首批设备与线缆入库，PO-0001', $poId);

// 2) 补充采购：网线、机柜（体现价格变动）
seed_doc('in', '2026-09-02', $P1, $sup2, [
    ['WL-005', 20, 760, '二次补货，单价下降'],
    ['WL-016', 3, 2450],
], '常用物资备库');

// 3) 本级库调拨到 P1 项目库
seed_doc('transfer', '2026-08-18', $P1, null, [
    ['WL-002', 40],
    ['WL-004', 6],
    ['WL-005', 30],
    ['WL-019', 1500],
    ['WL-011', 250],
], '按备料计划调拨到现场');

// 4) P1 领用出库（形成材料成本）
seed_doc('out', '2026-09-10', $P1, null, [
    ['WL-002', 36],
    ['WL-004', 5],
    ['WL-005', 26],
    ['WL-019', 1200],
    ['WL-011', 230],
], '东区点位安装领用');

// 5) 直发工地：P2
seed_doc('in_direct', '2026-06-05', $P2, $sup2, [
    ['WL-001', 40, 380, '直发曹妃甸现场'],
    ['WL-021', 10, 980],
], '供应商直发项目库');

// 6) 现场自采：P2 零星急件
seed_doc('in_self', '2026-06-20', $P2, null, [
    ['WL-018', 500, 3.2, '现场急采电源线'],
    ['WL-015', 20, 18],
], '项目部现场自采（须录真实单价）');

// 7) P2 领用
seed_doc('out', '2026-07-05', $P2, null, [
    ['WL-001', 40],
    ['WL-021', 10],
    ['WL-018', 480],
    ['WL-015', 18],
], '改造点位安装');

// 8) P2 完工余料回退本级库
seed_doc('return', '2026-10-22', $P2, null, [
    ['WL-018', 20, 0, '完工余料回退'],
    ['WL-015', 2],
], '完工余料退回本级库，按原领用单价冲减成本');

// ---------- 标签流转日志 ----------
$pdo->prepare("INSERT INTO project_logs(project_id,action,detail,user,created_at) VALUES(?,?,?,?,?)")
    ->execute([$P1, '标签变更', '待进场订单 → 已进场订单', '张伟', '2026-08-01 09:20:00']);
$pdo->prepare("INSERT INTO project_logs(project_id,action,detail,user,created_at) VALUES(?,?,?,?,?)")
    ->execute([$P2, '标签变更', '已进场订单 → 完工订单', '刘建', '2026-10-20 17:40:00']);

cfg_set('seeded', '1');
