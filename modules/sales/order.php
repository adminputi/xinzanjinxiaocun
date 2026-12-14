<?php
require_once __DIR__ . '/../../includes/header.php';
// 业务员 / 状态筛选：报价、合同、订单、出库四个列表共用同一套
require_once __DIR__ . '/bill_filter.php';
// 业务回收站（二期）：删除订单前写快照（含上游合同/报价状态）
require_once __DIR__ . '/../../includes/recycle_bin.php';
require_permission('sales_order');
$pdo = getDB();
$page = max(1, intval($_GET['page'] ?? 1));
$search = $_GET['search'] ?? '';
$isAdmin = (get_user_role() === 'admin');
// 订单页的「出库」与「撤销出库」按独立权限控制，不再只有 admin 能点：
// 库管勾了 sales_outstock_create / sales_outstock_undo 就能操作，销售则看不到这两个按钮
$canCreate = check_sales_outstock_create();
$canUndo   = check_sales_outstock_undo();

$employee = trim($_GET['employee'] ?? '');   // 按业务员筛：下拉直接选某个人
// 已取消订单默认隐藏（2026-11-15）：无状态参数时显示全部未取消订单；
// 下拉选「已取消」单独查看，选「全部状态（含已取消）」看全部——'all' 规范化为不过滤
$status   = $_GET['status'] ?? '__active';   // 按状态筛
$dateRange = sales_date_range();             // 业务日期区间：按订单日期 order_date 过滤

$where = ''; $params = [];
$conditions = [];
if ($search) {
    // 业务员名字在 users 表（单据只存 employee_id），JOIN 过来才能按名字搜
    $conditions[] = "(o.bill_no LIKE ? OR c.name LIKE ? OR IFNULL(u.real_name,'') LIKE ?)";
    $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%";
}
if ($employee !== '') {
    $ec = sales_emp_cond($pdo, $employee, 'o');
    if ($ec['cond'] !== '') { $conditions[] = $ec['cond']; $params = array_merge($params, $ec['params']); }
}
if ($status === '__active') {
    $status = '';
    $conditions[] = "o.status <> 'cancelled'";   // 默认视图：隐藏已取消
} elseif ($status === 'all') {
    $status = '';   // 真·全部（含已取消）
} elseif ($status !== '') {
    $conditions[] = "o.status = ?";
    $params[] = $status;
}
if ($dateRange['from'] !== '' && $dateRange['to'] !== '') {
    $dc = sales_date_condition('o', 'order_date', $dateRange['from'], $dateRange['to']);
    if ($dc['cond'] !== '') { $conditions[] = $dc['cond']; $params = array_merge($params, $dc['params']); }
}
// 数据范围（2026-11-25 统一）：勾了 sales_view_all 的角色看全部订单；
// 其他人看「客户归属本人 OR 本人创建」——解决管理员代建的单业务员看不到的问题
$scope = sales_scope_where(check_sales_all(), 'o');
if ($scope['where'] !== '') {
    $conditions[] = ltrim($scope['where'], ' AND');
    $params = array_merge($params, $scope['params']);
}
if ($conditions) {
    $where = "WHERE " . implode(" AND ", $conditions);
}

$perPage = ITEMS_PER_PAGE; $offset = ($page-1)*$perPage;
// COUNT 也必须 JOIN users：搜索条件里用到 u.real_name，漏了会报 Unknown column
$stmt = $pdo->prepare("SELECT COUNT(*) FROM sales_orders o LEFT JOIN customers c ON o.customer_id=c.id LEFT JOIN users u ON o.employee_id=u.id $where"); $stmt->execute($params); $total = $stmt->fetchColumn();
$pages = ceil($total/$perPage);

