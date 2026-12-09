<?php
require_perm('reports');

$tab = (string)get('tab', 'proj');
if (!in_array($tab, ['proj', 'stock', 'flow', 'ret'], true)) $tab = 'proj';
$mid = (int)get('material_id', 0);

page_header('经营报表', '项目毛利、库存资金、物料流水与质保金，一张表看清', 'reports');
?>

<div class="tabs">
  <a class="tab <?= $tab === 'proj' ? 'on' : '' ?>" href="index.php?r=reports&tab=proj">项目经营台账</a>
  <a class="tab <?= $tab === 'stock' ? 'on' : '' ?>" href="index.php?r=reports&tab=stock">库存台账</a>
  <a class="tab <?= $tab === 'flow' ? 'on' : '' ?>" href="index.php?r=reports&tab=flow">物料流水</a>
  <a class="tab <?= $tab === 'ret' ? 'on' : '' ?>" href="index.php?r=reports&tab=ret">质保金台账</a>
</div>

<?php if ($tab === 'proj'): ?>
<?php
$list = all("SELECT * FROM projects ORDER BY id DESC");
$sum = ['con' => 0, 'output' => 0, 'cost' => 0, 'gross' => 0, 'inv' => 0, 'rec' => 0, 'ret' => 0, 'con_cost' => 0, 'mat' => 0];
?>
<div class="card">
  <div class="card-head"><h2>项目经营台账</h2><span class="hint">毛利口径：合同额（含变更）− 实际成本</span></div>
  <table class="tbl">
    <thead><tr><th>项目号</th><th>项目</th><th>标签</th><th class="num">合同额</th><th class="num">产值</th>
      <th class="num">材料费</th><th class="num">其他成本</th><th class="num">实际成本</th><th class="num">毛利</th>
      <th class="num">毛利率</th><th class="num">开票</th><th class="num">收款</th><th class="num">应收</th></tr></thead>
    <tbody>
    <?php foreach ($list as $p):
        $con = project_contract((int)$p['id']);
        $cost = project_cost((int)$p['id']);
        $mn = project_money((int)$p['id']);
        $mat = $cost['actual']['材料费'] ?? 0;
        $gross = $con - $cost['total'];
        $sum['con'] += $con; $sum['output'] += $mn['output']; $sum['cost'] += $cost['total']; $sum['mat'] += $mat;
        $sum['inv'] += $mn['invoiced']; $sum['rec'] += $mn['received'];
        if ($cost['total'] > 0) { $sum['gross'] += $gross; $sum['con_cost'] += $con; }
    ?>
      <tr>
        <td class="mono"><a class="link" href="index.php?r=project&id=<?= $p['id'] ?>"><?= e($p['code']) ?></a></td>
        <td><?= e($p['name']) ?><div class="tiny"><?= e($p['customer']) ?></div></td>
        <td><?= tag_badge($p['tag']) ?></td>
        <td class="num"><?= money($con) ?></td>
        <td class="num"><?= money($mn['output']) ?></td>
        <td class="num"><?= money($mat) ?></td>
        <td class="num"><?= money($cost['total'] - $mat) ?></td>
        <td class="num"><?= money($cost['total']) ?></td>
        <td class="num <?= $gross < 0 ? 'neg' : 'pos' ?>"><?= $cost['total'] > 0 ? money($gross) : '<span class="tiny">未发生成本</span>' ?></td>
        <td class="num"><?= $cost['total'] > 0 && $con > 0 ? round($gross / $con * 100, 1) . '%' : '—' ?></td>
        <td class="num"><?= money($mn['invoiced']) ?></td>
        <td class="num"><?= money($mn['received']) ?></td>
        <td class="num"><?= money($mn['receivable']) ?></td>
      </tr>
    <?php endforeach; ?>
      <tr class="total">
        <td colspan="3">合计</td>
        <td class="num"><?= money($sum['con']) ?></td><td class="num"><?= money($sum['output']) ?></td>
        <td class="num"><?= money($sum['mat']) ?></td><td class="num"><?= money($sum['cost'] - $sum['mat']) ?></td>
        <td class="num"><?= money($sum['cost']) ?></td>
        <td class="num"><?= money($sum['gross']) ?></td>
        <td class="num"><?= $sum['con_cost'] > 0 ? round($sum['gross'] / $sum['con_cost'] * 100, 1) . '%' : '—' ?></td>
        <td class="num"><?= money($sum['inv']) ?></td><td class="num"><?= money($sum['rec']) ?></td>
        <td class="num"><?= money($sum['inv'] - $sum['rec']) ?></td>
      </tr>
    </tbody>
  </table>
</div>

