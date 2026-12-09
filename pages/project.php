<?php
require_perm('projects');

$pid  = (int)(get('id') ?: post('id', 0));
$proj = one("SELECT * FROM projects WHERE id=?", [$pid]);
if (!$proj) {
    flash('项目不存在', 'err');
    redirect('index.php?r=projects');
}
$tab = (string)get('tab', 'overview');
if (!in_array($tab, ['overview', 'cost', 'progress', 'money', 'stock', 'logs'], true)) $tab = 'overview';
$act = post('act');

$canWrite = can('projects', 'w');
$costEditable = cost_editable($proj);
$pdo      = db();

// 只读角色（如部门经理）提交任何写操作：明确拒绝，不静默丢弃
if ($act && !$canWrite) {
    flash('当前账号只有审核权，不能修改项目数据', 'err');
    redirect("index.php?r=project&id={$pid}&tab={$tab}");
}

// ---------------- 成本明细模板导出（CSV，Excel 可直接打开/另存） ----------------
if (get('act') === 'cost_export') {
    $d = cost_detail($pid, (int)get('ver', 0) ?: null);
    $verName = $d['ver'] ? ($d['ver']['title'] ?: ('V' . $d['ver']['ver'])) : '未登记';
    $safe = preg_replace('/[\/\\\\:*?"<>|]+/u', '_', $verName);
    $fname = '成本明细_' . $proj['code'] . '_' . $safe . (get('tpl') ? '_模板' : '') . '.csv';
    $num = function ($v) { return rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.'); };
    header('Content-Type: text/csv; charset=UTF-8');
    header("Content-Disposition: attachment; filename=\"cost.csv\"; filename*=UTF-8''" . rawurlencode($fname));
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, array_keys(cost_csv_cols()));
    if (!get('tpl') && $d['ver']) {
        foreach ($d['items'] as $it) {
            fputcsv($out, [
                $it['area'], $it['name'], $it['spec'] ?? '', $it['unit'], $num($it['qty']),
                $num($it['labor_price']), $num($it['material_price']),
                $it['source'] ?? '', $it['labor_source'] ?? '', $it['note'],
            ]);
        }
    }
    fclose($out);
    exit;
}