$stmt = $pdo->prepare("SELECT o.*, c.name as customer_name, w.name as warehouse_name, u.real_name as employee_name, (SELECT COUNT(*) FROM sales_outstocks WHERE order_id=o.id AND status='confirmed') as outstock_count FROM sales_orders o LEFT JOIN customers c ON o.customer_id=c.id LEFT JOIN warehouses w ON o.warehouse_id=w.id LEFT JOIN users u ON o.employee_id=u.id $where ORDER BY o.id DESC LIMIT $offset,$perPage");
$stmt->execute($params); $list = $stmt->fetchAll();

// 状态枚举一共有 6 个值（draft/confirmed/shipped/partial/completed/cancelled），
// 这里补全映射：原来只映射了 3 个，遇到 partial/completed/cancelled 会显示成英文原值
$statusLabels = ['draft'=>'可编辑','confirmed'=>'已锁定','shipped'=>'已出库','partial'=>'部分出库','completed'=>'已完成','cancelled'=>'已取消'];
$statusBadges = ['draft'=>'warning','confirmed'=>'info','shipped'=>'success','partial'=>'primary','completed'=>'success','cancelled'=>'gray'];

// 确认订单（draft → confirmed）仅admin
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'confirm') {
    csrf_verify();
    if (!$isAdmin) die('仅管理员可确认订单');
    $oid = intval($_POST['id']??0);
    $stmt = $pdo->prepare("SELECT * FROM sales_orders WHERE id=?");
    $stmt->execute([$oid]);
    $order = $stmt->fetch();
    if ($order && $order['status'] === 'draft') {
        $pdo->prepare("UPDATE sales_orders SET status='confirmed' WHERE id=?")->execute([$oid]);
        add_log(get_user_id(), 'update', 'sales_order', "确认订单: {$order['bill_no']}");
    }
    redirect("order.php?page=$page");
}

// 解锁订单（confirmed → draft）仅admin
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'unlock') {
    csrf_verify();
    if (!$isAdmin) die('无权限');
    $oid = intval($_POST['id']??0);
    $stmt = $pdo->prepare("SELECT * FROM sales_orders WHERE id=?");
    $stmt->execute([$oid]);
    $order = $stmt->fetch();
    if ($order && $order['status'] === 'confirmed') {
        $pdo->prepare("UPDATE sales_orders SET status='draft' WHERE id=?")->execute([$oid]);
        add_log(get_user_id(), 'update', 'sales_order', "解锁订单: {$order['bill_no']}");
    }
    redirect("order.php?page=$page");
}

// 撤销出库（分批发货 2026-11-14 改造）：弹窗里可选撤销订单名下哪一张出库单（原来固定撤第一张），
// 订单状态 partial/shipped 均可撤销；撤销后订单状态按剩余有效出库量自动重算（undo_sales_outstock 内部处理）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'undo_outstock') {
    csrf_verify();
    if (!$canUndo) die('无权限：撤销出库需要「销售出库：撤销出库」权限');
    $outstockId = intval($_POST['outstock_id']??0);
    $reason = trim($_POST['cancel_reason']??'');
    $st = $pdo->prepare("SELECT o.*, so.status AS order_status FROM sales_outstocks o JOIN sales_orders so ON so.id=o.order_id WHERE o.id=?");
    $st->execute([$outstockId]);
    $out = $st->fetch();
    if (!$out) {
        flash_set('出库单不存在');
    } elseif ($out['status'] !== 'confirmed') {
        flash_set('该出库单已撤销，无需重复操作');
    } elseif (!in_array($out['order_status'], ['shipped', 'partial'], true)) {
        flash_set('该出库单所属订单当前状态不可撤销出库');
    } elseif ($reason === '') {
        flash_set('撤销出库必须填写原因');
    } else {
        $pdo->beginTransaction();
        try {
            undo_sales_outstock($outstockId, $reason);
            $pdo->commit();
            flash_set('已撤销出库 ' . $out['bill_no'] . '：库存已恢复，出库单留痕保留，订单状态已按剩余出库量重算', 'success');
        } catch (Exception $e) {
            $pdo->rollBack();
            flash_set('撤销出库失败：' . $e->getMessage());
        }
    }
    redirect("order.php?page=$page");
}