<?php elseif ($tab === 'stock'): ?>
<div class="card">
  <div class="card-head"><h2>库存台账</h2><span class="hint">按仓库分布，含结存金额与均价</span></div>
  <table class="tbl">
    <thead><tr><th>物料编码</th><th>名称 / 规格</th><th>仓库</th><th class="num">数量</th>
      <th class="num">金额</th><th class="num">均价</th><th class="num">安全库存</th></tr></thead>
    <tbody>
    <?php
    $rows = all("SELECT m.code mcode, m.name mname, m.spec, m.unit, w.name wname, w.kind wkind,
                        s.qty, s.amount, m.safety_qty
                 FROM stock s JOIN materials m ON m.id=s.material_id JOIN warehouses w ON w.id=s.wh_id
                 WHERE s.qty > 0
                 ORDER BY m.code, w.kind DESC");
    if (!$rows): ?><tr><td colspan="7"><?php empty_state('暂无库存'); ?></td></tr><?php endif;
    $tv = 0;
    foreach ($rows as $r): $tv += (float)$r['amount'];
    ?>
      <tr class="<?= (float)$r['qty'] < (float)$r['safety_qty'] ? 'row-warn' : '' ?>">
        <td class="mono"><?= e($r['mcode']) ?></td>
        <td><?= e($r['mname']) ?><span class="tiny"> <?= e($r['spec']) ?></span></td>
        <td><?= e($r['wname']) ?></td>
        <td class="num"><?= qty($r['qty']) ?></td>
        <td class="num"><?= money($r['amount']) ?></td>
        <td class="num"><?= money((float)$r['qty'] > 0 ? (float)$r['amount'] / (float)$r['qty'] : 0) ?></td>
        <td class="num"><?= qty($r['safety_qty']) ?></td>
      </tr>
    <?php endforeach; ?>
      <tr class="total"><td colspan="4">结存合计</td><td class="num"><?= money($tv) ?></td><td colspan="2"></td></tr>
    </tbody>
  </table>
</div>

<?php elseif ($tab === 'flow'): ?>
<div class="card">
  <div class="card-head"><h2>物料流水</h2>
    <form method="get" class="inline">
      <input type="hidden" name="r" value="reports"><input type="hidden" name="tab" value="flow">
      <select name="material_id" onchange="this.form.submit()" class="w280">
        <option value="">全部物料</option>
        <?php foreach (all("SELECT id,code,name,spec FROM materials ORDER BY code") as $m): ?>
          <option value="<?= $m['id'] ?>" <?= $mid === (int)$m['id'] ? 'selected' : '' ?>>
            <?= e($m['code'] . '｜' . $m['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  </div>
  <table class="tbl">
    <thead><tr><th>日期</th><th>单号</th><th>类型</th><th>物料</th><th>仓库</th>
      <th class="num">数量</th><th class="num">单价</th><th class="num">金额</th><th>项目</th></tr></thead>
    <tbody>
    <?php
    $sql = "SELECT d.id did, d.no, d.doc_date, d.type, d.status, l.qty, l.price, l.amount,
                   m.code mcode, m.name mname, m.unit, p.code pcode,
                   fw.name fname, tw.name tname
            FROM stock_lines l
            JOIN stock_docs d ON d.id=l.doc_id
            JOIN materials m ON m.id=l.material_id
            LEFT JOIN projects p ON p.id=d.project_id
            LEFT JOIN warehouses fw ON fw.id=d.from_wh
            LEFT JOIN warehouses tw ON tw.id=d.to_wh
            WHERE d.status='posted'" . ($mid ? " AND l.material_id=" . $mid : "") . "
            ORDER BY d.doc_date DESC, d.id DESC LIMIT 300";
    $flows = all($sql);
    $in = 0; $out = 0;
    foreach ($flows as $f):
        $isIn = in_array($f['type'], ['in', 'in_direct', 'in_self'], true);
        if ($isIn) $in += (float)$f['qty']; else $out += (float)$f['qty'];
    ?>
      <tr>
        <td><?= e($f['doc_date']) ?></td>
        <td class="mono"><a class="link" href="index.php?r=stock&act=view&id=<?= $f['did'] ?>"><?= e($f['no']) ?></a></td>
        <td><?= e(doc_title($f['type'])) ?></td>
        <td class="tiny"><?= e($f['mcode'] . ' ' . $f['mname']) ?></td>
        <td class="tiny"><?= e(($f['fname'] ?: '外部') . ' → ' . ($f['tname'] ?: '成本')) ?></td>
        <td class="num"><?= qty($f['qty']) ?></td>
        <td class="num"><?= money($f['price']) ?></td>
        <td class="num"><?= money($f['amount']) ?></td>
        <td class="tiny"><?= e($f['pcode'] ?: '—') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="foot-note">共 <?= count($flows) ?> 行；入库合计 <?= qty($in) ?>，出库合计 <?= qty($out) ?>（按数量口径）。</div>
</div>

<?php else: ?>
<div class="card">
  <div class="card-head"><h2>质保金台账</h2><span class="hint">到期前 60 天开始催收</span></div>
  <table class="tbl">
    <thead><tr><th>项目号</th><th>项目</th><th class="num">基数</th><th class="num">比例</th><th class="num">质保金</th>
      <th class="num">已释放</th><th class="num">在库</th><th>到期日</th><th>状态</th></tr></thead>
    <tbody>
    <?php
    $rs = all("SELECT r.*, p.code pcode, p.name pname FROM retentions r JOIN projects p ON p.id=r.project_id ORDER BY r.due_date");
    $hold = 0;
    foreach ($rs as $r):
        $rest = (float)$r['amount'] - (float)$r['released_amount'];
        $hold += $rest;
        $left = $r['due_date'] ? (int)floor((strtotime($r['due_date']) - strtotime(today())) / 86400) : 9999;
        $st = $rest <= 0 ? ['已释放', 'gray'] : ($left < 0 ? ['已到期未收', 'red'] : ($left <= 60 ? ['临近到期', 'amber'] : ['未到期', 'green']));
    ?>
      <tr>
        <td class="mono"><?= e($r['pcode']) ?></td>
        <td><?= e($r['pname']) ?></td>
        <td class="num"><?= money($r['base']) ?></td>
        <td class="num"><?= $r['rate'] ?>%</td>
        <td class="num"><?= money($r['amount']) ?></td>
        <td class="num"><?= money($r['released_amount']) ?></td>
        <td class="num"><?= money($rest) ?></td>
        <td><?= e($r['due_date']) ?></td>
        <td><span class="tag <?= $st[1] ?>"><?= $st[0] ?></span></td>
      </tr>
    <?php endforeach; ?>
      <tr class="total"><td colspan="6">在库合计</td><td class="num"><?= money($hold) ?></td><td colspan="2"></td></tr>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php page_footer(); ?>
