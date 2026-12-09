<?php
require_perm('master');

$pdo = db();
$act = post('act');

if ($act === 'add_material' && can('master', 'w')) {
    $code = (string)post('code');
    if ($code === '' || post('name') === null) {
        flash('物料编码与名称必填', 'err');
    } elseif (one("SELECT id FROM materials WHERE code=?", [$code])) {
        flash('物料编码重复：' . $code, 'err');
    } else {
        $pdo->prepare("INSERT INTO materials(code,name,spec,unit,category,safety_qty,note) VALUES(?,?,?,?,?,?,?)")
            ->execute([$code, post('name'), post('spec', ''), post('unit', '个'), post('category', ''),
                       fnum(post('safety_qty')), post('note', '')]);
        flash('物料已新增');
    }
    redirect('index.php?r=master&tab=mat');
}

if ($act === 'save_material' && can('master', 'w')) {
    $pdo->prepare("UPDATE materials SET name=?, spec=?, unit=?, category=?, safety_qty=?, note=? WHERE id=?")
        ->execute([post('name'), post('spec', ''), post('unit', '个'), post('category', ''),
                   fnum(post('safety_qty')), post('note', ''), (int)post('row_id')]);
    flash('物料已更新');
    redirect('index.php?r=master&tab=mat');
}

if ($act === 'add_supplier' && can('master', 'w')) {
    if (post('name') === null) {
        flash('供应商名称必填', 'err');
    } else {
        $pdo->prepare("INSERT OR IGNORE INTO suppliers(name,contact,phone,note) VALUES(?,?,?,?)")
            ->execute([post('name'), post('contact', ''), post('phone', ''), post('note', '')]);
        flash('供应商已登记');
    }
    redirect('index.php?r=master&tab=sup');
}

if ($act === 'add_warehouse' && can('master', 'w')) {
    $code = (string)post('code');
    if ($code === '') {
        flash('仓库编码必填', 'err');
    } else {
        $pdo->prepare("INSERT INTO warehouses(code,name,kind,keeper) VALUES(?,?,?,?)")
            ->execute([$code, post('name', $code), post('kind', 'temp'), post('keeper', '')]);
        flash('仓库已新增');
    }
    redirect('index.php?r=master&tab=wh');
}

if ($act === 'save_wh' && can('master', 'w')) {
    $pdo->prepare("UPDATE warehouses SET name=?, keeper=? WHERE id=?")
        ->execute([post('name'), post('keeper', ''), (int)post('row_id')]);
    flash('仓库信息已更新');
    redirect('index.php?r=master&tab=wh');
}

$tab = (string)get('tab', 'mat');
if (!in_array($tab, ['mat', 'wh', 'sup', 'price'], true)) $tab = 'mat';

