<?php
// 库存单据：类型定义、过账

const DOC_TYPES = [
    'in'       => ['采购入库单',      '供应商 → 公司本级库', 'RK'],
    'in_direct'=> ['直发项目入库单',  '供应商 → 项目库（直发）', 'ZF'],
    'in_self'  => ['现场自采入库单',  '项目部自采 → 项目库', 'ZC'],
    'out'      => ['领用出库单',      '项目库 → 工程成本', 'CK'],
    'transfer' => ['项目调拨单',      '本级库 ⇄ 项目库', 'DB'],
    'return'   => ['退料/完工回退单', '项目库 → 公司本级库', 'TL'],
    'adjust'   => ['盘点调整单',      '盘盈 / 盘亏', 'PD'],
];

function doc_meta(string $type): array
{
    return DOC_TYPES[$type] ?? ['未知单据', '', 'UN'];
}

function doc_title(string $type): string
{
    return doc_meta($type)[0];
}

function doc_code(string $type): string
{
    return doc_meta($type)[2];
}

/**
 * 各类单据可选的项目阶段。null = 不限制。
 * 入库（采购/直发/自采）、出库：待进场 + 已进场；调拨：再加完工（完工余料回本级库）；
 * 退料、盘点不限制。
 */
function doc_project_tags(string $type): ?array
{
    return match ($type) {
        'in', 'in_direct', 'in_self', 'out' => ['pending', 'onsite'],
        'transfer'                            => ['pending', 'onsite', 'done'],
        default                               => null,
    };
}

/** 项目阶段文字，如「待进场订单 / 已进场订单」 */
function doc_project_tags_text(string $type): string
{
    $tags = doc_project_tags($type);
    if ($tags === null) return '';
    $names = array_map(fn($t) => tag_meta($t)[0], $tags);
    return implode(' / ', $names);
}

/** 校验单据挂的项目阶段是否合法 */
function doc_project_ok(string $type, int $pid): bool
{
    $tags = doc_project_tags($type);
    if ($tags === null) return true;
    if (!$pid) return true; // 未选项目时由 doc_route/过账去拦
    $p = one("SELECT tag FROM projects WHERE id=?", [$pid]);
    return $p && in_array($p['tag'], $tags, true);
}

