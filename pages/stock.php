<?php
require_perm('stock');

$pdo  = db();
$act  = get('act', 'list');
$post = post('act');

// 只读角色（如部门经理）不能录单 / 过账 / 删单
if (in_array($post, ['create', 'post', 'del'], true) && !can('stock', 'w')) {
    flash('当前账号只有审核权，不能新建或修改库存单据', 'err');
    redirect('index.php?r=stock');
}

// ---------------- 新建单据 ----------------
if ($post === 'create' && can('stock', 'w')) {
    $type = (string)post('type');
    $pid  = (int)post('project_id');
    if (!isset(DOC_TYPES[$type])) {
        flash('单据类型不正确', 'err');
        redirect('index.php?r=stock&act=new');
    }
    if (!doc_project_ok($type, $pid)) {
        $pt = one("SELECT tag FROM projects WHERE id=?", [$pid]);
        flash('「' . doc_title($type) . '」的项目只能选' . doc_project_tags_text($type)
            . '，当前项目是「' . tag_meta((string)($pt['tag'] ?? ''))[0] . '」', 'err');
        redirect('index.php?r=stock&act=new&type=' . $type);
    }
    $route = doc_route($type, $pid);
    if ($route['err'] !== '') {
        flash($route['err'], 'err');
        redirect('index.php?r=stock&act=new&type=' . $type . '&project_id=' . $pid);
    }
    $lines = [];
    // 出库、调拨、退料不认表单里的价格：单价一律按发出仓的结存均价（来自采购入库）算
    $autoPrice = in_array($type, ['out', 'transfer', 'return'], true);
    $srcWh     = (int)($route['from'] ?? 0);
    foreach ((array)($_POST['material_id'] ?? []) as $i => $mid) {
        $q = fnum($_POST['qty'][$i] ?? 0);
        if (!$mid || $q == 0) continue;
        $p = $autoPrice ? round(stock_avg_price($srcWh, (int)$mid), 4) : fnum($_POST['price'][$i] ?? 0);
        $lines[] = ['material_id' => (int)$mid, 'qty' => $q, 'price' => $p, 'note' => (string)($_POST['line_note'][$i] ?? '')];
    }
    if (!$lines) {
        flash('请至少填写一行明细', 'err');
        redirect('index.php?r=stock&act=new&type=' . $type . '&project_id=' . $pid);
    }

    $pdo->beginTransaction();
    try {
        $no = next_no(doc_code($type), 'stock_docs', (string)(post('doc_date') ?: today()));
        $pdo->prepare("INSERT INTO stock_docs(no,type,doc_date,project_id,from_wh,to_wh,supplier_id,po_id,operator,status,note,created_at)
                       VALUES(?,?,?,?,?,?,?,?,?,'draft',?,?)")
            ->execute([$no, $type, post('doc_date') ?: today(), $pid ?: null, $route['from'], $route['to'],
                       post('supplier_id') ? (int)post('supplier_id') : null,
                       post('po_id') ? (int)post('po_id') : null,
                       post('operator', $_SESSION['name'] ?? ''), post('note', ''), date('Y-m-d H:i:s')]);
        $docId = (int)$pdo->lastInsertId();
        foreach ($lines as $l) {
            $pdo->prepare("INSERT INTO stock_lines(doc_id,material_id,qty,price,amount,note) VALUES(?,?,?,?,?,?)")
                ->execute([$docId, $l['material_id'], $l['qty'], $l['price'], round($l['qty'] * $l['price'], 2), $l['note']]);
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        flash('保存失败：' . $ex->getMessage(), 'err');
        redirect('index.php?r=stock&act=new&type=' . $type);
    }

    if (post('do_post') === '1') {
        [$ok, $msg] = stock_post($docId);
        flash($ok ? ('单据 ' . $no . ' 已过账，库存已更新') : ('单据已存为草稿：' . $msg), $ok ? 'ok' : 'err');
    } else {
        flash('单据 ' . $no . ' 已保存为草稿，确认后点“过账”才会动库存', 'warn');
    }
    redirect('index.php?r=stock&act=view&id=' . $docId);
}

// ---------------- 过账 ----------------
if ($post === 'post' && can('stock', 'w')) {
    $id = (int)post('id');
    [$ok, $msg] = stock_post($id);
    flash(($ok ? '已过账：' : '过账失败：') . $msg, $ok ? 'ok' : 'err');
    redirect('index.php?r=stock&act=view&id=' . $id);
}

// ---------------- 删除草稿 ----------------
if ($post === 'del' && can('stock', 'w')) {
    $id  = (int)post('id');
    $doc = one("SELECT * FROM stock_docs WHERE id=?", [$id]);
    if ($doc && $doc['status'] === 'draft') {
        q("DELETE FROM stock_docs WHERE id=?", [$id]);
        flash('草稿单据已删除', 'warn');
    } else {
        flash('已过账的单据不能删除；如确需纠正，请做盘点调整单', 'err');
    }
    redirect('index.php?r=stock');
}

// ---------------- 单据详情 ----------------
if ($act === 'view') {
    $id  = (int)get('id');
    $doc = one("SELECT * FROM stock_docs WHERE id=?", [$id]);
    if (!$doc) { flash('单据不存在', 'err'); redirect('index.php?r=stock'); }
    $lines = doc_lines($id);
    $total = doc_total($id);
    $proj  = $doc['project_id'] ? one("SELECT * FROM projects WHERE id=?", [$doc['project_id']]) : null;
    $sup   = $doc['supplier_id'] ? one("SELECT * FROM suppliers WHERE id=?", [$doc['supplier_id']]) : null;

    page_header(doc_title($doc['type']), e($doc['no']), 'stock');
    ?>
    <div class="doc-actions no-print">
      <a class="btn" href="index.php?r=stock">← 返回单据列表</a>
      <a class="btn" href="index.php?r=print&type=doc&id=<?= $doc['id'] ?>" target="_blank">打印</a>
      <?php if ($doc['status'] === 'draft' && can('stock', 'w')): ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="act" value="post">
          <input type="hidden" name="id" value="<?= $doc['id'] ?>">
          <button class="btn primary" type="submit">过账（更新库存）</button></form>
        <form method="post" class="inline" onsubmit="return confirm('删除这张草稿？')"><?= csrf_field() ?>
          <input type="hidden" name="act" value="del"><input type="hidden" name="id" value="<?= $doc['id'] ?>">
          <button class="btn" type="submit">删除草稿</button></form>
      <?php endif; ?>
    </div>

    <div class="card doc-card">
      <div class="doc-head">
        <div>
          <div class="doc-co"><?= e(cfg('company')) ?></div>
          <div class="doc-name"><?= e(doc_title($doc['type'])) ?></div>
        </div>
        <div class="doc-meta">
          <div>单号：<b class="mono"><?= e($doc['no']) ?></b></div>
          <div>日期：<?= e($doc['doc_date']) ?></div>
          <div>状态：<span class="tag <?= $doc['status'] === 'posted' ? 'green' : 'gray' ?>"><?= $doc['status'] === 'posted' ? '已过账' : '草稿' ?></span></div>
        </div>
      </div>
      <div class="doc-fields">
        <div><span>项目</span><?= $proj ? e($proj['code'] . ' ' . $proj['name']) : '—' ?></div>
        <div><span>供应商</span><?= $sup ? e($sup['name']) : '—' ?></div>
        <div><span>出库仓</span><?= e(wh_name($doc['from_wh'] ? (int)$doc['from_wh'] : null)) ?></div>
        <div><span>入库仓</span><?= e(wh_name($doc['to_wh'] ? (int)$doc['to_wh'] : null)) ?></div>
        <div><span>经办人</span><?= e($doc['operator']) ?></div>
        <div><span>备注</span><?= e($doc['note']) ?></div>
      </div>
      <table class="tbl doc-tbl">
        <thead><tr><th class="w40">序号</th><th>物料编码</th><th>名称 / 规格</th><th>单位</th>
          <th class="num">数量</th><th class="num">单价</th><th class="num">金额</th><th>备注</th></tr></thead>
        <tbody>
        <?php $i = 0; $totalShow = 0.0; foreach ($lines as $l):
            $dp = (float)$l['price'];
            $dAmt = (float)$l['amount'];
            if ($dp <= 0 && $doc['from_wh'] && in_array($doc['type'], ['out', 'transfer', 'return'], true)) {
                $dp = stock_avg_price((int)$doc['from_wh'], (int)$l['material_id']);
                $dAmt = round($dp * (float)$l['qty'], 2);
            }
            if ($total > 0) $totalShow = $total; else $totalShow += $dAmt;
            $i++;
        ?>
          <tr><td class="num"><?= $i ?></td><td class="mono"><?= e($l['mcode']) ?></td>
            <td><?= e($l['mname']) ?><span class="tiny"> <?= e($l['spec']) ?></span></td>
            <td><?= e($l['unit']) ?></td><td class="num"><?= qty($l['qty']) ?></td>
            <td class="num"><?= money($dp) ?></td><td class="num"><?= money($dAmt) ?></td>
            <td class="tiny"><?= e($l['note']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr><td colspan="6" class="num">合计</td><td class="num"><?= money($totalShow) ?></td><td></td></tr>
          <tr><td colspan="8" class="tiny">金额大写：<?= e(rmb_upper($totalShow)) ?></td></tr>
        </tfoot>
      </table>
      <div class="sign-row">
        <div>制单：<?= e($doc['operator']) ?></div>
        <div>过账：<?= $doc['status'] === 'posted'
            ? e((($doc['posted_by'] ?? '') ?: '系统') . '　' . ($doc['posted_at'] ?? ''))
            : '未过账' ?></div>
        <div class="tiny" style="grid-column:span 2">审批与过账以对应账号在线确认，无需人工签字。</div>
      </div>
    </div>
    <?php
    page_footer();
    exit;
}

// ---------------- 新建表单 ----------------
if ($act === 'new') {
    require_perm('stock', 'w');
    $type = (string)get('type', 'in');
    if (!isset(DOC_TYPES[$type])) $type = 'in';
    $pid  = (int)get('project_id', 0);
    $poId = (int)get('po_id', 0);
    $po   = $poId ? one("SELECT * FROM purchase_orders WHERE id=?", [$poId]) : null;
    $poLines = $poId ? all("SELECT l.*, m.code mcode, m.name mname, m.spec, m.unit FROM po_lines l
                            JOIN materials m ON m.id=l.material_id WHERE l.po_id=?", [$poId]) : [];
    if ($po && !$pid) $pid = (int)$po['project_id'];

    $autoPrice = in_array($type, ['out', 'transfer', 'return'], true);
    $srcWh     = (int)(doc_route($type, $pid)['from'] ?? 0);
    $pmap      = ($autoPrice && $srcWh) ? stock_avg_prices($srcWh) : [];
    if ($pmap) {
        echo '<script>window.WH_PRICES=' . json_encode($pmap, JSON_UNESCAPED_UNICODE) . ';</script>';
    }
    if ($type === 'transfer') {
        echo '<script>window.PROJECT_TAGS=' . json_encode(array_column(all("SELECT id, tag FROM projects"), 'tag', 'id')) . ';</script>';
    }

    page_header('新建' . doc_title($type), e(doc_meta($type)[1]), 'stock');
    ?>
    <div class="doc-actions no-print"><a class="btn" href="index.php?r=stock">← 返回</a></div>
    <div class="card">
      <form method="post" class="form-grid">
        <?= csrf_field() ?><input type="hidden" name="act" value="create">
        <label>单据类型
          <select name="type" onchange="location.href='index.php?r=stock&act=new&type='+this.value">
            <?php foreach (DOC_TYPES as $k => $v): ?>
              <option value="<?= $k ?>" <?= $k === $type ? 'selected' : '' ?>><?= e($v[0] . '（' . $v[1] . '）') ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>项目 <?php select_projects($pid, 'project_id', '', doc_project_tags($type)); ?>
          <?php if (doc_project_tags($type) !== null): ?>
            <span class="tiny">只列<?= e(doc_project_tags_text($type)) ?></span>
          <?php endif; ?>
          <?php if ($type === 'transfer'): ?><div class="tiny" id="routeHint"></div><?php endif; ?>
        </label>
        <label>单据日期 <input type="date" name="doc_date" value="<?= today() ?>"></label>
        <label>供应商
          <select name="supplier_id">
            <option value="">—</option>
            <?php foreach (all("SELECT id,name FROM suppliers ORDER BY name") as $s): ?>
              <option value="<?= $s['id'] ?>" <?= $po && (int)$po['supplier_id'] === (int)$s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>关联订单
          <select name="po_id">
            <option value="">—</option>
            <?php foreach (all("SELECT o.id,o.no,p.code FROM purchase_orders o JOIN projects p ON p.id=o.project_id ORDER BY o.id DESC") as $o): ?>
              <option value="<?= $o['id'] ?>" <?= $poId === (int)$o['id'] ? 'selected' : '' ?>><?= e($o['no'] . ' · ' . $o['code']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>经办人 <input name="operator" value="<?= e($_SESSION['name'] ?? '') ?>"></label>
        <label class="span2">备注 <input name="note" placeholder="用途 / 说明"></label>

        <div class="span4">
          <div class="lines-head">
            <b>明细</b>
            <span class="hint"><?= $autoPrice
              ? '出库、调拨、退料不填价：单价按发出仓的结存均价自动带出（来自采购入库），过账时再按账面重算'
              : '入库必须录真实单价，采购价历史与成本核算都按它算' ?></span>
          </div>
          <table class="tbl mini" id="docLines">
            <thead><tr><th>物料</th><th class="num w90">数量</th><th class="num w110">单价<?= $autoPrice ? '（自动）' : '' ?></th>
              <th class="w160">备注</th><th class="w60"></th></tr></thead>
            <tbody>
            <?php
            $rows = $poLines ?: array_fill(0, 4, null);
            foreach ($rows as $pl):
                $mid = $pl['material_id'] ?? null;
                $ap  = $autoPrice && $mid ? ($pmap[(int)$mid] ?? 0) : 0;
            ?>
              <tr>
                <td><?php select_materials($mid === null ? null : (string)$mid, 'material_id[]'); ?></td>
                <td><input name="qty[]" class="num" value="<?= $pl ? qty($pl['qty']) : '' ?>"></td>
                <?php if ($autoPrice): ?>
                  <td class="num"><span class="auto-price"><?= $ap ? money($ap) : '—' ?></span></td>
                <?php else: ?>
                  <td><input name="price[]" class="num" value="<?= $pl ? money($pl['price']) : '' ?>"></td>
                <?php endif; ?>
                <td><input name="line_note[]" value="<?= $pl ? e($pl['note'] ?? '') : '' ?>"></td>
                <td><button type="button" class="link" onclick="delRow(this)">删除</button></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          <button type="button" class="btn small" onclick="addRow('docLines')">＋ 加一行</button>
        </div>

        <div class="span4 form-foot">
          <label class="check"><input type="checkbox" name="do_post" value="1" checked> 保存后立即过账（库存与成本同步）</label>
          <button class="btn primary" type="submit">保存单据</button>
        </div>
      </form>
    </div>
    <?php
    page_footer();
    exit;
}

// ---------------- 列表 ----------------
$type = get('type', '');
$wh   = (int)get('wh', 0);
if (!$wh) $wh = hq_wh();

$where = [];
$args  = [];
if ($type && isset(DOC_TYPES[$type])) { $where[] = 'd.type=?'; $args[] = $type; }
$st = get('st', '');
if ($st) { $where[] = 'd.status=?'; $args[] = $st; }
$sql = "SELECT d.*, p.code pcode FROM stock_docs d LEFT JOIN projects p ON p.id=d.project_id";
if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
$sql .= ' ORDER BY d.id DESC LIMIT 200';
$docs = all($sql, $args);

$whs = all("SELECT w.*, p.code pcode FROM warehouses w LEFT JOIN projects p ON p.id=w.project_id
            WHERE w.active=1 ORDER BY CASE w.kind WHEN 'hq' THEN 0 WHEN 'project' THEN 1 ELSE 2 END, w.id");
$rows = all("SELECT s.*, m.code mcode, m.name mname, m.spec, m.unit, m.safety_qty
             FROM stock s JOIN materials m ON m.id=s.material_id
             WHERE s.wh_id=? ORDER BY m.code", [$wh]);
$whValue = 0.0;
foreach ($rows as $r) $whValue += (float)$r['amount'];

page_header('库存管理', '本级库是所有流转的枢纽，项目库只对自个项目进出', 'stock');
?>

<div class="toolbar">
  <div class="chips">
    <a class="chip <?= $type === '' ? 'on' : '' ?>" href="index.php?r=stock">全部单据</a>
    <?php foreach (DOC_TYPES as $k => $v): ?>
      <a class="chip <?= $type === $k ? 'on' : '' ?>" href="index.php?r=stock&type=<?= $k ?>"><?= e($v[0]) ?></a>
    <?php endforeach; ?>
  </div>
  <?php if (can('stock', 'w')): ?>
  <div class="quick">
    <a class="btn primary" href="index.php?r=stock&act=new&type=in">＋ 新建入库单</a>
    <a class="btn" href="index.php?r=stock&act=new&type=transfer">调拨</a>
    <a class="btn" href="index.php?r=stock&act=new&type=out">领用出库</a>
    <a class="btn" href="index.php?r=stock&act=new&type=return">退料 / 回退</a>
  </div>
  <?php endif; ?>
</div>

<div class="card">
  <div class="card-head"><h2>库存余额</h2>
    <select onchange="location.href='index.php?r=stock&wh='+this.value" class="w220">
      <?php foreach ($whs as $w): ?>
        <option value="<?= $w['id'] ?>" <?= $w['id'] == $wh ? 'selected' : '' ?>>
          <?= e($w['name'] . ($w['pcode'] ? '（' . $w['pcode'] . '）' : '')) ?>
        </option>
      <?php endforeach; ?>
    </select>
    <span class="hint">结存金额 <?= money($whValue) ?></span>
  </div>
  <table class="tbl">
    <thead><tr><th>物料编码</th><th>名称 / 规格</th><th>单位</th><th class="num">数量</th>
      <th class="num">金额</th><th class="num">均价</th><th class="num">安全库存</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="7"><?php empty_state('该仓库暂无库存'); ?></td></tr><?php endif; ?>
    <?php foreach ($rows as $r):
        $low = (float)$r['qty'] < (float)$r['safety_qty'];
    ?>
      <tr class="<?= $low ? 'row-warn' : '' ?>">
        <td class="mono"><?= e($r['mcode']) ?></td>
        <td><?= e($r['mname']) ?><span class="tiny"> <?= e($r['spec']) ?></span></td>
        <td><?= e($r['unit']) ?></td>
        <td class="num"><?= qty($r['qty']) ?></td>
        <td class="num"><?= money($r['amount']) ?></td>
        <td class="num"><?= money((float)$r['qty'] > 0 ? (float)$r['amount'] / (float)$r['qty'] : 0) ?></td>
        <td class="num"><?= qty($r['safety_qty']) ?><?= $low ? ' <span class="tag red">偏低</span>' : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="card">
  <div class="card-head"><h2>单据流水</h2><span class="hint">共 <?= count($docs) ?> 张（最近 200 张）</span></div>
  <table class="tbl">
    <thead><tr><th>单号</th><th>类型</th><th>日期</th><th>项目</th><th>出 → 入</th>
      <th class="num">金额</th><th>状态</th><th></th></tr></thead>
    <tbody>
    <?php if (!$docs): ?><tr><td colspan="8"><?php empty_state('还没有单据'); ?></td></tr><?php endif; ?>
    <?php foreach ($docs as $d): ?>
      <tr>
        <td class="mono"><a class="link" href="index.php?r=stock&act=view&id=<?= $d['id'] ?>"><?= e($d['no']) ?></a></td>
        <td><?= e(doc_title($d['type'])) ?></td>
        <td><?= e($d['doc_date']) ?></td>
        <td class="tiny"><?= e($d['pcode'] ?: '—') ?></td>
        <td class="tiny"><?= e(($d['from_wh'] ? wh_name((int)$d['from_wh']) : '外部') . ' → ' . ($d['to_wh'] ? wh_name((int)$d['to_wh']) : '成本')) ?></td>
        <td class="num"><?= money(doc_total((int)$d['id'])) ?></td>
        <td><span class="tag <?= $d['status'] === 'posted' ? 'green' : 'gray' ?>"><?= $d['status'] === 'posted' ? '已过账' : '草稿' ?></span></td>
        <td class="num nowrap">
          <a class="link" href="index.php?r=print&type=doc&id=<?= $d['id'] ?>" target="_blank">打印</a>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php page_footer(); ?>
