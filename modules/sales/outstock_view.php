<?php
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/migration.php';
// 业务回收站（二期）：详情页彻底删除已撤销出库单前写快照
require_once __DIR__ . '/../../includes/recycle_bin.php';
require_permission('sales_outstock');
$pdo = getDB();
run_migrations();
$id = intval($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT so.*, c.name as customer_name, c.owner_id as customer_owner_id, c.phone as customer_phone, c.address as customer_address, c.contact as customer_contact, w.name as warehouse_name, u.real_name as employee_name, u.phone as employee_phone FROM sales_outstocks so LEFT JOIN customers c ON so.customer_id=c.id LEFT JOIN warehouses w ON so.warehouse_id=w.id LEFT JOIN users u ON so.employee_id=u.id WHERE so.id=?");
$stmt->execute([$id]);
$outstock = $stmt->fetch();
if (!$outstock) { die('出库单不存在'); }
// 非admin用户只能查看与自己相关的记录：本人创建，或该客户归属本人
// （与追踪码/CRM 一致按客户 owner_id 判定，否则从追踪码列表点进来会被拒）
$isAdmin = ($_SESSION['user_role'] ?? '') === 'admin';
// 可见范围与列表页同一口径：客户归属本人、或本人亲手创建；
// 勾了 sales_outstock_all（或 sales_view_all）的可以看全部（典型：库管）
if (!$isAdmin
    && !check_sales_outstock_all()
    && intval($outstock['user_id'] ?? 0) !== intval(get_user_id())
    && intval($outstock['customer_owner_id'] ?? 0) !== intval(get_user_id())) {
    die('无权查看此记录');
}
// 登记收款 / 修改收款状态：管理员，或被授予 sales_receive 的角色
$canReceive = $isAdmin || check_permission('sales_receive');

// 查询追踪码及打印开关
$printTracking = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='print_tracking_code'")->fetchColumn();
$printTracking = ($printTracking === false) ? '1' : $printTracking; // 默认开启
$trackingCode = null;
if ($printTracking === '1') {
    $stmtTracking = $pdo->prepare("SELECT tracking_no, qrcode_path FROM tracking_codes WHERE outstock_id=? LIMIT 1");
    $stmtTracking->execute([$id]);
    $trackingCode = $stmtTracking->fetch();
}
$trackingNoHtml = '';
if ($trackingCode) {
    $qrImg = '';
    if (!empty($trackingCode['qrcode_path']) && file_exists(__DIR__ . '/../../' . $trackingCode['qrcode_path'])) {
        $fullPath = __DIR__ . '/../../' . $trackingCode['qrcode_path'];
        $imgData = @file_get_contents($fullPath);
        if ($imgData !== false && strlen($imgData) > 100) {
            $base64 = base64_encode($imgData);
            $src = 'data:image/png;base64,' . $base64;
            $qrImg = '<img src="' . htmlspecialchars($src) . '" style="width:80px;height:80px;" alt="追踪码二维码"><br>';
        }
    }
    $trackingNoHtml = '<div style="text-align:center;font-size:12px;">' . $qrImg . '追踪码：' . htmlspecialchars($trackingCode['tracking_no']) . '</div>';
}

$stmt2 = $pdo->prepare("SELECT i.*, p.name as product_name, p.sku, p.spec, p.image as product_image, p.description as product_description, u.name as unit_name FROM sales_outstock_items i JOIN products p ON i.product_id=p.id LEFT JOIN units u ON p.unit_id=u.id WHERE i.outstock_id=?");
$stmt2->execute([$id]);
$items = $stmt2->fetchAll();

// 费用明细 + 整单优惠（2026-11-04）：费用走独立表 doc_fees，不是出库明细，不参与库存扣减
require_once __DIR__ . '/../../includes/doc_fees.php';
$oFees           = doc_fees_get('outstock', $id);
$oFeesTotal      = doc_fees_total($oFees);
$oDiscount       = floatval($outstock['discount_amount'] ?? 0);
$oDiscountReason = (string)($outstock['discount_reason'] ?? '');
// 费用计税（2026-11-10）：勾了费用计税的单，费用行/合计显示含税金额（与 total_amount 同口径，Q3 定稿）
$oFeeTax = (intval($outstock['fee_tax'] ?? 0) === 1 && floatval($outstock['tax_rate'] ?? 0) > 0) ? 1 : 0;
$oFeeDisplay = function ($amount) use ($oFeeTax, $outstock) {
    return $oFeeTax ? calc_tax_row_amount(floatval($amount), 1, floatval($outstock['tax_rate'] ?? 0), intval($outstock['tax_mode'] ?? 1)) : floatval($amount);
};
// 出库单的「合计」行在费用块上方，标题写清楚「已计入合计」，避免客户看成二次相加
$oFeePrintHtml   = doc_fees_print_html($oFees, 'detail', '费用明细（已计入合计）', floatval($outstock['tax_rate'] ?? 0), intval($outstock['tax_mode'] ?? 1), $oFeeTax);
$oDiscountHtml   = doc_discount_print_html($oDiscount, $oDiscountReason);
// 打印明细数据（2026-11-11 替换式）：勾含税时把每行 price 换成含税单价，专供打印 items；
// $items 本身不动（详情表/合计都用它）。模板表头文字在 renderPrintContent() 里替换
$oTaxPrice = floatval($outstock['tax_rate'] ?? 0) > 0;
$printItems = $items;
if ($oTaxPrice) {
    foreach ($printItems as $k => $pi) {
        $printItems[$k]['price'] = calc_tax_row_amount(floatval($pi['price']), 1, floatval($outstock['tax_rate'] ?? 0), intval($outstock['tax_mode'] ?? 1));
    }
}
// 商品图片【不在服务端转 base64】：图片多/大时会使页面 HTML 暴涨，导致详情页加载卡顿。
// 首屏只输出图片路径，打印/导出时再由前端按需转成压缩后的 dataURL（见 assets/js/print-image.js）

// 查询关联销售订单信息
$linkedOrder = null; $linkedOrderItems = [];
if ($outstock['order_id'] > 0) {
    $stmt3 = $pdo->prepare("SELECT o.*, c.name as customer_name FROM sales_orders o LEFT JOIN customers c ON o.customer_id=c.id WHERE o.id=?");
    $stmt3->execute([$outstock['order_id']]);
    $linkedOrder = $stmt3->fetch();
    if ($linkedOrder) {
        $stmt4 = $pdo->prepare("SELECT i.*, p.name as product_name, p.sku, p.spec, u.name as unit_name FROM sales_order_items i JOIN products p ON i.product_id=p.id LEFT JOIN units u ON p.unit_id=u.id WHERE i.order_id=?");
        $stmt4->execute([$outstock['order_id']]);
        $linkedOrderItems = $stmt4->fetchAll();
    }
    // 订单出库进度（2026-11-14 分批发货）：让"这张出库单已确认"与"订单整体出到哪了"分开看清楚
    $ordShippedQty = 0; $ordOrderedQty = 0; $thisOutQty = 0;
    if ($outstock['order_id'] > 0) {
        $stProg = $pdo->prepare("SELECT COALESCE(SUM(quantity),0) FROM sales_order_items WHERE order_id=?");
        $stProg->execute([$outstock['order_id']]);
        $ordOrderedQty = floatval($stProg->fetchColumn());
        $stProg = $pdo->prepare("SELECT COALESCE(SUM(oi.quantity),0) FROM sales_outstock_items oi JOIN sales_outstocks o ON o.id=oi.outstock_id WHERE o.order_id=? AND o.status='confirmed'");
        $stProg->execute([$outstock['order_id']]);
        $ordShippedQty = floatval($stProg->fetchColumn());
        $stProg = $pdo->prepare("SELECT COALESCE(SUM(quantity),0) FROM sales_outstock_items WHERE outstock_id=?");
        $stProg->execute([$outstock['id']]);
        $thisOutQty = floatval($stProg->fetchColumn());
    }
}
$fmtQtyV = function ($n) { return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.'); };

// 收款状态与订单实际收款是否脱节（2026-11-14 方案A）：按 sync_order_received 同一口径推断，
// 不一致时详情页显示提示条 + 一键修正按钮。
// ⚠️ 必须在 HTML 输出前计算（232 行的显示点在前面）——曾放在文件后部 POST 区导致线上
// Undefined variable $payMismatch（显示代码先执行、计算还没跑到）
$payMismatch = false; $paySuggested = '';
if (($outstock['order_id'] ?? 0) > 0 && !empty($linkedOrder) && ($outstock['status'] ?? '') === 'confirmed') {
    $recvChk = floatval($linkedOrder['received_amount'] ?? 0);
    $totChk  = floatval($linkedOrder['total_amount'] ?? 0);
    $paySuggested = ($totChk > 0 && $recvChk >= $totChk - 0.01) ? 'paid_full' : ($recvChk > 0.01 ? 'paid_deposit' : 'unpaid');
    $payMismatch = ($paySuggested !== ($outstock['pay_status'] ?? 'unpaid'));
}

$payLabels = ['paid_full'=>'已付全款','paid_deposit'=>'已付定金','unpaid'=>'未付款'];
$payBadge = ['paid_full'=>'success','paid_deposit'=>'warning','unpaid'=>'danger'];

// 确保打印模板表存在且模板已更新到最新版本
ensure_print_templates_table($pdo);
// 仅删除过时的默认模板（按名称精确匹配，不触碰用户自定义模板）
$pdo->exec("DELETE FROM print_templates WHERE type='sales_outstock' AND name IN ('默认销售出库单（含单价金额）','默认销售出库单（不含单价金额）') AND (content NOT LIKE '%<thead>%' OR content NOT LIKE '%{tracking_no}%')");
$existA = $pdo->query("SELECT COUNT(*) FROM print_templates WHERE type='sales_outstock' AND name='默认销售出库单（含单价金额）'")->fetchColumn();
$existB = $pdo->query("SELECT COUNT(*) FROM print_templates WHERE type='sales_outstock' AND name='默认销售出库单（不含单价金额）'")->fetchColumn();
if ($existA == 0) {
    $defaultTplA = '<div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:16px;"><div style="flex:1;text-align:center;"><h2>{company_name}</h2><h3>销售出库单</h3></div><div style="flex-shrink:0;">{tracking_no}</div></div><div style="margin-bottom:12px;"><span>单号：{bill_no}</span><span style="margin-left:24px;">日期：{bill_date}</span></div><div style="margin-bottom:12px;"><span>客户：{customer_name}</span><span style="margin-left:24px;">电话：{customer_phone}</span></div><div style="margin-bottom:12px;"><span>地址：{customer_address}</span><span style="margin-left:24px;">仓库：{warehouse_name}</span></div><table border="1" cellspacing="0" cellpadding="6" style="border-collapse:collapse;width:100%;"><thead><tr><th>序号</th><th>商品名称</th><th>规格</th><th>单位</th><th>数量</th><th>单价</th><th>金额</th><th>备注</th></tr></thead><tbody>{items}</tbody><tfoot><tr><td colspan="7" align="right"><strong>合计金额：</strong></td><td>{total_amount}</td></tr></tfoot></table>{fee_rows}{discount_row}<div style="margin-top:16px;display:flex;justify-content:space-between;"><span>制单人：{user_name}</span><span>打印时间：' . date('Y-m-d H:i:s') . '</span></div>';
    $pdo->prepare("INSERT INTO print_templates (name,type,content,is_default) VALUES (?,?,?,1)")->execute(['默认销售出库单（含单价金额）','sales_outstock',$defaultTplA]);
}
if ($existB == 0) {
    $defaultTplB = '<div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:16px;"><div style="flex:1;text-align:center;"><h2>{company_name}</h2><h3>销售出库单（送货单）</h3></div><div style="flex-shrink:0;">{tracking_no}</div></div><div style="margin-bottom:12px;"><span>单号：{bill_no}</span><span style="margin-left:24px;">日期：{bill_date}</span></div><div style="margin-bottom:12px;"><span>客户：{customer_name}</span><span style="margin-left:24px;">电话：{customer_phone}</span></div><div style="margin-bottom:12px;"><span>地址：{customer_address}</span><span style="margin-left:24px;">仓库：{warehouse_name}</span></div><table border="1" cellspacing="0" cellpadding="6" style="border-collapse:collapse;width:100%;"><thead><tr><th>序号</th><th>商品名称</th><th>规格</th><th>单位</th><th>数量</th><th>备注</th></tr></thead><tbody>{items}</tbody></table><div style="margin-top:40px;display:flex;justify-content:space-between;flex-wrap:wrap;"><span>制单人：{user_name}</span><span>审核人：___________</span><span>客户签字：___________</span><span>业务签字：___________</span></div>';
    $pdo->prepare("INSERT INTO print_templates (name,type,content,is_default) VALUES (?,?,?,0)")->execute(['默认销售出库单（不含单价金额）','sales_outstock',$defaultTplB]);
}

// 获取所有打印模板（不限类型，用户可在详情页选择任意模板打印）
$templates = $pdo->query("SELECT * FROM print_templates ORDER BY type, is_default DESC, id ASC")->fetchAll();
$selectedTplId = intval($_GET['tpl_id'] ?? 0);
if ($selectedTplId > 0) {
    $stmt5 = $pdo->prepare("SELECT * FROM print_templates WHERE id=?");
    $stmt5->execute([$selectedTplId]);
    $tpl = $stmt5->fetch();
} else {
    // 优先选默认且匹配出库单类型的模板
    $tpl = $pdo->query("SELECT * FROM print_templates WHERE is_default=1 AND type IN('sales_outstock','sales_order') LIMIT 1")->fetch();
    if (!$tpl) $tpl = $pdo->query("SELECT * FROM print_templates WHERE is_default=1 LIMIT 1")->fetch();
}
if (!$tpl && $templates) $tpl = $templates[0];

// 自动初始化"产品项目方案单"模板（type=quote）
$existQuoteOut = $pdo->prepare("SELECT COUNT(*) FROM print_templates WHERE name='产品项目方案单（含图片+描述）'");
$existQuoteOut->execute();
if ($existQuoteOut->fetchColumn() == 0) {
    $quoteTplContentOut = '<div style="font-family:SimSun,Arial;padding:10px;max-width:900px;margin:0 auto;color:#000;">'
    . '<div style="background:#000;color:#fff;padding:14px 18px;display:flex;align-items:center;justify-content:space-between;border-radius:4px 4px 0 0;">'
    . '<h1 style="margin:0;font-size:28px;font-weight:bold;letter-spacing:4px;">产品项目方案单</h1>'
    . '<div style="text-align:right;line-height:1.7;">'
    . '<div style="font-size:18px;font-weight:bold;">{company_name}</div>'
    . '<div style="font-size:13px;opacity:0.9;">{company_address}</div>'
    . '</div></div>'
    . '<div style="padding:10px 0 4px 0;font-size:14px;line-height:1.9;">'
    . '<div><strong>TO：</strong>{customer_name}</div>'
    . '<div style="display:flex;flex-wrap:wrap;gap:20px;">'
    . '<span><strong>报价日期：</strong>{bill_date}</span>'
    . '<span><strong>电话：</strong>{customer_phone}</span>'
    . '<span><strong>联系人：</strong>{customer_contact}</span>'
    . '</div></div>'
    . '<div style="background:#ffc000;padding:8px 16px;font-weight:bold;margin:8px 0 0 0;font-size:14px;border:1px solid #000;border-bottom:none;">感谢您对本公司的支持与信赖，贵公司所需产品报价如下：</div>'
    . '<table border="1" cellspacing="0" cellpadding="5" style="border-collapse:collapse;width:100%;font-size:12px;border:1px solid #000;table-layout:fixed;">'
    . '<thead><tr style="background:#1e6bb8;color:#fff;font-size:14px;font-weight:bold;">'
    . '<th style="width:55px;">编码</th>'
    . '<th style="width:100px;">产品图片</th>'
    . '<th style="width:75px;">产品名称</th>'
    . '<th>描述</th>'
    . '<th style="width:75px;">价格</th>'
    . '<th style="width:50px;">数量</th>'
    . '<th style="width:80px;">金额</th>'
    . '</tr></thead>'
    . '<tbody>{items}</tbody>'
    . '</table>'
    // 费用明细 + 整单优惠（2026-11-04）：没有费用/优惠时是空字符串，打印出来无痕
    . '{fee_rows}'
    . '{discount_row}'
    . '<div style="background:#ffc000;padding:10px 16px;display:flex;justify-content:space-between;font-weight:bold;font-size:14px;border:1px solid #000;border-top:none;">'
    . '<span>小写合计（人民币）：{total_amount}</span>'
    . '<span>大写合计（人民币）：{total_amount_cn}</span>'
    . '</div>'
    . '<div style="background:#ffc000;padding:10px 16px;font-size:13px;line-height:1.9;border:1px solid #000;border-top:1px dashed #000;">'
    . '<strong>备注：</strong><br>{remark}'
    . '</div>'
    . '</div>';
    try {
        $pdo->prepare("INSERT INTO print_templates (name,type,content,is_default) VALUES (?,?,?,0)")
            ->execute(['产品项目方案单（含图片+描述）', 'quote', $quoteTplContentOut]);
    } catch (Exception $e) {
        error_log('print_templates quote init failed: ' . $e->getMessage());
    }
    $templates = $pdo->query("SELECT * FROM print_templates ORDER BY type, is_default DESC, id ASC")->fetchAll();
}

// 收款状态变更记录
$stmt6 = $pdo->prepare("SELECT * FROM sales_outstock_paylogs WHERE outstock_id=? ORDER BY id DESC");
$stmt6->execute([$id]);
$payLogs = $stmt6->fetchAll();
?>

<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-eye"></i> 销售出库单详情</h1>
    <div class="page-actions">
        <?php if ($canReceive && $outstock['status'] !== 'cancelled'): ?>
        <?php // 已撤销单据只读（2026-11-15）：收款入口只对有效单据开放 ?>
        <?php if (!empty($outstock['order_id'])): ?>
        <a class="btn btn-success" href="../finance/receive.php?order_id=<?=intval($outstock['order_id'])?>&back=<?=urlencode('modules/sales/outstock_view.php?id='.$id)?>"><i class="fa-solid fa-money-bill-wave"></i> 登记收款</a>
        <?php endif; ?>
        <button class="btn btn-outline" onclick="showPayModal()"><i class="fa-solid fa-credit-card"></i> 收款状态</button>
        <?php endif; ?>
        <?php if ($outstock['status'] === 'cancelled' && $isAdmin): ?>
        <form method="post" style="display:inline" onsubmit="return confirm('彻底删除出库单 <?= htmlspecialchars($outstock['bill_no'], ENT_QUOTES) ?>？\n将连同明细、收款变更记录一起物理删除，不可恢复！')"><?= csrf_field() ?><input type="hidden" name="action" value="hard_delete"><input type="hidden" name="id" value="<?=intval($id)?>"><button class="btn btn-outline" style="color:var(--danger);border-color:var(--danger);"><i class="fa-solid fa-trash"></i> 彻底删除</button></form>
        <?php endif; ?>
        <?php if ($isAdmin && ($outstock['status'] ?? '') !== 'draft'): ?>
        <?php // 业务类型标记（2026-11-28 方案C）：管理员可补标/撤销「抵账出库」，用于修复历史单据，无需跑 SQL ?>
        <form method="post" style="display:inline;margin-left:6px;" onsubmit="return confirm('<?= ($outstock['biz_type'] ?? 'normal') === 'barter' ? '取消抵账标记后，本单将重新计入销售额？' : '将本单标记为抵账/非销售出库？标记后不计入销售额（本月销售/今日经营状况/销售排名）。' ?>')"><?= csrf_field() ?><input type="hidden" name="action" value="set_biz_type"><input type="hidden" name="biz_type" value="<?= ($outstock['biz_type'] ?? 'normal') === 'barter' ? 'normal' : 'barter' ?>"><input type="hidden" name="id" value="<?=intval($id)?>"><button class="btn btn-outline" style="<?= ($outstock['biz_type'] ?? 'normal') === 'barter' ? 'color:var(--warning);border-color:var(--warning);' : '' ?>"><i class="fa-solid fa-tag"></i> <?= ($outstock['biz_type'] ?? 'normal') === 'barter' ? '取消抵账标记' : '标记为抵账出库' ?></button></form>
        <?php endif; ?>
        <div style="display:flex;align-items:center;gap:4px;">
            <select id="tplSelect" class="form-control" style="width:auto;display:inline-block;" onchange="selectTpl(this.value)">
                <?php 
                $typeLabels = ['sales_order'=>'销售单','sales_outstock'=>'销售出库单','purchase_order'=>'采购单','purchase_instock'=>'采购入库单','quote'=>'报价方案单','product_catalog'=>'产品目录'];
                foreach ($templates as $tp): ?>
                <option value="<?=$tp['id']?>" <?=($tpl && $tpl['id']==$tp['id'])?'selected':''?>><?=htmlspecialchars($tp['name'])?> [<?=$typeLabels[$tp['type']]??$tp['type']?>]<?=$tp['is_default']?' ★':''?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-outline" id="btnPrint" onclick="printOutstock()"><i class="fa-solid fa-print"></i> 打印出库单</button>
        </div>
        <a href="outstock.php" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> 返回</a>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h3 class="card-title">销售出库单 #<?= $outstock['bill_no'] ?></h3>
        <span class="badge badge-<?= $outstock['status']=='confirmed' ? 'success' : ($outstock['status']=='cancelled' ? 'gray' : 'warning') ?>"><?= $outstock['status']=='confirmed'?'已确认':($outstock['status']=='cancelled'?'已撤销':'草稿') ?></span>
        <?php if (($outstock['biz_type'] ?? 'normal') === 'barter'): ?>
        <?php // 业务类型标记（2026-11-28 方案C）：抵账出库醒目提示，避免被当成正常销售单 ?>
        <span class="badge badge-warning" title="本单为抵账/非销售出库，不计入销售额统计（本月销售/今日经营状况/销售排名）"><i class="fa-solid fa-tag"></i> 抵账出库·不计销售额</span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <?php if ($outstock['status'] === 'cancelled'): ?>
        <?php // 已撤销单据只读横幅（2026-11-15）：库存已回滚，页面仅供查看留痕 ?>
        <div style="background:var(--gray-100,#f3f4f6);border:1px solid var(--gray-300);border-radius:6px;padding:8px 12px;margin-bottom:14px;color:var(--gray-600);font-size:13px;">
            <i class="fa-solid fa-ban"></i> <strong>该出库单已撤销</strong>，库存已恢复，页面仅供查看留痕，不能修改收款信息。
            <?php if (!empty($outstock['cancel_reason'])): ?>撤销原因：<?= htmlspecialchars($outstock['cancel_reason']) ?><?php endif; ?>
        </div>
        <?php endif; ?>
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;margin-bottom:20px;">
            <div><strong>客户：</strong><?= htmlspecialchars($outstock['customer_name']?:'-') ?></div>
            <div><strong>仓库：</strong><?= htmlspecialchars($outstock['warehouse_name']?:'-') ?></div>
            <div><strong>业务员：</strong><?= htmlspecialchars($outstock['salesperson_name']?:$outstock['employee_name']?:'-') ?></div>
            <div><strong>出库日期：</strong><?= $outstock['outstock_date'] ?></div>
            <div><strong>关联订单：</strong><?= $outstock['order_id']>0 ? '#'.$outstock['order_id'] : '-' ?></div>
            <div><strong>收款状态：</strong><span class="badge badge-<?=$payBadge[$outstock['pay_status']??'unpaid']?>"><?=$payLabels[$outstock['pay_status']??'unpaid']?></span></div>
                <?php if ($payMismatch && $canReceive): ?>
                <?php // 历史单据收款状态脱节提示（2026-11-14 方案A）：一键修正写变更记录，不动手动设置过的单子 ?>
                <div style="background:var(--warning,#fef3c7);border:1px solid #f59e0b33;border-radius:6px;padding:6px 10px;margin-top:4px;font-size:13px;width:100%;">
                    该订单实际收款为「<?= $payLabels[$paySuggested] ?>」，本单状态可能未同步（历史单据）。
                    <form method="post" style="display:inline;margin-left:6px;"><?= csrf_field() ?><input type="hidden" name="action" value="fix_pay"><button type="submit" class="btn btn-sm btn-outline" onclick="return confirm('将收款状态修正为「<?= $payLabels[$paySuggested] ?>」？')">修正为<?= $payLabels[$paySuggested] ?></button></form>
                </div>
                <?php endif; ?>
            <?php if ($outstock['receiver_name']): ?><div><strong>接货人：</strong><?= htmlspecialchars($outstock['receiver_name']) ?><?= $outstock['receiver_phone'] ? ' ('.$outstock['receiver_phone'].')' : '' ?></div><?php endif; ?>
            <?php if ($outstock['pay_updated_at']): ?><div><strong>收款变更时间：</strong><?= $outstock['pay_updated_at'] ?></div><?php endif; ?>
            <div><strong>创建时间：</strong><?= $outstock['created_at'] ?></div>
        </div>
        <div class="table-container"><table>
            <thead><tr><th style="width:52px;">图片</th><th>#</th><th>SKU</th><th>商品名称</th><th>规格</th><th>单位</th><th>数量</th><th><?= $oTaxPrice ? '含税单价' : '单价' ?></th><th>金额</th><th>备注</th></tr></thead>
            <tbody>
                <?php $i=1; foreach($items as $item): ?>
                <tr>
                <td>
                <?php if (!empty($item['product_image'])): ?>
                <img src="../../<?= htmlspecialchars($item['product_image']) ?>" loading="lazy" decoding="async" style="width:40px;height:40px;object-fit:cover;border-radius:4px;cursor:pointer;" onclick="previewImage('../../<?= htmlspecialchars($item['product_image']) ?>')" title="点击放大" alt="">
                <?php else: ?>
                <span style="display:inline-block;width:40px;height:40px;background:var(--gray-100);border-radius:4px;text-align:center;line-height:40px;color:var(--gray-400);"><i class="fa-solid fa-box"></i></span>
                <?php endif; ?>
                </td>
                <td><?=$i++?></td><td><?=$item['sku']?></td><td><?=htmlspecialchars($item['product_name'])?></td><td><?=$item['spec']?:'-'?></td><td><?=$item['unit_name']?:'-'?></td><td><?=$item['quantity']?></td><td>¥<?=format_money($oTaxPrice ? calc_tax_row_amount(floatval($item['price']), 1, floatval($outstock['tax_rate'] ?? 0), intval($outstock['tax_mode'] ?? 1)) : $item['price'])?></td><td>¥<?=format_money($item['amount'])?></td><td><?=htmlspecialchars($item['remark']??'')?:'-'?></td></tr>
                <?php endforeach; ?>
                <?php if (empty($items)): ?>
                <tr><td colspan="10"><div class="empty-state"><p>暂无明细数据</p></div></td></tr>
                <?php endif; ?>
            </tbody>
            <?php // 含税时标出来：这时明细里「数量×单价」不等于「金额」列（金额是价税合计），
                  // 不明示的话会以为是算错了。老出库单 tax_rate=0，用 ?? 兜底迁移未跑的情况 ?>
            <tfoot>
                <?php // 费用合计 / 整单优惠（2026-11-04）：为 0 时整行不出现，与报价单、订单同口径 ?>
                <?php if ($oFeesTotal > 0): ?>
                <tr><td colspan="8" class="text-right">费用合计<?= $oFeeTax ? '（含税）' : '' ?>：</td><td>¥<?= format_money(array_sum(array_map(function ($f) use ($oFeeDisplay) { return $oFeeDisplay($f['amount']); }, $oFees))) ?></td></tr>
                <?php endif; ?>
                <?php if ($oDiscount > 0): ?>
                <tr><td colspan="8" class="text-right">整单优惠<?= $oDiscountReason !== '' ? '（' . htmlspecialchars($oDiscountReason, ENT_QUOTES, 'UTF-8') . '）' : '' ?>：</td><td style="color:var(--danger)">−¥<?= format_money($oDiscount) ?></td><td></td></tr>
                <?php endif; ?>
                <tr><td colspan="8" class="text-right"><strong>合计<?= floatval($outstock['tax_rate'] ?? 0) > 0 ? '（含' . floatval($outstock['tax_rate']) . '%税）' : '' ?>：</strong></td><td><strong>¥<?= format_money($outstock['total_amount']) ?></strong></td><td></td></tr>
            </tfoot>
        </table>
        <?php // 费用明细逐项列出（2026-11-04）：合计行只给总数，具体哪几笔在这里看 ?>
        <?php if ($oFees): ?>
        <div style="padding:10px 14px;font-size:13px;color:#334155;border-top:1px dashed var(--gray-200);">
            <strong>费用明细：</strong>
            <?php
                $feeParts = [];
                foreach ($oFees as $f) {
                    // 费用计税单（2026-11-10）：逐项也显示含税金额，与合计区/打印一致
                    $feeParts[] = htmlspecialchars($f['fee_name'], ENT_QUOTES, 'UTF-8') . ' ¥' . format_money($oFeeDisplay($f['amount']))
                        . (!empty($f['remark']) ? '（' . htmlspecialchars($f['remark'], ENT_QUOTES, 'UTF-8') . '）' : '');
                }
                echo implode('　', $feeParts);
            ?>
            <span style="color:var(--gray-500);">（已计入合计，不占商品明细、不影响库存）</span>
        </div>
        <?php endif; ?>
        </div>
        <?php if ($outstock['remark'] || $outstock['pay_remark'] || $outstock['cancel_reason']): ?>
        <div class="mt-2">
            <?php if ($outstock['remark']): ?><div><strong>备注：</strong><?= nl2br(htmlspecialchars($outstock['remark'])) ?></div><?php endif; ?>
            <?php if ($outstock['pay_remark']): ?><div><strong>收款备注：</strong><?= nl2br(htmlspecialchars($outstock['pay_remark'])) ?></div><?php endif; ?>
            <?php if ($outstock['cancel_reason']): ?><div style="color:var(--danger)"><strong>撤销原因：</strong><?= nl2br(htmlspecialchars($outstock['cancel_reason'])) ?></div><?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- 关联销售订单信息 -->
<?php if ($linkedOrder): ?>
<div class="card mt-3">
    <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-link"></i> 关联销售订单 #<?= htmlspecialchars($linkedOrder['bill_no']) ?></h3></div>
    <div class="card-body">
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;margin-bottom:16px;">
            <div><strong>客户：</strong><?= customer_link($linkedOrder['customer_id'] ?? 0, $linkedOrder['customer_name']??'-') ?></div>
            <div><strong>订单日期：</strong><?= $linkedOrder['order_date'] ?></div>
            <div><strong>订单金额：</strong>¥<?= format_money($linkedOrder['total_amount']) ?></div>
                        <div><strong>订单出库进度：</strong>已出 <?= $fmtQtyV($ordShippedQty) ?>/<?= $fmtQtyV($ordOrderedQty) ?>，本单 <?= $fmtQtyV($thisOutQty) ?><?= $ordShippedQty + 0.001 < $ordOrderedQty ? '，剩余 ' . $fmtQtyV(max(0, $ordOrderedQty - $ordShippedQty)) . ' 未出' : '' ?></div>
        </div>
        <?php if ($linkedOrderItems): ?>
        <div class="table-container"><table>
            <thead><tr><th>#</th><th>SKU</th><th>商品名称</th><th>规格</th><th>数量</th><th>单价</th><th>备注</th></tr></thead>
            <tbody>
                <?php $k=1; foreach($linkedOrderItems as $li): ?>
                <tr><td><?=$k++?></td><td><?=$li['sku']?></td><td><?=htmlspecialchars($li['product_name'])?></td><td><?=$li['spec']?:'-'?></td><td><?=$li['quantity']?></td><td>¥<?=format_money($li['price'])?></td><td><?=htmlspecialchars($li['remark']??'')?:'-'?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
        <div class="mt-2">
            <?php if ($linkedOrder['remark']): ?><div><strong>订单总备注：</strong><?= nl2br(htmlspecialchars($linkedOrder['remark'])) ?></div><?php endif; ?>
            <?php if ($linkedOrder['cancel_reason']): ?><div style="color:var(--danger)"><strong>取消原因：</strong><?= nl2br(htmlspecialchars($linkedOrder['cancel_reason'])) ?></div><?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- 收款状态变更记录 -->
<?php if ($payLogs): ?>
<div class="card mt-3">
    <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-clock-rotate-left"></i> 收款状态变更记录</h3></div>
    <div class="card-body" style="padding:0;">
        <div class="table-container"><table>
            <thead><tr><th>#</th><th>原状态</th><th>新状态</th><th>备注</th><th>操作人</th><th>变更时间</th></tr></thead>
            <tbody>
                <?php $j=1; foreach($payLogs as $log): ?>
                <tr>
                    <td><?=$j++?></td>
                    <td><span class="badge badge-<?=$payBadge[$log['from_status']??'unpaid']?>"><?=$payLabels[$log['from_status']??'unpaid']?></span></td>
                    <td><span class="badge badge-<?=$payBadge[$log['to_status']??'unpaid']?>"><?=$payLabels[$log['to_status']??'unpaid']?></span></td>
                    <td><?= htmlspecialchars($log['remark']?:'-') ?></td>
                    <td><?= htmlspecialchars($log['user_name']??'-') ?></td>
                    <td><?= $log['created_at'] ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>
</div>
<?php endif; ?>

<!-- 收款状态修改弹窗 -->
<div class="modal-overlay" id="payModal">
    <div class="modal modal-sm">
        <div class="modal-header"><h3 class="modal-title">修改收款状态</h3><button class="modal-close" onclick="closeModal('payModal')">&times;</button></div>
        <form method="post" action="outstock_view.php?id=<?=$id?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="change_pay">
            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label">当前状态</label>
                    <span class="badge badge-<?=$payBadge[$outstock['pay_status']??'unpaid']?>"><?=$payLabels[$outstock['pay_status']??'unpaid']?></span>
                </div>
                <div class="form-group">
                    <label class="form-label">新状态 <span class="required">*</span></label>
                    <select name="new_pay_status" class="form-control" required>
                        <option value="">请选择</option>
                        <option value="unpaid" <?=$outstock['pay_status']=='unpaid'?'disabled':''?>>未付款</option>
                        <option value="paid_deposit" <?=$outstock['pay_status']=='paid_deposit'?'disabled':''?>>已付定金</option>
                        <option value="paid_full" <?=$outstock['pay_status']=='paid_full'?'disabled':''?>>已付全款</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">备注</label>
                    <textarea name="pay_remark" class="form-control" rows="3" placeholder="请输入变更原因或备注"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('payModal')">取消</button>
                <button type="submit" class="btn btn-primary">确认修改</button>
            </div>
        </form>
    </div>
</div>

<div id="printContent" style="display:none;"></div>

<?php $companyName = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_name'")->fetchColumn() ?: SITE_NAME;
$companyAddress = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_address'")->fetchColumn() ?: '';
$companyPhone = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_phone'")->fetchColumn() ?: '';
// 出库主体（2026-11-17）：订单上指定了乙方主体预设 → 打印抬头用预设的公司名/地址，
// 与报价单/合同保持一致；不指定（手工订单/老单据）回落系统设置。
// 预设没有电话字段，{company_phone} 仍走系统设置
if (intval($outstock['order_id'] ?? 0) > 0) {
    $stSp = $pdo->prepare("SELECT sp.company_name, sp.company_address
        FROM sales_orders o
        JOIN contract_sign_presets sp ON sp.id = o.sign_preset_id AND sp.status = 1
        WHERE o.id = ?");
    $stSp->execute([intval($outstock['order_id'])]);
    if ($sp = $stSp->fetch()) {
        if (trim((string)$sp['company_name']) !== '')    { $companyName = trim((string)$sp['company_name']); }
        if (trim((string)$sp['company_address']) !== '') { $companyAddress = trim((string)$sp['company_address']); }
    }
}
?>
<script>
function showPayModal(){ openModal('payModal'); }

// 数字转中文大写金额（用于 {total_amount_cn} 变量）
// numToCny 已抽取为全站唯一实现：assets/js/num-cny.js
// （由 includes/header.php 在页面 head 里引入，本页不再内联定义，避免多份副本算出不同结果）

// 商品明细数据（供打印模板使用；2026-11-11 替换式：勾含税时 PHP 已把 price 换成含税单价）
var printItems = <?= json_encode($printItems, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;

// 智能生成商品明细行：根据模板<thead>列名自动匹配数据字段
function buildItemsHtml(items, templateHtml) {
    if (!items || !items.length) return '<tr><td colspan="10">暂无明细数据</td></tr>';
    // 列名 → 数据字段 映射（支持产品项目方案单：产品图片/描述/编码/产品名称/价格）
    var colMap = {
        '序号':'__idx__','SKU':'sku','编码':'sku','商品名称':'product_name','产品名称':'product_name',
        '规格':'spec','单位':'unit_name','数量':'quantity','单价':'price','价格':'price',
        // 含税单价（2026-11-11）：勾含税时表头已替换成这两种字样，price 数据也已是含税值
        '含税单价':'price','含税价格':'price',
        '金额':'amount','备注':'__remark__',
        '产品图片':'__image__','描述':'__description__'
    };
    // 从模板中提取列名（支持带 style 属性的 <th>）
    var theadMatch = templateHtml.match(/<thead>([\s\S]*?)<\/thead>/);
    var columns = [];
    if (theadMatch) {
        var thRe = /<th[^>]*>(.*?)<\/th>/g, m;
        while ((m = thRe.exec(theadMatch[1])) !== null) {
            var col = m[1].trim();
            if (col) columns.push(col);
        }
    }
    if (!columns.length) columns = ['序号','商品名称','规格','单位','数量','单价','金额','备注'];
    // 生成行
    var rows = '';
    for (var i = 0; i < items.length; i++) {
        var item = items[i];
        rows += '<tr>';
        for (var c = 0; c < columns.length; c++) {
            var field = colMap[columns[c]] || '';
            if (field === '__idx__') {
                rows += '<td>' + (i + 1) + '</td>';
            } else if (field === '__remark__') {
                rows += '<td>' + (item.remark || '') + '</td>';
            } else if (field === '__image__') {
                if (item.image_base64) {
                    rows += '<td><img src="' + item.image_base64 + '" style="max-width:100px;max-height:75px;object-fit:contain;" alt=""></td>';
                } else if (item.product_image) {
                    rows += '<td><img src="' + absUrl(item.product_image) + '" loading="lazy" style="max-width:100px;max-height:75px;object-fit:contain;" alt=""></td>';
                } else {
                    rows += '<td style="color:#999;">-</td>';
                }
            } else if (field === '__description__') {
                var desc = (item.product_description || '').replace(/\r\n/g, '\n').replace(/\r/g, '\n');
                rows += '<td style="text-align:left;vertical-align:top;line-height:1.5;white-space:pre-line;">' + desc + '</td>';
            } else if (field && item[field] !== undefined && item[field] !== null) {
                var val = String(item[field]);
                if (field === 'price' || field === 'amount') val = '¥' + Number(val).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
                var tdStyle = '';
                if (columns[c] === '产品名称' || columns[c] === '商品名称') {
                    tdStyle = ' style="text-align:left;word-break:break-all;"';
                }
                rows += '<td' + tdStyle + '>' + val + '</td>';
            } else {
                rows += '<td></td>';
            }
        }
        rows += '</tr>';
    }
    return rows;
}

var allTemplates = <?= json_encode($templates, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
var currentTpl = <?= $tpl ? json_encode($tpl, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) : 'null' ?>;
var printData = {
    bill_no: '<?= js_escape($outstock['bill_no']) ?>',
    bill_date: '<?= js_escape($outstock['outstock_date']) ?>',
    customer_name: '<?= js_escape($outstock['customer_name']??'') ?>',
    customer_phone: '<?= js_escape($outstock['customer_phone']??'') ?>',
    customer_address: '<?= js_escape($outstock['customer_address']??'') ?>',
    customer_contact: '<?= js_escape($outstock['customer_contact']??'') ?>',
    warehouse_name: '<?= js_escape($outstock['warehouse_name']??'') ?>',
    employee_name: '<?= js_escape($outstock['employee_name']??'') ?>',
    employee_phone: '<?= js_escape($outstock['employee_phone']??'') ?>',
    total_amount: '¥<?= format_money($outstock['total_amount']) ?>',
    total_amount_cn: '',
    // 费用明细块与整单优惠行（2026-11-04）：没有费用/优惠时为空字符串，模板里无痕
    fee_rows: <?= json_encode($oFeePrintHtml, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
    discount_row: <?= json_encode($oDiscountHtml, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
    fee_total: '<?= number_format(array_sum(array_map(function ($f) use ($oFeeDisplay) { return $oFeeDisplay($f['amount']); }, $oFees)), 2, '.', '') ?>',
    discount_amount: '<?= number_format($oDiscount, 2, '.', '') ?>',
    remark: '<?= js_escape($outstock['remark']??'') ?>',
    user_name: '<?= js_escape(get_user_name()) ?>',
    company_name: '<?= js_escape($companyName ?? SITE_NAME) ?>',
    company_address: '<?= js_escape($companyAddress) ?>',
    company_phone: '<?= js_escape($companyPhone) ?>',
    tracking_no: '<?= js_escape($trackingNoHtml) ?>'
};

function selectTpl(id) {
    for (var i = 0; i < allTemplates.length; i++) {
        if (allTemplates[i].id == id) { currentTpl = allTemplates[i]; break; }
    }
    renderPrintContent();
}
function renderPrintContent() {
    if (!currentTpl) return;
    // 自动从 total_amount 提取数字并转为中文大写（用于 {total_amount_cn}）
    var rawAmount = parseFloat(String(printData.total_amount).replace(/[¥,\s]/g, ''));
    if (!isNaN(rawAmount)) {
        printData.total_amount_cn = numToCny(rawAmount);
    } else {
        printData.total_amount_cn = '';
    }
    var html = currentTpl.content;
    // 含税单价（2026-11-11 替换式）：勾含税时把模板表头的「单价/价格」改成「含税单价/含税价格」；
    // 用户改过其它列头字样则不动，数据仍正确
    if (<?= $oTaxPrice ? 'true' : 'false' ?>) {
        html = html.replace(/>(\s*)(单价|价格)(\s*)</g, '>$1含税$2$3<');
    }
    for (var k in printData) {
        var v = String(printData[k] == null ? '' : printData[k]);
        // 总备注可能分行：HTML 会把换行折叠成空格，转成 <br> 打印出来才能正常分行
        if (k === 'remark') v = v.replace(/\n/g, '<br>');
        // 用函数形式返回替换值：避免值里的 $& / $1 被当成正则捕获组引用而丢失
        html = html.replace(new RegExp('\\{'+k+'\\}', 'g'), function(){ return v; });
    }
    html = html.replace(/\{items\}/g, buildItemsHtml(printItems, currentTpl.content));
    document.getElementById('printContent').innerHTML = html;
}
if (currentTpl) renderPrintContent();

<?php if (isset($_GET['print']) && $_GET['print']=='1'): ?>
// 来自打印按钮，高亮提示用户可以模版选择和打印
setTimeout(function(){ renderPrintContent(); }, 300);
<?php endif; ?>
function printOutstock() {
    if (!currentTpl) return;
    var outstockIsCancelled = <?= ($outstock['status'] ?? '') === 'cancelled' ? 'true' : 'false' ?>;
    // 先异步准备好商品图片（压缩后的 dataURL），再执行打印
    runPrintAction(function () {
    renderPrintContent();
    var win = window.open('', '_blank', 'width=900,height=600');
    win.document.write('<html><head><title>销售出库单打印</title>');
    win.document.write('<style>body{font-family:SimSun,Arial;padding:10px;color:#000;background:#fff;margin:0;}*{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important;color-adjust:exact!important;}table{border-collapse:collapse;width:100%;}table th,table td{border:1px solid #000;padding:5px;text-align:center;font-size:12px;vertical-align:middle;}table th{font-weight:bold;}@media print{body{padding:0;margin:0;}.noprint{display:none;}}</style>');
    win.document.write('</head><body>');
    win.document.write(document.getElementById('printContent').innerHTML);
    // 已撤销单据打印水印（2026-11-15）：斜置半透明大字，打印留证时一眼可辨
    if (outstockIsCancelled) {
        win.document.write('<div style="position:fixed;top:45%;left:50%;transform:translate(-50%,-50%) rotate(-25deg);font-size:72px;font-weight:bold;color:rgba(150,150,150,0.18);border:6px solid rgba(150,150,150,0.18);padding:8px 40px;pointer-events:none;white-space:nowrap;">已撤销</div>');
    }
    win.document.write('</body></html>');
    win.document.close();
    setTimeout(function(){win.print();}, 500);
    }, { items: printItems, ids: ['btnPrint'] });
}
</script>

<?php
// 彻底删除已撤销的出库单（2026-11-15）：仅 admin，与列表页同逻辑（库存已在撤销时回滚）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'hard_delete') {
    csrf_verify();
    if (!$isAdmin) { die('无权限：彻底删除仅管理员可操作'); }
    if (($outstock['status'] ?? '') !== 'cancelled') { die('只能彻底删除「已撤销」的出库单'); }
    $pdo->beginTransaction();
    $rbId = 0;
    try {
        $rbId = recycle_bin_capture_outstock($pdo, $id, 'outstock_view.php:hard_delete');
        $pdo->prepare("DELETE FROM sales_outstock_items WHERE outstock_id=?")->execute([$id]);
        try { $pdo->prepare("DELETE FROM sales_outstock_paylogs WHERE outstock_id=?")->execute([$id]); } catch (Exception $e) {}
        $pdo->prepare("DELETE FROM doc_fees WHERE doc_type='outstock' AND doc_id=?")->execute([$id]);
        $pdo->prepare("DELETE FROM sales_outstocks WHERE id=?")->execute([$id]);
        recycle_bin_record_sales_post_delete($pdo, $rbId, 'sales_outstock');
        add_log(get_user_id(), 'delete', 'sales_outstock', "彻底删除已撤销出库单: {$outstock['bill_no']}(ID:$id)（已入回收站 #$rbId）");
        $pdo->commit();
        flash_set('已彻底删除出库单：' . $outstock['bill_no'] . '（可从回收站恢复）', 'success');
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        recycle_bin_rollback_capture($rbId);
        flash_set('删除失败：' . $e->getMessage());
    }
    redirect('outstock.php');
}

// 业务类型标记（2026-11-28 方案C）：仅 admin，补标/撤销「抵账出库」——修复历史单据用，不用跑 SQL
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'set_biz_type') {
    csrf_verify();
    if (!$isAdmin) { die('无权限：抵账标记仅管理员可操作'); }
    $newBiz = (($_POST['biz_type'] ?? '') === 'barter') ? 'barter' : 'normal';
    $pdo->prepare("UPDATE sales_outstocks SET biz_type=? WHERE id=?")->execute([$newBiz, $id]);
    add_log(get_user_id(), 'update', 'sales_outstock', ($newBiz === 'barter' ? '标记抵账出库: ' : '取消抵账标记: ') . $outstock['bill_no'] . "(ID:$id)");
    flash_set($newBiz === 'barter' ? '已标记为抵账出库（不计销售额）' : '已取消抵账标记（重新计入销售额）', 'success');
    redirect('outstock_view.php?id=' . $id);
}

// 历史收款状态一键修正（2026-11-14 方案A）：老出库单创建时一律落「未付款」，而收款发生在
// 出库之前时订单状态后续不再变化、自动联动永远不触发 → 存储状态与订单实际收款脱节。
// 这里按订单实际收款重算并写变更记录；只在本页提示时才可能出现，不批量刷库、不覆盖手动设置
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'fix_pay') {
    csrf_verify();
    if (!$canReceive) { die('无权限'); }
    // 已撤销单据只读（2026-11-15）：服务端兜底
    if (($outstock['status'] ?? '') === 'cancelled') { die('已撤销的出库单不可修改收款状态（单据仅供查看留痕）'); }
    $stFix = $pdo->prepare("SELECT total_amount, received_amount FROM sales_orders WHERE id=?");
    $stFix->execute([intval($outstock['order_id'])]);
    $oFix = $stFix->fetch();
    if ($oFix) {
        $recvFix = floatval($oFix['received_amount']);
        $totFix  = floatval($oFix['total_amount']);
        $newFix = ($totFix > 0 && $recvFix >= $totFix - 0.01) ? 'paid_full' : ($recvFix > 0.01 ? 'paid_deposit' : 'unpaid');
        $oldFix = $outstock['pay_status'] ?? 'unpaid';
        if ($newFix !== $oldFix) {
            $nowFix = date('Y-m-d H:i:s');
            $pdo->prepare("UPDATE sales_outstocks SET pay_status=?, pay_updated_at=? WHERE id=?")->execute([$newFix, $nowFix, $id]);
            $pdo->prepare("INSERT INTO sales_outstock_paylogs (outstock_id, from_status, to_status, remark, user_name, created_at) VALUES (?,?,?,?,?,?)")
                ->execute([$id, $oldFix, $newFix, '历史数据修正（按订单实际收款）', get_user_name(), $nowFix]);
            add_log(get_user_id(), 'update', 'sales_outstock', "修正收款状态: {$outstock['bill_no']} {$oldFix} -> {$newFix}");
        }
    }
    redirect("outstock_view.php?id=$id");
}

// 收款状态与订单实际收款是否脱节（2026-11-14 方案A）：见文件头部计算区（$payMismatch），
// 这里只保留一键修正的 POST 处理

// 处理收款状态变更
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'change_pay') {
    csrf_verify();
    if (!$canReceive) { die('<div style="text-align:center;margin-top:100px;"><h3>无权限操作</h3><p>修改收款状态需要「销售收款登记」权限，请联系管理员。</p><a href="' . htmlspecialchars(site_url('index.php')) . '">返回首页</a></div>'); }
    // 已撤销单据只读（2026-11-15）：服务端兜底——藏按钮不够，直接构造 POST 也拦住
    if (($outstock['status'] ?? '') === 'cancelled') { die('已撤销的出库单不可修改收款状态（单据仅供查看留痕）'); }
    $newStatus = $_POST['new_pay_status'] ?? '';
    $payRemark = trim($_POST['pay_remark'] ?? '');
    $oldStatus = $outstock['pay_status'] ?? 'unpaid';

    if ($newStatus && $newStatus !== $oldStatus) {
        $now = date('Y-m-d H:i:s');
        $userName = get_user_name();
        try {
            $pdo->prepare("UPDATE sales_outstocks SET pay_status=?, pay_remark=?, pay_updated_at=? WHERE id=?")->execute([$newStatus, $payRemark, $now, $id]);
            $pdo->prepare("INSERT INTO sales_outstock_paylogs (outstock_id, from_status, to_status, remark, user_name, created_at) VALUES (?,?,?,?,?,?)")->execute([$id, $oldStatus, $newStatus, $payRemark, $userName, $now]);
            add_log(get_user_id(), 'update', 'sales_outstock', "变更收款状态: {$outstock['bill_no']} {$oldStatus} -> {$newStatus}");
            redirect("outstock_view.php?id=$id");
        } catch (Exception $e) {
            error_log('Outstock paylog error: ' . $e->getMessage());
            echo '<div class="alert alert-danger">保存失败，请查看系统日志</div>';
        }
    }
}

require_once __DIR__ . '/../../includes/footer.php';
?>
