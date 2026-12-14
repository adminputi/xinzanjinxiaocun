<?php
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/migration.php';
// 两种入口：
//   1) finance_receive（收款记录）：完整功能 —— 列表 + 登记 + 作废
//   2) sales_receive（销售收款登记）：受限模式 —— 只能登记收款，看不到收款列表、不能作废
if (!isset($_SESSION['user_id'])) { redirect(site_url('index.php')); }
$fullFinance = check_permission('finance_receive');
$canSalesReceive = check_permission('sales_receive');
if (!$fullFinance && !$canSalesReceive) {
    $home = htmlspecialchars(site_url('index.php'));
    die('<div style="text-align:center;margin-top:100px;"><h3>无权限访问</h3><p>您没有访问收款功能的权限，请联系管理员在「角色权限」中勾选「收款记录」或「销售收款登记」。</p><a href="' . $home . '">返回首页</a></div>');
}
$limitedMode = !$fullFinance;   // 仅持 sales_receive 的角色
$pdo = getDB();

// 执行数据库迁移（含核销表与历史数据回填）
run_migrations();

// 登记完成后返回来源页（由订单/出库单详情传入；只接受站内相对路径，防开放重定向）
$backParam = trim($_GET['back'] ?? '');
$backUrl = '';
if ($backParam !== '' && !preg_match('#^(https?:)?//#i', $backParam) && strpos($backParam, '..') === false) {
    $backUrl = ltrim($backParam, '/');
}

$page = max(1, intval($_GET['page'] ?? 1));

