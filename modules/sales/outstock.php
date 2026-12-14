<?php
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/migration.php';
// 业务员 / 状态筛选：报价、合同、订单、出库四个列表共用同一套
require_once __DIR__ . '/bill_filter.php';
// 费用明细 + 整单优惠（2026-11-04）：费用走独立表 doc_fees，不进商品明细，不影响库存
require_once __DIR__ . '/../../includes/doc_fees.php';
// 业务回收站（二期）：彻底删除已撤销出库单前写快照
require_once __DIR__ . '/../../includes/recycle_bin.php';
require_permission('sales_outstock');
$pdo = getDB();
$isAdmin = (get_user_role() === 'admin');
// 出库的三个动作分开授权：能看这张列表（sales_outstock，上面已校验）
// ≠ 能出库（create）≠ 能撤销（undo）≠ 能看全部（all）
$canCreate = check_sales_outstock_create();
$canUndo   = check_sales_outstock_undo();
$seeAll    = check_sales_outstock_all();

// 执行数据库迁移（替代运行时 ALTER TABLE）
run_migrations();

$page = max(1, intval($_GET['page'] ?? 1));
$search = $_GET['search'] ?? '';
$employee = trim($_GET['employee'] ?? '');   // 按业务员筛：下拉直接选某个人
// 已撤销单据默认隐藏（2026-11-15）：进入页面默认只看有效出库单；
// 下拉选「已撤销」单独查看，选「全部状态（含已撤销）」看全部——'all' 规范化为不过滤
$status   = $_GET['status'] ?? 'confirmed';  // 按状态筛
if ($status === 'all') { $status = ''; }
$dateRange = sales_date_range();             // 业务日期区间：按出库日期 outstock_date 过滤

$where = ''; $params = [];
$conditions = [];
// 出库单的业务员有两处：employee_id（关联 users.real_name）和 salesperson_name
// （单据上直接存的名字），历史单据存在 employee_id=0 但名字有值，两边都要认
if ($search) {
    $conditions[] = "(so.bill_no LIKE ? OR c.name LIKE ?
                      OR IFNULL(u.real_name,'') LIKE ? OR IFNULL(so.salesperson_name,'') LIKE ?)";
    $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%";
}
if ($employee !== '') {
    $ec = sales_emp_cond($pdo, $employee, 'so', 'employee_id', 'salesperson_name');
    if ($ec['cond'] !== '') { $conditions[] = $ec['cond']; $params = array_merge($params, $ec['params']); }
}
if ($status !== '') {
    $conditions[] = "so.status = ?";
    $params[] = $status;
}
if ($dateRange['from'] !== '' && $dateRange['to'] !== '') {
    $dc = sales_date_condition('so', 'outstock_date', $dateRange['from'], $dateRange['to']);
    if ($dc['cond'] !== '') { $conditions[] = $dc['cond']; $params = array_merge($params, $dc['params']); }
}
// 出库单可见范围：与出库详情页同一口径 —— 客户归属本人，或本人亲手创建。
//
// 原来只按 user_id（创建人）过滤，这里有个坑：出库单通常是库管在订单页
// 替业务员点的「出库」，user_id 记的是库管，于是业务员永远看不到自己客户的
// 出库单（表现就是「明明给了销售出库权限却看不到单子」）。
//
// 保留 user_id 这一支是兜底：库管替别人出货时，也不会把自己刚出的单弄丢。
// 勾了 sales_outstock_all（或 sales_view_all）的人不加限制。
// 注：没有关联客户的出库单（customer_id 为空或客户已删）c.owner_id 为 NULL，
//     谁都匹配不上，仅管理员可见 —— 与 CRM/销售/追踪全站口径一致。
if (!$seeAll) {
    $conditions[] = "(c.owner_id = ? OR so.user_id = ?)";
    $params[] = get_user_id();
    $params[] = get_user_id();
}
if ($conditions) {
    $where = "WHERE " . implode(" AND ", $conditions);
}

$perPage = ITEMS_PER_PAGE; $offset = ($page-1)*$perPage;
// COUNT 和列表都必须 JOIN users：搜索/筛选用到 u.real_name，漏了会报 Unknown column
$stmt = $pdo->prepare("SELECT COUNT(*) FROM sales_outstocks so LEFT JOIN customers c ON so.customer_id=c.id LEFT JOIN users u ON so.employee_id=u.id $where"); $stmt->execute($params); $total = $stmt->fetchColumn();
$pages = ceil($total/$perPage);

$stmt = $pdo->prepare("SELECT so.*, c.name as customer_name, w.name as warehouse_name, u.real_name as employee_name FROM sales_outstocks so LEFT JOIN customers c ON so.customer_id=c.id LEFT JOIN warehouses w ON so.warehouse_id=w.id LEFT JOIN users u ON so.employee_id=u.id $where ORDER BY so.id DESC LIMIT $offset,$perPage");
$stmt->execute($params); $list = $stmt->fetchAll();

