<?php
require_perm('admin');

$pdo = db();
$act = post('act') ?: get('act');

// 备份下载
if ($act === 'backup') {
    $file = DATA_DIR . '/app.db';
    if (!file_exists($file)) exit('数据库文件不存在');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="em-backup-' . date('Ymd-Hi') . '.db"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

if ($act === 'add_user' && can('admin', 'w')) {
    $u = (string)post('username');
    $p = (string)post('password');
    if ($u === '' || $p === '' || strlen($p) < 6) {
        flash('账号必填，密码至少 6 位', 'err');
    } elseif (one("SELECT id FROM users WHERE username=?", [$u])) {
        flash('账号已存在', 'err');
    } else {
        $pdo->prepare("INSERT INTO users(username,pass,real_name,role,active,created_at) VALUES(?,?,?,?,1,?)")
            ->execute([$u, password_hash($p, PASSWORD_DEFAULT), post('real_name', $u), post('role', 'pm'), date('Y-m-d H:i:s')]);
        flash('账号已创建');
    }
    redirect('index.php?r=admin');
}

if ($act === 'save_user' && can('admin', 'w')) {
    $id = (int)post('row_id');
    $u  = one("SELECT * FROM users WHERE id=?", [$id]);
    if ($u) {
        $pdo->prepare("UPDATE users SET real_name=?, role=?, active=? WHERE id=?")
            ->execute([post('real_name', $u['real_name']), post('role', $u['role']),
                       post('active') === '1' ? 1 : 0, $id]);
        flash('账号已更新');
    }
    redirect('index.php?r=admin');
}

if ($act === 'reset_pass' && can('admin', 'w')) {
    $id = (int)post('row_id');
    $p  = (string)post('password');
    if (strlen($p) >= 6) {
        $pdo->prepare("UPDATE users SET pass=? WHERE id=?")->execute([password_hash($p, PASSWORD_DEFAULT), $id]);
        flash('密码已重置');
    } else {
        flash('密码至少 6 位', 'err');
    }
    redirect('index.php?r=admin');
}

if ($act === 'save_company' && can('admin', 'w')) {
    cfg_set('company', (string)post('company', ''));
    cfg_set('company_short', (string)post('company_short', ''));
    flash('公司信息已保存，打印抬头同步更新');
    redirect('index.php?r=admin');
}

if ($act === 'clear_demo' && can('admin', 'w')) {
    $pdo->exec("DELETE FROM stock_lines; DELETE FROM stock_docs; DELETE FROM stock;
                DELETE FROM po_lines; DELETE FROM purchase_orders;
                DELETE FROM pr_lines; DELETE FROM purchase_requests;
                DELETE FROM expenses; DELETE FROM retentions; DELETE FROM receipts;
                DELETE FROM invoices; DELETE FROM progress_reports;
                DELETE FROM target_costs; DELETE FROM contract_changes; DELETE FROM contracts;
                DELETE FROM project_logs; DELETE FROM projects;
                DELETE FROM prices; DELETE FROM materials; DELETE FROM suppliers;
                DELETE FROM warehouses;");
    hq_wh();
    cfg_set('seeded', '2');
    flash('业务数据已清空（账号与公司信息保留），可以开始录入真实项目', 'warn');
    redirect('index.php?r=admin');
}

$users = all("SELECT * FROM users ORDER BY id");
page_header('用户与设置', '账号权限、公司抬头与数据维护', 'admin');
?>

<div class="grid2">
  <div class="card">
    <div class="card-head"><h2>公司信息</h2><span class="hint">用于登录页与所有打印单据抬头</span></div>
    <form method="post" class="form-grid">
      <?= csrf_field() ?><input type="hidden" name="act" value="save_company">
      <label class="span2">公司全称 <input name="company" value="<?= e(cfg('company')) ?>"></label>
      <label class="span2">简称 <input name="company_short" value="<?= e(cfg('company_short')) ?>"></label>
      <div class="span2 form-foot"><button class="btn primary" type="submit">保存</button></div>
    </form>
  </div>

  <div class="card">
    <div class="card-head"><h2>数据维护</h2><span class="hint">数据全在本机，建议每周备份</span></div>
    <div class="stack">
      <div class="row">
        <div><b>备份数据库</b><div class="tiny">下载 app.db 文件，复制到移动硬盘即可</div></div>
        <a class="btn" href="index.php?r=admin&act=backup">下载备份</a>
      </div>
      <div class="row">
        <div><b>清空演示数据</b><div class="tiny">删除全部项目、合同、单据与库存，保留账号与公司信息</div></div>
        <form method="post" onsubmit="return confirm('确认清空全部业务数据？此操作不可撤销，请先备份。')">
          <?= csrf_field() ?><input type="hidden" name="act" value="clear_demo">
          <button class="btn danger" type="submit">清空业务数据</button>
        </form>
      </div>
      <div class="row">
        <div><b>数据库位置</b><div class="tiny mono"><?= e(DATA_DIR . '/app.db') ?></div></div>
        <span class="tag gray">SQLite</span>
      </div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-head"><h2>账号与权限</h2><span class="hint">项目经理可管项目与采购，部门经理只能审批不能改数据，仓管管出入库，财务管开票回款</span></div>
  <table class="tbl">
    <thead><tr><th>账号</th><th>姓名</th><th>角色</th><th>状态</th><th>创建时间</th><th>重置密码</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr>
        <td class="mono"><?= e($u['username']) ?></td>
        <td><input form="u<?= $u['id'] ?>" name="real_name" value="<?= e($u['real_name']) ?>" class="w110"></td>
        <td>
          <select form="u<?= $u['id'] ?>" name="role" class="w130">
            <?php foreach (ROLE_NAMES as $k => $v): ?>
              <option value="<?= $k ?>" <?= $k === $u['role'] ? 'selected' : '' ?>><?= e($v) ?></option>
            <?php endforeach; ?>
          </select>
        </td>
        <td>
          <select form="u<?= $u['id'] ?>" name="active" class="w90">
            <option value="1" <?= $u['active'] ? 'selected' : '' ?>>启用</option>
            <option value="0" <?= !$u['active'] ? 'selected' : '' ?>>停用</option>
          </select>
        </td>
        <td class="tiny"><?= e(substr((string)$u['created_at'], 0, 10)) ?></td>
        <td>
          <form method="post" class="inline">
            <?= csrf_field() ?><input type="hidden" name="act" value="reset_pass">
            <input type="hidden" name="row_id" value="<?= $u['id'] ?>">
            <input name="password" placeholder="新密码" class="w110">
            <button class="link" type="submit">改密</button>
          </form>
        </td>
        <td class="num">
          <form id="u<?= $u['id'] ?>" method="post" class="inline">
            <?= csrf_field() ?><input type="hidden" name="act" value="save_user">
            <input type="hidden" name="row_id" value="<?= $u['id'] ?>">
            <button class="link" type="submit">保存</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php if (can('admin', 'w')): ?>
<div class="card">
  <div class="card-head"><h2>新增账号</h2></div>
  <form method="post" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="act" value="add_user">
    <input name="username" placeholder="登录账号（拼音）" class="w160" required>
    <input name="real_name" placeholder="姓名" class="w120">
    <select name="role" class="w130">
      <?php foreach (ROLE_NAMES as $k => $v): ?><option value="<?= $k ?>"><?= e($v) ?></option><?php endforeach; ?>
    </select>
    <input name="password" placeholder="初始密码（≥6位）" class="w160" required>
    <button class="btn primary" type="submit">创建账号</button>
  </form>
</div>
<?php endif; ?>

<?php page_footer(); ?>
