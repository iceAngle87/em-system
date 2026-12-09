<?php
require_perm('purchase');

$pdo = db();
$act = post('act');

// 只读角色（如部门经理）只有审批权，不能新建 / 改采购单据
if (in_array($act, ['add_pr', 'add_po', 'po_status', 'del'], true) && !can('purchase', 'w')) {
    flash('当前账号只有审核权，不能新建或修改采购单据', 'err');
    redirect('index.php?r=purchase');
}

// ---------- 提交采购申请：进入“待成本审批” ----------
if ($act === 'add_pr' && can('purchase', 'w')) {
    $pid = (int)post('project_id');
    if (!$pid) { flash('请选择项目（只有已进场订单能提采购申请）', 'err'); redirect('index.php?r=purchase'); }
    if (!purchase_project_ok($pid)) {
        flash('采购申请只能挂在「已进场订单」上，当前项目是「' . tag_meta((string)(one("SELECT tag FROM projects WHERE id=?", [$pid])['tag'] ?? ''))[0] . '」，请等项目进场后再提', 'err');
        redirect('index.php?r=purchase');
    }
    $no = next_no('PR', 'purchase_requests');
    $pdo->prepare("INSERT INTO purchase_requests(no,project_id,apply_date,applicant,need_date,status,note)
                   VALUES(?,?,?,?,?,?,?)")
        ->execute([$no, $pid, post('apply_date') ?: today(), post('applicant', $_SESSION['name'] ?? ''),
                   post('need_date') ?: null, 'pending_cost', post('note', '')]);
    $prId = (int)$pdo->lastInsertId();
    $n = 0;
    foreach ((array)($_POST['material_id'] ?? []) as $i => $mid) {
        $q = fnum($_POST['qty'][$i] ?? 0);
        if (!$mid || $q <= 0) continue;
        $pdo->prepare("INSERT INTO pr_lines(pr_id,material_id,qty,note) VALUES(?,?,?,'')")->execute([$prId, (int)$mid, $q]);
        $n++;
    }
    if (!$n) {
        $pdo->prepare("DELETE FROM purchase_requests WHERE id=?")->execute([$prId]);
        flash('请至少填写一行申请明细', 'err');
        redirect('index.php?r=purchase');
    }
    flash('采购申请 ' . $no . ' 已提交，等待成本审批');
    redirect('index.php?r=purchase');
}

// ---------- 两级审批：成本 → 部门经理 ----------
if ($act === 'approve_pr') {
    $id   = (int)post('pr_id');
    $step = (string)post('step');
    $dec  = (string)post('decision');
    $note = trim((string)post('note', ''));
    $pr   = one("SELECT * FROM purchase_requests WHERE id=?", [$id]);
    if (!$pr) { flash('申请单不存在', 'err'); redirect('index.php?r=purchase'); }
    if (!in_array($step, ['cost', 'mgr'], true) || pr_pending_step($pr['status']) !== $step) {
        flash('该申请当前不在这个审批环节，可能已被处理', 'err'); redirect('index.php?r=purchase');
    }
    if (!pr_step_can($step)) {
        flash('你没有这个环节的审批权限（成本＝财务岗，经理＝项目经理/部门经理）', 'err');
        redirect('index.php?r=purchase');
    }
    if ($dec === 'reject' && $note === '') {
        flash('驳回必须填写理由', 'err'); redirect('index.php?r=purchase&act=approve&id=' . $id);
    }
    $who  = $_SESSION['name'] ?? '';
    $role = ROLE_NAMES[$_SESSION['role'] ?? ''] ?? '';
    if ($dec === 'pass') {
        if ($step === 'cost') {
            q("UPDATE purchase_requests SET cost_approver=?,cost_at=?,cost_note=?,status='pending_mgr' WHERE id=?",
              [$who, now(), $note, $id]);
            $msg = '成本审批已通过，转部门经理审批';
        } else {
            q("UPDATE purchase_requests SET mgr_approver=?,mgr_at=?,mgr_note=?,status='approved' WHERE id=?",
              [$who, now(), $note, $id]);
            $msg = '部门经理审批已通过，可以下采购订单了';
        }
    } else {
        if ($step === 'cost') {
            q("UPDATE purchase_requests SET cost_approver=?,cost_at=?,cost_note=?,status='rejected' WHERE id=?",
              [$who, now(), $note, $id]);
        } else {
            q("UPDATE purchase_requests SET mgr_approver=?,mgr_at=?,mgr_note=?,status='rejected' WHERE id=?",
              [$who, now(), $note, $id]);
        }
        $msg = $step === 'cost' ? '已驳回（成本环节）' : '已驳回（部门经理环节）';
    }
    q("INSERT INTO pr_approvals(pr_id,step,decision,approver,role,note,created_at) VALUES(?,?,?,?,?,?,?)",
      [$id, $step, $dec === 'pass' ? 'pass' : 'reject', $who, $role, $note, now()]);
    flash($msg);
    redirect('index.php?r=purchase');
}

// ---------- 创建采购订单：必须来自已批准的申请 ----------
if ($act === 'add_po' && can('purchase', 'w')) {
    $prId = (int)post('pr_id');
    $pid  = (int)post('project_id');
    $sup  = (int)post('supplier_id');
    if (!$prId) { flash('采购订单必须关联采购申请，请先在申请完成两级审批', 'err'); redirect('index.php?r=purchase'); }
    $pr = one("SELECT * FROM purchase_requests WHERE id=?", [$prId]);
    if (!$pr) { flash('申请单不存在', 'err'); redirect('index.php?r=purchase'); }
    if ($pr['status'] !== 'approved') {
        flash('申请 ' . $pr['no'] . ' 未完成两级审批（当前：' . (PR_STATUS[$pr['status']][0] ?? '未知') . '），不能下单', 'err');
        redirect('index.php?r=purchase');
    }
    if (!$pid) $pid = (int)$pr['project_id'];
    if (!purchase_project_ok($pid)) {
        flash('采购订单只能挂「已进场订单」，申请 ' . $pr['no'] . ' 的项目还未进场，不能下单', 'err');
        redirect('index.php?r=purchase');
    }
    $no = next_no('PO', 'purchase_orders');
    $pdo->prepare("INSERT INTO purchase_orders(no,pr_id,project_id,supplier_id,order_date,status,note)
                   VALUES(?,?,?,?,?,?,?)")
        ->execute([$no, $prId, $pid, $sup ?: null,
                   post('order_date') ?: today(), 'open', post('note', '')]);
    $poId = (int)$pdo->lastInsertId();
    $sum = 0; $n = 0;
    $stockQty = []; $needTotal = []; $orderedFor = []; $adjusted = []; $covered = [];
    foreach ((array)($_POST['material_id'] ?? []) as $i => $mid) {
        $mid = (int)$mid;
        $q = fnum($_POST['qty'][$i] ?? 0);
        $p = fnum($_POST['price'][$i] ?? 0);
        if (!$mid || $q <= 0) continue;

        // 下单前先查公司本级库存：够的整行不再采购，不够的只采购差额
        if (!isset($stockQty[$mid])) $stockQty[$mid] = hq_stock_qty($mid);
        $needTotal[$mid] = ($needTotal[$mid] ?? 0) + $q;
        $allow = max(0, $needTotal[$mid] - $stockQty[$mid]);
        $keep  = $allow - ($orderedFor[$mid] ?? 0);
        if ($keep <= 0.0001) {
            $covered[$mid] = ($covered[$mid] ?? 0) + $q;
            continue;
        }
        $orderedFor[$mid] = ($orderedFor[$mid] ?? 0) + $keep;
        if ($keep < $q - 0.0001) {
            $adjusted[] = material_name($mid) . ' 申请 ' . qty($q) . '、公司库结存 ' . qty($stockQty[$mid]) . '，只采购 ' . qty($keep);
        }
        $pdo->prepare("INSERT INTO po_lines(po_id,material_id,qty,price,tax_rate) VALUES(?,?,?,?,?)")
            ->execute([$poId, $mid, $keep, $p, fnum(post('tax_rate', '13'))]);
        $sum += $keep * $p; $n++;
    }
    if (!$n) {
        $pdo->prepare("DELETE FROM purchase_orders WHERE id=?")->execute([$poId]);
        $msg = '公司本级库库存充足，本次无需采购：';
        foreach ($covered as $mid => $cq) {
            $msg .= material_name($mid) . '（申请 ' . qty($cq) . '，库存 ' . qty($stockQty[$mid]) . '）；';
        }
        flash(rtrim($msg, '；'), 'warn');
        redirect('index.php?r=purchase&act=new_po&pr_id=' . $prId);
    }
    q("UPDATE purchase_requests SET status='ordered' WHERE id=?", [$prId]);
    if ($adjusted || $covered) {
        $msg = '已按公司本级库结存调整采购数量：';
        foreach ($adjusted as $t) $msg .= $t . '；';
        foreach ($covered as $mid => $cq) {
            $msg .= material_name($mid) . '（申请 ' . qty($cq) . '，库存充足，此项无需采购）；';
        }
        flash(rtrim($msg, '；'), 'warn');
    }
    flash('采购订单 ' . $no . ' 已创建，金额 ' . money($sum));
    redirect('index.php?r=purchase');
}

// ---------- 订单状态 ----------
if ($act === 'po_status' && can('purchase', 'w')) {
    q("UPDATE purchase_orders SET status=? WHERE id=?", [post('status'), (int)post('row_id')]);
    flash('订单状态已更新');
    redirect('index.php?r=purchase');
}

// ---------- 删除：只允许未进入审批流或已驳回的申请 ----------
if ($act === 'del' && can('purchase', 'w')) {
    if (post('kind') === 'pr') {
        $rid = (int)post('row_id');
        $pr  = one("SELECT status FROM purchase_requests WHERE id=?", [$rid]);
        if (!$pr) { flash('申请单不存在', 'err'); redirect('index.php?r=purchase'); }
        if (!in_array($pr['status'], ['pending_cost', 'rejected'], true)) {
            flash('已进入经理审批或已下单的申请不能删除', 'err'); redirect('index.php?r=purchase');
        }
        q("DELETE FROM purchase_requests WHERE id=?", [$rid]);
    } else {
        q("DELETE FROM purchase_orders WHERE id=?", [(int)post('row_id')]);
    }
    flash('已删除', 'warn');
    redirect('index.php?r=purchase');
}

$prs = all("SELECT r.*, p.code pcode, p.name pname FROM purchase_requests r
            JOIN projects p ON p.id=r.project_id ORDER BY r.id DESC");
$pos = all("SELECT o.*, p.code pcode, s.name supname, r.no prno,
            (SELECT IFNULL(SUM(qty*price),0) FROM po_lines WHERE po_id=o.id) amt
            FROM purchase_orders o
            JOIN projects p ON p.id=o.project_id
            LEFT JOIN suppliers s ON s.id=o.supplier_id
            LEFT JOIN purchase_requests r ON r.id=o.pr_id
            ORDER BY o.id DESC");

// 统计
$stat = ['pending_cost' => 0, 'pending_mgr' => 0, 'approved' => 0];
foreach ($prs as $r) if (isset($stat[$r['status']])) $stat[$r['status']]++;

$poStatus = ['open' => ['待到货', 'amber'], 'received' => ['已入库', 'green'], 'closed' => ['已关闭', 'slate']];

page_header('采购管理', '申请 → 成本审批 → 部门经理审批 → 订单 → 到货入库', 'purchase');

// ---------- 审批页 ----------
if (get('act') === 'approve'):
    $pr = one("SELECT r.*, p.code pcode, p.name pname FROM purchase_requests r
               JOIN projects p ON p.id=r.project_id WHERE r.id=?", [(int)get('id', 0)]);
    if (!$pr) { flash('申请单不存在', 'err'); redirect('index.php?r=purchase'); }
    $lines = all("SELECT l.*, m.code mcode, m.name mname, m.spec, m.unit FROM pr_lines l
                  JOIN materials m ON m.id=l.material_id WHERE l.pr_id=? ORDER BY l.id", [$pr['id']]);
    $hist  = all("SELECT * FROM pr_approvals WHERE pr_id=? ORDER BY id", [$pr['id']]);
    $step  = pr_pending_step($pr['status']);
?>
<div class="card">
  <div class="card-head"><h2>审批：<?= e($pr['no']) ?></h2>
    <span class="hint"><?= e($pr['pcode'] . ' ' . $pr['pname']) ?> · 申请人 <?= e($pr['applicant']) ?></span>
    <a class="btn small" href="index.php?r=purchase">返回列表</a>
  </div>

  <table class="tbl">
    <thead><tr><th>序号</th><th>物料编码</th><th>名称 / 规格</th><th>单位</th><th class="num">申请数量</th><th>用途 / 说明</th></tr></thead>
    <tbody>
    <?php foreach ($lines as $k => $l): ?>
      <tr><td><?= $k + 1 ?></td><td class="mono"><?= e($l['mcode']) ?></td>
        <td><?= e($l['mname']) ?><?= $l['spec'] ? '<div class="tiny">' . e($l['spec']) . '</div>' : '' ?></td>
        <td><?= e($l['unit']) ?></td><td class="num"><?= qty($l['qty']) ?></td><td><?= e($l['note']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($pr['note']): ?><div class="hint" style="margin-top:8px">说明：<?= e($pr['note']) ?></div><?php endif; ?>
</div>

<div class="grid2">
  <div class="card">
    <div class="card-head"><h2>审批轨迹</h2></div>
    <table class="tbl">
      <thead><tr><th>环节</th><th>结果</th><th>审批人</th><th>时间</th><th>意见</th></tr></thead>
      <tbody>
      <?php if (!$hist): ?><tr><td colspan="5"><?php empty_state('尚无审批记录'); ?></td></tr><?php endif; ?>
      <?php foreach ($hist as $h): ?>
        <tr><td><?= $h['step'] === 'cost' ? '成本审批' : '部门经理审批' ?></td>
          <td><span class="tag <?= $h['decision'] === 'pass' ? 'green' : 'red' ?>"><?= $h['decision'] === 'pass' ? '通过' : '驳回' ?></span></td>
          <td><?= e($h['approver']) ?><div class="tiny"><?= e($h['role']) ?></div></td>
          <td><?= e($h['created_at']) ?></td><td><?= e($h['note']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="card">
    <div class="card-head"><h2>本环节处理</h2><span class="hint"><?= $step ? ($step === 'cost' ? '成本审核（财务/成本岗）' : '部门经理审核') : '无需处理' ?></span></div>
    <?php if (!$step): ?>
      <div class="hint" style="padding:12px 4px">该申请当前状态为「<?= e(PR_STATUS[$pr['status']][0] ?? '—') ?>」，不在审批环节。</div>
    <?php elseif (!pr_step_can($step)): ?>
      <div class="hint" style="padding:12px 4px">你没有本环节的审批权限（成本＝财务，经理＝项目经理/部门经理），可用对应账号登录或由管理员代签。</div>
    <?php else: ?>
      <form method="post" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="approve_pr">
        <input type="hidden" name="pr_id" value="<?= $pr['id'] ?>">
        <input type="hidden" name="step" value="<?= e($step) ?>">
        <label class="span4">审批意见 <input name="note" placeholder="同意，按此数量采购 / 数量偏多，砍半后重报"></label>
        <div class="span4 form-foot">
          <button class="btn primary" type="submit" name="decision" value="pass">通过</button>
          <button class="btn" type="submit" name="decision" value="reject">驳回</button>
        </div>
      </form>
    <?php endif; ?>
  </div>
</div>

<?php
    page_footer();
    exit;
endif;

// ---------- 转订单页（带出申请明细） ----------
if (get('act') === 'new_po'):
    $prId = (int)get('pr_id', 0);
    $pr   = $prId ? one("SELECT * FROM purchase_requests WHERE id=?", [$prId]) : null;
    if ($pr && $pr['status'] !== 'approved') { flash('该申请未完成两级审批，不能下单', 'err'); redirect('index.php?r=purchase'); }
    $plines = $pr ? all("SELECT * FROM pr_lines WHERE pr_id=? ORDER BY id", [$prId]) : [];
?>

<div class="card">
  <div class="card-head"><h2>新建采购订单</h2>
    <span class="hint"><?= $pr ? '来源申请：' . e($pr['no']) . '（已批准）' : '须关联已批准的采购申请' ?></span>
    <a class="btn small" href="index.php?r=purchase">返回</a>
  </div>
  <form method="post" class="form-grid">
    <?= csrf_field() ?><input type="hidden" name="act" value="add_po">
    <label class="span2">采购申请
      <select name="pr_id" required>
        <option value="">选择已批准的申请…</option>
        <?php foreach ($prs as $r): if ($r['status'] !== 'approved') continue; ?>
          <option value="<?= $r['id'] ?>" <?= $pr && $pr['id'] == $r['id'] ? 'selected' : '' ?>><?= e($r['no'] . ' · ' . $r['pcode']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="span2">供应商
      <select name="supplier_id">
        <option value="">选择供应商…</option>
        <?php foreach (all("SELECT id,name FROM suppliers ORDER BY name") as $s): ?>
          <option value="<?= $s['id'] ?>"><?= e($s['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>项目 <?php select_projects($pr ? (int)$pr['project_id'] : (int)get('project_id', 0), 'project_id', '', 'onsite'); ?><div class="tiny" style="margin-top:2px">只列已进场订单</div></label>
    <label>下单日期 <input type="date" name="order_date" value="<?= today() ?>"></label>
    <label>税率% <input name="tax_rate" value="13" class="num"></label>
    <label class="span2">备注 <input name="note" placeholder="含税 13%，货到付款"></label>
    <div class="span4">
      <table class="tbl mini" id="poLines">
        <thead><tr><th>物料</th><th class="num">本级库存</th><th class="num">数量（净需求）</th><th class="num">含税单价</th><th></th></tr></thead>
        <tbody>
        <?php
        $rows = $plines;
        $hqStk = [];
        foreach ($plines as $l) {
            $m = (int)$l['material_id'];
            if ($m && !isset($hqStk[$m])) $hqStk[$m] = hq_stock_qty($m);
        }
        for ($i = 0; $i < max(4, count($rows)); $i++):
            $mid  = isset($rows[$i]) ? (int)$rows[$i]['material_id'] : null;
            $need = isset($rows[$i]) ? (float)$rows[$i]['qty'] : null;
            $st   = ($mid && isset($hqStk[$mid])) ? $hqStk[$mid] : null;
            $q    = $need === null ? '' : max(0, $need - (float)($st ?? 0));
        ?>
          <tr><td><?php select_materials($mid, 'material_id[]'); ?></td>
            <td class="num"><?= $st === null ? '<span class="tiny">—</span>' : qty($st) ?><?= ($st !== null && $need !== null && $need > 0 && $st >= $need) ? '<div class="tiny">库存充足</div>' : '' ?></td>
            <td class="num"><input name="qty[]" class="num w90" value="<?= $q !== '' ? qty($q) : '' ?>"></td>
            <td class="num"><input name="price[]" class="num w100"></td>
            <td><button type="button" class="link" onclick="delRow(this)">删除</button></td></tr>
        <?php endfor; ?>
        </tbody>
      </table>
      <div class="hint" style="margin:6px 0 0">下单时先查公司本级库结存：库存够的整行不再采购，不够的只采购差额；数量以系统计算为准，已按库存预填净需求。</div>
      <button type="button" class="btn small" onclick="addRow('poLines')">＋ 加一行</button>
    </div>
    <div class="span4 form-foot"><button class="btn primary" type="submit">创建订单</button></div>
  </form>
</div>

<?php
    page_footer();
    exit;
endif;
?>

<div class="card">
  <div class="card-head"><h2>采购流程</h2>
    <span class="hint">申请提交后先过成本、再过部门经理，两级都通过才允许下订单</span></div>
  <div class="flow">
    <div class="st"><b>① 提交申请</b><span>项目经理/采购员按项目提需求</span></div>
    <div class="st <?= $stat['pending_cost'] ? 'on' : '' ?>"><b>② 成本审批</b><span>财务/成本岗核价与预算，待办 <?= $stat['pending_cost'] ?> 单</span></div>
    <div class="st <?= $stat['pending_mgr'] ? 'on' : '' ?>"><b>③ 部门经理审批</b><span>核必要性，待办 <?= $stat['pending_mgr'] ?> 单</span></div>
    <div class="st <?= $stat['approved'] ? 'on' : '' ?>"><b>④ 下采购订单</b><span>可下单 <?= $stat['approved'] ?> 单</span></div>
    <div class="st"><b>⑤ 到货入库</b><span>入库单自动带出订单与价格</span></div>
  </div>
</div>

<div class="card">
  <div class="card-head"><h2>采购申请</h2><span class="hint">共 <?= count($prs) ?> 单 · 状态由审批推动，不能手工改</span></div>
  <table class="tbl">
    <thead><tr><th>申请单号</th><th>项目</th><th>申请人</th><th>申请 / 需求</th><th>审批进度</th><th>状态</th><th class="num">操作</th></tr></thead>
    <tbody>
    <?php if (!$prs): ?><tr><td colspan="7"><?php empty_state('暂无采购申请'); ?></td></tr><?php endif; ?>
    <?php foreach ($prs as $r):
        [$sn, $sc] = PR_STATUS[$r['status']] ?? ['—', 'gray'];
        $step = pr_pending_step($r['status']);
    ?>
      <tr>
        <td class="mono nowrap"><?= e($r['no']) ?></td>
        <td><?= e($r['pcode']) ?><div class="tiny"><?= e($r['pname']) ?></div></td>
        <td><?= e($r['applicant']) ?></td>
        <td><?= e($r['apply_date']) ?><div class="tiny">需求 <?= e($r['need_date'] ?: '—') ?></div></td>
        <td class="nowrap">
          <span class="tiny">成本：<?= $r['cost_at'] ? '✓ ' . e($r['cost_approver']) : '—' ?></span>
          <div class="tiny">经理：<?= $r['mgr_at'] ? '✓ ' . e($r['mgr_approver']) : '—' ?></div>
        </td>
        <td><span class="tag <?= $sc ?>"><?= $sn ?></span></td>
        <td class="num nowrap">
          <a class="link" href="index.php?r=print&type=pr&id=<?= $r['id'] ?>" target="_blank">打印</a>
          <?php if ($step && pr_step_can($step)): ?>
            <a class="link" href="index.php?r=purchase&act=approve&id=<?= $r['id'] ?>">审批</a>
          <?php endif; ?>
          <?php if ($r['status'] === 'approved'): ?>
            <a class="link" href="index.php?r=purchase&act=new_po&pr_id=<?= $r['id'] ?>">转订单</a>
          <?php endif; ?>
          <?php if (can('purchase', 'w') && in_array($r['status'], ['pending_cost', 'rejected'], true)): ?>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="act" value="del">
            <input type="hidden" name="kind" value="pr"><input type="hidden" name="row_id" value="<?= $r['id'] ?>">
            <button class="link" type="submit" onclick="return confirm('确认删除该申请？')">删除</button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="card">
  <div class="card-head"><h2>采购订单</h2><span class="hint">含税单价，到货后一键生成入库单</span></div>
  <table class="tbl">
    <thead><tr><th>订单号</th><th>项目 / 供应商</th><th>来源申请</th><th class="num">金额</th><th>状态</th><th class="num">操作</th></tr></thead>
    <tbody>
    <?php if (!$pos): ?><tr><td colspan="6"><?php empty_state('暂无采购订单'); ?></td></tr><?php endif; ?>
    <?php foreach ($pos as $o): [$sn, $sc] = $poStatus[$o['status']] ?? ['—', 'gray']; ?>
      <tr><td class="mono nowrap"><?= e($o['no']) ?></td>
        <td><?= e($o['pcode']) ?><div class="tiny"><?= e($o['supname'] ?: '未指定供应商') ?></div></td>
        <td class="mono"><?= e($o['prno'] ?: '—') ?></td>
        <td class="num"><?= money($o['amt']) ?></td>
        <td><span class="tag <?= $sc ?>"><?= $sn ?></span></td>
        <td class="num nowrap">
          <a class="link" href="index.php?r=print&type=po&id=<?= $o['id'] ?>" target="_blank">打印</a>
          <a class="link" href="index.php?r=stock&act=new&type=in&po_id=<?= $o['id'] ?>&project_id=<?= $o['project_id'] ?>">入库</a>
        </td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php if (can('purchase', 'w')): ?>
<div class="card">
  <div class="card-head"><h2>新建采购申请</h2><span class="hint">提交后自动进入成本审批，审批通过才能下单</span></div>
  <form method="post" class="form-grid">
    <?= csrf_field() ?><input type="hidden" name="act" value="add_pr">
    <label class="span2">项目 <?php select_projects((int)get('project_id', 0), 'project_id', '', 'onsite'); ?><div class="tiny" style="margin-top:2px">只列已进场订单</div></label>
    <label>申请日期 <input type="date" name="apply_date" value="<?= today() ?>"></label>
    <label>需求日期 <input type="date" name="need_date"></label>
    <label class="span2">申请人 <input name="applicant" value="<?= e($_SESSION['name'] ?? '') ?>"></label>
    <label class="span2">说明 <input name="note" placeholder="备料计划 / 急件"></label>
    <div class="span4">
      <table class="tbl mini" id="prLines">
        <thead><tr><th>物料</th><th class="num">数量</th><th></th></tr></thead>
        <tbody>
        <?php for ($i = 0; $i < 4; $i++): ?>
          <tr><td><?php select_materials(null, 'material_id[]'); ?></td>
            <td class="num"><input name="qty[]" class="num w90"></td>
            <td><button type="button" class="link" onclick="delRow(this)">删除</button></td></tr>
        <?php endfor; ?>
        </tbody>
      </table>
      <button type="button" class="btn small" onclick="addRow('prLines')">＋ 加一行</button>
    </div>
    <div class="span4 form-foot"><button class="btn primary" type="submit">提交申请</button></div>
  </form>
</div>
<?php endif; ?>

<?php page_footer(); ?>
