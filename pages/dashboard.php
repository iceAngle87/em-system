<?php
require_perm('dashboard');

$projects = all("SELECT * FROM projects ORDER BY id DESC");

$tagStat = [];
foreach (PROJECT_TAGS as $k => $v) {
    $tagStat[$k] = ['name' => $v[0], 'cls' => $v[1], 'n' => 0, 'amt' => 0.0];
}
$totContract = 0.0;
$totReceivable = 0.0;
$rows = [];
foreach ($projects as $p) {
    $con  = project_contract((int)$p['id']);
    $cost = project_cost((int)$p['id']);
    $mn   = project_money((int)$p['id']);
    $gross = $con - $cost['total'];
    $margin = $con > 0 ? $gross / $con * 100 : 0;
    $tagStat[$p['tag']]['n']   += 1;
    $tagStat[$p['tag']]['amt'] += $con;
    $totContract   += $con;
    $totReceivable += max(0, $mn['receivable']);
    $rows[] = ['p' => $p, 'con' => $con, 'cost' => $cost['total'], 'gross' => $gross,
               'margin' => $margin, 'mn' => $mn];
}
$hqValue = (float)one("SELECT IFNULL(SUM(amount),0) v FROM stock WHERE wh_id=?", [hq_wh()])['v'];
$projValue = (float)one("SELECT IFNULL(SUM(amount),0) v FROM stock s
                         JOIN warehouses w ON w.id=s.wh_id WHERE w.kind='project'")['v'];

// 质保金到期提醒（90 天内）
$retSoon = all("SELECT r.*, p.name pname, p.code pcode FROM retentions r
                JOIN projects p ON p.id=r.project_id
                WHERE r.amount > r.released_amount
                  AND r.due_date IS NOT NULL
                ORDER BY r.due_date LIMIT 10");

$recentDocs = all("SELECT d.*, p.code pcode, p.name pname FROM stock_docs d
                   LEFT JOIN projects p ON p.id=d.project_id
                   ORDER BY d.id DESC LIMIT 8");

page_header('经营看板', '在手订单结构、项目毛利与库存资金一屏看清', 'dashboard');
?>

<div class="kpis">
  <div class="kpi">
    <div class="kpi-label">合同额合计（含变更）</div>
    <div class="kpi-value"><?= money($totContract) ?></div>
    <div class="kpi-note"><?= count($projects) ?> 个项目，含变更后金额</div>
  </div>
  <div class="kpi">
    <div class="kpi-label">已进场项目</div>
    <div class="kpi-value"><?= $tagStat['onsite']['n'] ?> <span class="unit">个</span></div>
    <div class="kpi-note">待进场 <?= $tagStat['pending']['n'] ?> · 意向 <?= $tagStat['intent']['n'] ?></div>
  </div>
  <div class="kpi">
    <div class="kpi-label">库存资金占用</div>
    <div class="kpi-value"><?= money($hqValue + $projValue) ?></div>
    <div class="kpi-note">本级库 <?= money($hqValue) ?> · 项目库 <?= money($projValue) ?></div>
  </div>
  <div class="kpi alert">
    <div class="kpi-label">已开票未收款</div>
    <div class="kpi-value"><?= money($totReceivable) ?></div>
    <div class="kpi-note">财务口径：开票 − 到账</div>
  </div>
</div>

<div class="grid2">
  <div class="card">
    <div class="card-head"><h2>在手订单结构</h2><span class="hint">标签由流程驱动</span></div>
    <table class="tbl">
      <thead><tr><th>阶段标签</th><th class="num">项目数</th><th class="num">合同额</th><th class="num">占比</th></tr></thead>
      <tbody>
      <?php foreach ($tagStat as $k => $s): ?>
        <tr>
          <td><?= tag_badge($k) ?></td>
          <td class="num"><?= $s['n'] ?></td>
          <td class="num"><?= money($s['amt']) ?></td>
          <td class="num">
            <div class="bar"><span style="width:<?= $totContract > 0 ? round($s['amt'] / $totContract * 100) : 0 ?>%"></span></div>
            <?= $totContract > 0 ? round($s['amt'] / $totContract * 100) : 0 ?>%
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="card">
    <div class="card-head"><h2>质保金到期提醒</h2><span class="hint">到期前 60 天启动催收</span></div>
    <?php if (!$retSoon): empty_state('暂无质保金台账'); else: ?>
    <table class="tbl">
      <thead><tr><th>项目</th><th class="num">未释放</th><th>到期日</th><th class="num">状态</th></tr></thead>
      <tbody>
      <?php foreach ($retSoon as $r):
          $left = (int)floor((strtotime($r['due_date']) - strtotime(today())) / 86400);
          $cls = $left < 0 ? 'tag red' : ($left <= 60 ? 'tag amber' : 'tag gray');
          $txt = $left < 0 ? '已逾期 ' . abs($left) . ' 天' : ($left <= 60 ? '剩 ' . $left . ' 天' : '剩 ' . $left . ' 天');
      ?>
        <tr>
          <td><a href="index.php?r=project&id=<?= $r['project_id'] ?>&tab=money"><?= e($r['pcode']) ?></a>
            <div class="tiny"><?= e($r['pname']) ?></div></td>
          <td class="num"><?= money((float)$r['amount'] - (float)$r['released_amount']) ?></td>
          <td><?= e($r['due_date']) ?></td>
          <td class="num"><span class="<?= $cls ?>"><?= $txt ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <div class="card-head"><h2>项目经营一览</h2><span class="hint">毛利 = 合同额（含变更）− 实际成本</span></div>
  <table class="tbl">
    <thead>
      <tr><th>项目号</th><th>项目名称</th><th>标签</th><th class="num">合同额</th>
        <th class="num">已完产值</th><th class="num">实际成本</th><th class="num">毛利</th>
        <th class="num">毛利率</th><th class="num">应收</th></tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><a class="link" href="index.php?r=project&id=<?= $r['p']['id'] ?>"><?= e($r['p']['code']) ?></a></td>
        <td><?= e($r['p']['name']) ?></td>
        <td><?= tag_badge($r['p']['tag']) ?></td>
        <td class="num"><?= money($r['con']) ?></td>
        <td class="num"><?= money($r['mn']['output']) ?></td>
        <td class="num"><?= money($r['cost']) ?></td>
        <td class="num <?= $r['gross'] < 0 ? 'neg' : 'pos' ?>"><?= $r['cost'] > 0 ? money($r['gross']) : '<span class="tiny">未开工</span>' ?></td>
        <td class="num"><?= $r['cost'] > 0 ? round($r['margin'], 1) . '%' : '—' ?></td>
        <td class="num"><?= money($r['mn']['receivable']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="card">
  <div class="card-head"><h2>最近库存单据</h2><a class="more" href="index.php?r=stock">全部单据 →</a></div>
  <table class="tbl">
    <thead><tr><th>单号</th><th>单据类型</th><th>日期</th><th>项目</th><th class="num">金额</th><th>状态</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($recentDocs as $d): ?>
      <tr>
        <td class="mono"><?= e($d['no']) ?></td>
        <td><?= e(doc_title($d['type'])) ?></td>
        <td><?= e($d['doc_date']) ?></td>
        <td><?= $d['pcode'] ? e($d['pcode']) : '—' ?></td>
        <td class="num"><?= money(doc_total((int)$d['id'])) ?></td>
        <td><span class="tag <?= $d['status'] === 'posted' ? 'green' : 'gray' ?>"><?= $d['status'] === 'posted' ? '已过账' : '草稿' ?></span></td>
        <td class="num"><a class="link" href="index.php?r=stock&act=view&id=<?= $d['id'] ?>">查看</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php page_footer(); ?>