$mats = all("SELECT * FROM materials ORDER BY code");
$whs  = all("SELECT w.*, p.code pcode FROM warehouses w LEFT JOIN projects p ON p.id=w.project_id ORDER BY w.kind='hq' DESC, w.id");
$sups = all("SELECT * FROM suppliers ORDER BY name");
$priceMats = all("SELECT m.id, m.code, m.name, m.spec, m.unit,
                    (SELECT price FROM prices WHERE material_id=m.id ORDER BY price_date DESC, id DESC LIMIT 1) last_price,
                    (SELECT price_date FROM prices WHERE material_id=m.id ORDER BY price_date DESC, id DESC LIMIT 1) last_date,
                    (SELECT IFNULL(MIN(price),0) FROM prices WHERE material_id=m.id) min_price,
                    (SELECT IFNULL(MAX(price),0) FROM prices WHERE material_id=m.id) max_price,
                    (SELECT IFNULL(AVG(price),0) FROM prices WHERE material_id=m.id) avg_price,
                    (SELECT COUNT(*) FROM prices WHERE material_id=m.id) cnt
                  FROM materials m ORDER BY m.code");

page_header('基础数据', '物料主数据、仓库结构、供应商与采购价历史', 'master');
?>

<div class="tabs">
  <a class="tab <?= $tab === 'mat' ? 'on' : '' ?>" href="index.php?r=master&tab=mat">物料主数据</a>
  <a class="tab <?= $tab === 'wh' ? 'on' : '' ?>" href="index.php?r=master&tab=wh">仓库结构</a>
  <a class="tab <?= $tab === 'sup' ? 'on' : '' ?>" href="index.php?r=master&tab=sup">供应商</a>
  <a class="tab <?= $tab === 'price' ? 'on' : '' ?>" href="index.php?r=master&tab=price">采购价历史</a>
</div>

<?php if ($tab === 'mat'): ?>
<div class="card">
  <div class="card-head"><h2>物料主数据</h2><span class="hint">编码唯一，单位与安全库存按现场习惯定</span></div>
  <table class="tbl">
    <thead><tr><th>编码</th><th>名称</th><th>规格型号</th><th>单位</th><th>分类</th>
      <th class="num">安全库存</th><th class="num">本级库结存</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($mats as $m):
        $b = stock_balance(hq_wh(), (int)$m['id']);
    ?>
      <tr>
        <td class="mono"><?= e($m['code']) ?></td>
        <td><input form="f<?= $m['id'] ?>" name="name" value="<?= e($m['name']) ?>" class="w160"></td>
        <td><input form="f<?= $m['id'] ?>" name="spec" value="<?= e($m['spec']) ?>" class="w160"></td>
        <td><input form="f<?= $m['id'] ?>" name="unit" value="<?= e($m['unit']) ?>" class="w60"></td>
        <td><input form="f<?= $m['id'] ?>" name="category" value="<?= e($m['category']) ?>" class="w100"></td>
        <td class="num"><input form="f<?= $m['id'] ?>" name="safety_qty" value="<?= qty($m['safety_qty']) ?>" class="num w80"></td>
        <td class="num"><?= qty($b['qty']) ?></td>
        <td class="num"><?php if (can('master', 'w')): ?>
          <form id="f<?= $m['id'] ?>" method="post" class="inline">
            <?= csrf_field() ?><input type="hidden" name="act" value="save_material">
            <input type="hidden" name="row_id" value="<?= $m['id'] ?>">
            <button class="link" type="submit">保存</button>
          </form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php if (can('master', 'w')): ?>
<div class="card">
  <div class="card-head"><h2>新增物料</h2></div>
  <form method="post" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="act" value="add_material">
    <input name="code" placeholder="编码 WL-023" class="w120" required>
    <input name="name" placeholder="名称" class="w160" required>
    <input name="spec" placeholder="规格型号" class="w160">
    <input name="unit" placeholder="单位" class="w70" value="个">
    <input name="category" placeholder="分类" class="w110">
    <input name="safety_qty" placeholder="安全库存" class="num w90">
    <button class="btn primary" type="submit">新增</button>
  </form>
</div>
<?php endif; ?>

<?php elseif ($tab === 'wh'): ?>
<div class="card">
  <div class="card-head"><h2>仓库结构</h2><span class="hint">本级库是枢纽；项目库在项目推进为待进场 / 已进场时自动开通，意向阶段不建库</span></div>
  <table class="tbl">
    <thead><tr><th>编码</th><th>仓库名称</th><th>类型</th><th>所属项目</th><th>保管人</th>
      <th class="num">结存金额</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($whs as $w):
        $val = (float)one("SELECT IFNULL(SUM(amount),0) v FROM stock WHERE wh_id=?", [$w['id']])['v'];
    ?>
      <tr>
        <td class="mono"><?= e($w['code']) ?></td>
        <td><input form="w<?= $w['id'] ?>" name="name" value="<?= e($w['name']) ?>" class="w200"></td>
        <td><span class="tag <?= $w['kind'] === 'hq' ? 'green' : 'gray' ?>"><?= e(WAREHOUSE_KINDS[$w['kind']] ?? $w['kind']) ?></span></td>
        <td class="tiny"><?= e($w['pcode'] ?: '—') ?></td>
        <td><input form="w<?= $w['id'] ?>" name="keeper" value="<?= e($w['keeper']) ?>" class="w100"></td>
        <td class="num"><?= money($val) ?></td>
        <td class="num"><?php if (can('master', 'w')): ?>
          <form id="w<?= $w['id'] ?>" method="post" class="inline">
            <?= csrf_field() ?><input type="hidden" name="act" value="save_wh"><input type="hidden" name="row_id" value="<?= $w['id'] ?>">
            <button class="link" type="submit">保存</button>
          </form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php if (can('master', 'w')): ?>
<div class="card">
  <div class="card-head"><h2>新增周转仓</h2><span class="hint">临建、周转料具等临时库</span></div>
  <form method="post" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="act" value="add_warehouse">
    <input name="code" placeholder="编码 ZZ-01" class="w120">
    <input name="name" placeholder="仓库名称" class="w200">
    <select name="kind" class="w120"><option value="temp">周转仓</option><option value="hq">本级库（仅一个）</option></select>
    <input name="keeper" placeholder="保管人" class="w120">
    <button class="btn" type="submit">新增</button>
  </form>
</div>
<?php endif; ?>

<?php elseif ($tab === 'sup'): ?>
<div class="card">
  <div class="card-head"><h2>供应商</h2></div>
  <table class="tbl">
    <thead><tr><th>名称</th><th>联系人</th><th>电话</th><th>备注</th><th class="num">累计采购额</th></tr></thead>
    <tbody>
    <?php foreach ($sups as $s):
        $amt = (float)one("SELECT IFNULL(SUM(l.amount),0) v FROM stock_docs d JOIN stock_lines l ON l.doc_id=d.id
                           WHERE d.supplier_id=? AND d.status='posted'", [$s['id']])['v'];
    ?>
      <tr><td><?= e($s['name']) ?></td><td><?= e($s['contact']) ?></td><td><?= e($s['phone']) ?></td>
        <td class="tiny"><?= e($s['note']) ?></td><td class="num"><?= money($amt) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php if (can('master', 'w')): ?>
<div class="card">
  <form method="post" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="act" value="add_supplier">
    <input name="name" placeholder="供应商全称" class="w240">
    <input name="contact" placeholder="联系人" class="w120">
    <input name="phone" placeholder="电话" class="w140">
    <input name="note" placeholder="供货范围" class="grow">
    <button class="btn primary" type="submit">登记供应商</button>
  </form>
</div>
<?php endif; ?>

<?php else: ?>
<div class="card">
  <div class="card-head"><h2>采购价历史</h2><span class="hint">每次入库自动记价，含现场自采（source=self）</span></div>
  <table class="tbl">
    <thead><tr><th>物料</th><th>名称 / 规格</th><th class="num">最近价</th><th>最近采购日</th>
      <th class="num">均价</th><th class="num">最低</th><th class="num">最高</th><th class="num">笔数</th></tr></thead>
    <tbody>
    <?php foreach ($priceMats as $m): ?>
      <tr>
        <td class="mono"><?= e($m['code']) ?></td>
        <td><?= e($m['name']) ?><span class="tiny"> <?= e($m['spec']) ?></span></td>
        <td class="num"><?= $m['cnt'] ? money($m['last_price']) : '—' ?></td>
        <td class="tiny"><?= e($m['last_date'] ?: '—') ?></td>
        <td class="num"><?= $m['cnt'] ? money($m['avg_price']) : '—' ?></td>
        <td class="num"><?= $m['cnt'] ? money($m['min_price']) : '—' ?></td>
        <td class="num"><?= $m['cnt'] ? money($m['max_price']) : '—' ?></td>
        <td class="num"><?= $m['cnt'] ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php page_footer(); ?>