// 支持从订单/出库单详情跳转过来直接登记收款：receive.php?order_id=X
$prefillOrderId = intval($_GET['order_id'] ?? 0);
$prefill = null;
if ($prefillOrderId > 0) {
    $st = $pdo->prepare("SELECT o.id, o.bill_no, o.customer_id, o.total_amount, COALESCE(o.received_amount,0) as received_amount, c.name as customer_name
        FROM sales_orders o LEFT JOIN customers c ON c.id=o.customer_id WHERE o.id=?");
    $st->execute([$prefillOrderId]);
    $prefill = $st->fetch();
    if ($prefill) {
        $prefill['balance'] = floatval($prefill['total_amount']) - floatval($prefill['received_amount']);
    }
}

$perPage = ITEMS_PER_PAGE; $offset = ($page-1)*$perPage;
$total = 0; $pages = 1; $list = []; $sumAmount = 0.0;

// 收款用途：单独字段，避免拿自由文本的备注去做「定金/尾款」统计
// 2026-10-23 起由管理员在「收款用途」页维护（receipt_purposes 表），不再写死在代码里。
// $purposes 只含启用项（用于下拉和保存校验）；$purposesAll 含停用项（用于历史记录显示）——
// 某用途被停用或删除后，老收款记录仍要能显示当时的名称，不能变成空白
$purposes    = get_receipt_purposes();
$purposesAll = get_receipt_purposes(true);

// 查询条件（关键词可命中单号/客户/备注/关联订单）
$kw = trim($_GET['kw'] ?? '');
$filterCust = intval($_GET['customer_id'] ?? 0);
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo   = trim($_GET['date_to'] ?? '');
$filterPurpose = trim($_GET['purpose'] ?? '');
$where = []; $params = [];
if ($kw !== '') {
    $where[] = "(r.bill_no LIKE ? OR c.name LIKE ? OR r.remark LIKE ? OR r.related_bill_no LIKE ?)";
    $like = '%' . $kw . '%';
    $params = array_merge($params, [$like, $like, $like, $like]);
}
if ($filterCust > 0)     { $where[] = "r.customer_id = ?";  $params[] = $filterCust; }
if ($dateFrom !== '')    { $where[] = "r.receipt_date >= ?"; $params[] = $dateFrom; }
// receipt_date 已改成 DATETIME（精确到分）：若继续写「<= 2026-10-23」，MySQL 会当成
// 「<= 2026-10-23 00:00:00」，当天带时分的收款会被整批筛掉。所以上界取「次日 0 点」再比较。
// 不用 DATE(r.receipt_date)<=? —— 那样 idx_date 索引会失效，数据量上来后列表变慢。
if ($dateTo !== '')      { $where[] = "r.receipt_date < ?"; $params[] = date('Y-m-d', strtotime($dateTo . ' +1 day')); }
if ($filterPurpose !== '' && isset($purposes[$filterPurpose])) { $where[] = "r.purpose = ?"; $params[] = $filterPurpose; }
// 数据范围（2026-11-25 统一）：fullFinance 模式原来无任何行级过滤（勾了 finance_receive 就看全公司）。
// 现按业务线收紧：未勾 sales_view_all 的只看「客户归属本人 OR 本人登记」的收款
if (!$limitedMode && !check_sales_all()) {
    $where[] = "(c.owner_id = ? OR r.user_id = ?)";
    array_push($params, get_user_id(), get_user_id());
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

// 受限模式不查询收款列表，避免把全部客户的收款数据暴露给销售角色
if (!$limitedMode) {
    $st = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(CASE WHEN r.status='confirmed' THEN r.amount ELSE 0 END),0)
        FROM receipts r LEFT JOIN customers c ON r.customer_id=c.id $whereSql");
    $st->execute($params);
    $row = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
    $total = intval($row[0]); $sumAmount = floatval($row[1]);
    $pages = max(1, ceil($total/$perPage));
    $st = $pdo->prepare("SELECT r.*, c.name as customer_name, u.real_name as user_name,
        (SELECT COALESCE(GROUP_CONCAT(CONCAT(COALESCE(o.bill_no,'预收款'), ':', FORMAT(a.amount,2), IF(a.amount<0,'(退款)',''), IF(a.source='rebate','(返款折让)','')) SEPARATOR '、'), '')
            FROM receipt_allocations a LEFT JOIN sales_orders o ON o.id=a.order_id WHERE a.receipt_id=r.id) as alloc_text
        FROM receipts r LEFT JOIN customers c ON r.customer_id=c.id LEFT JOIN users u ON u.id=r.user_id
        $whereSql ORDER BY r.id DESC LIMIT $offset,$perPage");
    $st->execute($params);
    $list = $st->fetchAll();

    // 明细弹窗用的数据（一次查好塞进前端，避免每次点「查看」再发一次请求）
    $receiptDetails = [];
    foreach ($list as $item) {
        $isCancel = (($item['status'] ?? 'confirmed') === 'cancelled');
        $p = $item['purpose'] ?? '';
        $receiptDetails[intval($item['id'])] = [
            'bill_no'   => $item['bill_no'],
            'customer'  => $item['customer_name'] ?: '-',
            'amount'    => format_money($item['amount']) . (floatval($item['rebate_amount'] ?? 0) > 0.005 ? '（另含返款折让 ¥' . format_money($item['rebate_amount']) . '：' . ($item['rebate_reason'] ?? '') . '）' : ''),
            'purpose'   => receipt_purpose_label($p, $purposesAll),
            'pay_method'=> $payMethods[$item['pay_method']] ?? $item['pay_method'],
            'date'      => format_datetime_short($item['receipt_date']),
            'status'    => $isCancel ? '已作废' : '有效',
            'alloc'     => $item['alloc_text'] ?: '-',
            'remark'    => $item['remark'] ?: '',
            'cancel_reason' => $item['cancel_reason'] ?? '',
            'user'      => $item['user_name'] ?: '-',
            'created'   => $item['created_at'] ?? '',
        ];
    }

    // 退款弹窗用的数据源：每张有效收款单下还有哪些钱可以退
    $refundMap = [];
    // 返款折让行（source='rebate'）不是真金白银，不能出现在退款选项里
    $stRef = $pdo->prepare("SELECT a.id, a.order_id, a.amount, o.bill_no AS order_no
        FROM receipt_allocations a
        LEFT JOIN sales_orders o ON o.id=a.order_id
        WHERE a.receipt_id=? AND a.amount>0 AND a.refund_of=0 AND a.source <> 'rebate'
        ORDER BY a.id ASC");
    foreach ($list as $item) {
        if (($item['status'] ?? 'confirmed') === 'cancelled') continue;
        $stRef->execute([intval($item['id'])]);
        $rows = [];
        foreach ($stRef->fetchAll() as $a) {
            $refundable = get_allocation_refundable(intval($a['id']));
            if ($refundable <= 0.005) continue; // 已全额退过的不再出现在选项里
            $rows[] = [
                'id'         => intval($a['id']),
                'refundable' => round($refundable, 2),
                'text'       => ($a['order_no'] ?: '预收款（未核销）') . '　¥' . format_money($a['amount'])
                                . '　可退 ¥' . format_money($refundable),
            ];
        }
        if ($rows) { $refundMap[intval($item['id'])] = $rows; }
    }
}

// 受限模式只能给「归属自己」的客户登记收款
$customers = $limitedMode
    ? get_options('customers','id','name',[['status','=',1],['owner_id','=',get_user_id()]])
    : get_options('customers','id','name','status=1');

$payMethods = ['bank'=>'银行转账','cash'=>'现金','wechat'=>'微信','alipay'=>'支付宝','other'=>'其他'];

// ==================== 新增收款（按核销明细入账） ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'save') {
    csrf_verify();
    $customerId = intval($_POST['customer_id']??0);
    $amount = floatval($_POST['amount']??0);
    $payMethod = $_POST['pay_method']??'bank';
    if (!isset($payMethods[$payMethod])) { $payMethod = 'bank'; }
    // 收款日期已精确到分：datetime-local 提交的是 'YYYY-MM-DDTHH:MM'，统一成 'Y-m-d H:i:s' 落库。
    // 留空或格式异常时退回当前时间（沿用原来「没填就用今天」的兜底行为）
    $receiptDateRaw = normalize_datetime_input($_POST['receipt_date'] ?? '');
    $receiptDate = ($receiptDateRaw !== false && $receiptDateRaw !== null && $receiptDateRaw !== '')
        ? $receiptDateRaw : date('Y-m-d H:i:s');
    $remark = trim($_POST['remark']??'');
    $purpose = trim($_POST['purpose']??'');
    if (!isset($purposes[$purpose])) { $purpose = ''; }

    // 两种录入模式：
    //   simple（默认）—— 只做「把钱收进某一张订单」这一件事，金额默认带出该订单待收余额；
    //                    收多了的部分自动转成客户预收款，用户不用理解「核销」这个词。
    //   advanced      —— 高级选项里展开的多订单核销表格，沿用 alloc_* 明细数组。
    $mode = (($_POST['mode'] ?? 'simple') === 'advanced') ? 'advanced' : 'simple';
    $overflowToPrepay = 0.0;
    $allocs = [];

    if ($mode === 'simple') {
        $mainOrderId = intval($_POST['main_order_id'] ?? 0);
        $mainSource  = (($mainOrderId > 0) && (($_POST['main_source'] ?? '') === 'prepay')) ? 'prepay' : 'cash';
        // 本次落到订单上的金额：现金收款时等于收款金额；预收款抵扣时收款金额为 0，
        // 抵扣额由 main_amount 单独携带（此时不新增收款流水，只改挂预收明细）
        $mainAmount  = floatval($_POST['main_amount'] ?? 0);
        // 返款折让（2026-11-15）：合同/报价对外显示全额，实收=全额−回扣/返点。
        // 折让部分公司没实际收到钱，但订单按「实收+折让」核销 → 能到「已付全款」。
        // 两条路径（2026-11-15 方案三：填写权与生效权分离）：
        //   admin —— 直接填 rebate_amount，立即落折让核销（现状）
        //   销售  —— 填 rebate_apply_*，只生成「待审申请」，管理员批准后才落账
        $isAdminHere = (get_user_role() === 'admin');
        $rebateInput = round(floatval($_POST['rebate_amount'] ?? 0), 2);
        if ($rebateInput < 0) { $rebateInput = 0.0; }
        // 折让仅 admin 可直接落账；非 admin 提交必须明确报错（曾静默丢弃导致销售以为填了就生效）
        if (!$isAdminHere && $rebateInput > 0.005) {
            $error = '返款折让仅管理员可操作，销售请使用「申请返款折让」（需管理员审批）';
        }
        $rebateAmount = ($isAdminHere && $mainSource !== 'prepay') ? $rebateInput : 0.0;
        $rebateReason = trim((string)($_POST['rebate_reason'] ?? ''));
        if ($rebateAmount > 0.005 && $mainOrderId <= 0) {
            // 折让必须挂在订单上（预收池没有折让概念）——报错要在归零之前，否则提示成死代码
            $error = '返款折让必须指定核销的订单（折让是把订单往付清方向核销，不能进预收款）';
            $rebateAmount = 0.0;
        }
        if ($rebateAmount > 0.005 && $rebateReason === '') {
            $error = '使用返款折让必须填写理由（如：季度返点、客户回扣）';
        }
        // 销售的折让申请（审批流）：金额/理由先记录为 pending，不落核销
        $rebateApplyAmount = (!$isAdminHere && $mainSource !== 'prepay') ? round(floatval($_POST['rebate_apply_amount'] ?? 0), 2) : 0.0;
        $rebateApplyReason = trim((string)($_POST['rebate_apply_reason'] ?? ''));
        if ($rebateApplyAmount < 0) { $rebateApplyAmount = 0.0; }
        if ($rebateApplyAmount > 0.005) {
            if ($mainOrderId <= 0) {
                $error = '申请返款折让必须先选择核销的订单';
            } elseif ($rebateApplyReason === '') {
                $error = '申请返款折让必须填写理由（如：季度返点、客户回扣），将由管理员审批';
            }
        }
        if ($mainSource === 'prepay') {
            if ($mainOrderId > 0 && $mainAmount > 0.005) {
                $allocs[] = ['order_id' => $mainOrderId, 'amount' => round($mainAmount, 2), 'source' => 'prepay'];
            }
        } elseif ($mainAmount > 0.005 || $rebateAmount > 0.005) {
            if ($mainOrderId > 0) {
                $st = $pdo->prepare("SELECT id, total_amount, COALESCE(received_amount,0) as received_amount FROM sales_orders WHERE id=?");
                $st->execute([$mainOrderId]);
                $o = $st->fetch();
                $balance = $o ? max(0.0, floatval($o['total_amount']) - floatval($o['received_amount'])) : 0.0;
                // ⚠️ main_amount 是 JS 算好的「本次核销总额（实收＋折让）」，现金部分必须扣掉折让——
                // 曾直接把 main_amount 当现金核销、又单落一条 rebate 行 → 双算 → admin 填折让必报
                // 「核销合计超过待收」（2026-11-16 线上问题）。现金净额 = main_amount − 折让
                $cashNet = max(0.0, round($mainAmount - $rebateAmount, 2));
                // 折让先把订单往付清核销，现金核的是「扣掉折让后的剩余待收」
                $balAfterRebate = max(0.0, $balance - $rebateAmount);
                // 折让超额场景不在这里报错——构造阶段在事务外不能 throw，
                // 正常落核销行后由事务内「核销合计超过待收余额」校验统一拦截
                if ($cashNet - $balAfterRebate > 0.01) {
                    // 现金真收超了：折让+现金把订单收满，现金多出的部分自动进客户预收池
                    if ($balAfterRebate > 0.005) { $allocs[] = ['order_id' => $mainOrderId, 'amount' => round($balAfterRebate, 2), 'source' => 'cash']; }
                    if ($rebateAmount > 0.005) { $allocs[] = ['order_id' => $mainOrderId, 'amount' => $rebateAmount, 'source' => 'rebate', 'remark' => '返款折让：' . $rebateReason]; }
                    $overflowToPrepay = round($cashNet - $balAfterRebate, 2);
                    $allocs[] = ['order_id' => 0, 'amount' => $overflowToPrepay, 'source' => 'cash'];
                } else {
                    // 订单没收满：现金净额核销，折让单独立一条 rebate 核销行（amount=0+折让=补录折让也走这里）
                    if ($cashNet > 0.005) { $allocs[] = ['order_id' => $mainOrderId, 'amount' => $cashNet, 'source' => 'cash']; }
                    if ($rebateAmount > 0.005) { $allocs[] = ['order_id' => $mainOrderId, 'amount' => $rebateAmount, 'source' => 'rebate', 'remark' => '返款折让：' . $rebateReason]; }
                }
            } else {
                // 不指定订单：整笔记为该客户的预收款（折让被上面拦截，这里只可能全是现金）
                $allocs[] = ['order_id' => 0, 'amount' => round($mainAmount, 2), 'source' => 'cash'];
            }
        }
    } else {
        // 核销明细：alloc_order_id[] / alloc_amount[] / alloc_source[]
        // order_id=0 表示预收款；source=cash 用本次收款的钱，source=prepay 用客户名下的预收款抵扣
        // 高级模式暂不支持折让（多订单分摊时折让归属不明确）——明确报错而不是静默忽略
        if ($rebateAmount > 0.005) { $error = '多订单核销模式暂不支持返款折让，请改用单订单收款并填写折让'; }
        $allocOrderIds = $_POST['alloc_order_id'] ?? [];
        $allocAmounts  = $_POST['alloc_amount'] ?? [];
        $allocSources  = $_POST['alloc_source'] ?? [];
        if (is_array($allocOrderIds)) {
            foreach ($allocOrderIds as $i => $oid) {
                $oid = intval($oid);
                $amt = floatval($allocAmounts[$i] ?? 0);
                if (abs($amt) <= 0.000001) continue;
                $src = (($allocSources[$i] ?? '') === 'prepay') ? 'prepay' : 'cash';
                // 预收款抵扣必须落到具体订单上（order_id=0 的核销行本来就是预收池本身）
                if ($src === 'prepay' && $oid <= 0) { continue; }
                $allocs[] = ['order_id' => $oid, 'amount' => $amt, 'source' => $src];
            }
        }
    }

    // 受限模式：校验客户归属，防止构造请求给他人客户登记收款
    $custOwnerOk = true;
    if ($limitedMode && $customerId > 0) {
        $st = $pdo->prepare("SELECT owner_id FROM customers WHERE id=?");
        $st->execute([$customerId]);
        $custOwnerOk = intval($st->fetchColumn()) === intval(get_user_id());
    }
    // 按资金来源分账：cash=本次收到的钱，prepay=客户名下的预收款，rebate=返款折让（不占实收）
    $cashAllocs = []; $prepayAllocs = []; $rebateAllocs = [];
    foreach ($allocs as $a) {
        if (($a['source'] ?? 'cash') === 'prepay') { $prepayAllocs[] = $a; }
        elseif (($a['source'] ?? 'cash') === 'rebate') { $rebateAllocs[] = $a; }
        else { $cashAllocs[] = $a; }
    }
    $cashTotal = 0.0; $prepayTotal = 0.0; $rebateTotal = 0.0;
    foreach ($cashAllocs   as $a) { $cashTotal   += $a['amount']; }
    foreach ($prepayAllocs as $a) { $prepayTotal += $a['amount']; }
    foreach ($rebateAllocs as $a) { $rebateTotal += $a['amount']; }
    $prepayAvailable = get_customer_prepay($customerId);
    if ($rebateTotal > 0.005 && $rebateReason === '') { $rebateReason = trim((string)($_POST['rebate_reason'] ?? '')); }
    if ($rebateTotal > 0.005 && $rebateReason === '') { $error = '使用返款折让必须填写理由（如：季度返点、客户回扣）'; }

    if ($customerId <= 0) { $error = '请选择客户'; }
    elseif ($limitedMode && !$custOwnerOk) { $error = '无权限：该客户不属于您，无法登记收款'; }
    elseif ($amount < 0) { $error = '收款金额不能为负数'; }
    // 一笔钱都没有的新业务不允许提交；但「只用预收款抵扣订单」「只补录折让」是合法场景
    elseif ($amount <= 0 && $prepayTotal <= 0.01 && $rebateTotal <= 0.01) { $error = '请填写收款金额，或选择用预收款抵扣订单'; }
    elseif ($cashTotal - $amount > 0.01) {
        $error = '本次收款核销合计 ¥' . format_money($cashTotal) . ' 超过收款金额 ¥' . format_money($amount);
    } elseif ($prepayTotal - $prepayAvailable > 0.01) {
        $error = '预收款抵扣合计 ¥' . format_money($prepayTotal) . ' 超过该客户可用预收款 ¥' . format_money($prepayAvailable);
    } else {
        $pdo->beginTransaction();
        try {
            // 同一张订单可能被拆成多行核销，先按订单汇总再校验余额，防止拆行绕过超额检查
            $perOrder = [];
            foreach ($allocs as $a) {
                if ($a['order_id'] <= 0) continue;
                $perOrder[$a['order_id']] = ($perOrder[$a['order_id']] ?? 0) + $a['amount'];
            }
            $relatedBillNo = '';
            foreach ($perOrder as $oid => $oidAmount) {
                $st = $pdo->prepare("SELECT id, bill_no, customer_id, total_amount, COALESCE(received_amount,0) as received_amount FROM sales_orders WHERE id=?");
                $st->execute([$oid]);
                $order = $st->fetch();
                if (!$order) { throw new Exception('核销的销售订单不存在'); }
                if (intval($order['customer_id']) !== $customerId) { throw new Exception('订单 ' . $order['bill_no'] . ' 不属于该客户'); }
                $balance = floatval($order['total_amount']) - floatval($order['received_amount']);
                if ($oidAmount - $balance > 0.01) {
                    throw new Exception('订单 ' . $order['bill_no'] . ' 核销合计 ¥' . format_money($oidAmount) . ' 超过待收余额 ¥' . format_money($balance));
                }
                if ($relatedBillNo === '') { $relatedBillNo = $order['bill_no']; }
            }

            $billNo = '';
            // 实收 0 但只有折让（补录折让）也要建单，否则折让核销行无处挂（会静默丢失）
            if ($amount > 0 || $rebateTotal > 0.005) {
                $billNo = generate_bill_no($amount > 0 ? 'SK' : 'ZK');
                // 本次收款中未分配的差额记为预收款（order_id=0）
                $rest = round($amount - $cashTotal, 2);
                if ($rest > 0.01) { $cashAllocs[] = ['order_id' => 0, 'amount' => $rest]; }

                $firstOrderId = 0;
                foreach ($cashAllocs as $a) { if ($a['order_id'] > 0 && $firstOrderId === 0) { $firstOrderId = $a['order_id']; } }

                $st = $pdo->prepare("INSERT INTO receipts (bill_no,customer_id,amount,pay_method,receipt_date,related_bill_no,purpose,remark,user_id,created_at,order_id,status,rebate_amount,rebate_reason)
                    VALUES (?,?,?,?,?,?,?,?,?,NOW(),?,'confirmed',?,?)");
                $st->execute([$billNo,$customerId,$amount,$payMethod,$receiptDate,$relatedBillNo,$purpose,$remark,get_user_id(), $firstOrderId, $rebateTotal, $rebateReason]);
                $receiptId = $pdo->lastInsertId();

                foreach ($cashAllocs as $a) {
                    $pdo->prepare("INSERT INTO receipt_allocations (receipt_id,customer_id,order_id,amount,remark,user_id,created_at,source) VALUES (?,?,?,?,?,?,NOW(),'cash')")
                        ->execute([$receiptId,$customerId,$a['order_id'],$a['amount'],$remark,get_user_id()]);
                    if ($a['order_id'] > 0) { sync_order_received($a['order_id']); }
                }
                // 返款折让核销行（2026-11-15）：计入订单已收（sync 按 allocation 合计），
                // 但不是真金白银——receipts.rebate_amount 是汇总台账
                foreach ($rebateAllocs as $a) {
                    $pdo->prepare("INSERT INTO receipt_allocations (receipt_id,customer_id,order_id,amount,remark,user_id,created_at,source) VALUES (?,?,?,?,?,?,NOW(),'rebate')")
                        ->execute([$receiptId,$customerId,$a['order_id'],$a['amount'],'返款折让：' . $rebateReason,get_user_id()]);
                    if ($a['order_id'] > 0) { sync_order_received($a['order_id']); }
                }
            }

            // 预收款抵扣：钱早就收进账了，这里不新增收款流水，只把预收明细改挂到订单上
            foreach ($prepayAllocs as $a) {
                transfer_prepay_to_order($customerId, $a['order_id'], $a['amount']);
            }

            $logParts = [];
            if ($billNo !== '') { $logParts[] = "收款: $billNo ¥$amount（核销 " . count($cashAllocs) . " 项）"; }
            if ($prepayTotal > 0.01) { $logParts[] = '预收款核销订单 ¥' . round($prepayTotal, 2); }
            if ($rebateTotal > 0.01) { $logParts[] = '返款折让 ¥' . round($rebateTotal, 2) . '（' . $rebateReason . '）'; }
            // 销售的折让申请（2026-11-15 方案三）：只记 pending，不落核销；批准时才生成折让核销
            $rebateApplyId = 0;
            if ($rebateApplyAmount > 0.005 && $mainOrderId > 0) {
                $pdo->prepare("INSERT INTO receipt_rebate_applies (receipt_id,customer_id,order_id,amount,reason,status,apply_user_id,created_at)
                    VALUES (?,?,?,?,?,'pending',?,NOW())")
                    ->execute([$receiptId ?? 0, $customerId, $mainOrderId, $rebateApplyAmount, $rebateApplyReason, get_user_id()]);
                $rebateApplyId = intval($pdo->lastInsertId());
                $logParts[] = '折让申请 ¥' . round($rebateApplyAmount, 2) . '（' . $rebateApplyReason . '）待审批';
            }
            add_log(get_user_id(), 'create', 'receipt', implode('；', $logParts));
            $pdo->commit();

            $msgParts = [];
            if ($billNo !== '') { $msgParts[] = '收款已登记：' . $billNo; }
            if ($prepayTotal > 0.01) { $msgParts[] = '预收款核销订单 ¥' . format_money($prepayTotal); }
            if ($rebateTotal > 0.01) { $msgParts[] = '含返款折让 ¥' . format_money($rebateTotal) . '（' . $rebateReason . '）'; }
            if ($rebateApplyId > 0) { $msgParts[] = '返款折让申请（¥' . format_money($rebateApplyAmount) . '）已提交，等待管理员审批，批准后订单才会按折让核销'; }
            if ($overflowToPrepay > 0.01) { $msgParts[] = '超出订单待收的 ¥' . format_money($overflowToPrepay) . ' 已自动记为该客户的预收款'; }
            flash_set(implode('；', $msgParts), 'success');
            // 受限模式登记完直接回来源页（订单/出库单详情）
            if ($limitedMode && $backUrl !== '') { redirect(site_url($backUrl)); }
            redirect('receive.php');
        } catch (Exception $e) {
            $pdo->rollBack();
            error_log('Receive save error: '.$e->getMessage());
            $error = $e->getMessage() ?: '保存失败，请稍后重试';
        }
    }
}

// ==================== 返款折让申请审批（2026-11-15 方案三，仅 admin） ====================
// 批准：可改金额/理由，生成一张 amount=0 的折让收款单（ZK 前缀）承载 source='rebate' 核销行，
//       订单已收金额这时才加上折让；驳回：只留记录，订单维持差额
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'approve_rebate') {
    csrf_verify();
    if (get_user_role() !== 'admin') die('无权限：折让审批仅管理员可操作');
    $applyId = intval($_POST['apply_id'] ?? 0);
    $okAmount = round(floatval($_POST['approve_amount'] ?? 0), 2);
    $okReason = trim((string)($_POST['approve_reason'] ?? ''));
    $stA = $pdo->prepare("SELECT * FROM receipt_rebate_applies WHERE id=?");
    $stA->execute([$applyId]);
    $apply = $stA->fetch();
    if (!$apply) {
        flash_set('折让申请不存在');
    } elseif (($apply['status'] ?? '') !== 'pending') {
        flash_set('该申请已处理过，无需重复审批');
    } elseif ($okAmount <= 0.005) {
        flash_set('批准金额必须大于 0（要拒绝请用「驳回」）');
    } elseif ($okReason === '') {
        flash_set('批准时必须填写折让理由');
    } else {
        $pdo->beginTransaction();
        try {
            // 订单待收校验：批准金额不能超过订单剩余待收（多笔申请/直接折让叠加时防超）
            $stO = $pdo->prepare("SELECT bill_no, total_amount, COALESCE(received_amount,0) AS received_amount FROM sales_orders WHERE id=?");
            $stO->execute([intval($apply['order_id'])]);
            $oApp = $stO->fetch();
            if (!$oApp) { throw new Exception('折让申请指向的订单不存在'); }
            $appBalance = floatval($oApp['total_amount']) - floatval($oApp['received_amount']);
            if ($okAmount - $appBalance > 0.01) {
                throw new Exception('订单 ' . $oApp['bill_no'] . ' 待收余额 ¥' . format_money($appBalance) . '，批准折让 ¥' . format_money($okAmount) . ' 超过待收');
            }
            // 生成折让收款单（amount=0，不进现金统计；rebate_amount 记台账）
            $zkNo = generate_bill_no('ZK');
            $pdo->prepare("INSERT INTO receipts (bill_no,customer_id,amount,pay_method,receipt_date,related_bill_no,purpose,remark,user_id,created_at,order_id,status,rebate_amount,rebate_reason)
                VALUES (?,?,0,'other',NOW(),?,'other',?,?,NOW(),?,'confirmed',?,?)")
                ->execute([$zkNo, $apply['customer_id'], $oApp['bill_no'], '返款折让（申请批准）', get_user_id(), $apply['order_id'], $okAmount, $okReason]);
            $zkId = intval($pdo->lastInsertId());
            $pdo->prepare("INSERT INTO receipt_allocations (receipt_id,customer_id,order_id,amount,remark,user_id,created_at,source) VALUES (?,?,?,?,?,?,NOW(),'rebate')")
                ->execute([$zkId, $apply['customer_id'], $apply['order_id'], $okAmount, '返款折让（申请批准）：' . $okReason, get_user_id()]);
            sync_order_received(intval($apply['order_id']));
            $pdo->prepare("UPDATE receipt_rebate_applies SET status='approved', approve_amount=?, approve_reason=?, rebate_receipt_id=?, approve_user_id=?, approved_at=NOW() WHERE id=?")
                ->execute([$okAmount, $okReason, $zkId, get_user_id(), $applyId]);
            add_log(get_user_id(), 'approve', 'receipt_rebate_apply', "批准折让申请 #$applyId：订单 {$oApp['bill_no']} 折让 ¥$okAmount（$okReason），折让单 $zkNo");
            $pdo->commit();
            flash_set('已批准折让 ¥' . format_money($okAmount) . '（折让单 ' . $zkNo . '），订单收款状态已同步', 'success');
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Rebate approve error: '.$e->getMessage());
            flash_set('批准失败：' . $e->getMessage());
        }
    }
    redirect('receive.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'reject_rebate') {
    csrf_verify();
    if (get_user_role() !== 'admin') die('无权限：折让审批仅管理员可操作');
    $applyId = intval($_POST['apply_id'] ?? 0);
    $rejRemark = trim((string)($_POST['reject_remark'] ?? ''));
    $stA = $pdo->prepare("SELECT id, status FROM receipt_rebate_applies WHERE id=?");
    $stA->execute([$applyId]);
    $apply = $stA->fetch();
    if (!$apply) {
        flash_set('折让申请不存在');
    } elseif (($apply['status'] ?? '') !== 'pending') {
        flash_set('该申请已处理过，无需重复审批');
    } elseif ($rejRemark === '') {
        flash_set('驳回必须填写原因（申请人需要知道为什么）');
    } else {
        $pdo->prepare("UPDATE receipt_rebate_applies SET status='rejected', approve_remark=?, approve_user_id=?, approved_at=NOW() WHERE id=?")
            ->execute([$rejRemark, get_user_id(), $applyId]);
        add_log(get_user_id(), 'reject', 'receipt_rebate_apply', "驳回折让申请 #$applyId：$rejRemark");
        flash_set('已驳回折让申请', 'success');
    }
    redirect('receive.php');
}

// ==================== 收款单作废（不物理删除，自动回冲订单已收金额） ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'cancel') {
    csrf_verify();
    if ($limitedMode) {
        flash_set('无权限：收款单作废仅具备「收款记录」权限的人员可操作');
        redirect($backUrl !== '' ? site_url($backUrl) : site_url('index.php'));
    }
    $receiptId = intval($_POST['id']??0);
    $reason = trim($_POST['cancel_reason']??'');
    if ($receiptId <= 0) {
        flash_set('收款单不存在');
    } elseif ($reason === '') {
        flash_set('作废必须填写原因');
    } else {
        $st = $pdo->prepare("SELECT * FROM receipts WHERE id=?");
        $st->execute([$receiptId]);
        $receipt = $st->fetch();
        if (!$receipt) {
            flash_set('收款单不存在');
        } elseif (($receipt['status'] ?? 'confirmed') === 'cancelled') {
            flash_set('该收款单已作废，无需重复操作');
        } else {
            $pdo->beginTransaction();
            try {
                // 先记录要回冲的订单，再置为作废，最后按核销明细重算已收金额
                $st = $pdo->prepare("SELECT DISTINCT order_id FROM receipt_allocations WHERE receipt_id=? AND order_id>0");
                $st->execute([$receiptId]);
                $orderIds = $st->fetchAll(PDO::FETCH_COLUMN);

                $pdo->prepare("UPDATE receipts SET status='cancelled', cancel_reason=? WHERE id=?")->execute([$reason, $receiptId]);
                foreach ($orderIds as $oid) { sync_order_received(intval($oid)); }

                add_log(get_user_id(), 'cancel', 'receipt', "作废收款单: {$receipt['bill_no']} 原因: $reason");
                $pdo->commit();
                flash_set('收款单已作废，关联订单已收金额已回冲：' . $receipt['bill_no'], 'success');
            } catch (Exception $e) {
                $pdo->rollBack();
                error_log('Receive cancel error: '.$e->getMessage());
                flash_set('作废失败：' . $e->getMessage());
            }
        }
    }
    redirect('receive.php?page=' . $page);
}

// ==================== 退款红冲（钱真的退回客户时走这里，区别于「作废」用于录入错误）====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action']??'') === 'refund') {
    csrf_verify();
    if ($limitedMode) {
        flash_set('无权限：退款仅具备「收款记录」权限的人员可操作');
        redirect(site_url($backUrl !== '' ? $backUrl : 'index.php'));
    }
    $allocId = intval($_POST['alloc_id'] ?? 0);
    $rfAmount = floatval($_POST['refund_amount'] ?? 0);
    $rfReason = trim($_POST['refund_reason'] ?? '');
    if ($allocId <= 0) {
        flash_set('请选择要退款的那笔收款');
    } elseif ($rfReason === '') {
        flash_set('退款必须填写原因');
    } else {
        $pdo->beginTransaction();
        try {
            $billNo = refund_receipt_allocation($allocId, $rfAmount, $rfReason);
            $pdo->commit();
            flash_set('退款已登记：' . $billNo . '，对应订单已收/客户预收款已冲减', 'success');
        } catch (Exception $e) {
            $pdo->rollBack();
            flash_set('退款失败：' . $e->getMessage());
        }
    }
    redirect('receive.php?page=' . $page);
}
?>
<?php flash_show(); ?>

<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-money-bill-wave"></i> <?= $limitedMode ? '登记收款' : '收款记录' ?></h1>
    <div style="display:flex;gap:8px;">
        <?php if ($limitedMode && $backUrl !== ''): ?>
        <a class="btn btn-outline" href="<?=htmlspecialchars(site_url($backUrl))?>"><i class="fa-solid fa-arrow-left"></i> 返回</a>
        <?php endif; ?>
        <?php if (!$limitedMode && get_user_role() === 'admin'): ?>
        <a class="btn btn-outline" href="receive_purpose.php"><i class="fa-solid fa-tags"></i> 收款用途</a>
        <?php endif; ?>
        <button class="btn btn-primary" onclick="resetRecForm();openModal('recModal')"><i class="fa-solid fa-plus"></i> 新增收款</button>
    </div>
</div>
<?php if (isset($error)): ?><div class="alert alert-danger"><?=htmlspecialchars($error)?></div><?php endif; ?>

<?php if (!$limitedMode && get_user_role() === 'admin'):
// 待审折让申请（2026-11-15 方案三）：销售提交的回扣/返点申请，批准（可改金额/理由）才落账
$stRba = $pdo->prepare("SELECT a.*, c.name AS customer_name, o.bill_no AS order_no, u.real_name AS apply_name
    FROM receipt_rebate_applies a
    LEFT JOIN customers c ON c.id=a.customer_id
    LEFT JOIN sales_orders o ON o.id=a.order_id
    LEFT JOIN users u ON u.id=a.apply_user_id
    WHERE a.status='pending' ORDER BY a.id ASC");
$stRba->execute();
$pendingApplies = $stRba->fetchAll();
?>
<?php if ($pendingApplies): ?>
<div class="card" style="border:1px solid var(--warning,#f59e0b55);">
    <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-hourglass-half" style="color:var(--warning)"></i> 待审返款折让申请（<?=count($pendingApplies)?>）</h3></div>
    <div class="card-body" style="padding:0;"><div class="table-container">
    <table>
    <thead><tr><th>申请时间</th><th>客户</th><th>订单</th><th>申请金额</th><th>申请理由</th><th>申请人</th><th style="min-width:340px;">审批操作</th></tr></thead>
    <tbody>
    <?php foreach ($pendingApplies as $pa): ?>
    <tr>
        <td><?=format_datetime_short($pa['created_at'])?></td>
        <td><?=htmlspecialchars($pa['customer_name'] ?: '-')?></td>
        <td><strong><?=htmlspecialchars($pa['order_no'] ?: ('订单#'.$pa['order_id']))?></strong></td>
        <td style="color:var(--warning);font-weight:bold;">¥<?=format_money($pa['amount'])?></td>
        <td style="max-width:200px;"><?=htmlspecialchars($pa['reason'])?></td>
        <td><?=htmlspecialchars($pa['apply_name'] ?: '-')?></td>
        <td>
            <form method="post" style="display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap;" onsubmit="return confirm('批准该折让申请？\n批准后将生成折让核销，订单收款状态立即同步。')">
                <?= csrf_field() ?><input type="hidden" name="action" value="approve_rebate"><input type="hidden" name="apply_id" value="<?=intval($pa['id'])?>">
                <input type="number" step="0.01" min="0.01" name="approve_amount" value="<?=htmlspecialchars(number_format(floatval($pa['amount']), 2, '.', ''))?>" class="form-control" style="width:110px;" title="批准金额（可改）" required>
                <input type="text" name="approve_reason" value="<?=htmlspecialchars($pa['reason'])?>" class="form-control" style="width:150px;" title="批准理由（可改）" required>
                <button type="submit" class="btn btn-sm btn-primary">批准</button>
            </form>
            <form method="post" style="display:inline-flex;gap:6px;align-items:center;" onsubmit="var r=prompt('驳回原因（必填）：');if(r===null)return false;if(!r.trim()){alert('驳回必须填写原因');return false;}this.querySelector('[name=reject_remark]').value=r.trim();return true;">
                <?= csrf_field() ?><input type="hidden" name="action" value="reject_rebate"><input type="hidden" name="apply_id" value="<?=intval($pa['id'])?>"><input type="hidden" name="reject_remark" value="">
                <button type="submit" class="btn btn-sm btn-outline" style="color:var(--danger);">驳回</button>
            </form>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
    </table></div></div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($limitedMode): ?>
<div class="card"><div class="card-body" style="font-size:13px;color:var(--gray-600);">
    您当前为<strong>销售收款登记</strong>模式：可为自己负责的客户登记收款，款项核销到对应销售订单；收款记录列表与作废由「收款记录」权限管理。
</div></div>
<?php
// 折让申请进度（2026-11-16）：销售提交申请后原本只在管理员端可见进度，申请人自己看不到，
// 会以为"填了没反应"。这里展示本人最近 8 条申请的状态与驳回原因
$stMyRba = $pdo->prepare("SELECT a.*, o.bill_no AS order_no
    FROM receipt_rebate_applies a
    LEFT JOIN sales_orders o ON o.id=a.order_id
    WHERE a.apply_user_id=? ORDER BY a.id DESC LIMIT 8");
$stMyRba->execute([get_user_id()]);
$myRebates = $stMyRba->fetchAll();
if ($myRebates): ?>
<div class="card" style="margin-top:12px;">
    <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-hourglass-half"></i> 我的返款折让申请</h3></div>
    <div class="card-body" style="padding:0;"><div class="table-container">
    <table>
    <thead><tr><th>申请时间</th><th>订单</th><th>金额</th><th>理由</th><th>状态</th><th>审批结果</th></tr></thead>
    <tbody>
    <?php foreach ($myRebates as $mr): $mrSt = $mr['status']; ?>
    <tr>
        <td><?=format_datetime_short($mr['created_at'])?></td>
        <td><strong><?=htmlspecialchars($mr['order_no'] ?: ('订单#'.$mr['order_id']))?></strong></td>
        <td>¥<?=format_money($mr['amount'])?></td>
        <td><?=htmlspecialchars($mr['reason'])?></td>
        <td><span class="badge badge-<?=$mrSt==='pending'?'warning':($mrSt==='approved'?'success':'gray')?>"><?=$mrSt==='pending'?'待审批':($mrSt==='approved'?'已批准':'已驳回')?></span></td>
        <td style="font-size:12px;color:var(--gray-600);">
            <?php if ($mrSt === 'approved'): ?>批准 ¥<?=format_money($mr['approve_amount'])?>（折让单已生效，订单已按折让核销）
            <?php elseif ($mrSt === 'rejected'): ?><?=htmlspecialchars($mr['approve_remark'] ?: '已驳回')?>
            <?php else: ?>等待管理员审批，批准后订单才会按折让核销<?php endif; ?>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
    </table></div></div>
</div>
<?php endif; ?>
<?php else: ?>
<form class="filter-bar" method="get">
    <div class="search-box"><i class="fa-solid fa-search"></i><input type="text" name="kw" class="form-control" placeholder="单号/客户/备注/订单号" value="<?=htmlspecialchars($kw)?>"></div>
    <select name="customer_id" class="form-control" style="min-width:150px;">
        <option value="0">全部客户</option>
        <?php foreach($customers as $k=>$v): ?><option value="<?=$k?>" <?=$filterCust==$k?'selected':''?>><?=htmlspecialchars($v)?></option><?php endforeach; ?>
    </select>
    <select name="purpose" class="form-control" style="min-width:110px;">
        <option value="">全部用途</option>
        <?php foreach($purposes as $k=>$v): ?><option value="<?=$k?>" <?=$filterPurpose===$k?'selected':''?>><?=$v?></option><?php endforeach; ?>
    </select>
    <input type="date" name="date_from" class="form-control" value="<?=htmlspecialchars($dateFrom)?>" style="min-width:130px;">
    <span>至</span>
    <input type="date" name="date_to" class="form-control" value="<?=htmlspecialchars($dateTo)?>" style="min-width:130px;">
    <button type="submit" class="btn btn-primary btn-sm">查询</button>
    <?php if ($kw||$filterCust||$filterPurpose||$dateFrom||$dateTo): ?><a href="receive.php" class="btn btn-outline btn-sm">清除</a><?php endif; ?>
</form>

<div class="card"><div class="card-body" style="padding:0;"><div class="table-container">
<table>
<thead><tr><th>单号</th><th>客户</th><th>金额</th><th>用途</th><th>核销明细</th><th>方式</th><th>日期</th><th>状态</th><th>备注</th><th>操作</th></tr></thead>
<tbody>
<?php if ($list): foreach ($list as $item): $isCancel = (($item['status'] ?? 'confirmed') === 'cancelled'); ?>
<tr<?= $isCancel ? ' style="opacity:.6;text-decoration:line-through;"' : '' ?>>
    <td><strong><?=$item['bill_no']?></strong></td>
    <td><?=customer_link($item['customer_id'] ?? 0, $item['customer_name'])?></td>
    <td style="color:var(--success);font-weight:bold;">¥<?=format_money($item['amount'])?><?php if (floatval($item['rebate_amount'] ?? 0) > 0.005): ?><div style="font-size:11px;color:var(--warning);font-weight:normal;">＋返款折让 ¥<?=format_money($item['rebate_amount'])?></div><?php endif; ?></td>
    <td><?php $p = $item['purpose'] ?? ''; $pLabel = receipt_purpose_label($p, $purposesAll); if ($pLabel !== ''): ?><span class="badge badge-<?= $p==='deposit'?'warning':($p==='balance'?'info':'gray') ?>"><?=htmlspecialchars($pLabel)?></span><?php else: ?><span style="color:var(--gray-500);">—</span><?php endif; ?></td>
    <td style="font-size:12px;"><?=htmlspecialchars($item['alloc_text']?:'-')?></td>
    <td><?=$payMethods[$item['pay_method']]??$item['pay_method']?></td>
    <td><?=format_datetime_short($item['receipt_date'])?></td>
    <td><?php if ($isCancel): ?><span class="badge badge-gray">已作废</span><?php else: ?><span class="badge badge-success">有效</span><?php endif; ?></td>
    <td style="max-width:180px;"><div style="white-space:pre-line;word-break:break-all;"><?=htmlspecialchars($item['remark']?:'-')?></div><?php if ($isCancel && $item['cancel_reason']): ?><br><small style="color:var(--danger)">作废：<?=htmlspecialchars($item['cancel_reason'])?></small><?php endif; ?></td>
    <td style="white-space:nowrap;">
        <button class="btn btn-sm btn-outline" onclick="openRecDetail(<?=$item['id']?>)" title="查看明细"><i class="fa-solid fa-circle-info"></i></button>
        <?php if (!$isCancel): ?>
        <?php if (isset($refundMap[$item['id']])): ?>
        <button class="btn btn-sm btn-outline" onclick="openRefundModal(<?=$item['id']?>)" title="退款（钱已退回客户）"><i class="fa-solid fa-hand-holding-dollar" style="color:var(--warning)"></i></button>
        <?php endif; ?>
        <button class="btn btn-sm btn-outline" onclick="openCancelModal(<?=$item['id']?>,'<?=$item['bill_no']?>')" title="作废（录入错误时使用）"><i class="fa-solid fa-ban" style="color:var(--danger)"></i></button>
        <?php else: ?>
        <span style="color:var(--gray-500);font-size:12px;">—</span>
        <?php endif; ?>
    </td>
</tr>
<?php endforeach; else: ?>
<tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-money-bill-wave"></i><p>暂无收款记录</p></div></td></tr>
<?php endif; ?>
</tbody>
</table></div></div></div>

<div style="font-size:13px;color:var(--gray-600);margin-top:8px;">共 <?=$total?> 条记录，其中有效收款合计 <strong style="color:var(--success)">¥<?=format_money($sumAmount)?></strong></div>

<?php if($pages>1): ?><div class="pagination"><span class="info">共<?=$total?>条/<?=$pages?>页</span><?php for($i=1;$i<=$pages;$i++): ?><a href="?page=<?=$i?>&<?=http_build_query(array_filter(['kw'=>$kw,'customer_id'=>$filterCust?:'','purpose'=>$filterPurpose,'date_from'=>$dateFrom,'date_to'=>$dateTo]))?>" class="<?=$i==$page?'active':''?>"><?=$i?></a><?php endfor; ?></div><?php endif; ?>
<?php endif; // end 非受限模式 ?>

<!-- 收款明细 -->
<div class="modal-overlay" id="recDetailModal"><div class="modal"><div class="modal-header"><h3 class="modal-title">收款明细</h3><button class="modal-close" onclick="closeModal('recDetailModal')">&times;</button></div>
<div class="modal-body" id="recDetailBody"></div>
<div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('recDetailModal')">关闭</button></div>
</div></div>

<!-- 新增收款 -->
<div class="modal-overlay" id="recModal"><div class="modal"><div class="modal-header"><h3 class="modal-title">新增收款</h3><button class="modal-close" onclick="closeModal('recModal')">&times;</button></div>
<form method="post" id="recForm"><?= csrf_field() ?><input type="hidden" name="action" value="save">
<input type="hidden" name="mode" id="recMode" value="simple">
<input type="hidden" name="main_order_id" id="recMainOrderId" value="0">
<input type="hidden" name="main_amount" id="recMainAmount" value="0">
<input type="hidden" name="main_source" id="recMainSource" value="cash">
<div class="modal-body">
    <div class="form-group"><label class="form-label">客户 <span class="required">*</span></label>
        <select name="customer_id" id="recCustId" class="form-control searchable" required onchange="loadRecOrders()">
            <option value="">请选择客户</option>
            <?php foreach($customers as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="form-group" id="recOrderWrap"><label class="form-label">收款订单 <span class="required">*</span></label>
        <select id="recOrderSel" class="form-control" onchange="onRecOrderChange()"><option value="">请先选择客户</option></select>
        <div id="recOrderInfo" style="font-size:12px;color:var(--gray-600);margin-top:4px;">选定订单后金额会自动带出该订单的待收余额，可按实际收款金额修改。</div>
    </div>
    <div class="form-group"><label class="form-label">本次收款金额（元）</label>
        <input type="number" step="0.01" min="0" name="amount" id="recAmount" class="form-control" oninput="refreshRecSummary()" placeholder="0.00">
        <div id="recAmountHint" style="font-size:12px;color:var(--gray-600);margin-top:4px;"></div>
    </div>
    <?php if (get_user_role() === 'admin'): ?>
    <?php // 返款折让（2026-11-15）：仅 admin 直接生效。合同/报价对外显示全额，实收=全额−回扣/返点，
          // 折让部分把订单往付清方向核销（订单能显示已付全款），现金统计按实收不受虚增 ?>
    <div class="form-group" id="recRebateWrap">
        <label class="form-label">返款折让（选填，仅管理员）</label>
        <input type="number" step="0.01" min="0" name="rebate_amount" id="recRebateAmount" class="form-control" oninput="refreshRecSummary()" placeholder="0.00">
        <input type="text" name="rebate_reason" id="recRebateReason" class="form-control" style="margin-top:6px;" maxlength="200" placeholder="折让理由（填了折让则必填）：如 季度返点、客户回扣">
        <div style="font-size:12px;color:var(--gray-600);margin-top:4px;">客户实付之外、按约定返还给客户的金额（回扣/返点）。订单按「实收＋折让」核销，可以显示「已付全款」；合同/报价等单据不受影响仍显示全额。</div>
    </div>
    <?php else: ?>
    <?php // 折让申请（2026-11-15 方案三）：销售可申请但不落账，管理员批准（可改金额/理由）后生效 ?>
    <div class="form-group" id="recRebateApplyWrap">
        <label class="form-label">申请返款折让（选填，需管理员审批）</label>
        <input type="number" step="0.01" min="0" name="rebate_apply_amount" id="recRebateApplyAmount" class="form-control" oninput="refreshRecSummary()" placeholder="0.00">
        <input type="text" name="rebate_apply_reason" id="recRebateApplyReason" class="form-control" style="margin-top:6px;" maxlength="200" placeholder="申请理由（填了申请则必填）：如 季度返点、客户回扣">
        <div style="font-size:12px;color:var(--gray-600);margin-top:4px;">如订单含回扣/返点，在登记实收的同时提交折让申请。申请提交后由管理员审批（可调整金额），批准后订单才按「实收＋折让」核销为已付全款；审批前不影响账面。</div>
    </div>
    <?php endif; ?>
    <div id="prepayHint" style="font-size:12px;color:var(--gray-600);margin:0 0 10px;"></div>
    <div class="form-group"><label class="form-label">收款用途</label>
        <select name="purpose" class="form-control">
            <option value="">不指定</option>
            <?php foreach($purposes as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="form-group"><label class="form-label">收款方式</label>
        <select name="pay_method" class="form-control"><?php foreach($payMethods as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select>
    </div>
    <div class="form-group"><label class="form-label">收款日期</label><input type="datetime-local" name="receipt_date" class="form-control" value="<?=date('Y-m-d\TH:i')?>"><small style="color:var(--gray-500);">默认当前时间（时区取自系统设置），可手动修改</small></div>
    <div class="form-group"><label class="form-label">备注</label><textarea name="remark" class="form-control" rows="2" placeholder="如：定金、第二次付款、尾款等"></textarea></div>

    <details id="recAdvanced" style="margin-top:6px;border-top:1px solid var(--gray-200);padding-top:8px;">
        <summary style="cursor:pointer;font-size:13px;color:var(--gray-600);">高级选项（记预收款 / 拆分到多张订单）</summary>
        <div style="margin-top:10px;">
            <label style="font-size:13px;display:flex;align-items:center;gap:6px;cursor:pointer;">
                <input type="checkbox" id="recAllPrepay" onchange="toggleAllPrepay()"> 整笔记为预收款（不指定订单，钱先挂在客户名下）
            </label>
            <div style="margin-top:10px;">
                <div style="font-size:12px;color:var(--gray-600);margin-bottom:6px;">把这一笔收款拆分到多张订单：下面的合计不超过「本次收款金额」，未分配部分自动记为预收款。</div>
                <table id="allocTable" style="width:100%;font-size:13px;">
                    <thead><tr><th style="text-align:left;">销售订单</th><th style="width:110px;text-align:left;">核销金额</th><th style="width:150px;text-align:left;">资金来源</th><th style="width:60px;"></th></tr></thead>
                    <tbody id="allocBody"></tbody>
                </table>
                <button type="button" class="btn btn-outline btn-sm" onclick="addAllocRow()" style="margin-top:6px;"><i class="fa-solid fa-plus"></i> 添加核销订单</button>
                <div id="allocSummary" style="margin-top:8px;font-size:13px;"></div>
            </div>
        </div>
    </details>

    <div id="recSummary" style="margin-top:10px;font-size:13px;padding:8px 10px;background:var(--gray-100);border-radius:var(--radius);"></div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('recModal')">取消</button><button type="submit" class="btn btn-primary">保存</button></div>
</form></div></div>

<?php if (!$limitedMode): ?>
<!-- 收款单作废 -->
<div class="modal-overlay" id="cancelModal"><div class="modal modal-sm"><div class="modal-header"><h3 class="modal-title">作废收款单</h3><button class="modal-close" onclick="closeModal('cancelModal')">&times;</button></div>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" id="cancelId" value="0">
<div class="modal-body">
    <p style="margin-bottom:8px;">单号：<strong id="cancelBillNo"></strong></p>
    <div class="form-group"><label class="form-label">作废原因 <span class="required">*</span></label>
        <textarea name="cancel_reason" class="form-control" rows="3" required placeholder="如：录入错误、金额写错、单据开错"></textarea>
    </div>
    <div style="font-size:12px;color:var(--gray-600);">作废后该笔金额将从关联订单的已收金额中回冲，收款单保留留痕，不做物理删除。<br>
    <strong>作废只用于「录错了」</strong>；钱真的退给客户请点列表里的退款按钮，系统要留下对应的退款凭证。</div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('cancelModal')">取消</button><button type="submit" class="btn btn-danger">确认作废</button></div>
</form></div></div>

<!-- 退款（钱真的退回客户） -->
<div class="modal-overlay" id="refundModal"><div class="modal modal-sm"><div class="modal-header"><h3 class="modal-title">登记退款</h3><button class="modal-close" onclick="closeModal('refundModal')">&times;</button></div>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="refund">
<div class="modal-body">
    <div class="form-group"><label class="form-label">要退的那笔收款 <span class="required">*</span></label>
        <select name="alloc_id" id="refundAllocSel" class="form-control" required onchange="onRefundAllocChange()"></select>
    </div>
    <div class="form-group"><label class="form-label">退款金额（元）</label>
        <input type="number" step="0.01" min="0.01" name="refund_amount" id="refundAmount" class="form-control" required>
        <div id="refundAmountHint" style="font-size:12px;color:var(--gray-600);margin-top:4px;"></div>
    </div>
    <div class="form-group"><label class="form-label">退款原因 <span class="required">*</span></label>
        <textarea name="refund_reason" class="form-control" rows="3" required placeholder="如：客户取消订单，定金已全额退回"></textarea>
    </div>
    <div style="font-size:12px;color:var(--gray-600);">退款后：挂在订单上的会冲减该订单已收（付款状态同步回退）；挂在客户名下的会减少其可用预收款。<br>
    系统会自动生成退款单号并留痕，同一笔可以分多次退。</div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('refundModal')">取消</button><button type="submit" class="btn btn-primary">确认退款</button></div>
</form></div></div>
<?php endif; // end 非受限模式（作废/退款弹窗） ?>

<script>
var recOrders = <?= json_encode($prefill ? [['id'=>$prefill['id'],'bill_no'=>$prefill['bill_no'],'total_amount'=>$prefill['total_amount'],'received_amount'=>$prefill['received_amount'],'balance'=>$prefill['balance']]] : [], JSON_UNESCAPED_UNICODE) ?>;
var recPrefill = <?= json_encode($prefill ? ['customer_id'=>intval($prefill['customer_id']),'order_id'=>intval($prefill['id']),'amount'=>max(0, floatval($prefill['balance']))] : null, JSON_UNESCAPED_UNICODE) ?>;

// 该客户名下的可用预收款余额（由 api/get_prepay.php 加载）
var recPrepay = 0;

// 收款明细弹窗的数据源（服务端一次渲染好，点「查看明细」时不再发请求）
var recDetails = <?= json_encode($receiptDetails ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;

// 退款弹窗的数据源：收款单ID → [可退明细]
var recRefundMap = <?= json_encode($refundMap ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;

function resetRecForm(){
    document.getElementById('recForm').reset();
    document.getElementById('recCustId').selectedIndex = 0;
    document.getElementById('allocBody').innerHTML = '';
    document.getElementById('recOrderSel').innerHTML = '<option value="">请先选择客户</option>';
    document.getElementById('recMainOrderId').value = '0';
    document.getElementById('recMainAmount').value = '0';
    document.getElementById('recMainSource').value = 'cash';
    document.getElementById('recMode').value = 'simple';
    document.getElementById('recAllPrepay').checked = false;
    document.getElementById('recOrderWrap').style.display = '';
    recOrders = [];
    recPrepay = 0;
    renderPrepayHint();
    refreshRecSummary();
}

// 预收款提示条：有余额才出现，并直接给出「一键抵扣」按钮，
// 不让用户自己去核销明细里找「资金来源=预收款抵扣」
function renderPrepayHint(){
    var hint = document.getElementById('prepayHint');
    if (!hint) return;
    if (recPrepay > 0.005) {
        hint.innerHTML = '该客户名下有预收款 <strong style="color:var(--success)">¥' + recPrepay.toFixed(2)
            + '</strong>　<button type="button" class="btn btn-sm btn-outline" onclick="usePrepayForOrder()">用预收款抵扣所选订单</button>';
    } else {
        hint.innerHTML = '';
    }
}

// 用预收款冲抵所选订单：钱早就收过了，这里不新增收款流水，所以「本次收款金额」保持 0
function usePrepayForOrder(){
    var sel = document.getElementById('recOrderSel');
    var oid = parseInt(sel.value, 10) || 0;
    if (!oid) { alert('请先选择要用预收款抵扣的订单'); return; }
    var o = recOrders.filter(function(x){ return x.id === oid; })[0];
    var bal = o ? Math.max(0, parseFloat(o.balance) || 0) : 0;
    if (bal <= 0.005) { alert('该订单已收清，无需再抵扣'); return; }
    var amt = Math.min(bal, recPrepay);
    document.getElementById('recMainSource').value = 'prepay';
    document.getElementById('recMainAmount').value = amt.toFixed(2);
    document.getElementById('recAmount').value = '0';
    refreshRecSummary();
}

// 高级选项：整笔记为预收款时不选订单
function toggleAllPrepay(){
    var on = document.getElementById('recAllPrepay').checked;
    document.getElementById('recOrderWrap').style.display = on ? 'none' : '';
    refreshRecSummary();
}

// 同步多单核销行里的「资金来源」选项：没有预收款时禁用，避免选了却提交不过
function refreshSourceOptions(){
    document.querySelectorAll('#allocBody select[name="alloc_source[]"]').forEach(function(s){
        var opt = s.querySelector('option[value="prepay"]');
        if (!opt) return;
        opt.textContent = '预收款抵扣（可用¥' + recPrepay.toFixed(2) + '）';
        opt.disabled = recPrepay <= 0.005;
        if (opt.disabled && s.value === 'prepay') { s.value = 'cash'; }
    });
}

function loadRecOrders(callback){
    var custId = document.getElementById('recCustId').value;
    var done = false;
    function fin(){ if (!done) { done = true; if (typeof callback === 'function') callback(); } }
    document.getElementById('allocBody').innerHTML = '';
    recOrders = [];
    recPrepay = 0;
    renderRecOrderOptions();
    if (!custId) { refreshRecSummary(); fin(); return; }
    fetch('/api/get_orders.php?type=sales&customer_id=' + custId)
    .then(function(r){ if(!r.ok) throw new Error('HTTP '+r.status); return r.json(); })
    .then(function(data){
        recOrders = (data||[]).map(function(o){
            return {id:o.id, bill_no:o.bill_no, total_amount:o.total_amount, received_amount:o.received_amount||0,
                    balance:(parseFloat(o.total_amount)-(parseFloat(o.received_amount)||0))};
        });
        if (typeof initSearchableSelects === 'function') { initSearchableSelects(); }
        renderRecOrderOptions();
        refreshSourceOptions();
        refreshRecSummary();
        fin();
        // 预收款余额单独加载，不阻塞订单下拉的渲染
        return fetch('/api/get_prepay.php?customer_id=' + custId);
    })
    .then(function(r){ return r.ok ? r.json() : {available:0}; })
    .then(function(d){
        recPrepay = parseFloat((d||{}).available) || 0;
        refreshSourceOptions();
        renderPrepayHint();
        refreshRecSummary();
    })
    .catch(function(e){ console.error('加载订单/预收款失败:', e); fin(); });
}

// 收款订单下拉：只列还没收清的订单，选项上直接带出待收金额
function renderRecOrderOptions(){
    var sel = document.getElementById('recOrderSel');
    var keep = sel.value;
    sel.innerHTML = '';
    var unpaid = recOrders.filter(function(o){ return (parseFloat(o.balance)||0) > 0.005; });
    if (!recOrders.length) {
        sel.innerHTML = '<option value="">请先选择客户</option>';
    } else if (!unpaid.length) {
        sel.innerHTML = '<option value="">该客户的订单都已收清</option>';
    } else {
        var ph = document.createElement('option');
        ph.value = ''; ph.textContent = '请选择订单';
        sel.appendChild(ph);
        unpaid.forEach(function(o){
            var opt = document.createElement('option');
            opt.value = o.id;
            opt.textContent = o.bill_no + '　[待收 ¥' + (parseFloat(o.balance)||0).toFixed(2) + ']';
            sel.appendChild(opt);
        });
    }
    if (keep && Array.prototype.some.call(sel.options, function(op){ return op.value === keep; })) { sel.value = keep; }
}

// 选中订单后：金额自动带出待收余额（可改成实际收到的钱，支持分次收款）
function onRecOrderChange(){
    var sel = document.getElementById('recOrderSel');
    var oid = parseInt(sel.value, 10) || 0;
    var o = recOrders.filter(function(x){ return x.id === oid; })[0];
    var info = document.getElementById('recOrderInfo');
    var amtEl = document.getElementById('recAmount');
    var hintEl = document.getElementById('recAmountHint');
    if (o) {
        var bal = Math.max(0, parseFloat(o.balance) || 0);
        info.innerHTML = '订单金额 ¥' + (parseFloat(o.total_amount)||0).toFixed(2)
            + ' ｜ 已收 ¥' + (parseFloat(o.received_amount)||0).toFixed(2)
            + ' ｜ 待收 <strong style="color:var(--warning)">¥' + bal.toFixed(2) + '</strong>';
        if (!amtEl.value || parseFloat(amtEl.value) <= 0) { amtEl.value = bal.toFixed(2); }
        hintEl.textContent = '默认带出待收余额 ¥' + bal.toFixed(2) + '，按实际到账金额改即可（可分多次收）。';
    } else {
        info.textContent = '选定订单后金额会自动带出该订单的待收余额，可按实际收款金额修改。';
        hintEl.textContent = '';
    }
    refreshRecSummary();
}

// 高级选项里的多订单核销：一旦加了核销行就切成 advanced 模式，服务端改按明细数组入账
function addAllocRow(orderId, amount, source){
    var tbody = document.getElementById('allocBody');
    document.getElementById('recMode').value = 'advanced';
    var tr = document.createElement('tr');
    var tdSel = document.createElement('td');
    var sel = document.createElement('select');
    sel.name = 'alloc_order_id[]';
    sel.className = 'form-control';
    var opt0 = document.createElement('option');
    opt0.value = '0'; opt0.textContent = '不指定（记为预收款）';
    sel.appendChild(opt0);
    recOrders.forEach(function(o){
        var opt = document.createElement('option');
        opt.value = o.id;
        opt.textContent = o.bill_no + ' [待收¥' + parseFloat(o.balance).toFixed(2) + ']';
        sel.appendChild(opt);
    });
    if (orderId) { sel.value = String(orderId); }
    tdSel.appendChild(sel);

    var tdAmt = document.createElement('td');
    var inp = document.createElement('input');
    inp.type = 'number'; inp.step = '0.01'; inp.name = 'alloc_amount[]'; inp.className = 'form-control';
    inp.value = amount ? amount.toFixed(2) : '';
    inp.oninput = refreshRecSummary;
    tdAmt.appendChild(inp);

    // 资金来源：cash=本次收到的钱；prepay=客户账上已有的预收款（不新增收款流水）
    var tdSrc = document.createElement('td');
    var src = document.createElement('select');
    src.name = 'alloc_source[]';
    src.className = 'form-control';
    var srcCash = document.createElement('option');
    srcCash.value = 'cash'; srcCash.textContent = '本次收款';
    var srcPre = document.createElement('option');
    srcPre.value = 'prepay'; srcPre.textContent = '预收款抵扣';
    src.appendChild(srcCash); src.appendChild(srcPre);
    src.onchange = refreshRecSummary;
    tdSrc.appendChild(src);

    var tdDel = document.createElement('td');
    var btn = document.createElement('button');
    btn.type = 'button'; btn.className = 'btn btn-sm btn-outline'; btn.innerHTML = '<i class="fa-solid fa-trash" style="color:var(--danger)"></i>';
    btn.onclick = function(){ tr.remove(); refreshRecSummary(); };
    tdDel.appendChild(btn);

    tr.appendChild(tdSel); tr.appendChild(tdAmt); tr.appendChild(tdSrc); tr.appendChild(tdDel);
    tbody.appendChild(tr);
    sel.onchange = function(){
        var o = recOrders.filter(function(x){ return x.id === parseInt(sel.value,10); })[0];
        if (o) { inp.value = Math.max(0, o.balance).toFixed(2); refreshRecSummary(); }
    };
    if (source === 'prepay' && orderId) { src.value = 'prepay'; }
    refreshSourceOptions();
    refreshRecSummary();
}

function refreshAllocSummary(){
    var amount = parseFloat(document.getElementById('recAmount').value) || 0;
    var cashTotal = 0, prepayTotal = 0;
    document.querySelectorAll('#allocBody tr').forEach(function(tr){
        var inp = tr.querySelector('input[name="alloc_amount[]"]');
        var src = tr.querySelector('select[name="alloc_source[]"]');
        var ord = tr.querySelector('select[name="alloc_order_id[]"]');
        if (!inp) return;
        var v = parseFloat(inp.value) || 0;
        if (src && src.value === 'prepay' && ord && parseInt(ord.value,10) > 0) { prepayTotal += v; }
        else { cashTotal += v; }
    });
    var rest = amount - cashTotal;
    var el = document.getElementById('allocSummary');
    var html = '收款 ¥' + amount.toFixed(2);
    if (prepayTotal > 0.005) { html += ' ＋ 预收款抵扣 <strong style="color:var(--success)">¥' + prepayTotal.toFixed(2) + '</strong>'; }
    html += ' ｜ 本次已分配 <strong>¥' + cashTotal.toFixed(2) + '</strong>';
    html += rest > 0.005 ? ' ｜ 剩余 <strong style="color:var(--warning)">¥' + rest.toFixed(2) + '</strong>（记为预收款）'
                         : (rest < -0.005 ? ' ｜ <strong style="color:var(--danger)">已分配超过收款金额 ¥' + Math.abs(rest).toFixed(2) + '</strong>' : '');
    if (prepayTotal - recPrepay > 0.005) {
        html += ' ｜ <strong style="color:var(--danger)">预收款不足，还差 ¥' + (prepayTotal - recPrepay).toFixed(2) + '</strong>';
    }
    el.innerHTML = html;
}

// 主流程的一句话说明 + 隐藏字段同步：保存前就能看到「收完这笔还剩多少」
function refreshRecSummary(){
    var sel = document.getElementById('recOrderSel');
    var oid = parseInt(sel.value, 10) || 0;
    var amount = parseFloat(document.getElementById('recAmount').value) || 0;
    var srcEl = document.getElementById('recMainSource');
    var src = srcEl.value;
    // 预收款抵扣时本次不收钱；一旦手填了金额就按现金收款处理
    if (src === 'prepay' && amount > 0.005) { src = 'cash'; srcEl.value = 'cash'; }
    var allPre = document.getElementById('recAllPrepay').checked;
    var mainOrderEl = document.getElementById('recMainOrderId');
    var mainAmtEl = document.getElementById('recMainAmount');
    var advanced = document.querySelectorAll('#allocBody tr').length > 0;
    document.getElementById('recMode').value = advanced ? 'advanced' : 'simple';
    mainOrderEl.value = allPre ? '0' : String(oid);

    var o = recOrders.filter(function(x){ return x.id === oid; })[0];
    var sum = document.getElementById('recSummary');
    var html = '';

    if (advanced) {
        refreshAllocSummary();
        mainAmtEl.value = '0';
        html = '已启用多订单核销：请在上面的明细表里分配本次收款 ¥' + amount.toFixed(2) + '。';
    } else if (src === 'prepay') {
        var pa = parseFloat(mainAmtEl.value) || 0;
        html = '将用该客户的预收款 <strong style="color:var(--success)">¥' + pa.toFixed(2) + '</strong> 抵扣订单 '
             + (o ? o.bill_no : '') + '：钱已经收过，本次收款金额保持 0，不新增收款流水。';
    } else if (allPre) {
        mainAmtEl.value = amount.toFixed(2);
        html = '本次收款 <strong>¥' + amount.toFixed(2) + '</strong> 全部记为该客户的预收款，不冲抵任何订单。';
    } else if (o) {
        // 返款折让：核销额 = 实收 + 折让（折让是公司按约定返还的部分，订单照样往付清核销）
        var rebateEl = document.getElementById('recRebateAmount');
        var rebate = rebateEl ? (parseFloat(rebateEl.value) || 0) : 0;
        if (rebate < 0) rebate = 0;
        mainAmtEl.value = (amount + rebate).toFixed(2);
        var bal = Math.max(0, parseFloat(o.balance) || 0);
        if (amount <= 0.005 && rebate <= 0.005) {
            html = '订单 ' + o.bill_no + '：订单金额 ¥' + (parseFloat(o.total_amount)||0).toFixed(2)
                 + ' ｜ 已收 ¥' + (parseFloat(o.received_amount)||0).toFixed(2)
                 + ' ｜ 待收 <strong style="color:var(--warning)">¥' + bal.toFixed(2) + '</strong>。';
        } else if (amount + rebate - bal > 0.01) {
            // 与服务端口径一致：折让先把订单往付清核销，现金核「扣掉折让后的剩余待收」，多出的现金才转预收
            var overflow = amount + rebate - bal;
            html = '订单 ' + o.bill_no + ' 待收 ¥' + bal.toFixed(2) + '，本次核销 <strong>¥' + (amount + rebate).toFixed(2) + '</strong>'
                 + (rebate > 0.005 ? '（实收 ¥' + amount.toFixed(2) + ' ＋ 返款折让 ¥' + rebate.toFixed(2) + '）' : '')
                 + '：订单收满，超出的现金 <strong style="color:var(--warning)">¥' + overflow.toFixed(2) + '</strong> 自动记为预收款。';
        } else {
            html = '订单 ' + o.bill_no + '：本次核销 <strong>¥' + (amount + rebate).toFixed(2) + '</strong>'
                 + (rebate > 0.005 ? '（实收 ¥' + amount.toFixed(2) + ' ＋ 返款折让 <strong style="color:var(--warning)">¥' + rebate.toFixed(2) + '</strong>）' : '')
                 + '，收款后仍待收 <strong style="color:var(--warning)">¥' + Math.max(0, bal - amount - rebate).toFixed(2) + '</strong>。';
        }
    } else {
        mainAmtEl.value = amount.toFixed(2);
        html = '请选择客户与订单；收进去的钱会自动更新订单的已收金额与待收金额。';
    }
    if (!advanced) { document.getElementById('allocSummary').innerHTML = ''; }
    sum.innerHTML = html;
}

function openCancelModal(id, billNo){
    document.getElementById('cancelId').value = id;
    document.getElementById('cancelBillNo').textContent = billNo;
    openModal('cancelModal');
}

// 退款：把这张收款单下还能退的明细列出来，选一笔后金额默认带出剩余可退额
function openRefundModal(receiptId){
    var rows = recRefundMap[receiptId] || [];
    if (!rows.length) { alert('该收款单已没有可退金额'); return; }
    var sel = document.getElementById('refundAllocSel');
    sel.innerHTML = '';
    rows.forEach(function(r){
        var op = document.createElement('option');
        op.value = r.id; op.textContent = r.text; op.dataset.refundable = r.refundable;
        sel.appendChild(op);
    });
    onRefundAllocChange();
    openModal('refundModal');
}

function onRefundAllocChange(){
    var sel = document.getElementById('refundAllocSel');
    var op = sel.options[sel.selectedIndex];
    var max = op ? parseFloat(op.dataset.refundable) || 0 : 0;
    var amt = document.getElementById('refundAmount');
    amt.max = max.toFixed(2);
    amt.value = max.toFixed(2);
    document.getElementById('refundAmountHint').textContent = '最多可退 ¥' + max.toFixed(2) + '（同一笔可分多次退）';
}

// 收款记录明细弹窗：把这一笔的用途、核销去向、备注一次展示清楚
function recEsc(s){ return String(s === null || s === undefined ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

function openRecDetail(id){
    var d = recDetails[id];
    if (!d) { alert('未找到该收款记录'); return; }
    var rows = [
        ['收款单号', d.bill_no], ['客户', d.customer], ['收款金额', '¥' + d.amount],
        ['用途', d.purpose || '—'], ['收款方式', d.pay_method], ['收款日期', d.date],
        ['状态', d.status], ['核销去向', d.alloc], ['备注', d.remark || '—'],
        ['登记人', d.user], ['登记时间', d.created]
    ];
    var html = '<table style="width:100%;font-size:13px;">';
    rows.forEach(function(r){
        html += '<tr><td style="width:88px;color:var(--gray-600);padding:4px 0;">' + r[0] + '</td>'
             +  '<td style="padding:4px 0;">' + recEsc(r[1]) + '</td></tr>';
    });
    html += '</table>';
    if (d.cancel_reason) {
        html += '<div style="margin-top:8px;font-size:13px;color:var(--danger);">作废原因：' + recEsc(d.cancel_reason) + '</div>';
    }
    document.getElementById('recDetailBody').innerHTML = html;
    openModal('recDetailModal');
}

// 从订单/出库单详情跳转过来：自动带出客户、订单与待收金额
// 幂等保护：main.js 的 executeScripts() 会把内容区的 <script> 重建后再执行一次
// （see assets/js/main.js:334），不设栅栏就会重复触发（曾导致「一进来两行」）
(function(){
    if (!recPrefill) return;
    var custSel = document.getElementById('recCustId');
    if (custSel.getAttribute('data-prefill-done') === '1') return;
    custSel.setAttribute('data-prefill-done', '1');
    custSel.value = String(recPrefill.customer_id);
    loadRecOrders(function(){
        var oSel = document.getElementById('recOrderSel');
        if (recPrefill.order_id) { oSel.value = String(recPrefill.order_id); }
        onRecOrderChange();
        if (recPrefill.amount > 0.005) { document.getElementById('recAmount').value = recPrefill.amount.toFixed(2); }
        refreshRecSummary();
        openModal('recModal');
    });
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