// 取消订单（status='cancelled'，留痕不物理删）仅admin；逐笔收款的去处由界面指定
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'cancel') {
    csrf_verify();
    if (!$isAdmin) die('无权限');
    $oid = intval($_POST['id']??0);
    $reason = trim($_POST['cancel_reason']??'');
    $acts = $_POST['alloc_action'] ?? [];
    if (!is_array($acts)) { $acts = []; }
    if ($reason === '') {
        flash_set('取消订单必须填写原因');
    } else {
        $pdo->beginTransaction();
        try {
            cancel_sales_order($oid, $reason, $acts);
            $pdo->commit();
            flash_set('订单已取消（款项已按指定方式处理，留痕不可删）：' . ($order['bill_no'] ?? ''), 'success');
        } catch (Exception $e) {
            $pdo->rollBack();
            flash_set('取消订单失败：' . $e->getMessage());
        }
    }
    redirect("order.php?page=$page");
}

// 删除订单（仅admin；无下游单据、无已收金额才可删，已生效的走「取消订单」留痕）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'delete') {
    csrf_verify();
    if (!$isAdmin) die('无权限');
    $oid = intval($_POST['id']??0);
    $st = $pdo->prepare("SELECT * FROM sales_orders WHERE id=?");
    $st->execute([$oid]);
    $order = $st->fetch();
    if (!$order) {
        flash_set('订单不存在');
    } else {
        $chk = check_refs($oid, [
            '销售出库单' => "SELECT COUNT(*) FROM sales_outstocks WHERE order_id=? AND status='confirmed'",
            '销售报价'   => "SELECT COUNT(*) FROM sales_quotes WHERE order_id=?",
            '收款单'     => "SELECT COUNT(*) FROM receipts WHERE order_id=?",
        ]);
        if (!$chk['ok']) {
            flash_set($chk['msg'] . ' 如需终止该订单，请改用「取消订单」。');
        } elseif (floatval($order['received_amount'] ?? 0) > 0) {
            flash_set('该订单已收款 ¥' . format_money($order['received_amount']) . '，不允许删除（删除会让已收金额凭空消失）。');
        } else {
            $pdo->beginTransaction();
            $rbId = 0;
            try {
                // 必须在 rollback_upstream_on_order_cancel() 之前抓快照：
                // 它只回退合同/报价，没有反向函数，恢复时要靠快照把原状态写回去
                $rbId = recycle_bin_capture_sales_order($pdo, $oid, 'order.php:delete');
                $pdo->prepare("DELETE FROM sales_order_items WHERE order_id=?")->execute([$oid]);
                // 费用行（运费/安装费…）随单据一起删，避免留下孤儿记录
                try { $pdo->prepare("DELETE FROM doc_fees WHERE doc_type='order' AND doc_id=?")->execute([$oid]); } catch (Exception $e) {}
                $pdo->prepare("DELETE FROM sales_orders WHERE id=?")->execute([$oid]);
                // 同步回退上游（合同 → 报价单），否则合同会一直卡在执行中改不了
                rollback_upstream_on_order_cancel($pdo, $order);
                // 记录回退后的状态：恢复前若又被业务改过，原样恢复必须让位于降级恢复
                recycle_bin_record_sales_post_delete($pdo, $rbId, 'sales_order');
                add_log(get_user_id(), 'delete', 'sales_order', "删除订单: {$order['bill_no']}(ID:$oid)（已入回收站 #$rbId）");
                $pdo->commit();
                flash_set('订单已删除：' . $order['bill_no'] . '（可从回收站恢复）', 'success');
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                recycle_bin_rollback_capture($rbId);
                flash_set('删除失败：' . $e->getMessage());
            }
        }
    }
    redirect("order.php?page=$page");
}
?>

<?php // 业务员下拉：只列在订单里实际出现过的人，避免离职的、从没开过单的占一屏。
      // 2026-11-25 全员可见：选项按可见范围过滤——非 admin 只列出自己创建订单里出现过的业务员，
      // 筛选结果不会越出可见范围（数据范围仍由上面 user_id 条件把守） ?>