// ---------------- 写操作 ----------------
if ($act && $canWrite) {
    switch ($act) {
        case 'save_info':
            $pdo->prepare("UPDATE projects SET name=?, customer=?, location=?, pm=?, start_date=?, end_date=?, note=? WHERE id=?")
                ->execute([post('name'), post('customer', ''), post('location', ''), post('pm', ''),
                           post('start_date') ?: null, post('end_date') ?: null, post('note', ''), $pid]);
            flash('项目信息已保存');
            redirect("index.php?r=project&id={$pid}&tab=overview");

        case 'set_tag':
            $tag = (string)post('tag');
            if (!isset(PROJECT_TAGS[$tag]) || $tag === $proj['tag']) {
                redirect("index.php?r=project&id={$pid}&tab=overview");
            }
            // 状态只许按「意向 → 待进场 → 已进场 → 完工」逐级往前，跳级和退回都拦住
            if (!tag_can_advance((string)$proj['tag'], $tag)) {
                $nxt = tag_next((string)$proj['tag']);
                flash('订单状态只能按顺序推进，不能跳级也不能退回：当前「' . tag_meta($proj['tag'])[0] . '」'
                    . ($nxt ? '，下一步只能是「' . tag_meta($nxt)[0] . '」' : '（已完工，状态不再变更）'), 'err');
                redirect("index.php?r=project&id={$pid}&tab=overview");
            }
            $pdo->prepare("UPDATE projects SET tag=? WHERE id=?")->execute([$tag, $pid]);
            // 推进到待进场 / 已进场（或完工）时补开项目库；意向阶段不建库
            $hadWh = project_wh_exists($pid);
            $whId  = project_wh($pid);
            $pdo->prepare("INSERT INTO project_logs(project_id,action,detail,user,created_at) VALUES(?,?,?,?,?)")
                ->execute([$pid, '标签变更', tag_meta($proj['tag'])[0] . ' → ' . tag_meta($tag)[0]
                           . (($whId && !$hadWh) ? '（开通项目库）' : ''),
                           $_SESSION['name'] ?? '', date('Y-m-d H:i:s')]);
            flash(($whId && !$hadWh) ? '标签已推进为「' . tag_meta($tag)[0] . '」，项目库已开通' : '标签已推进为「' . tag_meta($tag)[0] . '」');
            redirect("index.php?r=project&id={$pid}&tab=overview");

        case 'add_contract':
            $pdo->prepare("INSERT INTO contracts(project_id,no,sign_date,amount,tax_rate,kind,note) VALUES(?,?,?,?,?,?,?)")
                ->execute([$pid, post('no', ''), post('sign_date') ?: today(), fnum(post('amount')),
                           fnum(post('tax_rate', '9')), post('kind', 'main'), post('note', '')]);
            flash('合同已登记');
            redirect("index.php?r=project&id={$pid}&tab=overview");

        case 'del_contract':
            q("DELETE FROM contracts WHERE id=? AND project_id=?", [(int)post('row_id'), $pid]);
            flash('合同记录已删除', 'warn');
            redirect("index.php?r=project&id={$pid}&tab=overview");

        case 'add_change':
            $pdo->prepare("INSERT INTO contract_changes(project_id,no,kind,amount,sign_date,reason,created_at) VALUES(?,?,?,?,?,?,?)")
                ->execute([$pid, post('no', ''), post('kind', 'add'), fnum(post('amount')),
                           post('sign_date') ?: today(), post('reason', ''), date('Y-m-d H:i:s')]);
            flash('合同变更已登记');
            redirect("index.php?r=project&id={$pid}&tab=overview");

        case 'del_change':
            q("DELETE FROM contract_changes WHERE id=? AND project_id=?", [(int)post('row_id'), $pid]);
            flash('变更记录已删除', 'warn');
            redirect("index.php?r=project&id={$pid}&tab=overview");

        case 'save_targets':
            if (!$costEditable) { flash('已进场 / 完工订单的成本已锁定，不能再修改', 'err');
                redirect("index.php?r=project&id={$pid}&tab=cost"); }
            foreach (COST_SUBJECTS as $s) {
                $v = fnum(post('t_' . $s, '0'));
                $pdo->prepare("INSERT INTO target_costs(project_id,subject,amount) VALUES(?,?,?)
                               ON CONFLICT(project_id,subject) DO UPDATE SET amount=excluded.amount")
                    ->execute([$pid, $s, $v]);
            }
            flash('目标成本已保存');
            redirect("index.php?r=project&id={$pid}&tab=cost");

        case 'add_progress':
            $pdo->prepare("INSERT INTO progress_reports(project_id,doc_no,period,report_date,output_value,image_pct,note) VALUES(?,?,?,?,?,?,?)")
                ->execute([$pid, next_no('CY', 'progress_reports'), post('period', date('Y-m')),
                           post('report_date') ?: today(), fnum(post('output_value')),
                           fnum(post('image_pct')), post('note', '')]);
            flash('产值单已登记');
            redirect("index.php?r=project&id={$pid}&tab=progress");

        case 'del_progress':
            q("DELETE FROM progress_reports WHERE id=? AND project_id=?", [(int)post('row_id'), $pid]);
            flash('产值记录已删除', 'warn');
            redirect("index.php?r=project&id={$pid}&tab=progress");

        case 'add_invoice':
            $pdo->prepare("INSERT INTO invoices(project_id,no,issue_date,amount,tax_rate,note) VALUES(?,?,?,?,?,?)")
                ->execute([$pid, post('no', ''), post('issue_date') ?: today(), fnum(post('amount')),
                           fnum(post('tax_rate', '9')), post('note', '')]);
            flash('开票已登记');
            redirect("index.php?r=project&id={$pid}&tab=money");

        case 'del_invoice':
            q("DELETE FROM invoices WHERE id=? AND project_id=?", [(int)post('row_id'), $pid]);
            flash('开票记录已删除', 'warn');
            redirect("index.php?r=project&id={$pid}&tab=money");

        case 'add_receipt':
            $pdo->prepare("INSERT INTO receipts(project_id,invoice_id,receive_date,amount,method,note) VALUES(?,?,?,?,?,?)")
                ->execute([$pid, post('invoice_id') ? (int)post('invoice_id') : null,
                           post('receive_date') ?: today(), fnum(post('amount')), post('method', ''), post('note', '')]);
            flash('回款已登记');
            redirect("index.php?r=project&id={$pid}&tab=money");

        case 'del_receipt':
            q("DELETE FROM receipts WHERE id=? AND project_id=?", [(int)post('row_id'), $pid]);
            flash('回款记录已删除', 'warn');
            redirect("index.php?r=project&id={$pid}&tab=money");

        case 'add_retention':
            $base = fnum(post('base'));
            $rate = fnum(post('rate', '5'));
            $amt  = fnum(post('amount')) ?: round($base * $rate / 100, 2);
            $pdo->prepare("INSERT INTO retentions(project_id,base,rate,amount,due_date,note) VALUES(?,?,?,?,?,?)")
                ->execute([$pid, $base, $rate, $amt, post('due_date') ?: null, post('note', '')]);
            flash('质保金已登记');
            redirect("index.php?r=project&id={$pid}&tab=money");

        case 'release_retention':
            $rid  = (int)post('row_id');
            $rel  = fnum(post('released_amount'));
            $pdo->prepare("UPDATE retentions SET released_amount=released_amount+?, released_date=? WHERE id=? AND project_id=?")
                ->execute([$rel, post('released_date') ?: today(), $rid, $pid]);
            flash('质保金释放已登记');
            redirect("index.php?r=project&id={$pid}&tab=money");

        case 'add_expense':
            if (!$costEditable) { flash('已进场 / 完工订单的成本已锁定，不能再登记费用', 'err');
                redirect("index.php?r=project&id={$pid}&tab=cost"); }
            $pdo->prepare("INSERT INTO expenses(project_id,subject,amount,happen_date,payee,note,doc_no) VALUES(?,?,?,?,?,?,?)")
                ->execute([$pid, post('subject', '其他直接费'), fnum(post('amount')),
                           post('happen_date') ?: today(), post('payee', ''), post('note', ''),
                           next_no('FY', 'expenses')]);
            flash('费用已登记，已归集到对应成本科目');
            redirect("index.php?r=project&id={$pid}&tab=cost");

        case 'del_expense':
            if (!$costEditable) { flash('已进场 / 完工订单的成本已锁定，不能删除费用', 'err');
                redirect("index.php?r=project&id={$pid}&tab=cost"); }
            q("DELETE FROM expenses WHERE id=? AND project_id=?", [(int)post('row_id'), $pid]);
            flash('费用记录已删除', 'warn');
            redirect("index.php?r=project&id={$pid}&tab=cost");

        // ---- 成本明细（材料费 / 劳务费） ----
        case 'cost_save':
            if (!$costEditable) { flash('已进场 / 完工订单的成本已锁定，不能再修改', 'err');
                redirect("index.php?r=project&id={$pid}&tab=cost"); }
            $prev = cost_current_ver($pid);
            // 先把提交的行收进数组，确认有内容后再生版本（避免空表单造出一堆版本）
            $rows = [];
            foreach ((array)($_POST['c_name'] ?? []) as $i => $name) {
                $name = trim((string)$name);
                if ($name === '') continue;
                $rows[] = [
                    'area'    => trim((string)($_POST['c_area'][$i] ?? '')),
                    'name'    => $name,
                    'spec'    => trim((string)($_POST['c_spec'][$i] ?? '')),
                    'unit'    => trim((string)($_POST['c_unit'][$i] ?? '')),
                    'qty'     => fnum($_POST['c_qty'][$i] ?? 0),
                    'labor'   => fnum($_POST['c_labor'][$i] ?? 0),
                    'mat'     => fnum($_POST['c_mat'][$i] ?? 0),
                    'source'  => trim((string)($_POST['c_source'][$i] ?? '')),
                    'lsource' => trim((string)($_POST['c_lsource'][$i] ?? '')),
                    'note'    => trim((string)($_POST['c_note'][$i] ?? '')),
                ];
            }
            // 登记成本时，带材料费的清单项自动建入物料主数据（同名同规格复用，不重复建档）
            $matNew = [];
            foreach ($rows as $r) {
                if ((float)$r['mat'] <= 0) continue;
                $m = material_ensure($r['name'], $r['spec'], $r['unit']);
                if ($m['new']) $matNew[] = $r['name'] . '（' . $m['code'] . '）';
            }
            // 每次保存都生成一个新版本，名称按保存时间自动生成；
            // 但内容与上一版完全一致时不必新增版本，免得版本列表被「点保存」刷满
            if ($prev) {
                $old = array_map(function ($it) {
                    return [trim((string)$it['area']), trim((string)$it['name']), trim((string)($it['spec'] ?? '')),
                            trim((string)$it['unit']), round((float)$it['qty'], 3),
                            round((float)$it['labor_price'], 2), round((float)$it['material_price'], 2),
                            trim((string)($it['source'] ?? '')), trim((string)($it['labor_source'] ?? '')),
                            trim((string)($it['note'] ?? ''))];
                }, cost_items_of((int)$prev['id']));
                $new = array_map(function ($r) {
                    return [$r['area'], $r['name'], $r['spec'], $r['unit'], round((float)$r['qty'], 3),
                            round((float)$r['labor'], 2), round((float)$r['mat'], 2),
                            $r['source'], $r['lsource'], $r['note']];
                }, $rows);
                if ($old === $new) {
                    flash('内容与 V' . $prev['ver'] . ' 完全一致，未生成新版本', 'warn');
                    redirect("index.php?r=project&id={$pid}&tab=cost&ver=" . (int)$prev['id']);
                }
            }
            $nv = cost_next_version($pid, (string)($_SESSION['name'] ?? ''),
                '编辑保存自动生成' . ($prev ? '（上一版 ' . cost_ver_name($prev) . '）' : ''), null);
            $vid = (int)$nv['id'];
            foreach ($rows as $i => $r) {
                $pdo->prepare("INSERT INTO cost_items(project_id,version_id,area,name,spec,unit,qty,labor_price,material_price,source,labor_source,note,sort)
                               VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$pid, $vid, $r['area'], $r['name'], $r['spec'], $r['unit'], $r['qty'],
                               $r['labor'], $r['mat'], $r['source'], $r['lsource'], $r['note'], $i * 10]);
            }
            flash('已保存为 V' . $nv['ver'] . '「' . $nv['title'] . '」（' . count($rows) . ' 行），上一版保留可切换/对比'
                . ($matNew ? '；' . count($matNew) . ' 项材料已自动建入物料主数据：' . implode('、', $matNew) : ''));
            redirect("index.php?r=project&id={$pid}&tab=cost&ver={$vid}");

        case 'cost_import':
            if (!$costEditable) { flash('已进场 / 完工订单的成本已锁定，不能导入', 'err');
                redirect("index.php?r=project&id={$pid}&tab=cost"); }
            $view = (int)post('ver', 0);
            $cur  = cost_current_ver($pid);
            if ($cur && $view && $view !== (int)$cur['id']) {
                flash('历史版本只读，请先「基于当前查看版本另存」再导入', 'err');
                redirect("index.php?r=project&id={$pid}&tab=cost&ver={$view}");
            }
            $f = $_FILES['csv'] ?? null;
            if (!$f || (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                flash('请选择要导入的 CSV 文件（Excel 里「另存为 CSV UTF-8」）', 'err');
                redirect("index.php?r=project&id={$pid}&tab=cost");
            }
            if ((int)$f['size'] > 2 * 1024 * 1024) {
                flash('文件超过 2MB，请拆分后再导入', 'err');
                redirect("index.php?r=project&id={$pid}&tab=cost");
            }
            $rows = cost_parse_csv((string)$f['tmp_name']);
            if (!$rows) {
                flash('没读到数据行：请确认第一行是表头（可用「下载空白模板」把表头复制过去），文件存成 CSV UTF-8', 'err');
                redirect("index.php?r=project&id={$pid}&tab=cost");
            }
            // 导入同样算一次修改：基于当前版本生成新版本，再覆盖/追加
            $nv  = cost_next_version($pid, (string)($_SESSION['name'] ?? ''),
                'CSV 导入自动生成' . ($cur ? '（上一版 ' . cost_ver_name($cur) . '）' : ''), $cur ? (int)$cur['id'] : null);
            $vid = (int)$nv['id'];
            $mode = post('mode') === 'append' ? 'append' : 'replace';
            if ($mode === 'replace') {
                $pdo->prepare("DELETE FROM cost_items WHERE version_id=?")->execute([$vid]);
            }
            $base = 0;
            if ($mode === 'append') {
                $base = (int)(one("SELECT IFNULL(MAX(sort),0) s FROM cost_items WHERE version_id=?", [$vid])['s']) + 10;
            }
            $n = 0; $skip = 0; $matNew = [];
            foreach ($rows as $r) {
                $name = trim((string)($r['name'] ?? ''));
                if ($name === '') { $skip++; continue; }
                if (fnum($r['material_price'] ?? 0) > 0) {
                    $m = material_ensure($name, trim((string)($r['spec'] ?? '')), trim((string)($r['unit'] ?? '')));
                    if ($m['new']) $matNew[] = $name . '（' . $m['code'] . '）';
                }
                $pdo->prepare("INSERT INTO cost_items(project_id,version_id,area,name,spec,unit,qty,labor_price,material_price,source,labor_source,note,sort)
                               VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$pid, $vid, trim((string)($r['area'] ?? '')), $name, trim((string)($r['spec'] ?? '')),
                               trim((string)($r['unit'] ?? '')),
                               fnum($r['qty'] ?? 0), fnum($r['labor_price'] ?? 0), fnum($r['material_price'] ?? 0),
                               trim((string)($r['source'] ?? '')), trim((string)($r['labor_source'] ?? '')),
                               trim((string)($r['note'] ?? '')), $base + $n * 10]);
                $n++;
            }
            if ($n === 0) {
                flash('导入失败：表里没有有效行（「材料」一列不能为空）', 'err');
            } else {
                flash('已导入 ' . $n . ' 行，自动存为 V' . $nv['ver'] . '「' . $nv['title'] . '」（'
                    . ($mode === 'append' ? '追加到上一版末尾' : '覆盖上一版明细')
                    . '）' . ($skip > 0 ? '，跳过 ' . $skip . ' 行空材料' : '')
                    . ($matNew ? '；' . count($matNew) . ' 项材料已自动建入物料主数据：' . implode('、', $matNew) : ''));
            }
            redirect("index.php?r=project&id={$pid}&tab=cost&ver={$vid}");

        case 'cost_newver':
            if ($proj['tag'] !== 'intent') { flash('只有意向订单可以保存多个成本版本', 'err');
                redirect("index.php?r=project&id={$pid}&tab=cost"); }
            if (!$costEditable) { flash('当前账号无修改权限', 'err');
                redirect("index.php?r=project&id={$pid}&tab=cost"); }
            $from = cost_current_ver($pid);
            $title = trim((string)post('title', ''));
            $max  = (int)(one("SELECT IFNULL(MAX(ver),0) v FROM cost_versions WHERE project_id=?", [$pid])['v']);
            $title = $title !== '' ? $title : date('Y-m-d H:i:s');
            $pdo->prepare("UPDATE cost_versions SET is_current=0 WHERE project_id=?")->execute([$pid]);
            $pdo->prepare("INSERT INTO cost_versions(project_id,ver,title,note,created_by,created_at,is_current)
                           VALUES(?,?,?,?,?,?,1)")
                ->execute([$pid, $max + 1, $title, post('note', ''), $_SESSION['name'] ?? '', now()]);
            $newId = (int)$pdo->lastInsertId();
            if ($from) {
                foreach (cost_items_of((int)$from['id']) as $it) {
                    $pdo->prepare("INSERT INTO cost_items(project_id,version_id,area,name,spec,unit,qty,labor_price,material_price,source,labor_source,note,sort)
                                   VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)")
                        ->execute([$pid, $newId, $it['area'], $it['name'], $it['spec'] ?? '', $it['unit'], $it['qty'],
                                   $it['labor_price'], $it['material_price'], $it['source'] ?? '',
                                   $it['labor_source'] ?? '', $it['note'], $it['sort']]);
                }
            }
            flash('已保存新版本「' . $title . '」，可在下方下拉切换查看');
            redirect("index.php?r=project&id={$pid}&tab=cost&ver={$newId}");
    }
}

// ---------------- 汇总 ----------------
$con   = project_contract($pid);
$cost  = project_cost($pid);
$mn    = project_money($pid);
$ret   = project_retention($pid);
$gross = $con - $cost['total'];
$margin = $con > 0 ? $gross / $con * 100 : 0;
$pmax  = one("SELECT image_pct FROM progress_reports WHERE project_id=? ORDER BY report_date DESC, id DESC LIMIT 1", [$pid]);
$imagePct = $pmax ? (float)$pmax['image_pct'] : 0;

$contracts = all("SELECT * FROM contracts WHERE project_id=? ORDER BY id", [$pid]);
$changes   = all("SELECT * FROM contract_changes WHERE project_id=? ORDER BY id", [$pid]);
$progress  = all("SELECT * FROM progress_reports WHERE project_id=? ORDER BY report_date, id", [$pid]);
$invoices  = all("SELECT * FROM invoices WHERE project_id=? ORDER BY issue_date, id", [$pid]);
$receipts  = all("SELECT * FROM receipts WHERE project_id=? ORDER BY receive_date, id", [$pid]);
$rets      = all("SELECT * FROM retentions WHERE project_id=? ORDER BY id", [$pid]);
$expenses  = all("SELECT * FROM expenses WHERE project_id=? ORDER BY happen_date DESC, id DESC", [$pid]);
$projects_wh = project_wh($pid);
$stockRows = all("SELECT s.*, m.code mcode, m.name mname, m.spec, m.unit
                  FROM stock s JOIN materials m ON m.id=s.material_id
                  WHERE s.wh_id=? AND s.qty>0 ORDER BY m.code", [$projects_wh]);
$stockValue = 0.0;
foreach ($stockRows as $s) $stockValue += (float)$s['amount'];
$docs = all("SELECT * FROM stock_docs WHERE project_id=? ORDER BY id DESC", [$pid]);
$logs = all("SELECT * FROM project_logs WHERE project_id=? ORDER BY id DESC LIMIT 50", [$pid]);

page_header($proj['name'], e($proj['code']) . ' · ' . e($proj['customer']) . ' · 项目经理 ' . e($proj['pm']), 'projects');
?>

<div class="hero">
  <div class="hero-left">
    <div class="hero-tag">
      <?php
      $tagIdx = project_tag_index((string)$proj['tag']);
      $tagNxt = tag_next((string)$proj['tag']);
      ?>
      <span class="tagflow" title="订单状态只能按顺序推进：意向 → 待进场 → 已进场 → 完工">
        <?php $i = 0; foreach (PROJECT_TAGS as $k => $v): ?>
          <span class="tf tf-<?= $i < $tagIdx ? 'past' : ($i === $tagIdx ? 'curr' : 'next') ?>"><?= e($v[0]) ?></span>
          <?php if ($i < count(PROJECT_TAGS) - 1): ?><span class="tf-arrow">→</span><?php endif; ?>
        <?php $i++; endforeach; ?>
      </span>
      <?php if ($canWrite && $tagNxt): ?>
      <form method="post" class="inline tagform" onsubmit="return confirm('把订单从「<?= e(tag_meta($proj['tag'])[0]) ?>」推进为「<?= e(tag_meta($tagNxt)[0]) ?>」？\n\n状态只能按顺序往前走，推进后不能退回。')">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="set_tag">
        <input type="hidden" name="tag" value="<?= $tagNxt ?>">
        <button class="tf-go" type="submit">推进为「<?= e(tag_meta($tagNxt)[0]) ?>」</button>
      </form>
      <?php elseif ($canWrite): ?>
        <span class="tf-lock">已完工，状态不再变更</span>
      <?php endif; ?>
    </div>
    <div class="hero-meta">
      <span>合同额 <b><?= $con > 0 ? money($con) : '未签订' ?></b></span>
      <span>已完产值 <b><?= money($mn['output']) ?></b></span>
      <span>实际成本 <b><?= money($cost['total']) ?></b></span>
      <span>预计毛利 <b class="<?= $gross < 0 ? 'neg' : 'pos' ?>"><?= $con > 0 ? money($gross) : '—' ?></b><?= $con > 0 && $cost['total'] > 0 ? '（' . round($margin, 1) . '%）' : '' ?></span>
      <span>已开票未收 <b><?= money($mn['receivable']) ?></b></span>
      <span>质保金在库 <b><?= money($ret['hold']) ?></b></span>
    </div>
  </div>
  <div class="hero-right">
    <div class="mini">形象进度 <?= round($imagePct, 1) ?>%</div>
    <div class="bar big"><span style="width:<?= min(100, $imagePct) ?>%"></span></div>
  </div>
</div>

<div class="tabs">
  <?php
  $tabs = [
      'overview' => '概况与合同',
      'cost'     => '成本',
      'progress' => '进度产值',
      'money'    => '回款与质保金',
      'stock'    => '库存与单据',
      'logs'     => '变更留痕',
  ];
  foreach ($tabs as $k => $v):
  ?>
    <a class="tab <?= $tab === $k ? 'on' : '' ?>" href="index.php?r=project&id=<?= $pid ?>&tab=<?= $k ?>"><?= e($v) ?></a>
  <?php endforeach; ?>
</div>

<?php if ($tab === 'overview'): ?>

<div class="grid2">
  <div class="card">
    <div class="card-head"><h2>项目基本信息</h2></div>
    <form method="post" class="form-grid">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="save_info">
      <label class="span2">项目名称 <input name="name" value="<?= e($proj['name']) ?>"></label>
      <label class="span2">客户单位 <input name="customer" value="<?= e($proj['customer']) ?>"></label>
      <label class="span2">项目地点 <input name="location" value="<?= e($proj['location']) ?>"></label>
      <label>项目经理 <input name="pm" value="<?= e($proj['pm']) ?>"></label>
      <label>计划开工 <input type="date" name="start_date" value="<?= e($proj['start_date']) ?>"></label>
      <label>计划完工 <input type="date" name="end_date" value="<?= e($proj['end_date']) ?>"></label>
      <label class="span4">备注 <input name="note" value="<?= e($proj['note']) ?>"></label>
      <div class="span4 form-foot"><button class="btn primary" type="submit">保存</button></div>
    </form>
  </div>

  <div class="card">
    <div class="card-head"><h2>合同台账</h2><a class="more" href="index.php?r=print&type=contract&id=<?= $pid ?>" target="_blank">打印合同台账 →</a></div>
    <table class="tbl">
      <thead><tr><th>合同号</th><th>签订日期</th><th class="num">金额</th><th class="num">税率</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($contracts as $c): ?>
        <tr><td class="mono"><?= e($c['no']) ?></td><td><?= e($c['sign_date']) ?></td>
          <td class="num"><?= money($c['amount']) ?></td><td class="num"><?= $c['tax_rate'] ?>%</td>
          <td class="num"><?php if ($canWrite): ?><form method="post" onsubmit="return confirm('删除这条合同记录？')">
            <?= csrf_field() ?><input type="hidden" name="act" value="del_contract"><input type="hidden" name="row_id" value="<?= $c['id'] ?>">
            <button class="link danger" type="submit">删除</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php if ($canWrite): ?>
    <form method="post" class="form-row">
      <?= csrf_field() ?><input type="hidden" name="act" value="add_contract">
      <input name="no" placeholder="合同号" class="w120">
      <input type="date" name="sign_date" class="w140">
      <input name="amount" placeholder="金额" class="num w110">
      <input name="tax_rate" value="9" class="num w60">
      <button class="btn" type="submit">登记合同</button>
    </form>
    <?php endif; ?>

    <div class="card-head sub"><h2>合同变更</h2><span class="hint">增补 / 减项</span></div>
    <table class="tbl">
      <thead><tr><th>变更单号</th><th>类型</th><th class="num">金额</th><th>日期</th><th>原因</th><th></th></tr></thead>
      <tbody>
      <?php if (!$changes): ?><tr><td colspan="6"><?php empty_state('暂无变更'); ?></td></tr><?php endif; ?>
      <?php foreach ($changes as $c): ?>
        <tr><td class="mono"><?= e($c['no']) ?></td>
          <td><span class="tag <?= $c['kind'] === 'add' ? 'green' : 'red' ?>"><?= $c['kind'] === 'add' ? '增补' : '减项' ?></span></td>
          <td class="num"><?= money($c['amount']) ?></td><td><?= e($c['sign_date']) ?></td><td class="tiny"><?= e($c['reason']) ?></td>
          <td class="num"><?php if ($canWrite): ?><form method="post" onsubmit="return confirm('删除这条变更？')">
            <?= csrf_field() ?><input type="hidden" name="act" value="del_change"><input type="hidden" name="row_id" value="<?= $c['id'] ?>">
            <button class="link danger" type="submit">删除</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php if ($canWrite): ?>
    <form method="post" class="form-row">
      <?= csrf_field() ?><input type="hidden" name="act" value="add_change">
      <input name="no" placeholder="变更单号" class="w120">
      <select name="kind" class="w90"><option value="add">增补</option><option value="cut">减项</option></select>
      <input name="amount" placeholder="金额" class="num w110">
      <input type="date" name="sign_date" class="w140">
      <input name="reason" placeholder="变更原因" class="grow">
      <button class="btn" type="submit">登记变更</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php elseif ($tab === 'cost'): ?>

<div class="card">
  <div class="card-head"><h2>成本五科目：目标 vs 实际</h2>
    <a class="more" href="index.php?r=print&type=cost&id=<?= $pid ?>" target="_blank">打印成本表 →</a></div>
  <table class="tbl">
    <thead><tr><th>成本科目</th><th class="num">目标成本</th><th class="num">实际成本</th><th class="num">差异</th><th class="num">差异（剩余/超支）</th><th>口径</th></tr></thead>
    <tbody>
    <?php
    $tSum = 0; $aSum = 0;
    foreach (COST_SUBJECTS as $s):
        $t = $cost['target'][$s] ?? 0;
        $a = $cost['actual'][$s] ?? 0;
        $d = $t - $a;
        $tSum += $t; $aSum += $a;
        $hasDetail = (int)$cost['detail']['rows'] > 0;
        $note = $s === '材料费'
            ? ($hasDetail ? '按成本明细汇总（材料合价）' : '领用出库自动归集，退料冲减')
            : ($s === '劳务与分包费'
                ? ($hasDetail ? '按成本明细汇总（施工合价）' : '费用支出登记归集')
                : '费用支出登记归集');
    ?>
      <tr>
        <td><?= e($s) ?></td>
        <td class="num"><?= money($t) ?></td>
        <td class="num"><?= money($a) ?></td>
        <td class="num <?= $d < 0 ? 'neg' : 'pos' ?>"><?= money($d) ?></td>
        <td class="num"><?= $t > 0 ? round($d / $t * 100, 1) : 0 ?>%</td>
        <td class="tiny"><?= $note ?></td>
      </tr>
    <?php endforeach; ?>
      <tr class="total">
        <td>合计</td><td class="num"><?= money($tSum) ?></td><td class="num"><?= money($aSum) ?></td>
        <td class="num <?= ($tSum - $aSum) < 0 ? 'neg' : 'pos' ?>"><?= money($tSum - $aSum) ?></td>
        <td class="num"><?= $tSum > 0 ? round(($tSum - $aSum) / $tSum * 100, 1) : 0 ?>%</td>
        <td class="tiny">毛利 <?= money($con - $aSum) ?>，毛利率 <?= $con > 0 ? round(($con - $aSum) / $con * 100, 1) : 0 ?>%</td>
      </tr>
    </tbody>
  </table>
</div>

<?php
    $verId  = (int)get('ver', 0);
    $det    = cost_detail($pid, $verId ?: null);
    $vers   = cost_versions($pid);
    $hist   = $det['ver'] && (int)$det['ver']['is_current'] !== 1;
    $editing = get('act') === 'cost_edit' && $costEditable;
    $grouped = [];
    foreach ($det['items'] as $it) {
        $key = trim((string)$it['area']) !== '' ? $it['area'] : '未分区';
        $grouped[$key][] = $it;
    }
?>

<div class="card">
  <div class="card-head">
    <h2>成本明细：材料费 / 劳务费</h2>
    <span class="hint">按楼栋（区域）逐行登记，施工合价→劳务费，材料合价→材料费</span>
    <div class="more" style="display:flex;gap:8px;align-items:center">
      <?php if ($vers): ?>
      <form method="get" class="inline">
        <input type="hidden" name="r" value="project">
        <input type="hidden" name="id" value="<?= $pid ?>">
        <input type="hidden" name="tab" value="cost">
        <select name="ver" onchange="this.form.submit()">
          <?php foreach ($vers as $v): ?>
            <option value="<?= $v['id'] ?>" <?= $det['ver'] && $det['ver']['id'] == $v['id'] ? 'selected' : '' ?>><?= e(cost_ver_name($v)) . ((int)$v['is_current'] === 1 ? ' · 当前' : ' · 历史') ?></option>
          <?php endforeach; ?>
        </select>
      </form>
      <?php endif; ?>
      <?php if ($costEditable && !$editing && !$hist): ?>
        <a class="btn small" href="index.php?r=project&id=<?= $pid ?>&tab=cost&act=cost_edit&ver=<?= $det['ver'] ? $det['ver']['id'] : 0 ?>">编辑本版</a>
      <?php endif; ?>
    </div>
  </div>

  <?php if (!$costEditable): ?>
    <div class="hint" style="margin-bottom:8px">当前项目标签为「<?= e(tag_meta($proj['tag'])[0]) ?>」，按规则成本已锁定，只可查看不可修改。</div>
  <?php elseif ($proj['tag'] === 'intent'): ?>
    <div class="hint" style="margin-bottom:8px">每次「保存成本明细」都会按保存时间自动生成一个新版本，上一版自动保留为历史（只读），可在下方「版本对比」看出改了什么。</div>
  <?php endif; ?>

  <?php if ($editing): ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="act" value="cost_save">
    <datalist id="srcList">
      <?php foreach (all("SELECT name FROM suppliers ORDER BY name") as $sp): ?>
        <option value="<?= e($sp['name']) ?>"></option>
      <?php endforeach; ?>
      <option value="甲方指定品牌"></option><option value="集采框架价"></option><option value="现场询价"></option>
    </datalist>
    <datalist id="labList">
      <option value="自有班组"></option><option value="长期劳务队"></option><option value="甲方指定劳务"></option>
      <?php foreach (array_unique(array_filter(array_map(fn($x) => trim((string)($x['labor_source'] ?? '')), $det['items']))) as $ls): ?>
        <option value="<?= e($ls) ?>"></option>
      <?php endforeach; ?>
    </datalist>
    <div class="tbl-wrap">
    <table class="tbl mini cost-tbl" id="costRows">
      <thead><tr><th style="width:100px">区域 / 楼栋</th><th style="width:150px">材料</th><th style="width:118px">参数</th><th style="width:46px">单位</th>
        <th class="num" style="width:54px">数量</th><th class="num" style="width:78px">施工单价</th>
        <th class="num" style="width:78px">施工合价</th><th class="num" style="width:78px">材料单价</th>
        <th class="num" style="width:78px">材料合价</th><th class="num" style="width:84px">合价</th>
        <th style="width:180px">报价来源（材料 / 劳务）</th><th>备注</th><th style="width:38px"></th></tr></thead>
      <tbody>
      <?php
      $rows = $det['items'];
      $n = max(count($rows) + 6, 10);
      for ($i = 0; $i < $n; $i++):
          $it = $rows[$i] ?? null;
      ?>
        <tr>
          <td><input name="c_area[]" value="<?= e($it['area'] ?? '') ?>" placeholder="如 教学楼"></td>
          <td><input name="c_name[]" value="<?= e($it['name'] ?? '') ?>" placeholder="材料 / 设备名称"></td>
          <td><input name="c_spec[]" value="<?= e($it['spec'] ?? '') ?>" placeholder="参数 / 型号" title="参数"></td>
          <td><input name="c_unit[]" value="<?= e($it['unit'] ?? '') ?>" placeholder="米"></td>
          <td class="num"><input name="c_qty[]" class="num" value="<?= $it ? qty($it['qty']) : '' ?>" oninput="costRow(this)"></td>
          <td class="num"><input name="c_labor[]" class="num" value="<?= $it ? money($it['labor_price']) : '' ?>" oninput="costRow(this)"></td>
          <td class="num calc-l"><?= $it ? money($it['qty'] * $it['labor_price']) : '' ?></td>
          <td class="num"><input name="c_mat[]" class="num" value="<?= $it ? money($it['material_price']) : '' ?>" oninput="costRow(this)"></td>
          <td class="num calc-m"><?= $it ? money($it['qty'] * $it['material_price']) : '' ?></td>
          <td class="num calc-t"><?= $it ? money($it['qty'] * ($it['labor_price'] + $it['material_price'])) : '' ?></td>
          <td>
            <input name="c_source[]" list="srcList" value="<?= e($it['source'] ?? '') ?>" placeholder="材料报价来源" title="材料报价来源">
            <input name="c_lsource[]" list="labList" value="<?= e($it['labor_source'] ?? '') ?>" placeholder="劳务报价来源" title="劳务报价来源" style="margin-top:5px">
          </td>
          <td><input name="c_note[]" value="<?= e($it['note'] ?? '') ?>" placeholder="备注"></td>
          <td><button type="button" class="link" onclick="delRow(this)">删除</button></td>
        </tr>
      <?php endfor; ?>
      </tbody>
    </table>
    </div>
    <div class="form-row">
      <button type="button" class="btn small" onclick="addRow('costRows')">＋ 加一行</button>
      <span class="tiny">合价＝数量×(施工单价+材料单价)，保存后自动汇总</span>
      <div style="margin-left:auto;display:flex;gap:8px">
        <a class="btn" href="index.php?r=project&id=<?= $pid ?>&tab=cost">取消</a>
        <button class="btn primary" type="submit">保存成本明细</button>
      </div>
    </div>
  </form>

  <?php elseif (!$det['items']): ?>
    <?php empty_state($costEditable
        ? '尚未登记成本明细。点右上「编辑本版」按楼栋逐行录入材料与施工单价。'
        : '该项目未登记成本明细，材料费仍按库存领用（出库 - 退料）自动汇总。'); ?>

  <?php else: ?>
  <div class="tbl-wrap">
  <table class="tbl cost-tbl">
    <thead><tr><th style="width:92px">区域 / 楼栋</th><th style="width:150px">材料</th><th style="width:106px">参数</th><th style="width:42px">单位</th>
      <th class="num" style="width:50px">数量</th><th class="num" style="width:72px">施工单价</th><th class="num" style="width:76px">施工合价</th>
      <th class="num" style="width:72px">材料单价</th><th class="num" style="width:76px">材料合价</th><th class="num" style="width:78px">合价</th>
      <th style="width:128px">材料报价来源</th><th style="width:104px">劳务报价来源</th><th>备注</th></tr></thead>
    <tbody>
    <?php
    $gtMat = 0; $gtLabor = 0;
    foreach ($grouped as $area => $items):
        $sMat = 0; $sLabor = 0; $first = true;
    ?>
      <?php foreach ($items as $it):
          $m = (float)$it['qty'] * (float)$it['material_price'];
          $l = (float)$it['qty'] * (float)$it['labor_price'];
          $sMat += $m; $sLabor += $l;
      ?>
        <tr>
          <td><?= $first ? '<b>' . e($area) . '</b>' : '' ?></td>
          <td><?= e($it['name']) ?></td>
          <td class="tiny"><?= e($it['spec'] ?? '') ?></td>
          <td><?= e($it['unit']) ?></td>
          <td class="num"><?= qty($it['qty']) ?></td>
          <td class="num"><?= money($it['labor_price']) ?></td>
          <td class="num"><?= money($l) ?></td>
          <td class="num"><?= money($it['material_price']) ?></td>
          <td class="num"><?= money($m) ?></td>
          <td class="num"><?= money($m + $l) ?></td>
          <td class="tiny"><?= e($it['source'] ?? '') ?></td>
          <td class="tiny"><?= e($it['labor_source'] ?? '') ?></td>
          <td class="tiny"><?= e($it['note']) ?></td>
        </tr>
      <?php $first = false; endforeach; ?>
      <tr class="total">
        <td colspan="7"><?= e($area) ?> 小计</td>
        <td class="num"><?= money($sMat) ?></td>
        <td class="num"><?= money($sMat + $sLabor) ?></td>
        <td></td><td></td><td></td>
        <td class="tiny">劳务 <?= money($sLabor) ?></td>
      </tr>
    <?php $gtMat += $sMat; $gtLabor += $sLabor; endforeach; ?>
      <tr class="total">
        <td colspan="5">合计（<?= count($grouped) ?> 个区域 / <?= (int)$det['rows'] ?> 行）</td>
        <td class="num"><?= money($gtLabor) ?></td>
        <td></td>
        <td class="num"><?= money($gtMat) ?></td>
        <td class="num"><?= money($gtLabor + $gtMat) ?></td>
        <td></td><td></td><td></td>
        <td class="tiny">材料 <?= money($gtMat) ?> + 劳务 <?= money($gtLabor) ?></td>
      </tr>
    </tbody>
  </table>
  </div>
  <?php if ($hist): ?><div class="hint" style="margin-top:8px">正在查看历史版本「<?= e($det['ver']['title'] ?: ('V' . $det['ver']['ver'])) ?>」，只读；如需在其基础上修改，用下方「另存为新版本」。</div><?php endif; ?>
  <?php endif; ?>

  <?php if (!$editing): ?>
  <div class="cost-io">
    <span class="tiny">模板导入 / 导出：</span>
    <a class="btn small" href="index.php?r=project&id=<?= $pid ?>&tab=cost&act=cost_export&tpl=1">下载空白模板（CSV）</a>
    <a class="btn small" href="index.php?r=project&id=<?= $pid ?>&tab=cost&act=cost_export&ver=<?= $det['ver'] ? (int)$det['ver']['id'] : 0 ?>">导出当前明细</a>
    <?php if ($costEditable && !$hist): ?>
    <form method="post" enctype="multipart/form-data" class="inline" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
      <?= csrf_field() ?><input type="hidden" name="act" value="cost_import">
      <input type="hidden" name="ver" value="<?= $det['ver'] ? (int)$det['ver']['id'] : 0 ?>">
      <input type="file" name="csv" accept=".csv,text/csv" style="font-size:12px">
      <select name="mode">
        <option value="replace">覆盖当前版本</option>
        <option value="append">追加到末尾</option>
      </select>
      <button class="btn small primary" type="submit">导入 CSV</button>
    </form>
    <?php else: ?>
      <span class="tiny">导入只对意向 / 待进场订单的当前版本开放；历史版本请先另存</span>
    <?php endif; ?>
  </div>
  <div class="tiny" style="margin-top:6px">
    模板列：区域/楼栋、材料、参数、单位、数量、施工单价、材料单价、材料报价来源、劳务报价来源、备注。合价由系统算，不用填。
    用 Excel 打开模板 → 填好 → 另存为「CSV UTF-8（逗号分隔）」再上传。
  </div>
  <?php endif; ?>

  <?php if ($costEditable && $proj['tag'] === 'intent' && !$editing): ?>
  <form method="post" class="form-row" style="margin-top:10px;border-top:1px dashed var(--line);padding-top:10px">
    <?= csrf_field() ?><input type="hidden" name="act" value="cost_newver">
    <span class="tiny">另存为新版本：</span>
    <input name="title" placeholder="名称留空则按时间命名" class="w200">
    <input name="note" placeholder="版本说明（可选）" class="grow">
    <button class="btn" type="submit">基于当前查看版本另存</button>
  </form>
  <?php endif; ?>
</div>

<?php if (count($vers) >= 2):
    $da = (int)get('a', 0); $db = (int)get('b', 0);
    if (!$da || !$db) { $da = (int)$vers[1]['id']; $db = (int)$vers[0]['id']; }
    $cmp = get('diff') === '1' ? cost_diff($pid, $da, $db) : null;
    $onlyChg = get('only') === '1';
?>
<div class="card" id="costdiff">
  <div class="card-head"><h2>版本对比</h2>
    <span class="hint">选旧版和新版，逐行看数量、单价、合价怎么变的</span></div>
  <form method="get" class="form-row" style="align-items:center;gap:8px">
    <input type="hidden" name="r" value="project"><input type="hidden" name="id" value="<?= $pid ?>">
    <input type="hidden" name="tab" value="cost"><input type="hidden" name="diff" value="1">
    <span class="tiny">旧版</span>
    <select name="a" class="w220">
      <?php foreach ($vers as $v): ?>
        <option value="<?= $v['id'] ?>" <?= $da == $v['id'] ? 'selected' : '' ?>><?= e(cost_ver_name($v)) ?></option>
      <?php endforeach; ?>
    </select>
    <span class="tiny">→ 新版</span>
    <select name="b" class="w220">
      <?php foreach ($vers as $v): ?>
        <option value="<?= $v['id'] ?>" <?= $db == $v['id'] ? 'selected' : '' ?>><?= e(cost_ver_name($v)) ?></option>
      <?php endforeach; ?>
    </select>
    <label class="tiny" style="display:flex;align-items:center;gap:4px"><input type="checkbox" name="only" value="1" <?= $onlyChg ? 'checked' : '' ?>> 只看有变化的行</label>
    <button class="btn small primary" type="submit">对比</button>
  </form>

  <?php if ($cmp && (int)$cmp['old']['id'] === (int)$cmp['new']['id']): ?>
    <div class="hint">旧版和新版选成了同一版，换个版本再看。</div>
  <?php elseif ($cmp): ?>
    <div class="df-sum">
      <span>材料费 <b><?= money($cmp['a']['mat']) ?></b> → <b><?= money($cmp['b']['mat']) ?></b>
        <em class="<?= $cmp['dmat'] > 0 ? 'df-up' : ($cmp['dmat'] < 0 ? 'df-down' : '') ?>"><?= $cmp['dmat'] > 0 ? '+' : '' ?><?= money($cmp['dmat']) ?></em></span>
      <span>劳务费 <b><?= money($cmp['a']['labor']) ?></b> → <b><?= money($cmp['b']['labor']) ?></b>
        <em class="<?= $cmp['dlabor'] > 0 ? 'df-up' : ($cmp['dlabor'] < 0 ? 'df-down' : '') ?>"><?= $cmp['dlabor'] > 0 ? '+' : '' ?><?= money($cmp['dlabor']) ?></em></span>
      <span>合计 <b><?= money($cmp['a']['total']) ?></b> → <b><?= money($cmp['b']['total']) ?></b>
        <em class="<?= $cmp['dtotal'] > 0 ? 'df-up' : ($cmp['dtotal'] < 0 ? 'df-down' : '') ?>"><?= $cmp['dtotal'] > 0 ? '+' : '' ?><?= money($cmp['dtotal']) ?></em></span>
      <span class="tiny">新增 <?= $cmp['cnt']['new'] ?> 行 · 调整 <?= $cmp['cnt']['chg'] ?> 行 · 删除 <?= $cmp['cnt']['del'] ?> 行 · 未变 <?= $cmp['cnt']['same'] ?> 行</span>
    </div>
    <div class="tbl-wrap">
    <table class="tbl mini df-tbl">
      <thead><tr><th style="width:96px">区域 / 楼栋</th><th>材料 / 参数</th><th style="width:40px">单位</th>
        <th class="num" style="width:96px">数量</th><th class="num" style="width:112px">施工单价</th>
        <th class="num" style="width:112px">材料单价</th><th class="num" style="width:118px">合价</th>
        <th class="num" style="width:96px">差额</th><th style="width:56px">状态</th></tr></thead>
      <tbody>
      <?php
      $shown = 0;
      foreach ($cmp['groups'] as $area => $rows):
          $visible = array_values(array_filter($rows, fn($r) => !$onlyChg || $r['status'] !== 'same'));
          if (!$visible) continue;
          $shown++;
          $sDelta = 0; $first = true;
      ?>
        <?php foreach ($visible as $r):
            $sDelta += $r['delta'];
            $badge = ['new' => ['新增', 'df-new'], 'del' => ['删除', 'df-del'],
                      'chg' => ['调整', 'df-chg'], 'same' => ['未变', 'df-same']][$r['status']];
        ?>
          <tr class="<?= $r['status'] === 'del' ? 'df-row-del' : '' ?>">
            <td><?= $first ? '<b>' . e($area) . '</b>' : '' ?></td>
            <td><span class="df-name"><?= e($r['name']) ?></span><?php if (trim((string)$r['spec']) !== ''): ?><span class="tiny df-spec"><?= e($r['spec']) ?></span><?php endif; ?></td>
            <td class="tiny"><?= e($r['unit']) ?></td>
            <td class="num"><?= $r['oqty'] === null ? '—' : qty($r['oqty']) ?> → <b><?= $r['nqty'] === null ? '—' : qty($r['nqty']) ?></b></td>
            <td class="num"><?= $r['olabor'] === null ? '—' : money($r['olabor']) ?> → <b><?= $r['nlabor'] === null ? '—' : money($r['nlabor']) ?></b></td>
            <td class="num"><?= $r['omat'] === null ? '—' : money($r['omat']) ?> → <b><?= $r['nmat'] === null ? '—' : money($r['nmat']) ?></b></td>
            <td class="num"><?= money($r['osum']) ?> → <b><?= money($r['nsum']) ?></b></td>
            <td class="num <?= $r['delta'] > 0 ? 'df-up' : ($r['delta'] < 0 ? 'df-down' : '') ?>"><?= $r['delta'] > 0 ? '+' : '' ?><?= money($r['delta']) ?></td>
            <td><span class="df-badge <?= $badge[1] ?>"><?= $badge[0] ?></span></td>
          </tr>
        <?php $first = false; endforeach; ?>
        <tr class="total">
          <td colspan="7"><?= e($area) ?> 小计差额</td>
          <td class="num <?= $sDelta > 0 ? 'df-up' : ($sDelta < 0 ? 'df-down' : '') ?>"><?= $sDelta > 0 ? '+' : '' ?><?= money($sDelta) ?></td><td></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$shown): ?>
        <tr><td colspan="9"><?php empty_state('两个版本完全一致，没有变化'); ?></td></tr>
      <?php else: ?>
        <tr class="total">
          <td colspan="7">合计差额（材料 <?= $cmp['dmat'] > 0 ? '+' : '' ?><?= money($cmp['dmat']) ?> / 劳务 <?= $cmp['dlabor'] > 0 ? '+' : '' ?><?= money($cmp['dlabor']) ?>）</td>
          <td class="num <?= $cmp['dtotal'] > 0 ? 'df-up' : ($cmp['dtotal'] < 0 ? 'df-down' : '') ?>"><?= $cmp['dtotal'] > 0 ? '+' : '' ?><?= money($cmp['dtotal']) ?></td><td></td>
        </tr>
      <?php endif; ?>
      </tbody>
    </table>
    </div>
    <div class="tiny" style="margin-top:6px">「差额」＝新版合价 − 旧版合价；红色为增、绿色为减。行按「区域＋材料＋参数」配对，改名或改参数会被算成一行删除＋一行新增。</div>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="grid2">
  <div class="card">
    <div class="card-head"><h2>设定目标成本</h2>
      <span class="hint"><?= $costEditable ? '开工前一次定死，后续只做对比' : '已锁定' ?></span></div>
    <?php if ($costEditable): ?>
    <form method="post" class="form-grid">
      <?= csrf_field() ?><input type="hidden" name="act" value="save_targets">
      <?php foreach (COST_SUBJECTS as $s): ?>
        <label><?= e($s) ?> <input name="t_<?= e($s) ?>" class="num" value="<?= money($cost['target'][$s] ?? 0) ?>"></label>
      <?php endforeach; ?>
      <div class="span2 form-foot"><button class="btn primary" type="submit">保存目标成本</button></div>
    </form>
    <?php else: ?>
    <table class="tbl">
      <thead><tr><th>成本科目</th><th class="num">目标成本</th></tr></thead>
      <tbody>
      <?php foreach (COST_SUBJECTS as $s): ?>
        <tr><td><?= e($s) ?></td><td class="num"><?= money($cost['target'][$s] ?? 0) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <div class="hint" style="margin-top:8px">已进场 / 完工订单只读，如需调整请在开工前定稿。</div>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-head"><h2>费用支出登记</h2><span class="hint">机械、其他直接费、项目管理费</span></div>
    <?php if (!$costEditable): ?>
      <div class="hint" style="margin-bottom:8px">当前为「<?= e(tag_meta($proj['tag'])[0]) ?>」，成本已锁定，仅可查看。</div>
    <?php elseif ((int)$cost['detail']['rows'] > 0): ?>
      <div class="hint" style="margin-bottom:8px">劳务费已按成本明细汇总，这里不再登记「劳务与分包费」，避免重复计入。</div>
    <?php endif; ?>
    <table class="tbl">
      <thead><tr><th>日期</th><th>科目</th><th>收款方</th><th class="num">金额</th><th>说明</th><th></th></tr></thead>
      <tbody>
      <?php if (!$expenses): ?><tr><td colspan="6"><?php empty_state('还没有费用记录'); ?></td></tr><?php endif; ?>
      <?php foreach ($expenses as $x): ?>
        <tr><td><?= e($x['happen_date']) ?></td><td><?= e($x['subject']) ?></td>
          <td class="tiny"><?= e($x['payee']) ?></td><td class="num"><?= money($x['amount']) ?></td>
          <td class="tiny"><?= e($x['note']) ?></td>
          <td class="num"><?php if ($costEditable): ?><form method="post" onsubmit="return confirm('删除这笔费用？')">
            <?= csrf_field() ?><input type="hidden" name="act" value="del_expense"><input type="hidden" name="row_id" value="<?= $x['id'] ?>">
            <button class="link danger" type="submit">删除</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php if ($costEditable): ?>
    <form method="post" class="form-row">
      <?= csrf_field() ?><input type="hidden" name="act" value="add_expense">
      <select name="subject" class="w150">
        <?php
        $hasDetail = (int)$cost['detail']['rows'] > 0;
        foreach (array_slice(COST_SUBJECTS, 1) as $s) {
            if ($hasDetail && $s === '劳务与分包费') continue;  // 已含在成本明细里
            echo '<option>' . e($s) . '</option>';
        }
        ?>
      </select>
      <input name="amount" placeholder="金额" class="num w100">
      <input type="date" name="happen_date" class="w140">
      <input name="payee" placeholder="收款方" class="w140">
      <input name="note" placeholder="说明" class="grow">
      <button class="btn" type="submit">登记</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php elseif ($tab === 'progress'): ?>

<div class="card">
  <div class="card-head"><h2>进度与产值</h2><span class="hint">累计产值 <?= money($mn['output']) ?> / 合同额 <?= money($con) ?></span></div>
  <table class="tbl">
    <thead><tr><th>单号</th><th>期间</th><th>上报日期</th><th class="num">本期产值</th><th class="num">形象进度</th><th>说明</th><th></th></tr></thead>
    <tbody>
    <?php if (!$progress): ?><tr><td colspan="7"><?php empty_state('还没有产值单'); ?></td></tr><?php endif; ?>
    <?php $cum = 0; foreach ($progress as $g): $cum += (float)$g['output_value']; ?>
      <tr><td class="mono"><?= e($g['doc_no']) ?></td><td><?= e($g['period']) ?></td><td><?= e($g['report_date']) ?></td>
        <td class="num"><?= money($g['output_value']) ?></td><td class="num"><?= $g['image_pct'] ?>%</td>
        <td class="tiny"><?= e($g['note']) ?></td>
        <td class="num nowrap">
          <a class="link" href="index.php?r=print&type=progress&id=<?= $g['id'] ?>" target="_blank">打印</a>
          <?php if ($canWrite): ?>
          <form method="post" class="inline" onsubmit="return confirm('删除这张产值单？')">
            <?= csrf_field() ?><input type="hidden" name="act" value="del_progress"><input type="hidden" name="row_id" value="<?= $g['id'] ?>">
            <button class="link danger" type="submit">删除</button></form>
          <?php endif; ?>
        </td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php if ($canWrite): ?>
<div class="card">
  <div class="card-head"><h2>登记产值单</h2><span class="hint">本期产值 × 形象进度，作为开票与结算依据</span></div>
  <form method="post" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="act" value="add_progress">
    <input name="period" placeholder="期间 2026-12" value="<?= date('Y-m') ?>" class="w120">
    <input type="date" name="report_date" value="<?= today() ?>" class="w140">
    <input name="output_value" placeholder="本期产值" class="num w120">
    <input name="image_pct" placeholder="形象进度%" class="num w100">
    <input name="note" placeholder="形象进度说明" class="grow">
    <button class="btn primary" type="submit">登记</button>
  </form>
</div>
<?php endif; ?>

<?php elseif ($tab === 'money'): ?>

<div class="grid2">
  <div class="card">
    <div class="card-head"><h2>回款口径</h2><a class="more" href="index.php?r=print&type=statement&id=<?= $pid ?>" target="_blank">打印对账单 →</a></div>
    <table class="tbl">
      <tbody>
        <tr><td>合同额（含变更）</td><td class="num"><?= money($con) ?></td></tr>
        <tr><td>累计产值</td><td class="num"><?= money($mn['output']) ?></td></tr>
        <tr><td>已开票</td><td class="num"><?= money($mn['invoiced']) ?></td></tr>
        <tr><td>已到账</td><td class="num"><?= money($mn['received']) ?></td></tr>
        <tr class="total"><td>已开票未收款（应收）</td><td class="num <?= $mn['receivable'] > 0 ? 'neg' : 'pos' ?>"><?= money($mn['receivable']) ?></td></tr>
        <tr><td>已完未开票</td><td class="num"><?= money($mn['to_invoice']) ?></td></tr>
        <tr><td>质保金在库</td><td class="num"><?= money($ret['hold']) ?></td></tr>
      </tbody>
    </table>
  </div>

  <div class="card">
    <div class="card-head"><h2>开票记录</h2></div>
    <table class="tbl">
      <thead><tr><th>发票号</th><th>开票日期</th><th class="num">金额</th><th class="num">税率</th><th></th></tr></thead>
      <tbody>
      <?php if (!$invoices): ?><tr><td colspan="5"><?php empty_state('暂无开票'); ?></td></tr><?php endif; ?>
      <?php foreach ($invoices as $i): ?>
        <tr><td class="mono"><?= e($i['no']) ?></td><td><?= e($i['issue_date']) ?></td>
          <td class="num"><?= money($i['amount']) ?></td><td class="num"><?= $i['tax_rate'] ?>%</td>
          <td class="num"><?php if ($canWrite): ?><form method="post" onsubmit="return confirm('删除这张发票记录？')">
            <?= csrf_field() ?><input type="hidden" name="act" value="del_invoice"><input type="hidden" name="row_id" value="<?= $i['id'] ?>">
            <button class="link danger" type="submit">删除</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php if ($canWrite && can('money', 'w')): ?>
    <form method="post" class="form-row">
      <?= csrf_field() ?><input type="hidden" name="act" value="add_invoice">
      <input name="no" placeholder="发票号" class="w130">
      <input type="date" name="issue_date" value="<?= today() ?>" class="w140">
      <input name="amount" placeholder="金额" class="num w110">
      <input name="tax_rate" value="9" class="num w60">
      <button class="btn" type="submit">登记开票</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<div class="grid2">
  <div class="card">
    <div class="card-head"><h2>收款记录</h2></div>
    <table class="tbl">
      <thead><tr><th>到账日期</th><th>方式</th><th class="num">金额</th><th>备注</th><th></th></tr></thead>
      <tbody>
      <?php if (!$receipts): ?><tr><td colspan="5"><?php empty_state('暂无收款'); ?></td></tr><?php endif; ?>
      <?php foreach ($receipts as $r): ?>
        <tr><td><?= e($r['receive_date']) ?></td><td><?= e($r['method']) ?></td>
          <td class="num"><?= money($r['amount']) ?></td><td class="tiny"><?= e($r['note']) ?></td>
          <td class="num"><?php if ($canWrite && can('money', 'w')): ?><form method="post" onsubmit="return confirm('删除这笔回款？')">
            <?= csrf_field() ?><input type="hidden" name="act" value="del_receipt"><input type="hidden" name="row_id" value="<?= $r['id'] ?>">
            <button class="link danger" type="submit">删除</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php if ($canWrite && can('money', 'w')): ?>
    <form method="post" class="form-row">
      <?= csrf_field() ?><input type="hidden" name="act" value="add_receipt">
      <input type="date" name="receive_date" value="<?= today() ?>" class="w140">
      <input name="amount" placeholder="到账金额" class="num w110">
      <input name="method" placeholder="方式" value="银行转账" class="w100">
      <input name="note" placeholder="备注" class="grow">
      <button class="btn" type="submit">登记回款</button>
    </form>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-head"><h2>质保金台账</h2><a class="more" href="index.php?r=print&type=retention&id=<?= $pid ?>" target="_blank">打印 →</a></div>
    <table class="tbl">
      <thead><tr><th>基数</th><th class="num">比例</th><th class="num">金额</th><th class="num">已释放</th><th>到期日</th><th></th></tr></thead>
      <tbody>
      <?php if (!$rets): ?><tr><td colspan="6"><?php empty_state('暂无质保金'); ?></td></tr><?php endif; ?>
      <?php foreach ($rets as $r): ?>
        <tr><td class="num"><?= money($r['base']) ?></td><td class="num"><?= $r['rate'] ?>%</td>
          <td class="num"><?= money($r['amount']) ?></td><td class="num"><?= money($r['released_amount']) ?></td>
          <td><?= e($r['due_date']) ?></td>
          <td class="num"><?php if ($canWrite && can('money','w')): ?>
            <form method="post" class="inline">
              <?= csrf_field() ?><input type="hidden" name="act" value="release_retention">
              <input type="hidden" name="row_id" value="<?= $r['id'] ?>">
              <input type="hidden" name="released_amount" value="<?= (float)$r['amount'] - (float)$r['released_amount'] ?>">
              <button class="link" type="submit" onclick="return confirm('确认全部释放这笔质保金？')">释放</button>
            </form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php if ($canWrite && can('money','w')): ?>
    <form method="post" class="form-row">
      <?= csrf_field() ?><input type="hidden" name="act" value="add_retention">
      <input name="base" placeholder="结算基数" class="num w110" value="<?= money($con) ?>">
      <input name="rate" value="5" class="num w60">
      <input name="amount" placeholder="金额(可留空自动算)" class="num w140">
      <input type="date" name="due_date" class="w140">
      <button class="btn" type="submit">登记质保金</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php elseif ($tab === 'stock'): ?>

<div class="card">
  <div class="card-head"><h2>项目库库存</h2>
    <span class="hint"><?= $projects_wh ? e(wh_name($projects_wh)) . ' · 库存金额 ' . money($stockValue) : '意向订单暂不开通项目库，推进为待进场 / 已进场后自动开通' ?></span>
    <a class="more" href="index.php?r=stock&act=new&project_id=<?= $pid ?>" target="_blank" <?= $projects_wh ? '' : 'style="display:none"' ?>>新建项目单据 →</a></div>
  <table class="tbl">
    <thead><tr><th>物料编码</th><th>名称规格</th><th>单位</th><th class="num">数量</th><th class="num">金额</th><th class="num">均价</th></tr></thead>
    <tbody>
    <?php if (!$stockRows): ?><tr><td colspan="6"><?php empty_state($projects_wh ? '项目库暂无库存，先从本级库调拨' : '暂未开通项目库'); ?></td></tr><?php endif; ?>
    <?php foreach ($stockRows as $s): ?>
      <tr><td class="mono"><?= e($s['mcode']) ?></td>
        <td><?= e($s['mname']) ?><span class="tiny"> <?= e($s['spec']) ?></span></td>
        <td><?= e($s['unit']) ?></td>
        <td class="num"><?= qty($s['qty']) ?></td>
        <td class="num"><?= money($s['amount']) ?></td>
        <td class="num"><?= money((float)$s['qty'] > 0 ? (float)$s['amount'] / (float)$s['qty'] : 0) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="card">
  <div class="card-head"><h2>本项目单据</h2>
    <div class="quick">
      <?php if ($projects_wh): ?>
      <a class="btn" href="index.php?r=stock&act=new&type=transfer&project_id=<?= $pid ?>">调拨到项目库</a>
      <a class="btn" href="index.php?r=stock&act=new&type=out&project_id=<?= $pid ?>">领用出库</a>
      <a class="btn" href="index.php?r=stock&act=new&type=in_self&project_id=<?= $pid ?>">现场自采入库</a>
      <a class="btn" href="index.php?r=stock&act=new&type=return&project_id=<?= $pid ?>">退料/完工回退</a>
      <?php else: ?>
      <span class="hint">暂无可用入口，推进为待进场 / 已进场后开放调拨、领用与退料。</span>
      <?php endif; ?>
    </div>
  </div>
  <table class="tbl">
    <thead><tr><th>单号</th><th>类型</th><th>日期</th><th class="num">金额</th><th>过账人</th><th>状态</th><th></th></tr></thead>
    <tbody>
    <?php if (!$docs): ?><tr><td colspan="7"><?php empty_state('本项目还没有库存单据'); ?></td></tr><?php endif; ?>
    <?php foreach ($docs as $d): ?>
      <tr><td class="mono"><?= e($d['no']) ?></td><td><?= e(doc_title($d['type'])) ?></td>
        <td><?= e($d['doc_date']) ?></td><td class="num"><?= money(doc_total((int)$d['id'])) ?></td>
        <td class="tiny"><?= e($d['operator']) ?></td>
        <td><span class="tag <?= $d['status'] === 'posted' ? 'green' : 'gray' ?>"><?= $d['status'] === 'posted' ? '已过账' : '草稿' ?></span></td>
        <td class="num nowrap">
          <a class="link" href="index.php?r=stock&act=view&id=<?= $d['id'] ?>">查看</a>
          <a class="link" href="index.php?r=print&type=doc&id=<?= $d['id'] ?>" target="_blank">打印</a>
        </td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php else: ?>

<div class="card">
  <div class="card-head"><h2>项目变更留痕</h2><span class="hint">新建、标签流转、关键调整都有记录</span></div>
  <table class="tbl">
    <thead><tr><th>时间</th><th>动作</th><th>内容</th><th>操作人</th></tr></thead>
    <tbody>
    <?php if (!$logs): ?><tr><td colspan="4"><?php empty_state('暂无日志'); ?></td></tr><?php endif; ?>
    <?php foreach ($logs as $l): ?>
      <tr><td class="tiny"><?= e($l['created_at']) ?></td><td><?= e($l['action']) ?></td>
        <td><?= e($l['detail']) ?></td><td class="tiny"><?= e($l['user']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php endif; ?>

<?php page_footer(); ?>