// 状态列显示所属订单的出库进度（2026-11-14 分批发货）：出库单自身都是「已确认」没有区分度，
// 用户关心的是"这张单出完后，订单出完了没有"——未出完显示「部分出库」，出完显示「全部出库」。
// 批量聚合（IN + GROUP BY），不给列表加逐行查询；手工出库单（order_id=0）无订单概念，仍显示「已出库」
$osOrderedMap = []; $osOutedMap = [];
if ($list) {
    $osIds = array_filter(array_column($list, 'order_id'));
    if ($osIds) {
        $phOs = implode(',', array_fill(0, count($osIds), '?'));
        $stOs = $pdo->prepare("SELECT order_id, COALESCE(SUM(quantity),0) q FROM sales_order_items WHERE order_id IN ($phOs) GROUP BY order_id");
        $stOs->execute(array_values($osIds));
        foreach ($stOs->fetchAll() as $rOs) { $osOrderedMap[intval($rOs['order_id'])] = floatval($rOs['q']); }
        $stOs = $pdo->prepare("SELECT o.order_id, COALESCE(SUM(oi.quantity),0) q FROM sales_outstock_items oi
            JOIN sales_outstocks o ON o.id=oi.outstock_id
            WHERE o.order_id IN ($phOs) AND o.status='confirmed' GROUP BY o.order_id");
        $stOs->execute(array_values($osIds));
        foreach ($stOs->fetchAll() as $rOs) { $osOutedMap[intval($rOs['order_id'])] = floatval($rOs['q']); }
    }
}

// 状态筛选只列实际会出现的两种：出库即 confirmed，撤销后为 cancelled
// （draft 在出库单里不出现，所以不列，避免选了个永远为空的选项）
$statusLabels = ['confirmed'=>'已确认','cancelled'=>'已撤销'];

$customers = get_options('customers','id','name','status=1');
// 获取所有客户详细信息用于下拉
$custList = $pdo->query("SELECT id,name,phone,address,contact FROM customers WHERE status=1 ORDER BY name")->fetchAll();
$warehouses = get_options('warehouses','id','name','status=1');
$employees = get_options('users','id','real_name','status=1');
$empList = $pdo->query("SELECT id,real_name as name,phone FROM users WHERE status=1 ORDER BY real_name")->fetchAll();
$products = $pdo->query("SELECT id,sku,name,spec,sale_price,(SELECT name FROM units WHERE id=unit_id) as unit_name FROM products WHERE status=1 ORDER BY sort_order, id")->fetchAll();
// 费用项目预设（运费/安装费…），新增出库弹窗里的费用行用
$feeItemNames = get_fee_item_names();

// 从销售订单跳转过来的预填数据
$fromOrder = null; $fromItems = []; $fromFees = []; $fromDiscount = 0.0;
// 从订单页「出库」按钮跳过来时预填单据。没 create 权限的一律忽略这个参数：
// 否则销售只要手敲 outstock.php?from_order=xx 就能绕过按钮打开新增出库弹窗。
if ($canCreate && isset($_GET['from_order']) && intval($_GET['from_order']) > 0) {
    $oid = intval($_GET['from_order']);
    // 分批发货（2026-11-14）：允许同一订单多次出库（每次一张出库单），预填数量=剩余未出。
    // 已撤销的（status='cancelled'）不计入已出。历史出库单在表单上方列出供核对
    $stmt = $pdo->prepare("SELECT id, bill_no FROM sales_outstocks WHERE order_id=? AND status='confirmed' ORDER BY id");
    $stmt->execute([$oid]);
    $outHistory = $stmt->fetchAll();
    $outMap = [];   // product_id => 已出数量合计
    if ($outHistory) {
        $ohIds = array_column($outHistory, 'id');
        $phOh = implode(',', array_fill(0, count($ohIds), '?'));
        $stOh = $pdo->prepare("SELECT oi.product_id, SUM(oi.quantity) q FROM sales_outstock_items oi WHERE oi.outstock_id IN ($phOh) GROUP BY oi.product_id");
        $stOh->execute($ohIds);
        foreach ($stOh->fetchAll() as $rOh) { $outMap[intval($rOh['product_id'])] = floatval($rOh['q']); }
    }
    {
        $stmt = $pdo->prepare("SELECT o.*, c.name as customer_name, c.id as cid, u.real_name as emp_name, u.phone as emp_phone FROM sales_orders o LEFT JOIN customers c ON o.customer_id=c.id LEFT JOIN users u ON o.employee_id=u.id WHERE o.id=?");
        $stmt->execute([$oid]);
        $fromOrder = $stmt->fetch();
        if ($fromOrder) {
            // 使用订单明细的实际单价 i.price，而非产品主档的 sale_price；同时获取行备注
            $stmt = $pdo->prepare("SELECT i.*, p.name as product_name, p.sku, i.price as order_price FROM sales_order_items i JOIN products p ON i.product_id=p.id WHERE i.order_id=?");
            $stmt->execute([$oid]);
            $fromItems = $stmt->fetchAll();
            // 每行附上已出/剩余（分批发货）：预填数量=剩余，禁止累计超发
            foreach ($fromItems as &$fiRow) {
                $fiRow['outed_qty']  = $outMap[intval($fiRow['product_id'])] ?? 0;
                $fiRow['remain_qty'] = max(0, floatval($fiRow['quantity']) - $fiRow['outed_qty']);
            }
            unset($fiRow);
            // 费用行与优惠跟着订单带过来：否则出库金额和订单金额对不上
            $fromFees     = doc_fees_get('order', $oid);
            $fromDiscount = floatval($fromOrder['discount_amount'] ?? 0);
        }
    }
}

// 当前登录用户即默认操作人
$currentUser = get_user_name();
$currentEmpId = get_user_id();

// 彻底删除已撤销的出库单（2026-11-15）：仅 admin。库存已在撤销时回滚，物理删除只是清掉
// 留痕记录（含明细与收款变更日志）；有效单据（confirmed）绝不放行——必须先走撤销流程
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'hard_delete') {
    csrf_verify();
    if (!$isAdmin) die('无权限：彻底删除仅管理员可操作');
    $hid = intval($_POST['id'] ?? 0);
    $stH = $pdo->prepare("SELECT bill_no, status FROM sales_outstocks WHERE id=?");
    $stH->execute([$hid]);
    $hRow = $stH->fetch();
    if (!$hRow) {
        flash_set('出库单不存在');
    } elseif ($hRow['status'] !== 'cancelled') {
        flash_set('只能彻底删除「已撤销」的出库单，有效单据请先撤销');
    } else {
        $pdo->beginTransaction();
        $rbId = 0;
        try {
            // 已撤销出库单的库存已在撤销时回滚；这里只删留痕，快照恢复后仍保持 cancelled，不动库存
            $rbId = recycle_bin_capture_outstock($pdo, $hid, 'outstock.php:hard_delete');
            $pdo->prepare("DELETE FROM sales_outstock_items WHERE outstock_id=?")->execute([$hid]);
            try { $pdo->prepare("DELETE FROM sales_outstock_paylogs WHERE outstock_id=?")->execute([$hid]); } catch (Exception $e) {}
            $pdo->prepare("DELETE FROM doc_fees WHERE doc_type='outstock' AND doc_id=?")->execute([$hid]);
            $pdo->prepare("DELETE FROM sales_outstocks WHERE id=?")->execute([$hid]);
            recycle_bin_record_sales_post_delete($pdo, $rbId, 'sales_outstock');
            add_log(get_user_id(), 'delete', 'sales_outstock', "彻底删除已撤销出库单: {$hRow['bill_no']}(ID:$hid)（已入回收站 #$rbId）");
            $pdo->commit();
            flash_set('已彻底删除出库单：' . $hRow['bill_no'] . '（含明细与收款变更记录，可从回收站恢复）', 'success');
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            recycle_bin_rollback_capture($rbId);
            flash_set('删除失败：' . $e->getMessage());
        }
    }
    redirect("outstock.php?page=$page");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'save') {
    csrf_verify();
    // 藏了按钮还不够：直接构造 POST 一样能建单，这里必须再拦一道
    if (!$canCreate) die('无权限：执行出库需要「销售出库：执行出库」权限');
    $customerId = intval($_POST['customer_id']??0);
    $warehouseId = intval($_POST['warehouse_id']??0);
    $outstockDate = $_POST['outstock_date']??date('Y-m-d');
    $employeeId = intval($_POST['employee_id']??0);
    $receiverName = trim($_POST['receiver_name'] ?? '');
    $receiverPhone = trim($_POST['receiver_phone'] ?? '');
    $salespersonName = trim($_POST['salesperson_name'] ?? '');
    $salespersonPhone = trim($_POST['salesperson_phone'] ?? '');
    // 从选中的用户自动获取业务员信息
    if ($employeeId > 0) {
        $stmt = $pdo->prepare("SELECT real_name, phone FROM users WHERE id=?");
        $stmt->execute([$employeeId]);
        $userInfo = $stmt->fetch();
        if ($userInfo) {
            $salespersonName = $salespersonName ?: $userInfo['real_name'];
            $salespersonPhone = $salespersonPhone ?: ($userInfo['phone'] ?? '');
        }
    }
    $remark = $_POST['remark']??'';
    $pids = $_POST['product_id']??[];
    $qtys = $_POST['quantity']??[];
    $prices = $_POST['price']??[];
    $itemRemarks = $_POST['item_remark'] ?? [];





    $pdo->beginTransaction();
    try {
        // 含税口径（2026-10-27 对齐销售订单）：出库单的行金额必须是
        //   数量 × 单价 × (1 + 税率)，与 sales_orders 完全一致。
        // ⚠️ 原先这里是 $qty*$price（不含税），而**从订单转入时前端预填的却是订单明细的行金额
        //    （$fi['amount']，已含税）** —— 于是表单上看着 100 万、保存后变成 97 万，
        //    差的就是那 3% 的税。出库单金额要去给客户对账、又进销售统计，凭空少一块直接导致
        //    出库金额与订单金额长期对不上
        // 税率跟着单据走（写进 sales_outstocks.tax_rate）：老出库单税率 0，结果不变。
        // 税额算法（2026-11-10）同样跟随订单：从价内税订单出库时必须按 ÷(1−税率) 重算，
        // 否则出库金额与订单金额对不上（对账 Σ出库−Σ退货 也会跟着错）
        $taxRate = floatval($_POST['tax_rate'] ?? 0);
        if ($taxRate < 0) $taxRate = 0;
        $taxMode = (intval($_POST['tax_mode'] ?? 1) === 2 && $taxRate > 0) ? 2 : 1;
        if ($taxMode === 2 && $taxRate >= 100) $taxRate = 99.99;
        // 费用是否计税（2026-11-10 方案 A）：勾上后费用行是不含税价，按税率/算法算含税；
        // 不勾 = 现行口径（费用含税原值直加，老出库单全在此口径，金额永不变化）
        $feeTax = ($taxRate > 0 && !empty($_POST['fee_tax'])) ? 1 : 0;

        // 费用明细 + 整单优惠（2026-11-04）：与订单同口径，否则出库金额与订单金额对不上
        $feePost = doc_fees_from_post();
        if ($feePost['error'] !== '') throw new Exception($feePost['error'], 1);
        $feeRows   = $feePost['rows'];
        $feesTotal = doc_fees_total($feeRows);
        $discount  = doc_discount_from_post();
        $discountReason = trim((string)($_POST['discount_reason'] ?? ''));
        if (function_exists('mb_substr')) $discountReason = mb_substr($discountReason, 0, 100, 'UTF-8');
        // 业务类型（2026-11-28 方案C）：勾了「抵账出库」→ barter，销售统计排除；未勾默认 normal
        $bizType = (($_POST['biz_type'] ?? '') === 'barter') ? 'barter' : 'normal';

        $totalAmount = 0; $itemData = [];
        foreach ($pids as $i => $pid) {
            $qty = floatval($qtys[$i]??0); $price = floatval($prices[$i]??0);
            if ($pid && $qty>0) {
                // 复用 calc_doc_row_amount()：与后端它处、与前端 JS 是同一套公式，不会各自算出不同结果
                $amt = calc_doc_row_amount($qty, $price, $taxRate, $taxMode);
                $totalAmount += $amt;
                $itemData[]=['pid'=>intval($pid),'qty'=>$qty,'price'=>$price,'amt'=>$amt,'remark'=>$itemRemarks[$i]??''];
            }
        }

        // 分批发货（2026-11-14）：从订单出库时逐商品硬校验「本次 + 历史已出 ≤ 订购」，禁止超发。
        // 表单预填的是剩余数，这里再拦一道防止手改绕过；手工出库（order_id=0）不受此限
        // 数字格式化（去尾零）在超发校验和库存校验两处共用，必须定义在两个 if 块**之外**
        // （曾定义在超发 if 内部 → 手工出库时库存校验取不到，线上 Fatal error）
        $fmtNum = function ($n) { return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.'); };
        $fromOrderIdSave = intval($_POST['order_id'] ?? 0);
        if ($fromOrderIdSave > 0) {
            $stO = $pdo->prepare("SELECT i.product_id, i.quantity, p.name pname FROM sales_order_items i JOIN products p ON p.id=i.product_id WHERE i.order_id=?");
            $stO->execute([$fromOrderIdSave]);
            $orderedRows = [];
            foreach ($stO->fetchAll() as $rO) { $orderedRows[intval($rO['product_id'])] = ['qty'=>floatval($rO['quantity']), 'name'=>$rO['pname']]; }
            $stH = $pdo->prepare("SELECT oi.product_id, SUM(oi.quantity) q FROM sales_outstock_items oi JOIN sales_outstocks o ON o.id=oi.outstock_id WHERE o.order_id=? AND o.status='confirmed' GROUP BY oi.product_id");
            $stH->execute([$fromOrderIdSave]);
            $outedMapSave = [];
            foreach ($stH->fetchAll() as $rH) { $outedMapSave[intval($rH['product_id'])] = floatval($rH['q']); }
            foreach ($itemData as $itChk) {
                if (!isset($orderedRows[$itChk['pid']])) {
                    throw new Exception('出库商品不在订单明细中，请返回订单重新发起出库', 1);
                }
                $orderedQty = $orderedRows[$itChk['pid']]['qty'];
                $outedQty   = $outedMapSave[$itChk['pid']] ?? 0;
                if ($itChk['qty'] + $outedQty > $orderedQty + 0.001) {
                    throw new Exception('商品「' . $orderedRows[$itChk['pid']]['name'] . '」累计出库不能超过订购数量（已出 ' . $fmtNum($outedQty) . '，本次 ' . $fmtNum($itChk['qty']) . '，订购 ' . $fmtNum($orderedQty) . '）', 1);
                }
            }
        }

        // 优惠只能减商品部分（货值含税），不能超过它
        if ($discount > $totalAmount + 0.001) {
            throw new Exception('整单优惠不能超过商品价税合计 ¥' . number_format($totalAmount, 2, '.', ''), 1);
        }
        // 应收总计 = 商品价税合计 + 费用 − 优惠。
        // 费用计税（2026-11-10）时费用行是不含税价，先按本单税率+算法算成含税（与 calc_doc_amounts 同口径）
        $feesTaxed = $feeTax ? calc_tax_row_amount($feesTotal, 1, $taxRate, $taxMode) : $feesTotal;
        $totalAmount = round($totalAmount + $feesTaxed - $discount, 2);

        if (empty($itemData)) { $error='至少添加一个商品'; $pdo->rollBack(); }
        else {
            // 库存检查：出库前验证每个商品的库存是否充足（使用行锁防止超卖）。
            // 收集所有不足商品一次性报全（2026-11-15），并带上商品名——只报数字用户没法定位是哪个货
            $shortRows = [];
            foreach ($itemData as $it) {
                $stockCheck = $pdo->prepare("SELECT COALESCE(quantity,0) FROM inventory WHERE product_id=? AND warehouse_id=? FOR UPDATE");
                $stockCheck->execute([$it['pid'], $warehouseId]);
                $currentStock = floatval($stockCheck->fetchColumn());
                if ($currentStock < $it['qty']) {
                    $stmt = $pdo->prepare("SELECT name FROM products WHERE id=?");
                    $stmt->execute([$it['pid']]);
                    $pname = (string)$stmt->fetchColumn();
                    if ($pname === '') $pname = '商品#' . $it['pid'];
                    $shortRows[] = '「' . $pname . '」库存 ' . $fmtNum($currentStock) . '，本次出库 ' . $fmtNum($it['qty']);
                }
            }
            if ($shortRows) {
                throw new Exception('以下商品库存不足：' . implode('；', $shortRows), 1);
            }
            $billNo = generate_bill_no('CK');
            // 归属与业务员跟订单走（2026-11-04）：从订单出的出库单，user_id / employee_id
            // 直接继承订单——否则管理员代建的订单，业务员在出库列表里看不到自己的货。
            // 手工单（没关联订单）按"指定业务员 = 归属人"处理
            $docOwner = doc_owner_id($employeeId);
            $docEmployee = $employeeId;
            $fromOrderId = intval($_POST['order_id'] ?? 0);
            // 收款状态推断（2026-11-14）：创建出库单时按订单实际收款带出初始值，
            // 不再一律落「未付款」——订单收了定金，出库单就该显示已付定金。之后仍可手动修改
            $initPayStatus = 'unpaid';
            if ($fromOrderId > 0) {
                $ost = $pdo->prepare("SELECT user_id, employee_id, total_amount, received_amount FROM sales_orders WHERE id=?");
                $ost->execute([$fromOrderId]);
                if ($oRow = $ost->fetch()) {
                    if (intval($oRow['user_id']) > 0) { $docOwner = intval($oRow['user_id']); }
                    if (intval($oRow['employee_id']) > 0) { $docEmployee = intval($oRow['employee_id']); }
                    $oRecv = floatval($oRow['received_amount']);
                    $oTot  = floatval($oRow['total_amount']);
                    $initPayStatus = ($oRecv + 0.001 >= $oTot) ? 'paid_full' : ($oRecv > 0.001 ? 'paid_deposit' : 'unpaid');
                }
            }
            // tax_rate 跟着单据存：详情页/打印/后续可能的报表要按它还原价税构成
            $pdo->prepare("INSERT INTO sales_outstocks (bill_no,order_id,customer_id,warehouse_id,total_amount,pay_status,tax_rate,tax_mode,fee_tax,discount_amount,discount_reason,biz_type,status,outstock_date,employee_id,receiver_name,receiver_phone,salesperson_name,salesperson_phone,remark,user_id,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute([$billNo,$fromOrderId,$customerId,$warehouseId,round($totalAmount,2),$initPayStatus,$taxRate,$taxMode,$feeTax,$discount,$discountReason,$bizType,'confirmed',$outstockDate,$docEmployee,$receiverName,$receiverPhone,$salespersonName,$salespersonPhone,$remark,$docOwner,date('Y-m-d H:i:s')]);
            // ⚠️ 自增 id 必须立刻取，且必须校验 > 0（2026-11-11 事故）：
            // 之前这里取不到 id 时明细会被静默写成 outstock_id=0（该列没有外键约束，写入不报错），
            // 表现为「出库单有金额、明细却查不到」，而且整单能正常提交，属于最难发现的静默数据损坏。
            // 现在取不到就抛异常、整单回滚——宁可保存失败，也不许留下没有明细的出库单。
            $oid = intval($pdo->lastInsertId());
            if ($oid <= 0) {
                throw new Exception('出库单号获取失败（明细无法关联），请重新提交；若反复出现请联系管理员', 1);
            }
            // 归属与客户归属人不一致时只提示不拦
            $mismatchNotice = doc_owner_mismatch_notice($pdo, $docOwner, $customerId);
            $insStmt = $pdo->prepare("INSERT INTO sales_outstock_items (outstock_id,product_id,quantity,price,amount,remark) VALUES (?,?,?,?,?,?)");
            foreach ($itemData as $it) {
                $insStmt->execute([$oid,$it['pid'],$it['qty'],$it['price'],$it['amt'],$it['remark']]);
                update_inventory($it['pid'], $warehouseId, -$it['qty'], 'out', $billNo, 'sales_outstock', get_user_id());
            }
            // 更新关联订单状态（2026-11-14 分批发货）：按累计已出量流转
            // （累计<订购 → partial 部分出库；累计≥订购 → shipped），不再无条件置已出库
            $orderId = intval($_POST['order_id']??0);
            recalc_order_ship_status($orderId);
            // 费用行整组覆盖（先删后插），不进 sales_outstock_items —— 库存只按商品扣
            doc_fees_save('outstock', $oid, $feeRows);
            add_log(get_user_id(), 'create', 'sales_outstock', "销售出库: $billNo");
            $pdo->commit();
            if ($mismatchNotice !== '') { flash_set($mismatchNotice, 'warning'); }
            redirect('outstock.php');
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Outstock save error: '.$e->getMessage());
        // code=1 是费用/优惠的校验提示，直接展示；其它异常仍走通用文案
        $error = $e->getCode() === 1 ? $e->getMessage() : '保存失败：' . $e->getMessage();
    }

}

// 撤销出库（恢复库存 + 出库单置「已撤销」留痕 + 订单回到已确认）仅admin，原因必填
// Q1=B：不再物理删除，避免「出了库又撤」的痕迹在单据层面彻底消失
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'undo') {
    csrf_verify();
    if (!$canUndo) die('无权限：撤销出库需要「销售出库：撤销出库」权限');
    $oid = intval($_POST['id']??0);
    $cancelReason = trim($_POST['cancel_reason'] ?? '');
    $stmt = $pdo->prepare("SELECT * FROM sales_outstocks WHERE id=?");
    $stmt->execute([$oid]);
    $outstock = $stmt->fetch();
    if (!$outstock) {
        flash_set('出库单不存在');
    } elseif ($outstock['status'] !== 'confirmed') {
        flash_set('该出库单已撤销，无需重复操作');
    } elseif ($cancelReason === '') {
        flash_set('撤销出库必须填写原因');
    } else {
        $pdo->beginTransaction();
        try {
            undo_sales_outstock($oid, $cancelReason);
            $pdo->commit();
            flash_set('已撤销出库 ' . $outstock['bill_no'] . '：库存已恢复，出库单留痕保留', 'success');
        } catch (Exception $e) {
            $pdo->rollBack();
            error_log('Undo outstock error: '.$e->getMessage());
            flash_set('撤销出库失败：' . $e->getMessage());
        }
    }
    redirect('outstock.php');
}

?>

<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-truck-fast"></i> 销售出库</h1>
    <?php // 新增出库单原来谁都能点，销售也能自己开单；现在收口到 create 权限 ?>
    <?php if ($canCreate): ?>
    <button class="btn btn-primary" onclick="openOutModal()"><i class="fa-solid fa-plus"></i> 新增出库单</button>
    <?php endif; ?>
</div>
<?php flash_show(); ?>
<?php if (isset($error)): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>

<?php // 业务员下拉：出库单特殊，employee_id 关联的名字和 salesperson_name 文本名要合并去重 ?>
<?php // 2026-11-25 放开为全员可见：下拉选项按可见范围过滤——管理员/看全部的人拿全量名单，
      // 受限角色（业务员/库管）只列出「他可见出库单里出现过的业务员」，筛选结果永远不会越出可见范围 ?>
<?php
if ($isAdmin || $seeAll) {
    $empOptions = sales_emp_options($pdo, 'sales_outstocks', 'employee_id', 'salesperson_name');
} else {
    $empOptions = sales_emp_options($pdo, 'sales_outstocks', 'employee_id', 'salesperson_name',
        ' LEFT JOIN customers c ON c.id = t.customer_id',
        '(c.owner_id = ? OR t.user_id = ?)',
        [get_user_id(), get_user_id()]);
}
?>
<form class="filter-bar" method="get">
    <div class="search-box"><i class="fa-solid fa-search"></i><input type="text" name="search" class="form-control" placeholder="搜索单号/客户/业务员..." value="<?= htmlspecialchars($search) ?>"></div>
    <button type="submit" class="btn btn-primary btn-sm">查询</button>
    <?= sales_emp_select($empOptions, $employee) ?>
    <?= sales_status_select($statusLabels, $status, 'all', '全部状态（含已撤销）') ?>
    <?= sales_date_inputs($dateRange['from'], $dateRange['to'], $dateRange['range'], $dateRange['error']) ?>
    <?php if($search || $employee || $status || $dateRange['from'] || $dateRange['to'] || $dateRange['range']): ?><a href="outstock.php" class="btn btn-outline btn-sm">清除</a><?php endif; ?>
</form>

<div class="card"><div class="card-body" style="padding:0;"><div class="table-container">
<table>
<thead><tr><th>单号</th><th>客户</th><th>仓库</th><th>金额</th><th>日期</th><th>业务员</th><th>状态</th><th>操作</th></tr></thead>
<tbody>
<?php if ($list): foreach ($list as $item): ?>
<tr>
    <td><strong><?=$item['bill_no']?></strong><?php if (($item['biz_type'] ?? 'normal') === 'barter'): ?>
        <?php // 业务类型标记（2026-11-28 方案C）：抵账出库在列表里一眼可辨，且不计销售额 ?>
        <span class="badge badge-warning" title="抵账/非销售出库：不计入销售额统计">抵账</span><?php endif; ?></td>
    <td><?=customer_link($item['customer_id'] ?? 0, $item['customer_name'])?></td>
    <td><?=htmlspecialchars($item['warehouse_name']?:'-')?></td>
    <td><strong>¥<?=format_money($item['total_amount'])?></strong></td>
    <td><?=$item['outstock_date']?></td>
    <td><?=htmlspecialchars($item['salesperson_name']?:'-')?></td>
    <td><?php if ($item['status']==='cancelled'): ?><span class="badge badge-danger" title="已撤销，库存已恢复，不计入已出库">已撤销</span><?php
        // 分批发货（2026-11-14）：按所属订单的累计出库量区分「部分出库 / 全部出库」
        elseif (intval($item['order_id']) > 0):
            $osOrd = $osOrderedMap[intval($item['order_id'])] ?? 0;
            $osOut = $osOutedMap[intval($item['order_id'])] ?? 0;
            if ($osOrd > 0 && $osOut + 0.001 >= $osOrd): ?><span class="badge badge-success" title="该订单的全部货物已出完">全部出库</span><?php else: ?><span class="badge badge-warning" title="该订单还有部分货物未出库，可继续出库">部分出库</span><?php endif;
        else: ?><span class="badge badge-success" title="手工出库单，不关联订单">已出库</span><?php endif; ?></td>
    <td>
        <a href="outstock_view.php?id=<?=$item['id']?>" class="btn btn-sm btn-outline" title="详情"><i class="fa-solid fa-eye"></i></a>
        <a href="outstock_view.php?id=<?=$item['id']?>&print=1" class="btn btn-sm btn-outline" title="打印出库单"><i class="fa-solid fa-print"></i></a>
        <?php if ($item['status']=='confirmed' && $canUndo): ?>
        <a href="javascript:void(0)" class="btn btn-sm btn-outline" title="撤销出库（恢复库存，出库单置已撤销留痕）" style="color:var(--warning)" onclick="showUndoModal(<?=$item['id']?>,'<?=$item['bill_no']?>')"><i class="fa-solid fa-rotate-left"></i></a>
        <?php endif; ?>
        <?php if ($item['status']=='cancelled' && $isAdmin): ?>
        <?php // 已撤销单据物理删除（2026-11-15）：仅 admin，库存已在撤销时回滚，删除只清留痕 ?>
        <form method="post" style="display:inline" onsubmit="return confirm('彻底删除出库单 <?= htmlspecialchars($item['bill_no'], ENT_QUOTES) ?>？\n将连同明细、收款变更记录一起物理删除，不可恢复！')"><?= csrf_field() ?><input type="hidden" name="action" value="hard_delete"><input type="hidden" name="id" value="<?=$item['id']?>"><button class="btn btn-sm btn-outline" title="彻底删除（仅已撤销单）" style="color:var(--danger)"><i class="fa-solid fa-trash"></i></button></form>
        <?php endif; ?>
    </td>
</tr>
<?php endforeach; else: ?>
<tr><td colspan="8"><div class="empty-state"><i class="fa-solid fa-truck-fast"></i><p>暂无出库记录</p></div></td></tr>
<?php endif; ?>
</tbody>
</table></div></div></div>

<?php if($pages>1): ?><div class="pagination"><span class="info">共<?=$total?>条/<?=$pages?>页</span><?php // 翻页要带上当前所有筛选条件：原来写死成 ?page=N，一点第 2 页搜索词就丢了 ?>
<?php for($i=1;$i<=$pages;$i++): ?><a href="?<?=sales_page_query($i, ['search','employee','status','date_from','date_to','range'])?>" class="<?=$i==$page?'active':''?>"><?=$i?></a><?php endfor; ?></div><?php endif; ?>

<!-- 新增出库单弹窗 -->
<div class="modal-overlay" id="outModal"><div class="modal modal-lg"><div class="modal-header"><h3 class="modal-title">新增销售出库</h3><button class="modal-close" onclick="closeModal('outModal')">&times;</button></div>
<form method="post" onsubmit="return syncCustomerInfo()" style="display:flex;flex-direction:column;flex:1;min-height:0;"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="order_id" id="oform_order_id" value="<?=$fromOrder['id']??0?>">
<?php if (!empty($outHistory) && !empty($fromOrder)): ?>
<div class="alert alert-info" style="margin-bottom:10px;padding:8px 12px;font-size:13px;">
    <i class="fa-solid fa-truck-fast"></i> 该订单已出库 <?=count($outHistory)?> 次：
    <?php foreach ($outHistory as $oh): ?><a href="outstock_view.php?id=<?=intval($oh['id'])?>" target="_blank"><?=htmlspecialchars($oh['bill_no'])?></a>&nbsp;<?php endforeach; ?>
    <br>本次数量已自动填为<b>剩余未出数量</b>，可以改小（分批出），累计不能超过订购数量。
</div>
<?php endif; ?>
<div class="modal-body">
    <div class="form-row">
        <div class="form-group">
            <label class="form-label">客户 <span class="required">*</span></label>
            <div style="display:flex;gap:6px;">
                <select name="customer_id" id="ocust" class="form-control searchable" data-ajax="/api/search_partners.php?type=customer" onchange="onCustChange()" required style="flex:1;">
                    <option value="">选择客户</option>
                    <?php foreach($custList as $c): ?>
                    <option value="<?=$c['id']?>" data-phone="<?=htmlspecialchars($c['phone'])?>" data-address="<?=htmlspecialchars($c['address'])?>" data-contact="<?=htmlspecialchars($c['contact'])?>"><?=htmlspecialchars($c['name'])?></option>
                    <?php endforeach; ?>
                </select>
                <button type="button" class="btn btn-sm btn-outline" onclick="showNewCustomer()" style="white-space:nowrap;"><i class="fa-solid fa-plus"></i> 新增</button>
            </div>
        </div>
        <div class="form-group"><label class="form-label">仓库 <span class="required">*</span></label><select name="warehouse_id" class="form-control" required><option value="">选择仓库</option><?php foreach($warehouses as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></div>
        <div class="form-group"><label class="form-label">出库日期</label><input type="date" name="outstock_date" class="form-control" value="<?=date('Y-m-d')?>"></div>
    </div>

    <!-- 新增客户内联表单 -->
    <div id="newCustomerForm" style="display:none;background:#f8fafc;padding:16px;border-radius:8px;margin-bottom:12px;border:1px solid #e2e8f0;">
        <div class="flex-between mb-2"><strong>新增客户信息</strong><button type="button" class="btn btn-sm btn-outline" onclick="hideNewCustomer()">取消</button></div>
        <div class="form-row">
            <div class="form-group"><label class="form-label">客户名称 <span class="required">*</span></label><input type="text" id="nc_name" class="form-control" placeholder="必填"></div>
            <div class="form-group"><label class="form-label">客户电话</label><input type="text" id="nc_phone" class="form-control"></div>
        </div>
        <div class="form-group"><label class="form-label">客户地址</label><input type="text" id="nc_address" class="form-control"></div>
        <button type="button" class="btn btn-primary btn-sm" onclick="addNewCustomer()">保存客户并继续</button>
        <span id="nc_msg" style="margin-left:10px;font-size:12px;"></span>
    </div>

    <div class="form-row">
        <div class="form-group"><label class="form-label">接货人员</label><input type="text" name="receiver_name" id="oreceiver" class="form-control" placeholder="接货人姓名"></div>
        <div class="form-group"><label class="form-label">接货人电话</label><input type="text" name="receiver_phone" id="oreceiver_phone" class="form-control" placeholder="接货人电话"></div>
    </div>
    <div class="form-row">
        <div class="form-group">
            <label class="form-label">业务员</label>
            <select name="employee_id" id="osalesperson_select" class="form-control" onchange="onSalespersonSelect()">
                <option value="0">选择业务员</option>
                <?php foreach($empList as $e): ?>
                <option value="<?=$e['id']?>" data-phone="<?=htmlspecialchars($e['phone']??'')?>"><?=htmlspecialchars($e['name'])?> <?=htmlspecialchars($e['phone']??'')?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group"><label class="form-label">业务员电话</label><input type="text" name="salesperson_phone" id="osalesperson_phone" class="form-control" placeholder="自动填充" readonly></div>
    </div>
    <div class="form-row">
        <div class="form-group">
            <label class="form-label">操作人</label>
            <input type="text" class="form-control" value="<?=htmlspecialchars($currentUser)?>" readonly>
            <small style="color:var(--gray-500);">操作人默认为当前登录账户</small>
        </div>
    </div>

    <?php // 税率（2026-10-27 新增）：出库单必须与来源订单同口径，否则金额对不上。
          // 默认 0 —— 手工新建的出库单与改造前完全一致，不会莫名多出税。
          // 税额算法（2026-11-10）：与税率一起从来源订单带出（价内税订单出库也按价内算） ?>
    <div class="form-row">
        <div class="form-group">
            <label class="form-label">税率(%)</label>
            <input type="number" step="0.01" min="0" max="100" name="tax_rate" id="otaxRate" class="form-control" value="0" oninput="recalcAllORows()">
            <small style="color:var(--gray-500);">出库金额为<strong>含税金额</strong>，与销售订单保持一致；从订单出库时自动带出税率</small>
        </div>
        <div class="form-group">
            <label class="form-label">税额算法</label>
            <label style="display:inline-flex;align-items:center;gap:4px;font-size:13px;font-weight:400;margin:0 10px 0 0;cursor:pointer;">
                <input type="radio" name="tax_mode" value="1" checked onchange="recalcAllORows()" style="width:auto;">价外
            </label>
            <label style="display:inline-flex;align-items:center;gap:4px;font-size:13px;font-weight:400;margin:0;cursor:pointer;"
                   title="含税 = 不含税 ÷ (1−税率)，与价内税订单同口径">
                <input type="radio" name="tax_mode" value="2" onchange="recalcAllORows()" style="width:auto;">价内
            </label>
            <small style="color:var(--gray-500);display:block;">从订单出库时自动带出</small>
        </div>
        <div class="form-group">
            <?php // 费用计税（2026-11-10 方案 A）：勾上后费用行填【不含税价】，按税率/算法算含税进合计；
                  // 不勾 = 费用填多少算多少（老出库单口径）。从订单出库时跟随订单设置 ?>
            <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:400;margin:0;cursor:pointer;height:38px;"
                   title="勾选后费用行填不含税价，系统按税率算含税进合计；不勾则费用填多少算多少（老单据口径）">
                <input type="checkbox" name="fee_tax" id="oFeeTax" value="1" onchange="calcOTotal()" style="width:auto;">
                费用也计税
            </label>
            <small style="color:var(--gray-500);display:block;">勾选后费用行填不含税价</small>
        </div>
        <div class="form-group">
            <label class="form-label">不含税金额(¥)</label>
            <div class="form-control" style="background:var(--gray-100);" id="oGoodsAmount">0.00</div>
            <small style="color:var(--gray-500);">自动计算：Σ 数量×单价，用于核对</small>
        </div>
    </div>
    <div class="flex-between mb-2"><label class="form-label" style="margin:0;">商品明细</label><?php if (!$fromOrder): ?><button type="button" class="btn btn-sm btn-outline" onclick="addORow()"><i class="fa-solid fa-plus"></i> 添加</button><?php endif; ?></div>
    <div class="table-container"><table>
        <thead><tr><th>商品</th><th style="width:90px">数量</th><th style="width:90px">单价</th><th style="width:100px">金额</th><th style="width:110px">备注</th><?php if (!$fromOrder): ?><th style="width:50px"></th><?php endif; ?></tr></thead>
        <tbody id="outItems"><?php if (!$fromOrder): ?><tr id="outTpl">
            <td><select name="product_id[]" class="form-control psel" onchange="updateOp(this)" required><option value="">选择商品</option><?php foreach($products as $p): ?><option value="<?=$p['id']?>" data-price="<?=$p['sale_price']?>"><?=$p['name'].' ['.$p['sku'].']'?></option><?php endforeach; ?></select></td>
            <td><input type="number" step="1" name="quantity[]" class="form-control oqty" value="1" onchange="calcORow(this)" required></td>
            <td><input type="number" step="0.01" name="price[]" class="form-control oprice" value="0" onchange="calcORow(this)" required></td>
            <td><input type="text" class="form-control oamt" value="0" readonly></td>
            <td><input type="text" name="item_remark[]" class="form-control" placeholder="备注"></td>
            <td><button type="button" class="btn btn-sm btn-danger" onclick="this.closest('tr').remove();calcOTotal()">×</button></td>
        </tr><?php endif; ?></tbody>
        <?php // 合计是【含税】金额；税率 > 0 时在标签上标出来，避免与明细里「数量×单价」对不上时产生误解 ?>
        <tfoot><tr><td colspan="4" class="text-right"><strong>合计<span id="oTaxLabel"></span>：</strong></td><td><strong id="outTotal">¥0.00</strong></td><?php if (!$fromOrder): ?><td></td><?php endif; ?></tr></tfoot>
    </table></div>

    <?php // 费用明细（2026-11-04）：独立表 doc_fees，不进商品明细 —— 不参与库存扣减 ?>
    <?= doc_fees_form_html([], $feeItemNames) ?>
    <div class="form-row mt-2" style="align-items:flex-start;">
        <div class="form-group" style="max-width:200px;">
            <label class="form-label">整单优惠(¥)</label>
            <input type="number" step="0.01" min="0" name="discount_amount" id="docDiscountAmount" class="form-control" value="" placeholder="0.00">
            <small style="color:var(--gray-500);">只减商品部分</small>
        </div>
        <div class="form-group" style="flex:1;min-width:200px;">
            <label class="form-label">优惠原因</label>
            <input type="text" name="discount_reason" class="form-control" maxlength="100" value="" placeholder="选填">
        </div>
    </div>

    <?php // 业务类型（2026-11-28 方案C）：抵账出库不计销售额，货与应收流程不变 ?>
    <div class="form-group">
        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:13px;color:var(--gray-700);">
            <input type="checkbox" name="biz_type" value="barter" style="width:auto;margin:0;">
            抵账/非销售出库（不计销售额，货照出、应收照常核销）
        </label>
    </div>

    <div class="form-group mt-2"><label class="form-label">备注</label><textarea name="remark" class="form-control" rows="2"></textarea></div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('outModal')">取消</button><button type="submit" class="btn btn-primary">保存出库</button></div>
</form></div></div>

<?php // 费用行的增删与合计：与报价单 / 销售订单表单共用同一份；?v=filemtime 防浏览器缓存
      $docFeesJs = __DIR__ . '/../../assets/js/doc-fees.js'; ?>
<script src="../../assets/js/doc-fees.js?v=<?= file_exists($docFeesJs) ? filemtime($docFeesJs) : time() ?>"></script>
<script>
var outProductOptionsHtml='<?php foreach($products as $p): ?><option value="<?=$p['id']?>" data-price="<?=$p['sale_price']?>"><?=js_escape($p['name']).' ['.js_escape($p['sku']).']'?></option><?php endforeach; ?>';

function buildOutRow(pid,qty,price,amt,canDelete,remark,outed,remain){
    var tr=document.createElement('tr');
    var html='<td><select name="product_id[]" class="form-control psel" onchange="updateOp(this)" required><option value="">选择商品</option>'+outProductOptionsHtml+'</select></td>';
    // 分批发货（2026-11-14）：数量框下方显示「已出/剩余」参考；outed 传 null 时不显示（手工出库）
    var outHint = (outed !== null && outed !== undefined)
        ? '<small style="display:block;font-size:11px;color:var(--gray-500);line-height:1.2;margin-top:2px;">已出 '+outed+'，剩余 '+remain+'</small>' : '';
    html+='<td><input type="number" step="1" name="quantity[]" class="form-control oqty" value="'+qty+'" onchange="calcORow(this)" required>'+outHint+'</td>';
    html+='<td><input type="number" step="0.01" name="price[]" class="form-control oprice" value="'+price+'" onchange="calcORow(this)" required></td>';
    html+='<td><input type="text" class="form-control oamt" value="'+amt+'" readonly></td>';
    html+='<td><input type="text" name="item_remark[]" class="form-control" value="'+(remark||'')+'" placeholder="备注"></td>';
    if(canDelete) html+='<td><button type="button" class="btn btn-sm btn-danger" onclick="this.closest(\'tr\').remove();calcOTotal()">×</button></td>';
    tr.innerHTML=html;
    if(pid){ var sel=tr.querySelector('.psel'); for(var i=0;i<sel.options.length;i++){ if(sel.options[i].value==pid){sel.selectedIndex=i;break;} } }
    document.getElementById('outItems').appendChild(tr);
}

function openOutModal(){
    document.getElementById('ocust').selectedIndex=0;
    document.getElementById('oreceiver').value='';
    document.getElementById('oreceiver_phone').value='';
    document.getElementById('osalesperson_select').selectedIndex=0;
    document.getElementById('osalesperson_phone').value='';
    document.getElementById('oform_order_id').value='0';
    // 税率复位：手工出库默认不含税，不能沿用上一次留下的税率和来源订单的税率
    document.getElementById('otaxRate').value='0';
    // 税额算法复位为价外（手工出库默认口径）
    var otm = document.querySelector('input[name="tax_mode"][value="1"]'); if (otm) otm.checked = true;
    // 费用计税复位为不勾（手工出库默认口径：费用填多少算多少）
    var oft = document.getElementById('oFeeTax'); if (oft) oft.checked = false;
    // 费用/优惠复位：手工出库不带上一单的费用行（doc-fees.js 提供）
    if (typeof docFeeClear === 'function') docFeeClear();
    var dEl = document.getElementById('docDiscountAmount'); if (dEl) dEl.value = '';
    var btEl = document.querySelector('input[name="biz_type"]'); if (btEl) btEl.checked = false;
    hideNewCustomer();
    var items=document.getElementById('outItems');
    // ⚠️ 别用 items.innerHTML='' —— 那会把【模板行 #outTpl】也一起清掉，
    //    而 addORow() 第一行就是 if(!document.getElementById('outTpl')) return;
    //    模板没了 → 点「添加」没反应，手工出库单加不了任何商品行（只有「从订单出库」能用）。
    //    模板行必须留着当克隆源，这里只删除用户实际加出来的行。
    //    $fromOrder 时模板行本来就不存在（由 $fromOrder 决定是否输出），
    //    这时 'tr:not(#outTpl)' 等价于清空全部，仍由 buildOutRow() 逐行重建，不受影响
    items.querySelectorAll('tr:not(#outTpl)').forEach(function(r){ r.remove(); });
    var tplRow=document.getElementById('outTpl');
    if(tplRow){
        tplRow.style.display='';
        // 模板行自己也要复位：它是上一次编辑留下的值，不清的话关掉弹窗再打开，
        // 明细里会莫名其妙带着上次选的商品。（addORow() 克隆后会重置新行，但克隆源本人不会被重置）
        tplRow.querySelector('select').selectedIndex=0;
        tplRow.querySelector('.oqty').value=1;
        tplRow.querySelector('.oprice').value=0;
        tplRow.querySelector('.oamt').value=0;
        var rmk=tplRow.querySelector('[name="item_remark[]"]'); if(rmk) rmk.value='';
    }
    <?php if ($fromOrder): ?>
    document.getElementById('oform_order_id').value='<?=$fromOrder['id']?>';
    // ⚠️ 税率取自来源订单（2026-10-27）：出库金额必须与订单同口径。
    //    不带的话，表单虽然预填了订单明细的含税 amount，但 tax_rate 是 0，
    //    一旦用户改动任意一行触发重算，金额就会被按不含税重算回去
    document.getElementById('otaxRate').value='<?=floatval($fromOrder['tax_rate']??0)?>';
    // 税额算法跟随来源订单（2026-11-10）：价内税订单出库必须按 ÷(1−税率) 算，否则金额对不上
    var otmOrd = document.querySelector('input[name="tax_mode"][value="<?=intval($fromOrder['tax_mode']??1)===2?2:1?>"]'); if (otmOrd) otmOrd.checked = true;
    // 费用计税开关跟随来源订单（2026-11-10）：费用行已从订单带出（不含税输入），口径必须一致
    var oftOrd = document.getElementById('oFeeTax'); if (oftOrd) oftOrd.checked = <?=intval($fromOrder['fee_tax']??0)===1?'true':'false'?>;
    var custSel=document.getElementById('ocust');
    for(var i=0;i<custSel.options.length;i++){
        if(custSel.options[i].value=='<?=$fromOrder['cid']?>'){custSel.selectedIndex=i;onCustChange();break;}
    }
    var whSel=document.querySelector('[name="warehouse_id"]');
    for(var i=0;i<whSel.options.length;i++){
        if(whSel.options[i].value=='<?=$fromOrder['warehouse_id']?>'){whSel.selectedIndex=i;break;}
    }
    // 传递订单业务员信息
    <?php if(!empty($fromOrder['employee_id'])): ?>
    var empSel=document.getElementById('osalesperson_select');
    for(var i=0;i<empSel.options.length;i++){
        if(empSel.options[i].value=='<?=$fromOrder['employee_id']?>'){empSel.selectedIndex=i;onSalespersonSelect();break;}
    }
    <?php endif; ?>
    // 传递订单总备注
    document.querySelector('[name="remark"]').value='<?=js_escape($fromOrder['remark']??'')?>';
    <?php foreach($fromItems as $fi): ?>
    buildOutRow('<?=$fi['product_id']?>','<?=$fi['remain_qty']?>','<?=$fi['order_price']?>','<?=$fi['amount']?>',false,'<?=js_escape($fi['remark']??'')?>','<?=rtrim(rtrim(number_format($fi['outed_qty'],2,'.',''),'0'),'.')?>','<?=rtrim(rtrim(number_format($fi['remain_qty'],2,'.',''),'0'),'.')?>');
    <?php endforeach; ?>
    // 订单的费用行与整单优惠一起带过来（否则出库金额与订单对不上）
    if (typeof docFeeClear === 'function') docFeeClear();
    <?php foreach($fromFees as $ff): ?>
    docFeeAddRow(<?=json_encode($ff['fee_name'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)?>, <?=json_encode(number_format(floatval($ff['amount']), 2, '.', ''))?>);
    <?php endforeach; ?>
    <?php if ($fromDiscount > 0): ?>
    var dEl2 = document.getElementById('docDiscountAmount'); if (dEl2) dEl2.value = '<?=number_format($fromDiscount, 2, '.', '')?>';
    <?php endif; ?>
    <?php endif; ?>
    // 按当前税率把每一行重算一遍：订单明细的 amount 本身已是含税的，这里再算一次
    // 是为了保证行金额 = qty × price × (1+税率)，与后端 calc_doc_row_amount() 完全一致
    recalcAllORows();
    openModal('outModal');
}
function onSalespersonSelect(){
    var sel=document.getElementById('osalesperson_select');
    var opt=sel.options[sel.selectedIndex];
    var phone=document.getElementById('osalesperson_phone');
    if(opt&&opt.value!=='0'){ phone.value=opt.getAttribute('data-phone')||''; }
    else{ phone.value=''; }
}
function onCustChange(){
    var sel=document.getElementById('ocust');
    var opt=sel.options[sel.selectedIndex];
    if(opt.value==='') return;
    document.getElementById('oreceiver').value=opt.getAttribute('data-contact')||'';
    document.getElementById('oreceiver_phone').value=opt.getAttribute('data-phone')||'';
}
function showNewCustomer(){
    document.getElementById('newCustomerForm').style.display='block';
    document.getElementById('nc_msg').textContent='';
}
function hideNewCustomer(){
    document.getElementById('newCustomerForm').style.display='none';
    document.getElementById('nc_name').value='';
    document.getElementById('nc_phone').value='';
    document.getElementById('nc_address').value='';
    document.getElementById('nc_msg').textContent='';
}
function addNewCustomer(){
    var name=document.getElementById('nc_name').value.trim();
    if(!name){document.getElementById('nc_msg').innerHTML='<span style="color:red">请输入客户名称</span>';return;}
    var phone=document.getElementById('nc_phone').value.trim();
    var address=document.getElementById('nc_address').value.trim();
    var formData=new URLSearchParams();
    formData.append('_csrf_token','<?= csrf_token() ?>');
    formData.append('action','add_customer');
    formData.append('cust_name',name);
    formData.append('cust_phone',phone);
    formData.append('cust_address',address);
    document.getElementById('nc_msg').innerHTML='<span style="color:#666">保存中...</span>';
    fetch('ajax_add_customer.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:formData.toString()})
    .then(function(r){return r.json();})
    .then(function(d){
        if(d.success){
            document.getElementById('nc_msg').innerHTML='<span style="color:green">已添加: '+d.name+'</span>';
            // add to dropdown
            var sel=document.getElementById('ocust');
            var opt=document.createElement('option');
            opt.value=d.id;
            opt.textContent=d.name;
            opt.setAttribute('data-phone',d.phone);
            opt.setAttribute('data-address',d.address);
            opt.setAttribute('data-contact',d.contact||'');
            sel.appendChild(opt);
            sel.value=d.id;
            // fill receiver info
            document.getElementById('oreceiver').value=d.contact||'';
            document.getElementById('oreceiver_phone').value=d.phone||'';
            setTimeout(hideNewCustomer,1500);
        } else {
            document.getElementById('nc_msg').innerHTML='<span style="color:red">'+d.message+'</span>';
        }
    }).catch(function(e){document.getElementById('nc_msg').innerHTML='<span style="color:red">网络错误</span>';});
}
function syncCustomerInfo(){
    // ensure receiver info syncs (already handled via onchange)
    return true;
}
// ===== 出库单行金额（2026-10-27：对齐销售订单，改为含税口径）=====
// ⚠️ 必须与后端 calc_doc_row_amount()【同一套公式】：行金额 = 数量 × 单价 × (1+税率)。
//    以前这里是 q*p（不含税），而订单明细预填进来的 amount 是含税的 ——
//    表单上看着 100 万、保存时后端按 q*p 重算变成 97 万，出库单凭空少一个税额
function getOTaxRate(){var v=parseFloat(document.getElementById('otaxRate').value)||0;return v>0?v:0;}
// 税额算法（2026-11-10）：1=价外 2=价内，从订单带出；行金额与后端 calc_tax_row_amount() 同一套公式
function getOTaxMode(){var sel=document.querySelector('input[name="tax_mode"]:checked');return sel&&sel.value==='2'?2:1;}
function calcORow(el){var row=el.closest('tr');var q=parseFloat(row.querySelector('.oqty').value)||0;var p=parseFloat(row.querySelector('.oprice').value)||0;var r=getOTaxRate()/100,mode=getOTaxMode(),amt;if(mode===2){if(r>=1)r=0.9999;amt=q*p/(1-r);}else{amt=q*p*(1+r);}row.querySelector('.oamt').value=amt.toFixed(2);calcOTotal();}
// 改税率时所有行都要跟着重算，否则只有当前正在编辑的那一行会变
function recalcAllORows(){document.querySelectorAll('#outItems .oqty').forEach(function(q){calcORow(q);});}
// 费用是否计税（2026-11-10 方案 A）：勾上后费用行是不含税价，合计前先算成含税（与后端同口径）
function getOFeeTax(){var f=document.getElementById('oFeeTax');return (f&&f.checked)?1:0;}
function calcOTotal(){
    var t=0,g=0;
    document.querySelectorAll('#outItems .oamt').forEach(function(a){t+=parseFloat(a.value)||0;});
    document.querySelectorAll('#outItems tr').forEach(function(tr){
        var q=tr.querySelector('.oqty'),p=tr.querySelector('.oprice');
        if(q&&p) g+=(parseFloat(q.value)||0)*(parseFloat(p.value)||0);
    });
    // 费用/优惠（2026-11-04）：合计 = 商品价税合计 + 费用 − 整单优惠，与后端 calc_doc_amounts() 同口径。
    // 费用计税（2026-11-10）：docFeeSum() 是费用行原值（不含税输入），先按税率/算法算成含税再加
    var fees = (typeof docFeeSum === 'function') ? docFeeSum() : 0;
    if (getOFeeTax() && fees > 0) {
        var fr = getOTaxRate()/100, m = getOTaxMode();
        fees = (m === 2) ? (fr >= 1 ? fees/(1-0.9999) : fees/(1-fr)) : fees*(1+fr);
    }
    var disc = (typeof docDiscountValue === 'function') ? docDiscountValue() : 0;
    if (disc > t) disc = t;
    document.getElementById('outTotal').textContent='¥'+(t+fees-disc).toFixed(2);
    var ga=document.getElementById('oGoodsAmount'); if(ga) ga.textContent=g.toFixed(2);
    // 税率>0 时在「合计」标签上标出来：这时明细里 数量×单价 ≠ 金额列，不明示容易以为算错了
    var lbl=document.getElementById('oTaxLabel'),rate=getOTaxRate();
    if(lbl) lbl.textContent = rate>0 ? '（含'+rate+'%税）' : '';
}
// 供 doc-fees.js 调用：费用行 / 优惠输入变化后重算合计
window.docRecalc = calcOTotal;
function updateOp(sel){var row=sel.closest('tr');var p=sel.options[sel.selectedIndex].getAttribute('data-price')||0;row.querySelector('.oprice').value=p;calcORow(row.querySelector('.oprice'));}
function showUndoModal(id,billNo){
    document.getElementById('undoId').value=id;
    document.getElementById('undoBillNo').textContent=billNo;
    document.getElementById('undoReason').value='';
    openModal('undoModal');
}
<?php if ($fromOrder): ?>document.addEventListener('DOMContentLoaded',function(){openOutModal();});<?php endif; ?>
</script>

<!-- 撤销出库原因弹窗 -->
<div class="modal-overlay" id="undoModal">
    <div class="modal modal-sm">
        <div class="modal-header"><h3 class="modal-title">撤销出库</h3><button class="modal-close" onclick="closeModal('undoModal')">&times;</button></div>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="undo">
            <input type="hidden" name="id" id="undoId">
            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label">出库单号</label>
                    <span id="undoBillNo" style="font-weight:bold;"></span>
                </div>
                <div class="form-group">
                    <label class="form-label">撤销原因 <span class="required">*</span></label>
                    <textarea name="cancel_reason" id="undoReason" class="form-control" rows="3" required placeholder="请输入撤销原因"></textarea>
                </div>
                <p style="color:var(--warning);font-size:13px;">⚠️ 撤销后库存将自动恢复，出库记录将被删除，关联订单恢复为已锁定状态。</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('undoModal')">取消</button>
                <button type="submit" class="btn btn-warning">确认撤销</button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
