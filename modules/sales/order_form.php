<?php
require_once __DIR__ . '/../../includes/header.php';
require_permission('sales_order');
$pdo = getDB();
require_once __DIR__ . '/../../includes/migration.php';
run_migrations();

$id = intval($_GET['id'] ?? 0);
$order = null;
$items = [];

if ($id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM sales_orders WHERE id=?");
    $stmt->execute([$id]);
    $order = $stmt->fetch();
    if (!$order) die('订单不存在');
    // 仅admin可以编辑订单
    if ($_SESSION['user_role'] !== 'admin') die('仅管理员可编辑订单。<a href="order.php">返回列表</a>');
    // 非draft状态不允许编辑
    if ($order['status'] !== 'draft') {
        die('该订单已确认或已出库，无法编辑。<a href="order.php">返回列表</a>');
    }
    $stmt = $pdo->prepare("SELECT i.*, p.name as product_name, p.sku, p.spec, p.unit_id, u.name as unit_name FROM sales_order_items i JOIN products p ON i.product_id=p.id LEFT JOIN units u ON p.unit_id=u.id WHERE i.order_id=?");
    $stmt->execute([$id]);
    $items = $stmt->fetchAll();
}

// 带出租 / 含税（2026-10-26 新增）：口径与销售报价单**完全一致**，见 calc_doc_amounts()。
// 订单的押金与税率通常由来源报价单/合同带入（见 quote.php、contract_view.php 的转订单），
// 也允许在订单上直接改 —— 用户明确要求订单侧也要有（Q3 选 A）。
// 用 ?? 兜底：迁移未执行时 has_rental / tax_rate、明细的 deposit_price 都还不存在
$isRental   = $order ? intval($order['has_rental'] ?? 0) : 0;
$curTaxRate = $order ? floatval($order['tax_rate'] ?? 0) : 0;
if ($curTaxRate < 0) $curTaxRate = 0;
$includeTax = $curTaxRate > 0 ? 1 : 0;
$curTaxRateText = rtrim(rtrim(number_format($curTaxRate, 2, '.', ''), '0'), '.');
// 税额算法（2026-11-10）：1=价外税 ×(1+税率) 2=价内税 ÷(1−税率)，转单时继承来源报价单，老订单默认价外
$curTaxMode = ($order && intval($order['tax_mode'] ?? 1) === 2) ? 2 : 1;
// 费用明细是否计税（2026-11-10 方案 A）：1=费用行是不含税价，算含税并入税额行；0=含税原值直加（老单据）
$curFeeTax = ($order && intval($order['fee_tax'] ?? 0) === 1) ? 1 : 0;
// 费用明细 + 整单优惠（2026-11-04）：费用走独立表 doc_fees，不进商品明细 —— 不影响库存/出库/商品排行
require_once __DIR__ . '/../../includes/doc_fees.php';
$curFees           = $order ? doc_fees_get('order', $id) : [];
$curDiscount       = $order ? floatval($order['discount_amount'] ?? 0) : 0.0;
$curDiscountReason = $order ? (string)($order['discount_reason'] ?? '') : '';
$feeItemNames      = get_fee_item_names();

// 首屏的合计区数字：PHP 先算一遍，否则「货款小计 / 税额 / 押金合计 / 本单合计」在页面加载完、
// JS 的 calcTotal() 跑之前会一直显示占位值 0.00，编辑已有订单时一眼就看见
$initSum = calc_doc_amounts(array_map(function ($it) {
    return [
        'qty'     => $it['quantity'],
        'price'   => $it['price'],
        'deposit' => $it['deposit_price'] ?? 0,
    ];
}, $items), $curTaxRate, doc_fees_total($curFees), $curDiscount, $curTaxMode, $curFeeTax);

$isAdmin = ($_SESSION['user_role'] ?? '') === 'admin';

// 客户下拉显示「名称 + 电话」（同名客户靠电话区分），电话单独取一份；
// $customers 仍保持 id=>name 结构，表单回填等既有代码不用跟着改
$customers = [];
$customerPhones = [];
if ($isAdmin) {
    $stmt = $pdo->query("SELECT id, name, phone FROM customers WHERE status=1 ORDER BY id");
} else {
    $stmt = $pdo->prepare("SELECT id, name, phone FROM customers WHERE status=1 AND owner_id=? ORDER BY id");
    $stmt->execute([get_user_id()]);
}
foreach ($stmt->fetchAll() as $c) {
    $customers[$c['id']] = $c['name'];
    $customerPhones[$c['id']] = $c['phone'] ?? '';
}

// 预选客户（2026-10-16 新增）：?customer_id=X，从 CRM 客户详情页「新建销售订单」跳过来时自动带出。
//   这个参数以前传了也不生效 —— 表单只在编辑（$order 有值）时回填客户，新建永远空白。
//   逻辑与 quote_form.php 保持一致：编辑以单据自身客户为准，仅新建吃 URL 参数；
//   客户不在上面那个可选范围时要补进 $customers，否则名称回填不出来但隐藏域带着 id
$presetCustomerId = 0;
if ($order) {
    $presetCustomerId = intval($order['customer_id'] ?? 0);
} else {
    $presetCustomerId = intval($_GET['customer_id'] ?? 0);
}
if ($presetCustomerId && !isset($customers[$presetCustomerId])) {
    $stmtPre = $pdo->prepare("SELECT name, phone FROM customers WHERE id=?");
    $stmtPre->execute([$presetCustomerId]);
    $preRow = $stmtPre->fetch();
    if ($preRow) {
        $customers[$presetCustomerId] = $preRow['name'];
        $customerPhones[$presetCustomerId] = $preRow['phone'] ?? '';
    } else {
        $presetCustomerId = 0; // 客户不存在：不要把无效 id 带进隐藏域
    }
}

$warehouses = get_options('warehouses', 'id', 'name', 'status=1');
$employees = get_options('users', 'id', 'real_name', 'status=1');

// 出库主体（2026-11-17）：出库单打印抬头用哪套公司信息。
// 报价转的订单已由转单逻辑带出预设；手工订单默认「系统设置」，可在下拉里指定。
// NULL = 不指定，出库单打印回落系统设置 —— 老单据零变化
$signPresets = $pdo->query("SELECT id, name, company_name FROM contract_sign_presets WHERE status=1 ORDER BY sort, id")->fetchAll();
$curSignPresetId = intval($order['sign_preset_id'] ?? 0);

// 业务员：非管理员只能开自己名下的单（编辑订单本身已限定仅管理员，这里是新建场景）。
// 前端锁死下拉，保存时再强制覆盖一次，防止改 POST 挂到别人名下
$currentUid = get_user_id();
$employeeLocked = !$isAdmin;
if ($currentUid && !isset($employees[$currentUid])) {
    $stmt = $pdo->prepare("SELECT real_name FROM users WHERE id=?");
    $stmt->execute([$currentUid]);
    $currentName = $stmt->fetchColumn();
    if ($currentName) $employees[$currentUid] = $currentName;
}
$employeeValue = $order ? intval($order['employee_id'] ?? 0) : $currentUid;
if ($employeeLocked) $employeeValue = $currentUid;
// category_id 用于「添加商品」弹窗的分类筛选（2026-10-27 与报价单表单对齐）
$products = $pdo->query("SELECT id, sku, name, spec, image, sale_price, category_id, (SELECT name FROM units WHERE id=unit_id) as unit_name FROM products WHERE status=1 ORDER BY sort_order, id")->fetchAll();

