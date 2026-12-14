<?php
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/migration.php';
require_permission('sales_order');
$pdo = getDB();
run_migrations();
$id = intval($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT o.*, c.name as customer_name, c.owner_id as customer_owner_id, c.phone as customer_phone, c.address as customer_address, c.contact as customer_contact, w.name as warehouse_name, u.real_name as employee_name, u.phone as employee_phone FROM sales_orders o LEFT JOIN customers c ON o.customer_id=c.id LEFT JOIN warehouses w ON o.warehouse_id=w.id LEFT JOIN users u ON o.employee_id=u.id WHERE o.id=?");
$stmt->execute([$id]);
$order = $stmt->fetch();
if (!$order) { die('订单不存在'); }
// 单条归属校验（2026-11-25 与列表同口径）：勾了 sales_view_all 的看全部；
// 其他人：本人创建 或 客户归属本人（此前只认 isAdmin，勾权限码不生效）
$isAdmin = ($_SESSION['user_role'] ?? '') === 'admin';
if (!sales_doc_owner_ok(intval($order['user_id'] ?? 0), intval($order['customer_owner_id'] ?? 0))) {
    die('无权查看此记录');
}
// 登记收款：管理员，或被授予 sales_receive 的角色
$canReceive = $isAdmin || check_permission('sales_receive');

// 抵账出库标注（2026-11-28 方案C）：订单本身无业务类型，从关联出库单推断——
// 已确认出库全部为抵账 → 「全部抵账出库」；部分为抵账 → 「含抵账出库」（分批发货可能混合）
$orderBizBadge = '';
$stBiz = $pdo->prepare("SELECT biz_type, COUNT(*) AS c FROM sales_outstocks WHERE order_id=? AND status='confirmed' GROUP BY biz_type");
$stBiz->execute([intval($order['id'])]);
$bizMap = [];
foreach ($stBiz->fetchAll(PDO::FETCH_ASSOC) as $rB) { $bizMap[$rB['biz_type']] = intval($rB['c']); }
$barterCnt = $bizMap['barter'] ?? 0;
$normalCnt = $bizMap['normal'] ?? 0;
if ($barterCnt > 0 && $normalCnt === 0) { $orderBizBadge = 'all'; }
elseif ($barterCnt > 0) { $orderBizBadge = 'partial'; }

// 查询追踪码及打印开关
$printTracking = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='print_tracking_code'")->fetchColumn();
$printTracking = ($printTracking === false) ? '1' : $printTracking; // 默认开启
$trackingCode = null;
if ($printTracking === '1') {
    // 通过JOIN一次性查找：tracking_codes 可能通过order_id直接关联，也可能通过outstock_id间接关联
    $stmtTracking = $pdo->prepare("
        SELECT tc.tracking_no, tc.qrcode_path FROM tracking_codes tc
        LEFT JOIN sales_outstocks so ON tc.outstock_id = so.id
        WHERE tc.order_id = ? OR so.order_id = ?
        ORDER BY tc.id DESC
        LIMIT 1
    ");
    $stmtTracking->execute([$id, $id]);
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

$stmt2 = $pdo->prepare("SELECT i.*, p.name as product_name, p.sku, p.spec, p.image as product_image, p.description as product_description, u.name as unit_name FROM sales_order_items i JOIN products p ON i.product_id=p.id LEFT JOIN units u ON p.unit_id=u.id WHERE i.order_id=?");
$stmt2->execute([$id]);
$items = $stmt2->fetchAll();
// 每行的「押金总额」= 数量 × 单位押金（口径与 quote_view.php 完全一致）
// ⚠️ 明细行显示总额而不是单位押金：库里的 deposit_price 是**单位**押金，
//    直接摆出来客户会误读成「数量 10、押金 ¥500」总共只收 500，实际要收 5000。
//    库里的 deposit_price 仍是单位押金，别改它——订单表单录入的也是单位押金
foreach ($items as $k => $it) {
    $items[$k]['deposit_row_total'] = round(
        floatval($it['quantity']) * floatval($it['deposit_price'] ?? 0), 2
    );
}

// 带出租 / 含税（2026-10-26 新增）：展示口径与报价单详情页、订单表单保持一致。
// 押金与税率通常由来源报价单/合同在转订单时带入，也允许在订单上直接改。
// 用 ?? 兜底：迁移未执行时 has_rental / tax_rate、明细的 deposit_price 都还不存在
$isRental = intval($order['has_rental'] ?? 0);
$taxRate  = floatval($order['tax_rate'] ?? 0);
// 费用明细 + 整单优惠（2026-11-04）：费用走独立表 doc_fees，不进商品明细，不影响库存/排行
require_once __DIR__ . '/../../includes/doc_fees.php';
$oFees           = doc_fees_get('order', $id);
$oDiscount       = floatval($order['discount_amount'] ?? 0);
$oDiscountReason = (string)($order['discount_reason'] ?? '');
$oFeeTax       = (intval($order['fee_tax'] ?? 0) === 1 && $taxRate > 0) ? 1 : 0;
$oFeePrintHtml = doc_fees_print_html($oFees, 'detail', '费用明细', $taxRate, intval($order['tax_mode'] ?? 1), $oFeeTax);
$oDiscountHtml   = doc_discount_print_html($oDiscount, $oDiscountReason);
$sum = calc_doc_amounts(array_map(function ($it) {
    return [
        'qty'     => $it['quantity'],
        'price'   => $it['price'],
        'deposit' => $it['deposit_price'] ?? 0,
    ];
}, $items), $taxRate, doc_fees_total($oFees), $oDiscount, intval($order['tax_mode'] ?? 1), intval($order['fee_tax'] ?? 0));
$taxRateText = rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.');
// 打印明细数据（2026-11-11 替换式）：勾含税时把每行 price 换成含税单价，专供打印 items；
// $items 本身不动（详情表/合计都用它）。模板表头文字在 renderPrintContent() 里替换
$printItems = $items;
if ($taxRate > 0) {
    foreach ($printItems as $k => $pi) {
        $printItems[$k]['price'] = calc_tax_row_amount(floatval($pi['price']), 1, $taxRate, intval($order['tax_mode'] ?? 1));
    }
}
// 税额算法（2026-11-10）：价内税单据的税额/价税合计按 ÷(1−税率) 口径还原，明细金额是存库值天然正确
$taxModeLabel = (intval($order['tax_mode'] ?? 1) === 2) ? '·价内' : '·价外';
// 本订单的收款记录：一笔收款一行（含用途与备注），已作废的自动排除。
// 按核销明细关联，支持一单分多次收款；alloc_amount 是这笔落到本订单上的金额。
$stmtR = $pdo->prepare("SELECT r.id, r.bill_no, r.amount, r.pay_method, r.receipt_date, r.purpose, r.remark,
        COALESCE((SELECT SUM(a.amount) FROM receipt_allocations a WHERE a.receipt_id=r.id AND a.order_id=?),0) AS alloc_amount
    FROM receipts r
    WHERE r.status='confirmed'
      AND EXISTS (SELECT 1 FROM receipt_allocations a2 WHERE a2.receipt_id=r.id AND a2.order_id=?)
    ORDER BY r.receipt_date DESC, r.id DESC");
$stmtR->execute([$id, $id]);
$receipts = $stmtR->fetchAll();
$receiptTotal = 0.0;
foreach ($receipts as $r) { $receiptTotal += floatval($r['alloc_amount']); }
$orderBalance = floatval($order['total_amount']) - floatval($order['received_amount'] ?? 0);
// 收款用途 2026-10-23 起由管理员在「财务管理 → 收款用途」维护，这里不能再写死一份，
// 否则和 receive.php 两处迟早不一致。传 true 取「含停用」的完整列表：
// 用途被停用/删除后，历史收款记录仍要能显示当时的名称
$purposeLabels = get_receipt_purposes(true);
$payMethodLabels = ['bank'=>'银行转账','cash'=>'现金','wechat'=>'微信','alipay'=>'支付宝','other'=>'其他'];
// 该客户名下的预收款余额：登记收款时可一键抵扣本订单待收款
$customerPrepay = get_customer_prepay(intval($order['customer_id']));

// 商品图片【不在服务端转 base64】：图片多/大时会使页面 HTML 暴涨，导致详情页加载卡顿。
// 首屏只输出图片路径，打印/导出时再由前端按需转成压缩后的 dataURL（见 assets/js/print-image.js）
$statusLabels = ['draft'=>'可编辑','confirmed'=>'已锁定','shipped'=>'已出库','partial'=>'部分出库','completed'=>'已完成','cancelled'=>'已取消'];

// 确保打印模板表存在且模板已更新到最新版本
ensure_print_templates_table($pdo);
// 仅删除过时的默认模板（按名称精确匹配，不触碰用户自定义模板）
$pdo->exec("DELETE FROM print_templates WHERE type='sales_order' AND name IN ('默认销售单（含单价金额）','默认销售单（不含单价金额）') AND (content NOT LIKE '%<thead>%' OR content NOT LIKE '%{tracking_no}%')");
$existA = $pdo->query("SELECT COUNT(*) FROM print_templates WHERE type='sales_order' AND name='默认销售单（含单价金额）'")->fetchColumn();
$existB = $pdo->query("SELECT COUNT(*) FROM print_templates WHERE type='sales_order' AND name='默认销售单（不含单价金额）'")->fetchColumn();
if ($existA == 0) {
    $defaultTplA = '<div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:16px;"><div style="flex:1;text-align:center;"><h2>{company_name}</h2><h3>销售单</h3></div><div style="flex-shrink:0;">{tracking_no}</div></div><div style="margin-bottom:12px;"><span>单号：{bill_no}</span><span style="margin-left:24px;">日期：{bill_date}</span></div><div style="margin-bottom:12px;"><span>客户：{customer_name}</span><span style="margin-left:24px;">电话：{customer_phone}</span></div><div style="margin-bottom:12px;"><span>地址：{customer_address}</span><span style="margin-left:24px;">仓库：{warehouse_name}</span></div><table border="1" cellspacing="0" cellpadding="6" style="border-collapse:collapse;width:100%;"><thead><tr><th>序号</th><th>商品名称</th><th>规格</th><th>单位</th><th>数量</th><th>单价</th><th>金额</th><th>备注</th></tr></thead><tbody>{items}</tbody><tfoot><tr><td colspan="7" align="right"><strong>合计金额：</strong></td><td>{total_amount}</td></tr></tfoot></table>{fee_rows}{discount_row}<div style="margin-top:16px;display:flex;justify-content:space-between;"><span>制单人：{user_name}</span><span>打印时间：' . date('Y-m-d H:i:s') . '</span></div>';
    $pdo->prepare("INSERT INTO print_templates (name,type,content,is_default) VALUES (?,?,?,1)")->execute(['默认销售单（含单价金额）','sales_order',$defaultTplA]);
}
if ($existB == 0) {
    $defaultTplB = '<div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:16px;"><div style="flex:1;text-align:center;"><h2>{company_name}</h2><h3>销售单（送货单）</h3></div><div style="flex-shrink:0;">{tracking_no}</div></div><div style="margin-bottom:12px;"><span>单号：{bill_no}</span><span style="margin-left:24px;">日期：{bill_date}</span></div><div style="margin-bottom:12px;"><span>客户：{customer_name}</span><span style="margin-left:24px;">电话：{customer_phone}</span></div><div style="margin-bottom:12px;"><span>地址：{customer_address}</span><span style="margin-left:24px;">仓库：{warehouse_name}</span></div><table border="1" cellspacing="0" cellpadding="6" style="border-collapse:collapse;width:100%;"><thead><tr><th>序号</th><th>商品名称</th><th>规格</th><th>单位</th><th>数量</th><th>备注</th></tr></thead><tbody>{items}</tbody></table><div style="margin-top:40px;display:flex;justify-content:space-between;flex-wrap:wrap;"><span>制单人：{user_name}</span><span>审核人：___________</span><span>客户签字：___________</span><span>业务签字：___________</span></div>';
    $pdo->prepare("INSERT INTO print_templates (name,type,content,is_default) VALUES (?,?,?,0)")->execute(['默认销售单（不含单价金额）','sales_order',$defaultTplB]);
}

// 自动初始化"产品项目方案单"模板（type=quote）
$existQuote = $pdo->prepare("SELECT COUNT(*) FROM print_templates WHERE name='产品项目方案单（含图片+描述）'");
$existQuote->execute();
if ($existQuote->fetchColumn() == 0) {
    $quoteTplContent = '<div style="font-family:SimSun,Arial;padding:10px;max-width:900px;margin:0 auto;color:#000;">'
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
            ->execute(['产品项目方案单（含图片+描述）', 'quote', $quoteTplContent]);
    } catch (Exception $e) {
        // 模板初始化失败不应阻断详情页（打印模板可在「打印模板」页面另行维护）
        error_log('print_templates quote init failed: ' . $e->getMessage());
    }
}

// 获取所有打印模板
$templates = $pdo->query("SELECT * FROM print_templates ORDER BY type, is_default DESC, id ASC")->fetchAll();
$selectedTplId = intval($_GET['tpl_id'] ?? 0);
if ($selectedTplId > 0) {
    $stmt3 = $pdo->prepare("SELECT * FROM print_templates WHERE id=?");
    $stmt3->execute([$selectedTplId]);
    $tpl = $stmt3->fetch();
} else {
    // 优先使用 sales_order 类型的默认模板
    $tpl = $pdo->query("SELECT * FROM print_templates WHERE is_default=1 AND type='sales_order' LIMIT 1")->fetch();
    if (!$tpl) $tpl = $pdo->query("SELECT * FROM print_templates WHERE is_default=1 AND type='sales_outstock' LIMIT 1")->fetch();
    if (!$tpl) $tpl = $pdo->query("SELECT * FROM print_templates WHERE is_default=1 LIMIT 1")->fetch();
}
if (!$tpl && $templates) $tpl = $templates[0];

$companyName = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_name'")->fetchColumn() ?: SITE_NAME;
$companyAddress = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_address'")->fetchColumn() ?: '';
$companyPhone = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_phone'")->fetchColumn() ?: '';
?>

<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-eye"></i> 销售订单详情</h1>
    <div class="page-actions">
        <?php if ($canReceive && floatval($order['total_amount']) - floatval($order['received_amount'] ?? 0) > 0.005): ?>
        <a class="btn btn-success" href="../finance/receive.php?order_id=<?=$order['id']?>&back=<?=urlencode('modules/sales/order_view.php?id='.$id)?>"><i class="fa-solid fa-money-bill-wave"></i> 登记收款</a>
        <?php endif; ?>
        <div style="display:flex;align-items:center;gap:4px;">
            <select id="tplSelect" class="form-control" style="width:auto;display:inline-block;" onchange="selectTpl(this.value)">
                <?php 
                $typeLabels = ['sales_order'=>'销售单','sales_outstock'=>'销售出库单','purchase_order'=>'采购单','purchase_instock'=>'采购入库单','quote'=>'报价方案单','product_catalog'=>'产品目录'];
                foreach ($templates as $tp): ?>
                <option value="<?=$tp['id']?>" <?=($tpl && $tpl['id']==$tp['id'])?'selected':''?>><?=htmlspecialchars($tp['name'])?> [<?=$typeLabels[$tp['type']]??$tp['type']?>]<?=$tp['is_default']?' ★':''?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-outline" id="btnPrint" onclick="printOrder()"><i class="fa-solid fa-print"></i> 打印</button>
        </div>
        <a href="order.php" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> 返回</a>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h3 class="card-title">销售订单 #<?= $order['bill_no'] ?></h3>
        <span class="badge badge-<?= ['draft'=>'warning','confirmed'=>'info','shipped'=>'success','cancelled'=>'gray'][$order['status']] ?? 'gray' ?>"><?= $statusLabels[$order['status']] ?? $order['status'] ?></span>
        <?php if ($orderBizBadge === 'all'): ?>
        <?php // 抵账标注（2026-11-28 方案C）：该订单的出库单均为抵账出库，不计销售额 ?>
        <span class="badge badge-warning" title="该订单的出库单均为抵账/非销售出库，不计入销售额统计"><i class="fa-solid fa-tag"></i> 全部抵账出库·不计销售额</span>
        <?php elseif ($orderBizBadge === 'partial'): ?>
        <span class="badge badge-warning" title="该订单部分出库单为抵账出库，抵账部分不计入销售额统计"><i class="fa-solid fa-tag"></i> 含抵账出库</span>
        <?php endif; ?>
        <?php if ($order['status'] !== 'cancelled' && get_user_role() === 'admin'): ?>
        <a href="order_cancel.php?id=<?= intval($order['id']) ?>" class="btn btn-sm btn-outline" style="color:var(--danger);border-color:var(--danger);">取消订单</a>
        <?php endif; ?>
        <?php if ($order['status'] === 'cancelled' && !empty($order['cancel_reason'])): ?>
        <span style="font-size:12px;color:var(--danger);margin-left:8px;">取消原因：<?= htmlspecialchars($order['cancel_reason']) ?></span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <?php if ($order['status'] === 'cancelled'): ?>
        <?php // 已取消订单只读横幅（2026-11-15）：款项已按取消时指定方式处理（退款/转预收款） ?>
        <div style="background:var(--gray-100,#f3f4f6);border:1px solid var(--gray-300);border-radius:6px;padding:8px 12px;margin-bottom:14px;color:var(--gray-600);font-size:13px;">
            <i class="fa-solid fa-ban"></i> <strong>该订单已取消</strong>，仅供查看留痕；取消时名下收款已按指定方式处理（退款或转预收款）。
        </div>
        <?php endif; ?>
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;margin-bottom:20px;">
            <div><strong>客户：</strong><?= customer_link($order['customer_id'] ?? 0, $order['customer_name']) ?></div>
            <div><strong>仓库：</strong><?= htmlspecialchars($order['warehouse_name']?:'-') ?></div>
            <div><strong>业务员：</strong><?= htmlspecialchars($order['employee_name']?:'-') ?></div>
            <div><strong>订单日期：</strong><?= $order['order_date'] ?></div>
            <div><strong>预计交货：</strong><?= $order['delivery_date']?:'-' ?></div>
            <div><strong>已收金额：</strong><span style="color:var(--success)">¥<?= format_money($order['received_amount']) ?></span></div>
            <div><strong>待收金额：</strong><span style="color:var(--warning);font-weight:bold;">¥<?= format_money(max(0, $orderBalance)) ?></span></div>
            <?php
            // 折让审核中提示（2026-11-15 方案三）：销售的返款折让申请在管理员批准前不落账，
            // 这里提示"还有一笔折让在审批"，避免订单显示差额被误解为没收够
            $stRbo = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM receipt_rebate_applies WHERE order_id=? AND status='pending'");
            $stRbo->execute([intval($order['id'])]);
            $rebatePending = floatval($stRbo->fetchColumn());
            if ($rebatePending > 0.005): ?>
            <div><strong>折让审核中：</strong><span style="color:var(--info)">¥<?= format_money($rebatePending) ?>（待管理员审批，批准后计入已收）</span></div>
            <?php endif; ?>
        </div>
        <?php if (trim($order['site_condition'] ?? '') !== ''): ?>
        <div style="margin-bottom:20px;padding:10px 14px;background:var(--gray-50);border-radius:6px;font-size:13px;">
            <strong>场地情况：</strong><span class="pre-wrap"><?= nl2br(htmlspecialchars($order['site_condition'])) ?></span>
        </div>
        <?php endif; ?>
        <div class="table-container"><table>
            <thead><tr><th style="width:52px;">图片</th><th>#</th><th>SKU</th><th>商品名称</th><th>规格</th><th>单位</th><th>数量</th><th><?= $taxRate > 0 ? '含税单价' : '单价' ?></th><?php if ($isRental): ?><th>押金(¥)</th><?php endif; ?><th>金额</th><th>备注</th></tr></thead>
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
                <td><?=$i++?></td><td><?=$item['sku']?></td><td><?=htmlspecialchars($item['product_name'])?></td><td><?=$item['spec']?:'-'?></td><td><?=$item['unit_name']?:'-'?></td><td><?=$item['quantity']?></td><td>¥<?=format_money($taxRate > 0 ? calc_tax_row_amount(floatval($item['price']), 1, $taxRate, intval($order['tax_mode'] ?? 1)) : $item['price'])?></td><?php // 显示该行的押金【总额】（数量 × 单位押金） ?><?php if ($isRental): ?><td><?= floatval($item['deposit_row_total'] ?? 0) > 0 ? '¥'.format_money($item['deposit_row_total']) : '<span style="color:var(--gray-400);">—</span>' ?></td><?php endif; ?><td>¥<?=format_money($item['amount'])?></td><td><?=htmlspecialchars($item['remark']??'')?:'-'?></td></tr>
                <?php endforeach; ?>
            </tbody>
            <?php // 合计区顺序与显隐规则，与 order_form.php / quote_view.php【完全一致】（2026-10-26 定稿，2026-11-04 加费用/优惠）：
                  //   货款小计 → 押金合计 → 税额 → 价税合计（商品） → 费用合计 → 整单优惠 → 本单合计总金额
                  //   本单合计总金额始终显示；货款小计/税额仅含税时显示；押金合计仅带出租时显示；
                  //   价税合计（商品）含税或有费用/优惠时显示；费用合计/整单优惠为 0 时整行不出现 ?>
            <tfoot>
                <?php if ($taxRate > 0): ?>
                <tr><td colspan="<?= $isRental ? 9 : 8 ?>" class="text-right">货款小计：</td><td>¥<?= format_money($sum['goods']) ?></td><td></td></tr>
                <?php endif; ?>
                <?php if ($isRental): ?>
                <tr><td colspan="<?= $isRental ? 9 : 8 ?>" class="text-right">押金合计 <small style="color:var(--gray-500);font-weight:400;">（押金需退还）</small>：</td><td>¥<?= format_money($sum['deposit']) ?></td><td></td></tr>
                <?php endif; ?>
                <?php if ($taxRate > 0): ?>
                <tr><td colspan="<?= $isRental ? 9 : 8 ?>" class="text-right">税额（<?= htmlspecialchars($taxRateText . $taxModeLabel) ?>%）：</td><td>¥<?= format_money($sum['tax']) ?></td><td></td></tr>
                <?php endif; ?>
                <?php if ($taxRate > 0 || $sum['fees'] > 0 || $sum['discount'] > 0): ?>
                <tr><td colspan="<?= $isRental ? 9 : 8 ?>" class="text-right">价税合计（商品）：</td><td>¥<?= format_money($sum['subtotal']) ?></td><td></td></tr>
                <?php endif; ?>
                <?php if ($sum['fees'] > 0): ?>
                <tr><td colspan="<?= $isRental ? 9 : 8 ?>" class="text-right">费用合计<?= $oFeeTax ? '（含税）' : '' ?>：</td><td>¥<?= format_money($sum['fees']) ?></td><td></td></tr>
                <?php endif; ?>
                <?php if ($sum['discount'] > 0): ?>
                <tr><td colspan="<?= $isRental ? 9 : 8 ?>" class="text-right">整单优惠<?= $oDiscountReason !== '' ? '（' . htmlspecialchars($oDiscountReason, ENT_QUOTES, 'UTF-8') . '）' : '' ?>：</td><td style="color:var(--danger)">−¥<?= format_money($sum['discount']) ?></td><td></td></tr>
                <?php endif; ?>
                <?php // 本单合计总金额 = 价税合计 + 押金（对客口径）。
                      // ⚠️ 收款核销仍按上面的「价税合计」：押金进了订单也不是货款，
                      //    它走客户预收池，退押金时从预收池出、不冲减订单已收 ?>
                <tr><td colspan="<?= $isRental ? 9 : 8 ?>" class="text-right"><strong>本单合计总金额：</strong></td><td><strong style="color:var(--danger)">¥<?= format_money($sum['grand']) ?></strong></td><td></td></tr>
            </tfoot>
        </table>
        <?php // 费用明细逐项列出（2026-11-04）：合计行只给总数，具体哪几笔在这里看 ?>
        <?php if ($oFees): ?>
        <div style="padding:10px 14px;font-size:13px;color:#334155;border-top:1px dashed var(--gray-200);">
            <strong>费用明细：</strong>
            <?php
                $feeParts = [];
                foreach ($oFees as $f) {
                    $feeParts[] = htmlspecialchars($f['fee_name'], ENT_QUOTES, 'UTF-8') . ' ¥' . format_money($f['amount'])
                        . (!empty($f['remark']) ? '（' . htmlspecialchars($f['remark'], ENT_QUOTES, 'UTF-8') . '）' : '');
                }
                echo implode('　', $feeParts);
            ?>
            <span style="color:var(--gray-500);">（已计入合计，不占商品明细、不影响库存）</span>
        </div>
        <?php endif; ?>
        </div>
        <?php if ($order['remark']): ?><div class="mt-2"><strong>总备注：</strong><?= nl2br(htmlspecialchars($order['remark'])) ?></div><?php endif; ?>
    </div>
</div>

<!-- 收款记录：一单一目了然，定金/尾款分几次收的一看就懂 -->
<div class="card">
    <div class="card-header">
        <h3 class="card-title">收款记录</h3>
        <span style="font-size:13px;color:var(--gray-600);">订单金额 ¥<?=format_money($order['total_amount'])?> ｜ 已收 <strong style="color:var(--success)">¥<?=format_money($order['received_amount'])?></strong> ｜ 待收 <strong style="color:var(--warning)">¥<?=format_money(max(0,$orderBalance))?></strong></span>
    </div>
    <div class="card-body" style="padding:0;"><div class="table-container">
        <?php if ($customerPrepay > 0.005): ?>
        <div style="padding:10px 12px;font-size:13px;background:var(--gray-100);">
            该客户名下有预收款 <strong style="color:var(--success)">¥<?=format_money($customerPrepay)?></strong>，登记收款时可一键抵扣本订单待收款。
        </div>
        <?php endif; ?>
        <table>
            <thead><tr><th>收款单号</th><th>日期</th><th>本次收款</th><th>其中冲抵本单</th><th>用途</th><th>方式</th><th>备注</th></tr></thead>
            <tbody>
            <?php if ($receipts): foreach ($receipts as $r): ?>
                <tr>
                    <td><a href="../finance/receive.php" style="color:var(--primary);"><?=htmlspecialchars($r['bill_no'])?></a></td>
                    <td><?=format_datetime_short($r['receipt_date'])?></td>
                    <td>¥<?=format_money($r['amount'])?></td>
                    <td style="color:var(--success);">¥<?=format_money($r['alloc_amount'])?></td>
                    <td><?php $p=$r['purpose']??''; $pLabel=receipt_purpose_label($p, $purposeLabels); if ($pLabel!==''): ?><span class="badge badge-<?= $p==='deposit'?'warning':($p==='balance'?'info':'gray') ?>"><?=htmlspecialchars($pLabel)?></span><?php else: ?><span style="color:var(--gray-500);">—</span><?php endif; ?></td>
                    <td><?=$payMethodLabels[$r['pay_method']] ?? htmlspecialchars($r['pay_method'])?></td>
                    <td style="white-space:pre-line;"><?=htmlspecialchars($r['remark'] ?: '-')?></td>
                </tr>
            <?php endforeach; else: ?>
                <tr><td colspan="7"><div class="empty-state"><i class="fa-solid fa-money-bill-wave"></i><p>暂无收款记录</p></div></td></tr>
            <?php endif; ?>
            </tbody>
            <?php if ($receipts): ?>
            <tfoot><tr><td colspan="3" class="text-right"><strong>合计：</strong></td><td><strong>¥<?=format_money($receiptTotal)?></strong></td><td colspan="3"></td></tr></tfoot>
            <?php endif; ?>
        </table>
    </div></div>
</div>

<!-- 打印区域 -->
<div id="printContent" style="display:none;"></div>

<script>
// 商品明细数据（2026-11-11 替换式：勾含税时 PHP 已把 price 换成含税单价）
var printItems = <?= json_encode($printItems, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;

// 数字转中文大写金额（用于 {total_amount_cn} 变量）
// numToCny 已抽取为全站唯一实现：assets/js/num-cny.js
// （由 includes/header.php 在页面 head 里引入，本页不再内联定义，避免多份副本算出不同结果）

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
        // 押金：打印模板的「押金」列（由 print_tpl_deposit_tax 迁移加到模板里）。
        // 不带出租时该列会在 renderPrintContent() 里被整列删掉，这里留着映射不影响。
        // ⚠️ 指向 deposit_row_total（该行押金【总额】= 数量 × 单位押金），不是 deposit_price：
        //    印单位押金会让客户误以为那就是整行的押金总额
        '押金':'deposit_row_total',
        '产品图片':'__image__','描述':'__description__'
    };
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
                // 押金也是金额，与单价/金额同样加 ¥ 和千分位，免得同一张表里金额格式不一致
                if (field === 'price' || field === 'amount' || field === 'deposit_row_total') val = '¥' + Number(val).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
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
    bill_no: '<?= js_escape($order['bill_no']) ?>',
    bill_date: '<?= js_escape($order['order_date']) ?>',
    customer_name: '<?= js_escape($order['customer_name']??'') ?>',
    customer_phone: '<?= js_escape($order['customer_phone']??'') ?>',
    customer_address: '<?= js_escape($order['customer_address']??'') ?>',
    customer_contact: '<?= js_escape($order['customer_contact']??'') ?>',
    warehouse_name: '<?= js_escape($order['warehouse_name']??'') ?>',
    employee_name: '<?= js_escape($order['employee_name']??'') ?>',
    employee_phone: '<?= js_escape($order['employee_phone']??'') ?>',
    // ⚠️ 打印的「小写合计 / 大写合计」用【本单合计总金额】（价税合计 + 押金），不是财务口径的
    //    total_amount：订单给客户看的是要付的总数。财务口径（价税合计、不含押金）留给收款核销与应收。
    //    下面 {total_amount_cn} 是从这个字段自动提取数字转大写的，会跟着一起变成 12 万那个数
    total_amount: '¥<?= format_money($sum['grand']) ?>',
    total_amount_cn: '',
    // 费用明细块与整单优惠行（2026-11-04）：没有费用/优惠时是空字符串，模板里无痕。
    // ⚠️ 默认销售单模板已加 {fee_rows} / {discount_row}；改造前生成/改过的模板需手工加
    fee_rows: <?= json_encode($oFeePrintHtml, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
    discount_row: <?= json_encode($oDiscountHtml, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
    fee_total: '<?= number_format($sum['fees'], 2, '.', '') ?>',
    discount_amount: '<?= number_format($sum['discount'], 2, '.', '') ?>',
    remark: '<?= js_escape($order['remark']??'') ?>',
    user_name: '<?= js_escape(get_user_name()) ?>',
    company_name: '<?= js_escape($companyName ?? SITE_NAME) ?>',
    company_address: '<?= js_escape($companyAddress) ?>',
    company_phone: '<?= js_escape($companyPhone) ?>',
    tracking_no: '<?= js_escape($trackingNoHtml) ?>',
    // 带出租 / 含税（2026-10-26 新增）：打印模板用它们决定「押金」列与摘要行是否出现
    has_rental: <?= $isRental ? 1 : 0 ?>,
    tax_rate: <?= $taxRate ?>,
    // 摘要行只留两项：「货款合计」显示的是【商品价税合计】（不含费用、未扣优惠——
    // 费用和优惠各自在 {fee_rows} / {discount_row} 里单列，这样加减关系才对得上）
    pay_total: '¥<?= format_money($sum['subtotal']) ?>',
    deposit_total: '¥<?= format_money($sum['deposit']) ?>',
    tax_summary: ''   // 打印时动态生成，见 renderPrintContent()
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
    // 不带出租时把模板里的「押金」列删掉：明细行是按表头列名生成的，表头却写死在模板里，
    // 不先删 <th> 就会多出一个空列，整张明细表错位
    if (printData.has_rental != 1) {
        html = html.replace(/<th[^>]*>\s*押金\s*<\/th>/gi, '');
    }
    // 含税单价（2026-11-11 替换式）：勾含税时把模板表头的「单价/价格」改成「含税单价/含税价格」
    //（模板里已是「含税单价」不会被二次替换——字样前不是 > 开头）。用户改过其它列头字样则不动，数据仍正确
    if (<?= $taxRate > 0 ? 'true' : 'false' ?>) {
        html = html.replace(/>(\s*)(单价|价格)(\s*)</g, '>$1含税$2$3<');
    }
    // 摘要行只留「货款合计 / 押金合计」两项（2026-10-26 定稿）：
    // 「货款合计」显示【价税合计】，与「押金合计」相加正好等于上面的本单合计总金额。
    // 不带出租时整个置空：无押金时「货款合计」就等于总额，写出来是重复，
    // 老订单打印出来必须和改造前一模一样，不能凭空多出一行
    if (printData.has_rental == 1) {
        printData.tax_summary = '货款合计：' + printData.pay_total + '　　押金合计：' + printData.deposit_total;
    } else {
        printData.tax_summary = '';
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

function printOrder() {
    if (!currentTpl) return;
    // 先异步准备好商品图片（压缩后的 dataURL），再执行打印
    runPrintAction(function () {
    renderPrintContent();
    var win = window.open('', '_blank', 'width=900,height=600');
    win.document.write('<html><head><title>销售单打印</title>');
    win.document.write('<style>body{font-family:SimSun,Arial;padding:10px;color:#000;background:#fff;margin:0;}*{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important;color-adjust:exact!important;}table{border-collapse:collapse;width:100%;}table th,table td{border:1px solid #000;padding:5px;text-align:center;font-size:12px;vertical-align:middle;}table th{font-weight:bold;}@media print{body{padding:0;margin:0;}.noprint{display:none;}}</style>');
    win.document.write('</head><body>');
    win.document.write(document.getElementById('printContent').innerHTML);
    win.document.write('</body></html>');
    win.document.close();
    setTimeout(function(){win.print();}, 500);
    }, { items: printItems, ids: ['btnPrint'] });
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
