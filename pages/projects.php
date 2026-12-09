<?php
require_perm('projects');

$act = post('act') ?: get('act');

// 只读角色（如部门经理）不能新建项目、不能改状态
if ($act && !can('projects', 'w')) {
    flash('当前账号只有审核权，不能修改项目数据', 'err');
    redirect('index.php?r=projects');
}

if ($act === 'create' && can('projects', 'w')) {
    $code = (string)post('code', '');
    $name = (string)post('name', '');
    if ($code === '' || $name === '') {
        flash('项目号与项目名称必填', 'err');
        redirect('index.php?r=projects');
    }
    if (one("SELECT id FROM projects WHERE code=?", [$code])) {
        flash('项目号已存在：' . $code, 'err');
        redirect('index.php?r=projects');
    }
    $pdo = db();
    $pdo->prepare("INSERT INTO projects(code,name,customer,location,pm,tag,contract_amount,start_date,end_date,note,created_at)
                   VALUES(?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([
            $code, $name, post('customer', ''), post('location', ''), post('pm', ''),
            post('tag', 'intent'), fnum(post('amount', '0')), post('start_date') ?: null,
            post('end_date') ?: null, post('note', ''), date('Y-m-d H:i:s'),
        ]);
    $pid = (int)$pdo->lastInsertId();
    $initTag = (string)post('tag', 'intent');
    $withWh  = project_wh($pid);

    if (fnum(post('amount', '0')) > 0) {
        $pdo->prepare("INSERT INTO contracts(project_id,no,sign_date,amount,tax_rate,kind,note) VALUES(?,?,?,?,?, 'main','')")
            ->execute([$pid, post('contract_no', 'HT-' . $code), post('sign_date') ?: today(),
                       fnum(post('amount')), fnum(post('tax_rate', '9'))]);
    }
    $pdo->prepare("INSERT INTO project_logs(project_id,action,detail,user,created_at) VALUES(?,?,?,?,?)")
        ->execute([$pid, '新建项目', '初始标签：' . tag_meta((string)post('tag', 'intent'))[0],
                   $_SESSION['name'] ?? '', date('Y-m-d H:i:s')]);
    flash($withWh ? '项目已创建，项目库已开通' : '项目已创建（意向订单不建项目库，推进为待进场 / 已进场时自动开通）', 'ok');
    redirect('index.php?r=project&id=' . $pid);
}

if ($act === 'tag' && can('projects', 'w')) {
    $pid = (int)post('id');
    $tag = (string)post('tag');
    $p   = one("SELECT * FROM projects WHERE id=?", [$pid]);
    if ($p && $tag !== $p['tag']) {
        if (!isset(PROJECT_TAGS[$tag]) || !tag_can_advance((string)$p['tag'], $tag)) {
            $nxt = tag_next((string)$p['tag']);
            flash('订单状态只能按顺序推进，不能跳级也不能退回：当前「' . tag_meta($p['tag'])[0] . '」'
                . ($nxt ? '，下一步只能是「' . tag_meta($nxt)[0] . '」' : '（已完工，状态不再变更）'), 'err');
            redirect('index.php?r=project&id=' . $pid);
        }
        q("UPDATE projects SET tag=? WHERE id=?", [$tag, $pid]);
        $whNew = project_wh($pid);
        q("INSERT INTO project_logs(project_id,action,detail,user,created_at) VALUES(?,?,?,?,?)",
            [$pid, '标签变更', tag_meta($p['tag'])[0] . ' → ' . tag_meta($tag)[0], $_SESSION['name'] ?? '', date('Y-m-d H:i:s')]);
        flash($whNew ? '项目标签已推进为「' . tag_meta($tag)[0] . '」，项目库已开通' : '项目标签已推进为「' . tag_meta($tag)[0] . '」');
    }
    redirect('index.php?r=project&id=' . $pid);
}

$tag  = get('tag', '');
$kw   = get('kw', '');
$where = [];
$args  = [];
if (isset(PROJECT_TAGS[$tag])) { $where[] = 'p.tag=?'; $args[] = $tag; }
if ($kw !== '') {
    $where[] = '(p.code LIKE ? OR p.name LIKE ? OR p.customer LIKE ?)';
    $args[] = '%' . $kw . '%'; $args[] = '%' . $kw . '%'; $args[] = '%' . $kw . '%';
}
$sql = "SELECT p.* FROM projects p";
if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
$sql .= ' ORDER BY p.id DESC';
$list = all($sql, $args);

$counts = [];
foreach (PROJECT_TAGS as $k => $v) $counts[$k] = 0;
foreach (all("SELECT tag, COUNT(*) n FROM projects GROUP BY tag") as $r) $counts[$r['tag']] = (int)$r['n'];

page_header('项目台账', '一个项目一个项目号，合同、成本、进度、回款、库存全挂在项目上', 'projects');
?>

<div class="toolbar">
  <div class="chips">
    <a class="chip <?= $tag === '' ? 'on' : '' ?>" href="index.php?r=projects">全部 <b><?= array_sum($counts) ?></b></a>
    <?php foreach (PROJECT_TAGS as $k => $v): ?>
      <a class="chip <?= $tag === $k ? 'on' : '' ?>" href="index.php?r=projects&tag=<?= $k ?>"><?= e($v[0]) ?> <b><?= $counts[$k] ?></b></a>
    <?php endforeach; ?>
  </div>
  <form class="search" method="get" action="index.php">
    <input type="hidden" name="r" value="projects">
    <input type="text" name="kw" placeholder="搜索项目号 / 名称 / 客户" value="<?= e($kw) ?>">
    <button class="btn" type="submit">搜索</button>
  </form>
</div>

<?php if (can('projects', 'w')): ?>
<details class="card create" <?= $list ? '' : 'open' ?>>
  <summary>＋ 新建项目</summary>
  <form method="post" action="index.php?r=projects" class="form-grid">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="create">
    <label>项目号 <input name="code" placeholder="P2026-005" required></label>
    <label class="span2">项目名称 <input name="name" placeholder="××大厦弱电智能化工程" required></label>
    <label>客户单位 <input name="customer"></label>
    <label>项目地点 <input name="location"></label>
    <label>项目经理 <input name="pm" placeholder="张伟"></label>
    <label>初始标签
      <select name="tag">
        <?php foreach (PROJECT_TAGS as $k => $v): ?>
          <option value="<?= $k ?>" <?= $k === 'intent' ? 'selected' : '' ?>><?= e($v[0]) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>合同金额 <input name="amount" placeholder="0.00" class="num"></label>
    <label>税率% <input name="tax_rate" value="9" class="num"></label>
    <label>合同编号 <input name="contract_no" placeholder="留空自动生成"></label>
    <label>签订日期 <input type="date" name="sign_date"></label>
    <label>计划开工 <input type="date" name="start_date"></label>
    <label>计划完工 <input type="date" name="end_date"></label>
    <label class="span4">备注 <input name="note"></label>
    <div class="span4 form-foot">
      <span class="hint">意向订单不建项目库；推进为“待进场 / 已进场”时自动开通，编码 P-项目号</span>
      <button class="btn primary" type="submit">保存并进入项目</button>
    </div>
  </form>
</details>
<?php endif; ?>

<div class="card">
  <table class="tbl">
    <thead>
      <tr><th>项目号</th><th>项目名称 / 客户</th><th>标签</th><th class="num">合同额</th>
        <th class="num">已完产值</th><th class="num">形象进度</th><th class="num">应收</th><th>项目经理</th><th></th></tr>
    </thead>
    <tbody>
    <?php if (!$list): ?>
      <tr><td colspan="9"><?php empty_state('没有符合条件的项目'); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($list as $p):
        $con = project_contract((int)$p['id']);
        $mn  = project_money((int)$p['id']);
        $pr  = one("SELECT image_pct FROM progress_reports WHERE project_id=? ORDER BY report_date DESC, id DESC LIMIT 1", [$p['id']]);
        $pct = $pr ? (float)$pr['image_pct'] : 0;
    ?>
      <tr>
        <td><a class="link mono" href="index.php?r=project&id=<?= $p['id'] ?>"><?= e($p['code']) ?></a></td>
        <td><?= e($p['name']) ?><div class="tiny"><?= e($p['customer']) ?></div></td>
        <td><?= tag_badge($p['tag']) ?></td>
        <td class="num"><?= money($con) ?></td>
        <td class="num"><?= money($mn['output']) ?></td>
        <td class="num">
          <div class="bar"><span style="width:<?= min(100, $pct) ?>%"></span></div>
          <span class="tiny"><?= round($pct, 1) ?>%</span>
        </td>
        <td class="num"><?= money($mn['receivable']) ?></td>
        <td><?= e($p['pm']) ?></td>
        <td class="num"><a class="link" href="index.php?r=project&id=<?= $p['id'] ?>">打开 →</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php page_footer(); ?>