// 「添加商品」弹窗里的分类下拉：只取启用的一级分类，顺带统计每个分类下有多少在售商品。
// 用 LEFT JOIN 而不是 JOIN——否则 0 个商品的分类会整个消失，换季时正是要靠它发现
// 新季节还没维护商品。（与 quote_form.php 同款查询，两边保持一致）
$categories = $pdo->query("SELECT c.id, c.name, COUNT(p.id) AS product_count
    FROM product_categories c
    LEFT JOIN products p ON p.category_id = c.id AND p.status = 1
    WHERE c.status = 1
    GROUP BY c.id, c.name
    ORDER BY c.sort_order, c.id")->fetchAll();

// 没挂到任何分类下的商品：下拉里单独给一项，方便找出来补分类
$uncategorizedCount = intval($pdo->query(
    "SELECT COUNT(*) FROM products WHERE status=1 AND IFNULL(category_id,0)=0"
)->fetchColumn());

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $oid = intval($_POST['id'] ?? 0);
    $customerId = intval($_POST['customer_id']??0);
    $warehouseId = intval($_POST['warehouse_id']??0);
    $orderDate = $_POST['order_date'] ?? date('Y-m-d');
    $deliveryDate = $_POST['delivery_date'] ?? '';
    $employeeId = intval($_POST['employee_id']??0);
    // 非管理员强制记在自己名下：前端只是禁用下拉，这里兜底防止改 POST 把单子挂给别人
    if (($_SESSION['user_role'] ?? '') !== 'admin') {
        $employeeId = get_user_id();
    }
    $remark = $_POST['remark'] ?? '';
    $pids = $_POST['product_id'] ?? [];
    $qtys = $_POST['quantity'] ?? [];
    $prices = $_POST['price'] ?? [];
    $deposits = $_POST['deposit_price'] ?? [];
    $itemRemarks = $_POST['item_remark'] ?? [];
    // 带出租 / 含税（2026-10-26 新增）：口径与报价单**完全一致**，见 calc_doc_amounts()：
    // 行金额 = 数量×单价×(1+税率)，押金单独列示、不计入总额。
    // 未勾选带出租时即便 POST 里混进押金也清零；未勾选含税时税率输入框是 disabled（不会提交）
    $hasRental = !empty($_POST['has_rental']) ? 1 : 0;
    $includeTax = !empty($_POST['include_tax']) ? 1 : 0;
    $taxRate = $includeTax ? floatval($_POST['tax_rate'] ?? 0) : 0;
    if ($taxRate < 0) $taxRate = 0;
    // 税额算法（2026-11-10）：1=价外税 ×(1+税率) 2=价内税 ÷(1−税率)。未含税强制价外；价内税率须 < 100%
    $taxMode = ($includeTax && intval($_POST['tax_mode'] ?? 1) === 2) ? 2 : 1;
    if ($taxMode === 2 && $taxRate >= 100) $taxRate = 99.99;
    // 费用是否计税（2026-11-10 方案 A）：勾了含税才认，否则费用仍是含税原值直加（老单据口径）
    $feeTax = ($includeTax && !empty($_POST['fee_tax'])) ? 1 : 0;
    // 出库主体：0/未选 = 不指定（回落系统设置），存 NULL
    $signPresetId = intval($_POST['sign_preset_id'] ?? 0) ?: null;

    try {
        // 费用明细 + 整单优惠（2026-11-04）：费用只进合计，不进 sales_order_items
        $feePost = doc_fees_from_post();
        if ($feePost['error'] !== '') throw new Exception($feePost['error'], 1);
        $feeRows = $feePost['rows'];
        $feesTotal = doc_fees_total($feeRows);
        $discount = doc_discount_from_post();
        $discountReason = trim((string)($_POST['discount_reason'] ?? ''));
        if (function_exists('mb_substr')) $discountReason = mb_substr($discountReason, 0, 100, 'UTF-8');

        $itemsData = [];
        foreach ($pids as $i => $pid) {
            $qty = floatval($qtys[$i]??0);
            $price = floatval($prices[$i]??0);
            if ($pid && $qty > 0) {
                $itemsData[] = [
                    'pid'     => intval($pid),
                    'qty'     => $qty,
                    'price'   => $price,
                    'deposit' => $hasRental ? floatval($deposits[$i] ?? 0) : 0,
                    'remark'  => $itemRemarks[$i] ?? '',
                ];
            }
        }
        // 优惠只能减商品部分，最多把商品价税合计减到 0（费用不参与优惠）
        $goodsTax = calc_doc_amounts($itemsData, $taxRate, 0, 0, $taxMode, $feeTax)['subtotal'];
        if ($discount > $goodsTax + 0.001) {
            throw new Exception('整单优惠不能超过商品价税合计 ¥' . number_format($goodsTax, 2, '.', ''), 1);
        }

        // 后端权威重算（前端 JS 的数字只作预览），行金额回填后再取合计
        $sum = calc_doc_amounts($itemsData, $taxRate, $feesTotal, $discount, $taxMode, $feeTax);
        foreach ($itemsData as $k => $it) {
            $itemsData[$k]['amount'] = calc_doc_row_amount($it['qty'], $it['price'], $taxRate, $taxMode);
        }
        $totalAmount = $sum['total'];
        if (empty($itemsData)) { $error = '请至少添加一个商品'; }
        else {
            $pdo->beginTransaction();
            if ($oid > 0) {
                $billNo = $order['bill_no'];
                $pdo->prepare("UPDATE sales_orders SET customer_id=?,warehouse_id=?,total_amount=?,has_rental=?,tax_rate=?,tax_mode=?,fee_tax=?,discount_amount=?,discount_reason=?,order_date=?,delivery_date=?,employee_id=?,remark=?,user_id=?,sign_preset_id=? WHERE id=?")
                    ->execute([$customerId,$warehouseId,$totalAmount,$hasRental,$taxRate,$taxMode,$feeTax,$discount,$discountReason,$orderDate,$deliveryDate?:null,$employeeId,$remark,doc_owner_id($employeeId),$signPresetId,$oid]);
                $pdo->prepare("DELETE FROM sales_order_items WHERE order_id=?")->execute([$oid]);
                add_log(get_user_id(), 'update', 'sales_order', "编辑销售订单: $billNo");
            } else {
                $billNo = generate_bill_no('XS');
                $pdo->prepare("INSERT INTO sales_orders (bill_no,customer_id,warehouse_id,total_amount,has_rental,tax_rate,tax_mode,fee_tax,discount_amount,discount_reason,order_date,delivery_date,employee_id,remark,user_id,created_at,sign_preset_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$billNo,$customerId,$warehouseId,$totalAmount,$hasRental,$taxRate,$taxMode,$feeTax,$discount,$discountReason,$orderDate,$deliveryDate?:null,$employeeId,$remark,doc_owner_id($employeeId),date('Y-m-d H:i:s'),$signPresetId]);
                $oid = $pdo->lastInsertId();
                add_log(get_user_id(), 'create', 'sales_order', "新建销售订单: $billNo");
            }

            // deposit_price 只作展示，不计入 amount 与订单总额（押金需退还，不进应收）
            $insStmt = $pdo->prepare("INSERT INTO sales_order_items (order_id,product_id,quantity,price,amount,deposit_price,remark) VALUES (?,?,?,?,?,?,?)");
            foreach ($itemsData as $it) { $insStmt->execute([$oid,$it['pid'],$it['qty'],$it['price'],$it['amount'],$it['deposit'],$it['remark']]); }

            // 费用行整组覆盖（先删后插），不进 sales_order_items
            doc_fees_save('order', $oid, $feeRows);

            // 归属人 = 指定业务员（管理员代建/移交），与客户归属人不一致时弹一条提示但不拦
            $notice = doc_owner_mismatch_notice($pdo, doc_owner_id($employeeId), $customerId);
            if ($notice !== '') { flash_set($notice, 'warning'); }
            $pdo->commit();
            redirect('order.php');
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Order save error: '.$e->getMessage());
        // code=1 是我们自己抛的校验提示（费用/优惠不合规），直接给用户看；其它异常不暴露细节
        $error = $e->getCode() === 1 ? $e->getMessage() : '保存失败，请稍后重试';
    }
}

// 产品数据转为JSON供JS使用
$productsJson = [];
foreach ($products as $p) {
    $productsJson[] = [
        'id' => $p['id'],
        'sku' => $p['sku'],
        'name' => $p['name'],
        'spec' => $p['spec'],
        // 图片路径在库里是 uploads/products/... ，本页位于 /modules/sales/ 下，需补 ../../ 前缀
        'image_url' => $p['image'] ? '../../' . $p['image'] : '',
        'sale_price' => floatval($p['sale_price']),
        'unit_name' => $p['unit_name'],
        // 分类筛选用：弹窗里的分类下拉按这个字段过滤（纯前端，不额外发请求）
        'category_id' => intval($p['category_id'] ?? 0),
    ];
}
?>
<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-<?= $id>0?'pen-to-square':'plus' ?>"></i> <?= $id>0?'编辑':'新增' ?>销售订单</h1>
    <a href="order.php" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> 返回列表</a>
</div>
<?php if (isset($error)): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>

<div class="card">
    <form method="post" id="orderForm">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <div class="card-body">
            <div class="form-row">
                <div class="form-group" style="position:relative;">
                    <label class="form-label">客户 <span class="required">*</span></label>
                    <input type="text" id="customerSearch" class="form-control" placeholder="输入客户名称或电话搜索..." autocomplete="off" onfocus="showCustomerDropdown()" oninput="filterCustomers()" onkeydown="handleCustomerKey(event)" value="<?= $presetCustomerId ? htmlspecialchars($customers[$presetCustomerId] ?? '') : '' ?>">
                    <input type="hidden" name="customer_id" id="customerId" value="<?= $presetCustomerId ?: '' ?>" required>
                    <div class="search-dropdown" id="customerDropdown" style="display:none;position:absolute;top:100%;left:0;right:0;max-height:260px;overflow-y:auto;background:#fff;border:1px solid var(--gray-300);border-radius:6px;z-index:100;box-shadow:0 4px 12px rgba(0,0,0,0.1);"></div>
                </div>
                <div class="form-group">
                    <label class="form-label">仓库</label>
                    <select name="warehouse_id" class="form-control">
                        <option value="0">请选择仓库</option>
                        <?php foreach($warehouses as $wid=>$wname): ?><option value="<?=$wid?>" <?=$order&&$order['warehouse_id']==$wid?'selected':''?>><?=$wname?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">业务员<?php if ($employeeLocked): ?> <span style="font-weight:400;color:var(--gray-500);font-size:12px;">（默认本人，不可修改）</span><?php endif; ?></label>
                    <?php if ($employeeLocked): ?>
                    <!-- 禁用的 select 不会随表单提交，所以真正提交的是这个隐藏域 -->
                    <input type="hidden" name="employee_id" value="<?= intval($employeeValue) ?>">
                    <select class="form-control" disabled>
                        <option selected><?= htmlspecialchars($employees[$employeeValue] ?? '未知用户') ?></option>
                    </select>
                    <?php else: ?>
                    <select name="employee_id" class="form-control">
                        <option value="0">选择业务员</option>
                        <?php foreach($employees as $eid=>$ename): ?><option value="<?=$eid?>" <?=$employeeValue==$eid?'selected':''?>><?=htmlspecialchars($ename)?></option><?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                </div>
                <div class="form-group">
                    <label class="form-label">出库主体</label>
                    <select name="sign_preset_id" class="form-control">
                        <option value="0">系统设置的公司（默认）</option>
                        <?php foreach($signPresets as $sp): ?><option value="<?=intval($sp['id'])?>" <?=$curSignPresetId===intval($sp['id'])?'selected':''?>><?=htmlspecialchars($sp['name'])?><?=trim((string)$sp['company_name'])!==''?'（'.htmlspecialchars($sp['company_name']).'）':''?></option><?php endforeach; ?>
                    </select>
                    <small style="color:var(--gray-500);">出库单打印抬头的公司名/地址；报价转单会自动带出，手工订单默认系统设置</small>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">订单日期</label>
                    <input type="date" name="order_date" class="form-control" value="<?= $order['order_date']??date('Y-m-d') ?>">
                </div>
                <div class="form-group">
                    <label class="form-label">预计交货</label>
                    <input type="date" name="delivery_date" class="form-control" value="<?= $order['delivery_date']??'' ?>">
                </div>
            </div>

            <!-- 商品明细 -->
            <div class="mt-3">
                <div class="flex-between mb-2">
                    <div style="display:flex;align-items:center;gap:14px;">
                        <label class="form-label" style="margin:0;">商品明细</label>
                        <label style="display:inline-flex;align-items:center;gap:5px;font-size:13px;font-weight:400;margin:0;cursor:pointer;"
                               title="设备出租业务：勾选后明细显示「押金」列。押金单独统计，不计入合计金额（押金需退还，不属于收入）">
                            <input type="checkbox" name="has_rental" id="hasRental" value="1" <?= $isRental ? 'checked' : '' ?> onchange="toggleRental()" style="width:auto;">
                            带出租
                        </label>
                    </div>
                    <button type="button" class="btn btn-primary btn-sm" onclick="openProductModal()"><i class="fa-solid fa-plus"></i> 添加商品</button>
                </div>
                <div class="table-container">
                    <table>
                        <?php // 押金列只在勾了「带出租」时出现，列数会变，
                              // 表头与数据行统一带 .col-deposit，由 JS 的 toggleRental() 一起显隐 ?>
                        <thead><tr><th>商品名称</th><th style="width:130px">数量</th><th style="width:110px">单价(¥)</th><th class="col-taxprice" style="width:110px;<?= $includeTax ? '' : 'display:none;' ?>" title="含税单价 = 单价 × (1+税率)（价外）或 单价 ÷ (1−税率)（价内），由系统按本单税率换算，只读">含税单价(¥)</th><?php // 录入的是【单位】押金。打印与详情页显示的是「数量 × 单位押金」的**总额**，
                              // 表头必须写清「单位」二字，否则录入的人也分不清填的是哪个数 ?>
                        <th class="col-deposit" style="width:100px;<?= $isRental ? '' : 'display:none;' ?>" title="单位押金。打印与详情页显示的是「数量 × 单位押金」的押金总额">单位押金(¥)</th><th style="width:120px">金额(¥)</th><th style="width:140px">备注</th><th style="width:60px">操作</th></tr></thead>
                        <tbody id="itemsBody">
                            <?php if ($items): foreach ($items as $item): ?>
                            <tr class="editable-row">
                                <td>
                                    <input type="hidden" name="product_id[]" value="<?=$item['product_id']?>">
                                    <span class="product-display"><?=htmlspecialchars($item['product_name'])?> <small style="color:var(--gray-500)">[<?=$item['sku']?>] <?=$item['spec']?></small></span>
                                </td>
                                <td><div class="qty-stepper"><button type="button" class="stepper-btn" onclick="qtyDown(this)">−</button><input type="number" name="quantity[]" class="form-control qty-input" value="<?=$item['quantity']?>" min="1" step="1" onchange="calcRow(this)" style="text-align:center;" required><button type="button" class="stepper-btn" onclick="qtyUp(this)">+</button></div></td>
                                <td><input type="number" step="0.01" name="price[]" class="form-control number-input price-input" value="<?=$item['price']?>" onchange="calcRow(this)" required></td>
                                <?php // 含税单价（2026-11-11 方案 c）：只读展示列，不提交数据；输入框单价始终是不含税口径 ?>
                                <td class="col-taxprice" style="<?= $includeTax ? '' : 'display:none;' ?>"><input type="text" class="form-control number-input tax-price-display" value="<?=number_format(calc_tax_row_amount(floatval($item['price']), 1, $curTaxRate, $curTaxMode), 2, '.', '')?>" readonly title="系统按本单税率换算的含税单价，只读"></td>
                                <td class="col-deposit" style="<?= $isRental ? '' : 'display:none;' ?>"><input type="number" step="0.01" min="0" name="deposit_price[]" class="form-control number-input deposit-input" value="<?=floatval($item['deposit_price'] ?? 0)?>" onchange="calcRow(this)" title="单位押金：不计入金额与合计"></td>
                                <td><input type="text" class="form-control amount-display" value="<?=$item['amount']?>" readonly></td>
                                <td><input type="text" name="item_remark[]" class="form-control" value="<?=htmlspecialchars($item['remark']??'')?>" placeholder="行备注"></td>
                                <td><button type="button" class="btn btn-sm btn-danger" onclick="this.closest('tr').remove();calcTotal();">×</button></td>
                            </tr>
                            <?php endforeach; else: ?>
                            <tr id="emptyRow" class="editable-row" style="display:none;">
                                <td>
                                    <input type="hidden" name="product_id[]" value="">
                                    <span class="product-display"></span>
                                </td>
                                <td><div class="qty-stepper"><button type="button" class="stepper-btn" onclick="qtyDown(this)">−</button><input type="number" name="quantity[]" class="form-control qty-input" value="1" min="1" step="1" onchange="calcRow(this)" style="text-align:center;" required><button type="button" class="stepper-btn" onclick="qtyUp(this)">+</button></div></td>
                                <td><input type="number" step="0.01" name="price[]" class="form-control number-input price-input" value="0" onchange="calcRow(this)" required></td>
                                <td class="col-taxprice" style="display:none;"><input type="text" class="form-control number-input tax-price-display" value="0" readonly></td>
                                <?php // #emptyRow 永远不显示，但列数必须与真实行一致（含押金列） ?>
                                <td class="col-deposit" style="display:none;"><input type="number" step="0.01" min="0" name="deposit_price[]" class="form-control number-input deposit-input" value="0"></td>
                                <td><input type="text" class="form-control amount-display" value="0" readonly></td>
                                <td><input type="text" name="item_remark[]" class="form-control" placeholder="行备注"></td>
                                <td><button type="button" class="btn btn-sm btn-danger" onclick="this.closest('tr').remove();calcTotal();">×</button></td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                        <?php // 合计区：标签列跨到「金额」列之前，后面固定跟
                              // 「金额 + 备注占位 + 操作占位」3 个 td。
                              // 列数随押金列变化：无押金 6 列 → colspan=3，有押金 7 列 → colspan=4，
                              // 由 JS 的 syncSumColspan() 统一改。
                              // ⚠️ 原先写死 colspan=4 但只跟 2 个 td（共 6 列），多跨了「金额」列，
                              //    合计金额实际显示在**备注列**下方，这次按真实列数校正 ?>
                        <?php // 合计区顺序与显隐规则，与 quote_form.php【完全一致】：
                              //   货款小计 → 押金合计 → 税额 → 价税合计 → 本单合计总金额
                              //   本单合计总金额始终显示；货款小计/税额/价税合计仅含税时显示；
                              //   押金合计仅带出租时显示。无税无押金的老订单只显示一行「本单合计总金额」 ?>
                        <tfoot>
                            <tr id="rowGoods" style="<?= $includeTax ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $isRental ? 4 : 3 ?>">货款小计：</td>
                                <td><span id="sumGoods">¥<?= format_money($initSum['goods']) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <?php // 押金不计入「价税合计」，但计入「本单合计总金额」；退押金走预收池、不冲减货款 ?>
                            <tr id="rowDeposit" style="<?= $isRental ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $isRental ? 4 : 3 ?>">押金合计 <small style="color:var(--gray-500);font-weight:400;">（押金需退还）</small>：</td>
                                <td><span id="sumDeposit">¥<?= format_money($initSum['deposit']) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <tr id="rowTax" style="<?= $includeTax ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $isRental ? 4 : 3 ?>">税额（<span id="taxRateText"><?= htmlspecialchars($curTaxRateText) ?></span>%<span id="taxModeText"><?= $includeTax ? ($curTaxMode === 2 ? '·价内' : '·价外') : '' ?></span>）：</td>
                                <td><span id="sumTax">¥<?= format_money($initSum['tax']) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <?php // 价税合计（商品）：不含费用、未扣优惠；fees/discount 都为 0 时它就是应收总计 ?>
                            <tr id="rowTotal" style="<?= ($includeTax || $initSum['fees'] > 0 || $initSum['discount'] > 0) ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $isRental ? 4 : 3 ?>">价税合计（商品）：</td>
                                <td><span id="sumSubtotal">¥<?= format_money($initSum['subtotal']) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <?php // 费用合计：默认含税原值直加；勾了「费用也计税」时显示含税值（见 feeTaxHint 标注）；无费用时整行隐藏 ?>
                            <tr id="rowFees" style="<?= $initSum['fees'] > 0 ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $isRental ? 4 : 3 ?>">费用合计<span id="feeTaxHint"><?= $curFeeTax ? '（含税）' : '' ?></span>：</td>
                                <td><span id="sumFees">¥<?= format_money($initSum['fees']) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <?php // 整单优惠：只减商品部分；无优惠时整行隐藏 ?>
                            <tr id="rowDiscount" style="<?= $initSum['discount'] > 0 ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $isRental ? 4 : 3 ?>">整单优惠：</td>
                                <td><span id="sumDiscount" style="color:var(--danger)">−¥<?= format_money($initSum['discount']) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <?php // 本单合计总金额 = 应收总计（商品价税合计 + 费用 − 优惠）+ 押金（对客口径）。
                                  // ⚠️ 收款核销仍按上面的「应收总计」走，押金进了订单也不该被当成货款核销 ?>
                            <tr>
                                <td class="sumLabel text-right" colspan="<?= $isRental ? 4 : 3 ?>"><strong>本单合计总金额：</strong></td>
                                <td><strong id="grandAmount" style="color:var(--danger)">¥<?= format_money($initSum['grand']) ?></strong></td>
                                <td></td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <?php if (!$items): ?>
                <div class="empty-state" id="emptyHint" style="padding:24px;"><i class="fa-solid fa-cart-plus"></i><p>点击"添加商品"选择商品</p></div>
                <?php endif; ?>
            </div>

            <!-- 含税设置：勾选后行金额 = 数量 × 单价 ×（1+税率）。口径与报价单一致，押金不参与计税 -->
            <div class="form-row mt-2" style="align-items:flex-end;">
                <div class="form-group" style="display:flex;align-items:center;height:38px;">
                    <label style="display:inline-flex;align-items:center;gap:6px;font-weight:400;margin:0;cursor:pointer;"
                           title="勾选后，明细金额按「数量 × 单价 ×（1+税率）」自动核算">
                        <input type="checkbox" name="include_tax" id="includeTax" value="1" <?= $includeTax ? 'checked' : '' ?> onchange="toggleTax()" style="width:auto;">
                        是否含税
                    </label>
                </div>
                <div class="form-group" id="taxRateGroup" style="<?= $includeTax ? '' : 'opacity:.5;' ?>">
                    <label class="form-label">税率(%)</label>
                    <input type="number" step="0.01" min="0" max="100" name="tax_rate" id="taxRate" class="form-control"
                        list="taxRateList" style="width:120px;" placeholder="0"
                        value="<?= htmlspecialchars($curTaxRateText) ?>"
                        <?= $includeTax ? '' : 'disabled' ?> onchange="onTaxRateChange()"
                        title="可从预设里选，也可直接输入其他税率">
                    <datalist id="taxRateList">
                        <?php foreach (get_tax_rate_options() as $r): ?><option value="<?= $r ?>"><?php endforeach; ?>
                    </datalist>
                </div>
                <?php // 税额算法（2026-11-10）：与报价单同一套，随单保存，转单/出库都继承（全链金额一致） ?>
                <div class="form-group" id="taxModeGroup" style="<?= $includeTax ? '' : 'opacity:.5;' ?>">
                    <label class="form-label">税额算法</label>
                    <label style="display:inline-flex;align-items:center;gap:4px;font-size:13px;font-weight:400;margin:0 10px 0 0;cursor:pointer;"
                           title="含税 = 不含税 × (1+税率)，税额按不含税价计（法定发票口径）">
                        <input type="radio" name="tax_mode" value="1" <?= $curTaxMode === 1 ? 'checked' : '' ?> <?= $includeTax ? '' : 'disabled' ?> onchange="onTaxModeChange()" style="width:auto;">价外
                    </label>
                    <label style="display:inline-flex;align-items:center;gap:4px;font-size:13px;font-weight:400;margin:0;cursor:pointer;"
                           title="含税 = 不含税 ÷ (1−税率)，税额按含税价计（「含 X 个点」的商业口径，价内 3% ≈ 价外 3.09%）">
                        <input type="radio" name="tax_mode" value="2" <?= $curTaxMode === 2 ? 'checked' : '' ?> <?= $includeTax ? '' : 'disabled' ?> onchange="onTaxModeChange()" style="width:auto;">价内
                    </label>
                </div>
                <?php // 费用计税（2026-11-10 方案 A，Q1~Q4 定稿）：与报价单同一套，勾上后费用行填不含税价、算含税并入税额行；
                      // 不勾 = 费用含税原值直加（老单据口径，金额永不变化） ?>
                <div class="form-group" id="feeTaxGroup" style="<?= $includeTax ? '' : 'opacity:.5;' ?>">
                    <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:400;margin:0;cursor:pointer;height:38px;"
                           title="勾选后费用行填不含税价，系统按税率算含税并把费用税额并入税额；不勾则费用填多少算多少（老单据口径）">
                        <input type="checkbox" name="fee_tax" id="feeTax" value="1" <?= $curFeeTax ? 'checked' : '' ?> <?= $includeTax ? '' : 'disabled' ?> onchange="onFeeTaxChange()" style="width:auto;">
                        费用也计税
                    </label>
                </div>
                <div class="form-group" style="flex:1;min-width:220px;">
                    <small style="color:var(--gray-500);display:block;padding-bottom:9px;">
                        含税只算「数量 × 单价 ×（1+税率）」，<strong>押金不计税、也不计入合计金额</strong>（押金需退还，不进应收）
                    </small>
                </div>
            </div>

            <?php // 费用明细（2026-11-04）：独立表 doc_fees，不进商品明细，所以不影响库存/出库/商品排行 ?>
            <?= doc_fees_form_html($curFees, $feeItemNames) ?>

            <?php // 整单优惠：只减商品部分，不能超过「商品价税合计」；金额 0 时详情/打印不显示这一行 ?>
            <div class="form-row mt-2" style="align-items:flex-start;">
                <div class="form-group" style="max-width:200px;">
                    <label class="form-label">整单优惠(¥)</label>
                    <input type="number" step="0.01" min="0" name="discount_amount" id="docDiscountAmount" class="form-control"
                           value="<?= $curDiscount > 0 ? number_format($curDiscount, 2, '.', '') : '' ?>" placeholder="0.00">
                    <small style="color:var(--gray-500);">只减商品部分，不抵运费等费用</small>
                </div>
                <div class="form-group" style="flex:1;min-width:200px;">
                    <label class="form-label">优惠原因</label>
                    <input type="text" name="discount_reason" class="form-control" maxlength="100"
                           value="<?= htmlspecialchars($curDiscountReason, ENT_QUOTES, 'UTF-8') ?>" placeholder="选填">
                </div>
            </div>

            <div class="form-group mt-2">
                <label class="form-label">总备注</label>
                <textarea name="remark" class="form-control" rows="2" placeholder="整单备注信息"><?= htmlspecialchars($order['remark']??'') ?></textarea>
            </div>
        </div>
        <div class="modal-footer" style="border-top:1px solid var(--gray-200);padding:16px 20px;">
            <a href="order.php" class="btn btn-outline">取消</a>
            <button type="submit" class="btn btn-primary">保存订单</button>
        </div>
    </form>
</div>

<!-- ===== 商品选择弹窗 ===== -->
<div class="modal-overlay" id="productModal">
    <div class="modal modal-lg">
        <div class="modal-header">
            <h3 class="modal-title"><i class="fa-solid fa-search"></i> 选择商品</h3>
            <button class="modal-close" onclick="closeModal('productModal')"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="modal-body">
            <div class="mb-2" style="display:flex;gap:8px;">
                <?php // 一个分类都没建就别显示这个下拉了，否则就一个「全部分类」选项，纯占位 ?>
                <?php if ($categories || $uncategorizedCount > 0): ?>
                <?php // 分类下拉：默认「全部分类」，选了就只看该分类的商品。
                      // 选项后面带该分类的在售商品数；选择会记进 cookie，下次打开还保持 ?>
                <select id="productCategory" class="form-control" style="width:190px;flex-shrink:0;" onchange="onProductCategoryChange()" title="按商品分类筛选，默认显示全部">
                    <option value="">全部分类</option>
                    <?php foreach ($categories as $cat): ?>
                    <option value="<?=intval($cat['id'])?>"><?=htmlspecialchars($cat['name'])?>（<?=intval($cat['product_count'])?>）</option>
                    <?php endforeach; ?>
                    <?php if ($uncategorizedCount > 0): ?>
                    <option value="0">未分类（<?=$uncategorizedCount?>）</option>
                    <?php endif; ?>
                </select>
                <?php endif; ?>
                <input type="text" id="productSearch" class="form-control" placeholder="搜索商品名称 / SKU / 规格..." oninput="filterProducts()">
            </div>
            <div style="max-height:420px;overflow-y:auto;">
                <table class="table-select" style="width:100%;">
                    <thead><tr><th style="width:40px;"><input type="checkbox" id="selectAll" onchange="toggleSelectAll(this)" title="全选/取消"></th><th style="width:52px;">图片</th><th>SKU</th><th>商品名称</th><th>规格型号</th><th>单位</th><th style="width:80px;">售价</th><th style="width:100px;">数量</th></tr></thead>
                    <tbody id="productList"></tbody>
                </table>
                <div id="noProduct" style="display:none;text-align:center;padding:24px;color:var(--gray-500);">没有匹配的商品</div>
            </div>
        </div>
        <div class="modal-footer">
            <?php // 已选计数：切了分类之后，之前分类里勾的行就看不见了，
                  // 这里把「已选几项 + 有多少不在当前筛选结果里」显示出来，避免以为自己没勾 ?>
            <span id="pickedCount" style="margin-right:auto;font-size:13px;color:var(--gray-500);"></span>
            <button class="btn btn-outline" onclick="closeModal('productModal')">取消</button>
            <button class="btn btn-primary" onclick="addSelectedProducts()"><i class="fa-solid fa-check"></i> 确认添加</button>
        </div>
    </div>
</div>

<style>
.table-select { border-collapse:collapse; }
.table-select th, .table-select td { padding:8px 10px; border-bottom:1px solid var(--gray-200); font-size:13px; text-align:left; }
.table-select th { background:var(--gray-50); position:sticky; top:0; z-index:1; }
.table-select tbody tr { cursor:pointer; transition:background 0.15s; }
.table-select tbody tr:hover { background:var(--primary-light); }
.table-select tbody tr.selected { background:#e0e7ff; }
.product-display { display:block; line-height:1.4; }
.product-display small { font-size:12px; }
/* 数量步进器 */
.qty-stepper { display:flex; align-items:center; gap:0; border:1px solid var(--gray-300); border-radius:6px; overflow:hidden; width:100%; }
.qty-stepper .stepper-btn { width:32px; height:32px; border:none; background:var(--gray-50); color:var(--gray-700); font-size:16px; cursor:pointer; display:flex; align-items:center; justify-content:center; transition:background 0.15s; flex-shrink:0; }
.qty-stepper .stepper-btn:hover { background:var(--gray-200); }
.qty-stepper .qty-input { border:none !important; border-radius:0 !important; width:100%; min-width:40px; height:32px; padding:0 4px; font-size:13px; -moz-appearance:textfield; }
.qty-stepper .qty-input::-webkit-inner-spin-button,
.qty-stepper .qty-input::-webkit-outer-spin-button { -webkit-appearance:none; margin:0; }
/* 客户搜索下拉 */
.search-dropdown-item:hover { background:var(--primary-light); }
.search-dropdown-item.active { background:var(--primary-light); }
</style>

<?php // 金额计算公共实现（口径与后端 calc_doc_amounts() 一致），与报价单表单共用同一份。
      // 必须在本页脚本之前加载，否则下面的 docCollectRows / docCalcAmounts 会未定义。
      // ?v=filemtime 防浏览器缓存（与 footer.php 的 main.js 同口径）
$docAmountJs = __DIR__ . '/../../assets/js/doc-amount.js';
$docFeesJs   = __DIR__ . '/../../assets/js/doc-fees.js'; ?>
<script src="../../assets/js/doc-amount.js?v=<?= file_exists($docAmountJs) ? filemtime($docAmountJs) : time() ?>"></script>
<?php // 费用明细行的增删与合计：三张单据表单共用同一份 ?>
<script src="../../assets/js/doc-fees.js?v=<?= file_exists($docFeesJs) ? filemtime($docFeesJs) : time() ?>"></script>

<script>
// 客户数据
var allCustomers = <?= json_encode($customers, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
var allCustomerPhones = <?= json_encode($customerPhones, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;

function filterCustomers() {
    var q = (document.getElementById('customerSearch').value||'').toLowerCase();
    var dropdown = document.getElementById('customerDropdown');
    var html = '';
    var count = 0;
    for (var id in allCustomers) {
        if (!allCustomers.hasOwnProperty(id)) continue;
        var name = allCustomers[id];
        var phone = allCustomerPhones[id] || '';
        // 名称或电话任一命中即可，方便直接用手机号定位客户
        if (q && name.toLowerCase().indexOf(q) === -1 && phone.toLowerCase().indexOf(q) === -1) continue;
        count++;
        // 每行显示「名称 + 电话」，同名客户靠电话区分
        html += '<div class="search-dropdown-item" data-id="'+id+'" data-name="'+escapeHtml(name)+'" onclick="selectCustomer(this)" style="padding:8px 12px;cursor:pointer;font-size:13px;border-bottom:1px solid var(--gray-100);transition:background 0.15s;">'
              + '<div>'+escapeHtml(name)+'</div>'
              + (phone ? '<div style="font-size:12px;color:var(--gray-500);margin-top:2px;"><i class="fa-solid fa-phone" style="margin-right:4px;"></i>'+escapeHtml(phone)+'</div>' : '')
              + '</div>';
    }
    if (count === 0) {
        html = '<div style="padding:12px;text-align:center;color:var(--gray-400);font-size:13px;">未找到匹配的客户</div>';
    }
    dropdown.innerHTML = html;
    dropdown.style.display = 'block';
}

function selectCustomer(el) {
    document.getElementById('customerSearch').value = el.getAttribute('data-name');
    document.getElementById('customerId').value = el.getAttribute('data-id');
    document.getElementById('customerDropdown').style.display = 'none';
}

function showCustomerDropdown() {
    if (!document.getElementById('customerDropdown').innerHTML) filterCustomers();
    document.getElementById('customerDropdown').style.display = 'block';
}

function handleCustomerKey(e) {
    var dropdown = document.getElementById('customerDropdown');
    if (!dropdown || dropdown.style.display === 'none') {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') showCustomerDropdown();
        return;
    }
    var items = dropdown.querySelectorAll('.search-dropdown-item');
    if (items.length === 0) return;
    var current = dropdown.querySelector('.search-dropdown-item.active');
    var idx = -1;
    if (current) {
        for (var i = 0; i < items.length; i++) {
            if (items[i] === current) { idx = i; break; }
        }
    }
    if (e.key === 'ArrowDown') {
        e.preventDefault();
        idx = (idx + 1) % items.length;
        items.forEach(function(it){ it.classList.remove('active'); it.style.background=''; });
        items[idx].classList.add('active');
        items[idx].style.background = 'var(--primary-light)';
        items[idx].scrollIntoView({block:'nearest'});
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        idx = idx <= 0 ? items.length - 1 : idx - 1;
        items.forEach(function(it){ it.classList.remove('active'); it.style.background=''; });
        items[idx].classList.add('active');
        items[idx].style.background = 'var(--primary-light)';
        items[idx].scrollIntoView({block:'nearest'});
    } else if (e.key === 'Enter') {
        e.preventDefault();
        if (current) current.click();
    } else if (e.key === 'Escape') {
        dropdown.style.display = 'none';
    }
}

// 点击页面其他区域关闭客户下拉
document.addEventListener('click', function(e) {
    var input = document.getElementById('customerSearch');
    var dropdown = document.getElementById('customerDropdown');
    if (input && dropdown && !input.contains(e.target) && !dropdown.contains(e.target)) {
        dropdown.style.display = 'none';
    }
});

// 产品数据
var allProducts = <?= json_encode($productsJson, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;

// 已勾选商品的数量：{商品ID: 数量}
// filterProducts() 每次输入关键词都会重建整个 tbody，若不在这里留存，
// 用户换一个搜索词再切回来，之前勾选的行和填好的数量就被清空了。
var pickedQty = {};

// 勾选状态变化时同步数量表；取消勾选即丢弃该行数量
function syncPick(tr, checked) {
    var pid = tr.getAttribute('data-id');
    if (!checked) { delete pickedQty[pid]; return; }
    var inp = tr.querySelector('.sel-qty');
    var v = inp ? parseFloat(inp.value) : 1;
    pickedQty[pid] = (isFinite(v) && v > 0) ? v : 1;
}

// 输入数量时自动勾选该行。
// 否则用户填了数量却没打勾，点「确认」时该行会被 addSelectedProducts 静默跳过，且毫无提示。
// 不清空/非法的输入不会被在这里强行改写 value（避免用户想输 5 时先清成 1 导致变成 15），只取消勾选。
function pickQty(input, pid) {
    var tr = input.closest('tr');
    var cb = tr.querySelector('.product-check');
    var v = parseFloat(input.value);
    if (!isFinite(v) || v <= 0) {
        delete pickedQty[pid];
        cb.checked = false;
        tr.classList.remove('selected');
    } else {
        pickedQty[pid] = v;
        cb.checked = true;
        tr.classList.add('selected');
    }
    updateSelectAll();
}

function filterProducts() {
    var q = document.getElementById('productSearch').value.toLowerCase();
    var catEl = document.getElementById('productCategory');
    var cat = catEl ? catEl.value : '';
    var tbody = document.getElementById('productList');
    var noResult = document.getElementById('noProduct');
    var selectAll = document.getElementById('selectAll');
    selectAll.checked = false;
    var visible = 0;
    var rows = '';
    allProducts.forEach(function(p, idx) {
        // 分类与关键词取交集：先按分类筛掉，再在剩下的里面搜关键词
        if (cat !== '' && String(p.category_id || 0) !== cat) return;
        var text = (p.sku + ' ' + p.name + ' ' + (p.spec||'') + ' ' + (p.unit_name||'')).toLowerCase();
        if (q && text.indexOf(q) === -1) return;
        visible++;
        var spec = p.spec || '-';
        var picked = pickedQty.hasOwnProperty(p.id);
        var qty = picked ? pickedQty[p.id] : 1;
        rows += '<tr'+(picked?' class="selected"':'')+' data-id="'+p.id+'" data-price="'+p.sale_price+'" data-name="'+escapeHtml(p.name)+'" data-sku="'+escapeHtml(p.sku)+'" data-spec="'+escapeHtml(spec)+'" data-unit="'+(p.unit_name||'')+'" onclick="toggleProductRow(this)">'
            + '<td><input type="checkbox" class="product-check"'+(picked?' checked':'')+' onclick="event.stopPropagation();syncRowCheck(this);"></td>'
            + '<td>'+productThumbHtml(p.image_url, 40)+'</td>'
            + '<td>'+escapeHtml(p.sku)+'</td>'
            + '<td><strong>'+escapeHtml(p.name)+'</strong></td>'
            + '<td>'+escapeHtml(spec)+'</td>'
            + '<td>'+(p.unit_name||'-')+'</td>'
            + '<td>¥'+p.sale_price.toFixed(2)+'</td>'
            + '<td><input type="number" class="form-control sel-qty" value="'+qty+'" min="1" step="1" style="width:80px;text-align:center;"'
            + ' onclick="event.stopPropagation()" oninput="pickQty(this,'+p.id+')" title="输入本次数量，自动勾选"></td>'
            + '</tr>';
    });
    tbody.innerHTML = rows;
    noResult.style.display = visible === 0 ? '' : 'none';
    // 切分类/改关键词后要重算已选计数：有勾选的行可能已经不在结果里了
    updatePickedCount();
}

// ===== 商品分类筛选 =====
// 记住上次选的分类：开单往往连着开同一季的单，每次重新选一遍很烦。空串 = 全部分类。
// ⚠️ cookie 名与报价单表单（sales_quote_product_cat）各自独立，两边的记忆互不干扰
var PICKER_CAT_COOKIE = 'sales_order_product_cat';

function pickerGetCookie(name) {
    var m = document.cookie.match(new RegExp('(?:^|;\\s*)' + name + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : '';
}
function pickerSetCookie(name, val) {
    // 半年有效；path=/ 保证本页（/modules/sales/）以及以后可能读它的接口都能拿到
    document.cookie = name + '=' + encodeURIComponent(val)
        + ';path=/;max-age=' + (180 * 86400) + ';samesite=Lax';
}
// 切换分类：写进 cookie 再重画列表（分类与关键词取交集）
function onProductCategoryChange() {
    var sel = document.getElementById('productCategory');
    if (sel) pickerSetCookie(PICKER_CAT_COOKIE, sel.value);
    filterProducts();
}
// 进页面时恢复上次选的分类：只接受下拉里还存在的选项，
// 否则分类被删/停用后，旧 cookie 会让列表一打开就是空的
(function initProductCategory() {
    var sel = document.getElementById('productCategory');
    if (!sel) return;
    var v = pickerGetCookie(PICKER_CAT_COOKIE);
    var exists = Array.prototype.some.call(sel.options, function (o) { return o.value === v; });
    if (exists) sel.value = v;
})();

// 按 id 在 allProducts 里找商品。确认添加以 pickedQty 为准（见 addSelectedProducts），
// 名称/SKU/单价都从这里取，不再依赖列表里那一行的 data-* 属性——
// 切了分类之后那一行根本不存在于 DOM 里。
function findProductById(pid) {
    for (var i = 0; i < allProducts.length; i++) {
        if (String(allProducts[i].id) === String(pid)) return allProducts[i];
    }
    return null;
}

// 已选计数：切分类/改关键词后，之前勾的行会看不见，容易误以为没勾上。
// 顺带把「有多少项不在当前筛选结果里」列出来，因为确认时它们也会一起加进来。
function updatePickedCount() {
    var el = document.getElementById('pickedCount');
    if (!el) return;
    var ids = Object.keys(pickedQty);
    if (ids.length === 0) { el.textContent = ''; return; }
    var catEl = document.getElementById('productCategory');
    var cat = catEl ? catEl.value : '';
    var qEl = document.getElementById('productSearch');
    var q = qEl ? qEl.value.toLowerCase() : '';
    var hidden = 0;
    ids.forEach(function (pid) {
        var p = findProductById(pid);
        if (!p) { hidden++; return; }
        // 与 filterProducts() 同一套判断：分类 + 关键词
        if (cat !== '' && String(p.category_id || 0) !== cat) { hidden++; return; }
        if (q) {
            var text = (p.sku + ' ' + p.name + ' ' + (p.spec || '') + ' ' + (p.unit_name || '')).toLowerCase();
            if (text.indexOf(q) === -1) hidden++;
        }
    });
    el.textContent = hidden > 0
        ? '已选 ' + ids.length + ' 项（其中 ' + hidden + ' 项不在当前筛选结果里，也会一起添加）'
        : '已选 ' + ids.length + ' 项';
}

function escapeHtml(str) {
    var div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

// 商品缩略图：无图时返回灰色占位方块，避免该列塌缩导致每次搜索都抖动。
// 返回的 HTML 已自行转义，不要再对它二次 escapeHtml。
// 点击图片调用 previewImage() 放大 —— 该函数由 assets/js/print-image.js 提供，
// includes/footer.php 已全局引入，本页 :467 处 require 了 footer.php，可直接用。
function productThumbHtml(url, size) {
    size = size || 40;
    if (!url) {
        return '<span style="display:inline-block;width:'+size+'px;height:'+size+'px;background:var(--gray-100);border-radius:4px;text-align:center;line-height:'+size+'px;color:var(--gray-400);font-size:16px;"><i class="fa-solid fa-box"></i></span>';
    }
    // src 属性：escapeHtml() 不转义双引号，这里必须自己转，否则带引号的路径会截断属性
    var src = String(url).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    // onclick 参数：JSON.stringify 生成合法的 JS 字符串字面量，再把双引号转 &quot; 以便安全放进 HTML 属性
    var arg = JSON.stringify(String(url)).replace(/"/g,'&quot;');
    return '<img src="'+src+'" loading="lazy" decoding="async" style="width:'+size+'px;height:'+size+'px;object-fit:cover;border-radius:4px;cursor:pointer;"'
        + ' onclick="previewImage('+arg+')" onerror="this.onerror=null;this.style.visibility=\'hidden\';" title="点击放大" alt="">';
}

function toggleProductRow(tr) {
    var cb = tr.querySelector('.product-check');
    cb.checked = !cb.checked;
    tr.classList.toggle('selected', cb.checked);
    syncPick(tr, cb.checked);
    updateSelectAll();
}

function syncRowCheck(cb) {
    var tr = cb.closest('tr');
    tr.classList.toggle('selected', cb.checked);
    syncPick(tr, cb.checked);
    updateSelectAll();
}

function toggleSelectAll(cb) {
    var checks = document.querySelectorAll('#productList .product-check');
    checks.forEach(function(c) { c.checked = cb.checked; });
    document.querySelectorAll('#productList tr').forEach(function(r) {
        r.classList.toggle('selected', cb.checked);
        syncPick(r, cb.checked);
    });
    updateSelectAll();
}

function updateSelectAll() {
    var checks = document.querySelectorAll('#productList .product-check');
    var allChecked = checks.length > 0 && Array.from(checks).every(function(c) { return c.checked; });
    document.getElementById('selectAll').checked = allChecked;
}

// 每次打开弹窗都清空已选数量：本次选择是新一轮操作，不应残留上一次的数据
function openProductModal() {
    pickedQty = {};
    openModal('productModal');
    // 注意顺序：先清空搜索框再渲染列表。反过来的话列表会按上一次的关键词过滤，
    // 输入框却显示为空，看着像「商品少了一半」。
    // 分类下拉保持上次的选择不动——那是特意记住的，不清。
    document.getElementById('productSearch').value = '';
    filterProducts();
    setTimeout(function() { document.getElementById('productSearch').focus(); }, 150);
}

function addSelectedProducts() {
    // 以 pickedQty（{商品ID:数量}）为准，而不是只取当前列表里看得见的勾选行。
    // 有了分类筛选后这点尤其重要：在「配件」勾了 3 个、切到「整机」再勾 2 个，
    // 点确认时 5 个要一起加进来；只遍历 DOM 勾选行的话，切过分类就会静默漏掉之前勾的
    var ids = Object.keys(pickedQty);
    if (ids.length === 0) { alert('请至少选择一个商品'); return; }

    var tbody = document.getElementById('itemsBody');
    var emptyHint = document.getElementById('emptyHint');
    if (emptyHint) emptyHint.style.display = 'none';

    var existingIds = {};
    tbody.querySelectorAll('input[name="product_id[]"]').forEach(function(inp) {
        if (inp.value) existingIds[inp.value] = true;
    });

    var addedCount = 0;
    ids.forEach(function (pid) {
        if (existingIds[pid]) return;
        existingIds[pid] = true;

        // 名称/SKU/单价从 allProducts 取，不依赖列表行的 data-* —— 切了分类那行不在 DOM 里
        var prod = findProductById(pid);
        if (!prod) return;
        var name = escapeHtml(prod.name);
        var sku = escapeHtml(prod.sku);
        var spec = escapeHtml(prod.spec || '-');
        var price = prod.sale_price;

        // 数量取弹窗里填的（pickedQty 已记录）；非法值兜底为 1
        var qty = parseFloat(pickedQty[pid]) || 1;
        if (qty <= 0) qty = 1;
        // 小计不能再用原来的 value="'+price+'"（那是写死的「单价×1」）。
        // calcTotal() 是累加 .amount-display 的值，不填对这里，行小计和总合计都会显示成单价×1。
        // 后端保存时会用 数量×单价 重新计算，不受影响，但用户保存前看到的金额必须是正确的。
        // 行金额要含税（口径与后端 calc_doc_amounts() 一致）；押金单独统计，不算进这里
        var amount = docRowAmount(qty, price, getTaxRate(), getTaxMode()).toFixed(2);
        // 押金列跟随「带出租」勾选显隐，新增的行也要跟着当前勾选状态
        var depCell = '<td class="col-deposit"' + (isRentalOn() ? '' : ' style="display:none;"') + '>'
            + '<input type="number" step="0.01" min="0" name="deposit_price[]" class="form-control number-input deposit-input" value="0" onchange="calcRow(this)" title="单位押金：不计入金额与合计"></td>';

        var rowHtml = '<tr class="editable-row">'
            + '<td><input type="hidden" name="product_id[]" value="'+pid+'"><span class="product-display">'+name+' <small style="color:var(--gray-500)">['+sku+'] '+spec+'</small></span></td>'
            + '<td><div class="qty-stepper"><button type="button" class="stepper-btn" onclick="qtyDown(this)">−</button><input type="number" name="quantity[]" class="form-control qty-input" value="'+qty+'" min="1" step="1" onchange="calcRow(this)" style="text-align:center;" required><button type="button" class="stepper-btn" onclick="qtyUp(this)">+</button></div></td>'
            + '<td><input type="number" step="0.01" name="price[]" class="form-control number-input price-input" value="'+price+'" onchange="calcRow(this)" required></td>'
            // 含税单价列（2026-11-11 方案 c）：随当前含税勾选状态显隐，值由 calcRow 统一算（行拼完就调）
            + '<td class="col-taxprice"' + (isTaxOn() ? '' : ' style="display:none;"') + '><input type="text" class="form-control number-input tax-price-display" value="0" readonly></td>'
            + depCell
            + '<td><input type="text" class="form-control amount-display" value="'+amount+'" readonly></td>'
            + '<td><input type="text" name="item_remark[]" class="form-control" placeholder="行备注"></td>'
            + '<td><button type="button" class="btn btn-sm btn-danger" onclick="this.closest(\'tr\').remove();calcTotal();">×</button></td>'
            + '</tr>';
        tbody.insertAdjacentHTML('beforeend', rowHtml);
        addedCount++;
    });

    closeModal('productModal');
    recalcAllRows();   // 新行的含税单价（2026-11-11 方案 c）也要算出来
    calcTotal();
}

// ===== 金额计算 =====
// 口径与后端 calc_doc_amounts() 严格一致：行金额 = 数量×单价×(1+税率)，
// 押金单独统计、**不计入**合计。公共实现在 assets/js/doc-amount.js，与报价单表单共用同一份，
// 这里只负责渲染，别在本页另写一套公式。
function isRentalOn() {
    var cb = document.getElementById('hasRental');
    return !!(cb && cb.checked);
}
function getTaxRate() {
    var cb = document.getElementById('includeTax');
    if (!cb || !cb.checked) return 0;
    var v = parseFloat(document.getElementById('taxRate').value);
    return (isFinite(v) && v > 0) ? v : 0;
}
// 税额算法（2026-11-10）：1=价外 2=价内。未勾含税时返回 0（两算法等价）
function getTaxMode() {
    var cb = document.getElementById('includeTax');
    if (!cb || !cb.checked) return 0;
    var sel = document.querySelector('input[name="tax_mode"]:checked');
    return sel ? parseInt(sel.value, 10) : 1;
}
// 费用是否计税（2026-11-10）：勾了含税且勾了费用计税才返回 1
function getFeeTax() {
    var cb = document.getElementById('includeTax');
    if (!cb || !cb.checked) return 0;
    var f = document.getElementById('feeTax');
    return (f && f.checked) ? 1 : 0;
}
function calcRow(el) {
    var row = el.closest('tr');
    var qty = parseFloat(row.querySelector('.qty-input').value)||0;
    var price = parseFloat(row.querySelector('.price-input').value)||0;
    row.querySelector('.amount-display').value = docRowAmount(qty, price, getTaxRate(), getTaxMode()).toFixed(2);
    // 含税单价（2026-11-11 方案 c）：纯单价换算，与行金额同一套公式；金额列仍以存库口径为权威
    var tp = row.querySelector('.tax-price-display');
    if (tp) tp.value = docRowAmount(price, 1, getTaxRate(), getTaxMode()).toFixed(2);
    calcTotal();
}
function qtyDown(btn) {
    var inp = btn.parentElement.querySelector('.qty-input');
    var v = parseInt(inp.value)||1;
    if (v > 1) { inp.value = v - 1; calcRow(inp); }
}
function qtyUp(btn) {
    var inp = btn.parentElement.querySelector('.qty-input');
    var v = parseInt(inp.value)||0;
    inp.value = v + 1;
    calcRow(inp);
}
function calcTotal(){
    // 费用/优惠由 assets/js/doc-fees.js 提供（费用行是独立表 doc_fees，不进商品明细）
    var s = docCalcAmounts(docCollectRows(), getTaxRate(), docFeeSum(), docDiscountValue(), getTaxMode(), getFeeTax());
    var set = function(id, txt){ var el = document.getElementById(id); if (el) el.textContent = txt; };
    set('sumGoods',    '¥' + docMoney(s.goods));
    set('sumDeposit',  '¥' + docMoney(s.deposit)); // 押金合计，单独列示
    set('sumTax',      '¥' + docMoney(s.tax));
    set('sumSubtotal', '¥' + docMoney(s.subtotal)); // 价税合计（商品），不含费用、未扣优惠
    set('sumFees',     '¥' + docMoney(s.fees));     // 费用合计（含税，原值加总）
    set('sumDiscount', '−¥' + docMoney(s.discount));// 整单优惠（只减商品部分）
    set('grandAmount', '¥' + docMoney(s.grand));    // 本单合计总金额 = 应收总计 + 押金（对客口径）
    set('taxRateText', String(getTaxRate()));
    var mode = getTaxMode();
    set('taxModeText', mode > 0 ? (mode === 2 ? '·价内' : '·价外') : '');
    // 费用计税时「费用合计」显示的是含税值，标出来免得和填的数对不上
    set('feeTaxHint', getFeeTax() ? '（含税）' : '');

    // 没有费用/优惠时对应行整行隐藏，避免页面上多出 0.00 的行
    var show = function(id, on){ var el = document.getElementById(id); if (el) el.style.display = on ? '' : 'none'; };
    show('rowFees', s.fees > 0);
    show('rowDiscount', s.discount > 0);
    show('rowTotal', getTaxRate() > 0 || s.fees > 0 || s.discount > 0);
}
// 供 doc-fees.js 调用：费用行/优惠输入变化后重算合计
window.docRecalc = calcTotal;

// ===== 带出租 / 含税 两个开关（与报价单表单同一套实现）=====
// 含税是否勾选（2026-11-11 方案 c）：含税单价列与合计区 colspan 都跟着它走
function isTaxOn() {
    var cb = document.getElementById('includeTax');
    return !!(cb && cb.checked);
}
function syncSumColspan() {
    // 押金列、含税单价列（2026-11-11）随勾选显隐，合计行的 colspan 必须跟着变，否则「合计」会错位到备注列下面
    var span = 3 + (isRentalOn() ? 1 : 0) + (isTaxOn() ? 1 : 0);
    document.querySelectorAll('.sumLabel').forEach(function(td){ td.colSpan = span; });
}
function toggleRental() {
    var on = isRentalOn();
    document.querySelectorAll('.col-deposit').forEach(function(el){ el.style.display = on ? '' : 'none'; });
    var rd = document.getElementById('rowDeposit');
    if (rd) rd.style.display = on ? '' : 'none';
    syncSumColspan();
    if (!on) {
        // 取消勾选时把押金清零：列都藏了，留着值会让押金合计在下次勾选时凭空冒出来
        document.querySelectorAll('.deposit-input').forEach(function(i){ i.value = 0; });
    }
    calcTotal();
}
function toggleTax() {
    var on = document.getElementById('includeTax').checked;
    var inp = document.getElementById('taxRate');
    inp.disabled = !on;          // 未勾选时不提交，后端再兜底判一次 include_tax
    if (!on) inp.value = 0;
    var g = document.getElementById('taxRateGroup');
    if (g) g.style.opacity = on ? '' : '.5';
    // 税额算法单选（2026-11-10）跟随含税开关：未勾含税时 disabled 不提交（后端强制价外）
    var mg = document.getElementById('taxModeGroup');
    if (mg) mg.style.opacity = on ? '' : '.5';
    document.querySelectorAll('input[name="tax_mode"]').forEach(function(r){ r.disabled = !on; });
    // 费用计税（2026-11-10）跟随含税开关：未含税时禁用并取消勾选（税率为 0 乘不乘一样）
    var ft = document.getElementById('feeTax');
    if (ft) { ft.disabled = !on; if (!on) ft.checked = false; }
    var fg = document.getElementById('feeTaxGroup');
    if (fg) fg.style.opacity = on ? '' : '.5';
    // 含税单价列（2026-11-11 方案 c）：勾含税才显示；列显隐影响合计区 colspan，须同步
    document.querySelectorAll('.col-taxprice').forEach(function(el){ el.style.display = on ? '' : 'none'; });
    syncSumColspan();
    // 不含税时「货款小计 / 税额 / 价税合计」都等于本单合计，再显示是重复；含税时才展开这三行
    ['rowGoods', 'rowTax', 'rowTotal'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) el.style.display = on ? '' : 'none';
    });
    recalcAllRows();
    calcTotal();
}
// 税率或算法变化后，所有明细行都要重算行金额（只调 calcTotal 的话，行内金额还是旧算法/旧税率的值）
function recalcAllRows() {
    document.querySelectorAll('.qty-input').forEach(function(q){ calcRow(q); });
}
function onTaxRateChange() { recalcAllRows(); calcTotal(); }
function onTaxModeChange() { recalcAllRows(); calcTotal(); }
function onFeeTaxChange() { calcTotal(); }

// 首屏算一次：PHP 只输出了 total_amount，「货款小计 / 税额 / 押金合计」三行要在这里补齐。
// 编辑已有订单时不调用的话，那几行会一直停在占位值 0.00。
// syncSumColspan() 兜底：浏览器可能恢复刷新前的勾选状态（Firefox 会保留），
// 这时 PHP 输出的 colspan 与实际列数不