function doc_lines(int $docId): array
{
    return all("SELECT l.*, m.code mcode, m.name mname, m.spec, m.unit
                FROM stock_lines l JOIN materials m ON m.id=l.material_id
                WHERE l.doc_id=? ORDER BY l.id", [$docId]);
}

function doc_total(int $docId): float
{
    $r = one("SELECT IFNULL(SUM(amount),0) v FROM stock_lines WHERE doc_id=?", [$docId]);
    return (float)$r['v'];
}

/** 调整某仓某料的余额 */
function stock_delta(int $whId, int $matId, float $dq, float $da): void
{
    $b = stock_balance($whId, $matId);
    $q = $b['qty'] + $dq;
    $a = $b['amount'] + $da;
    if ($q < 0.0001) { $q = 0; $a = 0; }
    db()->prepare("INSERT INTO stock(wh_id, material_id, qty, amount) VALUES(?,?,?,?)
                   ON CONFLICT(wh_id, material_id) DO UPDATE SET qty=excluded.qty, amount=excluded.amount")
        ->execute([$whId, $matId, round($q, 3), round($a, 2)]);
}

/**
 * 单据过账。成功后单据状态为 posted，同时更新库存与采购价历史。
 * @return array{0:bool,1:string}
 */
function stock_post(int $docId): array
{
    $doc = one("SELECT * FROM stock_docs WHERE id=?", [$docId]);
    if (!$doc) return [false, '单据不存在'];
    if ($doc['status'] !== 'draft') return [false, '该单据已过账，不能重复过账'];

    $lines = doc_lines($docId);
    if (!$lines) return [false, '单据没有明细行'];

    $type  = $doc['type'];
    $date  = $doc['doc_date'] ?: today();
    $proj  = (int)($doc['project_id'] ?? 0);
    $from  = (int)($doc['from_wh'] ?? 0);
    $to    = (int)($doc['to_wh'] ?? 0);
    $hq    = hq_wh();

    // 意向订单不建项目库：需要项目库的单据在开通前一律拦下
    if ($proj && in_array($type, ['in_direct', 'in_self', 'out', 'transfer', 'return'], true) && !project_wh($proj)) {
        return [false, '该项目处于「意向订单」，尚未开通项目库；推进为「待进场 / 已进场」后再办理出入库'];
    }

    // 类型与仓库的合法组合
    switch ($type) {
        case 'in':
            if (!$to) $to = $hq;
            if ($to !== $hq) return [false, '采购入库只能进公司本级库；直发工地请用“直发项目入库单”'];
            break;
        case 'in_direct':
            if (!$proj) return [false, '直发入库必须指定项目'];
            if (!$to) $to = project_wh($proj);
            if ($to === $hq) return [false, '直发入库应进项目库'];
            break;
        case 'in_self':
            if (!$proj) return [false, '现场自采必须指定项目'];
            if (!$to) $to = project_wh($proj);
            if ($to === $hq) return [false, '现场自采应进项目库'];
            break;
        case 'out':
            if (!$proj) return [false, '领用出库必须指定项目'];
            if (!$from) $from = project_wh($proj);
            if ($from === $hq) return [false, '领用出库的发出仓应是项目库'];
            break;
        case 'transfer':
            if (!$proj) return [false, '调拨必须指定项目'];
            $pw   = project_wh($proj);
            $ptag = (string)(one("SELECT tag FROM projects WHERE id=?", [$proj])['tag'] ?? '');
            if ($ptag === 'done') {
                // 完工项目只允许调拨出库：项目库 → 本级库，不能反向调拨入库
                if (!$from) $from = $pw;
                if (!$to) $to = $hq;
                if ($from !== $pw || $to !== $hq) {
                    return [false, '完工项目只能调拨出库（项目库 → 公司本级库），不能再往项目库调拨入库'];
                }
            } else {
                if (!$from) $from = $hq;
                if (!$to) $to = $pw;
                if ($from !== $hq) return [false, '项目间调拨必须先回本级库，再由本级库发到项目库'];
            }
            break;
        case 'return':
            if (!$proj) return [false, '退料必须指定项目'];
            if (!$from) $from = project_wh($proj);
            if (!$to) $to = $hq;
            if ($to !== $hq) return [false, '项目退料只能退回公司本级库'];
            break;
        case 'adjust':
            if (!$to && $from) $to = $from;
            if (!$to) return [false, '盘点调整需要指定仓库'];
            break;
        default:
            return [false, '未知单据类型'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach ($lines as $ln) {
            $mat = (int)$ln['material_id'];
            $q   = (float)$ln['qty'];
            if ($q == 0) continue;
            $price = (float)$ln['price'];

            switch ($type) {
                case 'in':
                case 'in_direct':
                case 'in_self':
                    if ($price <= 0) {
                        throw new RuntimeException('“' . $ln['mname'] . '”没有单价。入库必须录入真实单价，否则采购价历史和成本核算失真');
                    }
                    if ($q < 0) throw new RuntimeException('入库数量不能为负数');
                    $amt = round($q * $price, 2);
                    stock_delta($to, $mat, $q, $amt);
                    $pdo->prepare("INSERT INTO prices(material_id,supplier_id,price,price_date,source)
                                   VALUES(?,?,?,?,?)")
                        ->execute([$mat, $doc['supplier_id'] ?: null, $price, $date,
                                   $type === 'in_self' ? 'self' : 'order']);
                    break;

                case 'out':
                case 'transfer':
                case 'return':
                    $bal = stock_balance($from, $mat);
                    if ($bal['qty'] + 0.0001 < $q) {
                        throw new RuntimeException('“' . $ln['mname'] . '”库存不足：' . wh_name($from)
                            . ' 现有 ' . qty($bal['qty']) . '，本单要出 ' . qty($q));
                    }
                    $avg = $bal['qty'] > 0 ? $bal['amount'] / $bal['qty'] : 0;
                    $amt = round($q * $avg, 2);
                    stock_delta($from, $mat, -$q, -$amt);
                    if ($type === 'transfer') {
                        stock_delta($to, $mat, $q, $amt);
                    } elseif ($type === 'return') {
                        stock_delta($hq, $mat, $q, $amt);
                    }
                    $pdo->prepare("UPDATE stock_lines SET price=?, amount=? WHERE id=?")
                        ->execute([round($avg, 4), $amt, $ln['id']]);
                    break;

                case 'adjust':
                    $avg = stock_avg_price($to, $mat);
                    $p = $price > 0 ? $price : $avg;
                    $amt = round($q * $p, 2);
                    stock_delta($to, $mat, $q, $amt);
                    $pdo->prepare("UPDATE stock_lines SET price=?, amount=? WHERE id=?")
                        ->execute([round($p, 4), $amt, $ln['id']]);
                    break;
            }
        }

        $pdo->prepare("UPDATE stock_docs SET status='posted', posted_by=?, posted_at=? WHERE id=?")
            ->execute([$_SESSION['name'] ?? '', date('Y-m-d H:i:s'), $docId]);
        $pdo->commit();
        return [true, '单据已过账'];
    } catch (Throwable $ex) {
        $pdo->rollBack();
        return [false, $ex->getMessage()];
    }
}

/** 单据涉及的项目材料成本影响（领用为正，退料为负） */
function doc_cost_effect(array $doc): float
{
    if (empty($doc['project_id']) || $doc['status'] !== 'posted') return 0.0;
    $amt = doc_total((int)$doc['id']);
    if ($doc['type'] === 'out') return $amt;
    if ($doc['type'] === 'return') return -$amt;
    return 0.0;
}

/**
 * 按单据类型推导出入仓，保证“项目间不直连、退料回本级库”的规则在服务端落地
 * @return array{from:?int,to:?int,err:string}
 */
function doc_route(string $type, int $projectId): array
{
    $hq = hq_wh();
    $pw = $projectId ? project_wh($projectId) : null;
    // 意向订单不建项目库，需要项目库的单据在开通前直接拦下
    if ($projectId && $pw === 0 && in_array($type, ['in_direct', 'in_self', 'out', 'transfer', 'return'], true)) {
        return ['from' => null, 'to' => null, 'err' => '该项目处于「意向订单」，尚未开通项目库；推进为「待进场 / 已进场」后再办理'];
    }
    switch ($type) {
        case 'in':
            return ['from' => null, 'to' => $hq, 'err' => ''];
        case 'in_direct':
        case 'in_self':
            return $projectId
                ? ['from' => null, 'to' => $pw, 'err' => '']
                : ['from' => null, 'to' => null, 'err' => '直发 / 现场自采必须选择项目'];
        case 'out':
            return $projectId
                ? ['from' => $pw, 'to' => null, 'err' => '']
                : ['from' => null, 'to' => null, 'err' => '领用出库必须选择项目'];
        case 'transfer':
            if (!$projectId) return ['from' => null, 'to' => null, 'err' => '调拨必须选择项目'];
            // 完工项目只能调拨出库：项目库 → 本级库；其余项目是本级库 → 项目库
            $ptag = (string)(one("SELECT tag FROM projects WHERE id=?", [$projectId])['tag'] ?? '');
            return $ptag === 'done'
                ? ['from' => $pw, 'to' => $hq, 'err' => '']
                : ['from' => $hq, 'to' => $pw, 'err' => ''];
        case 'return':
            return $projectId
                ? ['from' => $pw, 'to' => $hq, 'err' => '']
                : ['from' => null, 'to' => null, 'err' => '退料必须选择项目'];
        case 'adjust':
            return ['from' => null, 'to' => $hq, 'err' => ''];
        default:
            return ['from' => null, 'to' => null, 'err' => '未知单据类型'];
    }
}