<?php $empOptions = $isAdmin
    ? sales_emp_options($pdo, 'sales_orders')
    : sales_emp_options($pdo, 'sales_orders', 'employee_id', null, '', 't.user_id = ?', [get_user_id()]); ?>
<?php
// 分批发货（2026-11-14）：列表批量取「订购总量 / 累计已出」，状态列下显示出库进度。
// 一次聚合查询（IN + GROUP BY），不给列表页加逐行查询
$shipOrderedMap = []; $shipOutedMap = [];
if ($list) {
    $listIds = array_column($list, 'id');
    $phList = implode(',', array_fill(0, count($listIds), '?'));
    $stSo = $pdo->prepare("SELECT order_id, COALESCE(SUM(quantity),0) q FROM sales_order_items WHERE order_id IN ($phList) GROUP BY order_id");
    $stSo->execute($listIds);
    foreach ($stSo->fetchAll() as $rSo) { $shipOrderedMap[intval($rSo['order_id'])] = floatval($rSo['q']); }
    $stSh = $pdo->prepare("SELECT o.order_id, COALESCE(SUM(oi.quantity),0) q FROM sales_outstock_items oi
        JOIN sales_outstocks o ON o.id=oi.outstock_id
        WHERE o.order_id IN ($phList) AND o.status='confirmed' GROUP BY o.order_id");
    $stSh->execute($listIds);
    foreach ($stSh->fetchAll() as $rSh) { $shipOutedMap[intval($rSh['order_id'])] = floatval($rSh['q']); }
}
$fmtQty = function ($n) { return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.'); };
?>
<?php flash_show(); ?>
<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-file-invoice-dollar"></i> 销售订单</h1>
    <a href="order_form.php" class="btn btn-primary"><i class="fa-solid fa-plus"></i> 新增销售订单</a>
</div>

<form class="filter-bar" method="get">
    <div class="search-box"><i class="fa-solid fa-search"></i><input type="text" name="search" class="form-control" placeholder="搜索单号/客户/业务员..." value="<?= htmlspecialchars($search) ?>"></div>
    <button type="submit" class="btn btn-primary btn-sm">查询</button>
    <?php // 业务员筛选只给管理员：其他人本来就只看得到自己开的单，下拉里也只会有一个人 ?>
    <?= sales_emp_select($empOptions, $employee) ?>
    <?= sales_status_select($statusLabels, $_GET['status'] ?? '', 'all', '全部状态（含已取消）') ?>
    <?= sales_date_inputs($dateRange['from'], $dateRange['to'], $dateRange['range'], $dateRange['error']) ?>
    <?php if($search || $employee || $status || $dateRange['from'] || $dateRange['to'] || $dateRange['range']): ?><a href="order.php" class="btn btn-outline btn-sm">清除</a><?php endif; ?>
</form>

<div class="card"><div class="card-body" style="padding:0;"><div class="table-container">
<table>
<thead><tr><th>单号</th><th>客户</th><th>仓库</th><th>金额</th><th>已收</th><th>待收</th><th>业务员</th><th>日期</th><th>状态</th><th>操作</th></tr></thead>
<tbody>
<?php if ($list): foreach ($list as $item): ?>
<tr>
    <td><a href="order_view.php?id=<?=$item['id']?>"><strong><?= htmlspecialchars($item['bill_no']) ?></strong></a></td>
    <td><?= customer_link($item['customer_id'] ?? 0, $item['customer_name']) ?></td>
    <td><?= htmlspecialchars($item['warehouse_name']?:'-') ?></td>
    <td><strong>¥<?= format_money($item['total_amount']) ?></strong></td>
    <td style="color:var(--success)">¥<?= format_money($item['received_amount']) ?></td>
    <td style="color:var(--warning);font-weight:bold;">¥<?= format_money(max(0, floatval($item['total_amount']) - floatval($item['received_amount'] ?? 0))) ?></td>
    <td><?= htmlspecialchars($item['employee_name']?:'-') ?></td>
    <td><?= $item['order_date'] ?></td>
    <td><span class="badge badge-<?= $statusBadges[$item['status']]??'gray' ?>"><?= $statusLabels[$item['status']]??$item['status'] ?></span>
        <?php $shipO = $shipOutedMap[intval($item['id'])] ?? 0; $shipOrd = $shipOrderedMap[intval($item['id'])] ?? 0;
              if ($shipO > 0.001 && $shipOrd > 0): ?>
        <div style="font-size:11px;color:var(--gray-500);margin-top:2px;">已出 <?= $fmtQty($shipO) ?>/<?= $fmtQty($shipOrd) ?></div>
        <?php endif; ?></td>
    <td>
        <div class="table-actions">
            <?php if ($item['status'] === 'draft'): ?>
            <?php if ($isAdmin): ?>
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="confirm"><input type="hidden" name="id" value="<?=$item['id']?>"><button class="btn btn-sm btn-success">确认</button></form>
            <a href="order_form.php?id=<?=$item['id']?>" class="btn btn-sm btn-outline">编辑</a>
            <form method="post" style="display:inline" onsubmit="return confirm('确定删除该订单吗？删除后不可恢复。')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?=$item['id']?>"><button class="btn btn-sm btn-danger">删除</button></form>
            <?php endif; ?>
            <a href="order_view.php?id=<?=$item['id']?>" class="btn btn-sm btn-outline">详情</a>
            <?php elseif ($item['status'] === 'confirmed'): ?>
            <?php if ($isAdmin): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="unlock"><input type="hidden" name="id" value="<?=$item['id']?>"><button class="btn btn-sm" style="color:var(--gray-400);border-color:var(--gray-300);background:var(--gray-50);">已锁定</button></form><?php endif; ?>
            <?php if ($canCreate): ?><a href="../sales/outstock.php?from_order=<?=$item['id']?>" class="btn btn-sm btn-primary"><i class="fa-solid fa-truck-fast"></i> 出库</a><?php endif; ?>
            <?php if ($isAdmin): ?><a href="order_cancel.php?id=<?=$item['id']?>" class="btn btn-sm btn-outline" style="color:var(--danger);border-color:var(--danger)">取消订单</a><?php endif; ?>
            <a href="order_view.php?id=<?=$item['id']?>" class="btn btn-sm btn-outline">详情</a>
            <?php elseif (in_array($item['status'], ['partial', 'shipped'], true)): ?>
            <?php // 分批发货（2026-11-14）：partial（部分出库）与 shipped 同样可撤销出库；partial 还能继续出剩余 ?>
            <?php if ($canUndo): ?><button type="button" class="btn btn-sm btn-success" onclick="openUndoOutstock(<?=$item['id']?>, '<?= htmlspecialchars($item['bill_no'], ENT_QUOTES) ?>')">已出库（点此撤销）</button><?php endif; ?>
            <?php if ($item['status'] === 'partial' && $canCreate): ?><a href="../sales/outstock.php?from_order=<?=$item['id']?>" class="btn btn-sm btn-primary"><i class="fa-solid fa-truck-fast"></i> 继续出库</a><?php endif; ?>
            <a href="order_view.php?id=<?=$item['id']?>" class="btn btn-sm btn-outline">详情</a>
            <?php elseif ($item['status'] === 'cancelled'): ?>
            <?php // 已取消订单只读（2026-11-15）：仅详情 + admin 删除（删除走现有 delete，需无有效单据无收款） ?>
            <?php if ($isAdmin): ?><form method="post" style="display:inline" onsubmit="return confirm('彻底删除已取消订单 <?= htmlspecialchars($item['bill_no'], ENT_QUOTES) ?>？\n需无有效出库单/报价/收款且已收金额为 0，删除后不可恢复！')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?=$item['id']?>"><button class="btn btn-sm btn-outline" style="color:var(--danger)">彻底删除</button></form><?php endif; ?>
            <a href="order_view.php?id=<?=$item['id']?>" class="btn btn-sm btn-outline">详情</a>
            <?php endif; ?>
        </div>
    </td>
</tr>
<?php endforeach; else: ?>
<tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-file-invoice-dollar"></i><p>暂无销售订单</p></div></td></tr>
<?php endif; ?>
</tbody>
</table></div></div></div>

<?php if($pages>1): ?><div class="pagination"><span class="info">共<?=$total?>条/<?=$pages?>页</span>
<?php // 翻页要带上当前所有筛选条件，否则一点第 2 页业务员/状态筛选就丢了 ?>
<?php for($i=max(1,$page-2);$i<=min($pages,$page+2);$i++): ?><a href="?<?=sales_page_query($i, ['search','employee','status','date_from','date_to','range'])?>" class="<?=$i==$page?'active':''?>"><?=$i?></a><?php endfor; ?></div><?php endif; ?>

<?php if ($canUndo): ?>
<?php
// 分批发货（2026-11-14）：撤销弹窗列出订单名下所有有效出库单供选择（原来固定撤最早一张）
$orderOutstocksJs = [];
if ($list) {
    $undoIds = array_column($list, 'id');
    $phUndo = implode(',', array_fill(0, count($undoIds), '?'));
    $stUo = $pdo->prepare("SELECT id, order_id, bill_no FROM sales_outstocks WHERE order_id IN ($phUndo) AND status='confirmed' ORDER BY id");
    $stUo->execute($undoIds);
    foreach ($stUo->fetchAll() as $rUo) {
        $orderOutstocksJs[intval($rUo['order_id'])][] = ['id' => intval($rUo['id']), 'bill_no' => $rUo['bill_no']];
    }
}
?>
<!-- 撤销出库（软删除，保留出库单留痕） -->
<div class="modal-overlay" id="undoOutstockModal"><div class="modal modal-sm"><div class="modal-header"><h3 class="modal-title">撤销出库</h3><button class="modal-close" onclick="closeModal('undoOutstockModal')">&times;</button></div>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="undo_outstock">
<div class="modal-body">
    <p style="margin-bottom:8px;">订单：<strong id="undoBillNo"></strong></p>
    <div class="form-group"><label class="form-label">要撤销的出库单 <span class="required">*</span></label>
        <select name="outstock_id" id="undoOutstockSel" class="form-control" required></select>
        <small style="color:var(--gray-500);">分批发货的订单可能有多张出库单，请选择要撤销哪一批</small>
    </div>
    <div class="form-group"><label class="form-label">撤销原因 <span class="required">*</span></label>
        <textarea name="cancel_reason" class="form-control" rows="3" required placeholder="如：客户变更规格，先撤销出库再改合同"></textarea>
    </div>
    <div style="font-size:12px;color:var(--gray-600);">撤销后库存恢复到出库前，出库单置为「已撤销」并保留记录；订单状态按剩余出库量自动重算（部分出库仍可继续出），来源合同同步解锁。</div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('undoOutstockModal')">关闭</button><button type="submit" class="btn btn-primary">确认撤销出库</button></div>
</form></div></div>
<script>
var ORDER_OUTSTOCKS = <?= json_encode($orderOutstocksJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?: '[]' ?>;
function openUndoOutstock(orderId, billNo) {
    var sel = document.getElementById('undoOutstockSel');
    var opts = (window.ORDER_OUTSTOCKS && ORDER_OUTSTOCKS[orderId]) || [];
    sel.innerHTML = '';
    opts.forEach(function (o) {
        var op = document.createElement('option');
        op.value = o.id;
        op.textContent = o.bill_no;
        sel.appendChild(op);
    });
    document.getElementById('undoBillNo').textContent = billNo;
    openModal('undoOutstockModal');
}
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
