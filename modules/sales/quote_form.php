<?php
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
ini_set('display_errors', '0');
if (!ob_get_level()) { ob_start(); }

$isAjax = (($_POST['_ajax'] ?? '') === '1' || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest');

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/migration.php';
require_permission('sales_quote');
$pdo = getDB();
run_migrations();

$id = intval($_GET['id'] ?? 0);
// 复制模式：?id=X&copy=1 —— 载入 X 的内容作为副本，保存时走「新增」分支生成全新单号
$isCopy = ($id > 0 && ($_GET['copy'] ?? '') === '1');
// 实际提交给后端的单据ID：复制时为 0，表示新建一张单据，原单据不被修改
$saveId = $isCopy ? 0 : $id;
$quote = null;
$items = [];

if ($id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM sales_quotes WHERE id=?");
    $stmt->execute([$id]);
    $quote = $stmt->fetch();
    if (!$quote) die('报价单不存在');
    // 非admin用户只能查看/操作自己的记录（复制同样受限）
    if ($_SESSION['user_role'] !== 'admin' && ($quote['user_id'] ?? 0) != get_user_id()) die('无权操作此记录');
    // 非draft/withdrawn状态不允许编辑；但允许复制（复制不改原单据，只生成新单）
    if (!in_array($quote['status'], ['draft', 'withdrawn']) && !$isCopy) {
        die('该报价单已转订单，无法编辑。<a href="quote.php">返回列表</a>');
    }
    // 用 LEFT JOIN：即使明细里的商品已被删除，复制出来的行也不会凭空消失
    $stmt = $pdo->prepare("SELECT i.*, p.name as product_name, p.sku, p.spec, p.unit_id, p.image as product_image, u.name as unit_name FROM sales_quote_items i LEFT JOIN products p ON i.product_id=p.id LEFT JOIN units u ON p.unit_id=u.id WHERE i.quote_id=? ORDER BY i.id");
    $stmt->execute([$id]);
    $items = $stmt->fetchAll();
}

// 带出租 / 含税（2026-10-26 新增）
// 复制时 $quote 仍是原单据，所以复制会把「带出租+押金、含税+税率」一起带过来 —— 符合直觉，
// 否则复制一张带押金的报价还要重新勾一次、押金还得重填。
// 用 ?? 兜底：迁移没跑过时 has_rental / tax_rate 字段还不存在，页面要能照常打开
$isRental   = $quote ? intval($quote['has_rental'] ?? 0) : 0;
$curTaxRate = $quote ? floatval($quote['tax_rate'] ?? 0) : 0;
if ($curTaxRate < 0) $curTaxRate = 0;
// 税率 > 0 即视为含税：编辑老单据（税率 0）时保持不勾，行为与改造前完全一致
$includeTax = $curTaxRate > 0 ? 1 : 0;
// 税率回显：13.00 → 13、13.50 → 13.5，免得输入框里拖一串无意义的 0
$curTaxRateText = rtrim(rtrim(number_format($curTaxRate, 2, '.', ''), '0'), '.');
// 税额算法（2026-11-10）：1=价外税 ×(1+税率) 2=价内税 ÷(1−税率)，随单保存；
// 新建/老单据默认价外（老单金额永不变化）。编辑老单时不允许在页面之外改成其它值
$curTaxMode = ($quote && intval($quote['tax_mode'] ?? 1) === 2) ? 2 : 1;
// 费用明细是否计税（2026-11-10 方案 A）：1=费用行是不含税价，按税率/算法算含税并入税额行；
// 0=现行口径（含税原值直加）。老单据默认 0，金额永不变化
$curFeeTax = ($quote && intval($quote['fee_tax'] ?? 0) === 1) ? 1 : 0;
// 费用明细 + 整单优惠（2026-11-04）
// 费用走独立表 doc_fees，不进商品明细 —— 所以不影响库存/出库/商品排行
require_once __DIR__ . '/../../includes/doc_fees.php';
$curFees           = $quote ? doc_fees_get('quote', $id) : [];
$curDiscount       = $quote ? floatval($quote['discount_amount'] ?? 0) : 0.0;
$curDiscountReason = $quote ? (string)($quote['discount_reason'] ?? '') : '';
$curFeePrintMode   = $quote ? intval($quote['fee_print_mode'] ?? 1) : 1;
$feeItemNames      = get_fee_item_names();

// 打印模板 / 乙方主体预设（2026-11-13）：
// 报价打印和导出PDF用哪个模板、右上角用哪套公司名+地址，存在单据上，转合同后附件沿用同一份。
// 0 = 自动（模板取默认报价模板，抬头取默认预设、再回落系统设置）——新建单据的默认值，
// 语义与改造前完全一致，老单据（字段 NULL）同样走 0。
$quoteTpls     = $pdo->query("SELECT id, name FROM print_templates WHERE type='quote' ORDER BY is_default DESC, id")->fetchAll();
$signPresets   = $pdo->query("SELECT id, name, company_name, is_default FROM contract_sign_presets WHERE status=1 ORDER BY sort, id")->fetchAll();
$curPrintTplId   = intval($quote['print_tpl_id'] ?? 0);
$curSignPresetId = intval($quote['sign_preset_id'] ?? 0);

// 首屏的合计区数字：PHP 先算一遍。否则「货款小计 / 税额 / 押金合计 / 本单合计」在页面加载完、
// JS 的 calcTotal() 跑之前会一直显示占位值 0.00，编辑已有报价单时一眼就看见
$initSum = calc_doc_amounts(array_map(function ($it) {
    return [
        'qty'      => $it['quantity'],
        'price'    => $it['price'],
        'deposit'  => $it['deposit_price'] ?? 0,
        'purchase' => $it['purchase_price'] ?? 0,
    ];
}, $items), $curTaxRate, doc_fees_total($curFees), $curDiscount, $curTaxMode, $curFeeTax, doc_fees_cost_total($curFees));

// 「带采购」勾选状态（Q3 定稿：预计毛利仅单据归属人和管理员可见）
$isPurchase = intval($quote['has_purchase'] ?? 0) === 1;
// 合计区标签列的 colspan：5 基数 + 押金列(1) + 采购列(采购价/采购金额共 2 列)
$sumSpan = 5 + ($isRental ? 1 : 0) + ($isPurchase ? 2 : 0);

/**
 * 明细行里的商品缩略图（40px）：有图就显示并支持点击放大，无图显示灰色占位方块。
 * 样式刻意与「添加商品」弹窗、报价详情页 quote_view.php 保持一致，三处看起来是同一套东西。
 * $imagePath 是库里的相对路径（如 uploads/products/xx.jpg），本页在 /modules/sales/ 下，需补 ../../ 前缀。
 */
function quote_item_thumb($imagePath) {
    if (!$imagePath) {
        // 占位方块必须和图片同尺寸，否则有无图片的两种行会一高一矮
        return '<span style="display:inline-block;width:40px;height:40px;background:var(--gray-100);border-radius:4px;text-align:center;line-height:40px;color:var(--gray-400);" title="无图片"><i class="fa-solid fa-box"></i></span>';
    }
    $src = '../../' . $imagePath;
    // onclick 里塞的是一个 JS 字符串字面量，单/双引号要先转成 \u0027/\u0022：
    // 路径里一旦出现引号会直接打断这段 JS，只靠 htmlspecialchars 保护不了 JS 上下文
    // UNESCAPED_SLASHES / UNESCAPED_UNICODE 只为可读性：转义与否不影响安全性，
    // 但不转义的话路径里的 / 会被写成 \/、中文会被写成 \uXXXX，看源码时很难认
    $jsArg = json_encode($src, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" loading="lazy" decoding="async"'
         . ' style="width:40px;height:40px;object-fit:cover;border-radius:4px;cursor:pointer;"'
         . ' onclick="previewImage(' . htmlspecialchars($jsArg, ENT_QUOTES, 'UTF-8') . ')" title="点击放大" alt="">';
}

$isAdmin = ($_SESSION['user_role'] ?? '') === 'admin';

// 预计毛利可见性（Q3 定稿：谁的单子谁可见，管理员全可见）。新增单（$quote 为空）= 操作者自己的单
$canSeeProfit = $isAdmin || !$quote || intval($quote['user_id'] ?? 0) === get_user_id();

// 客户下拉要显示「名称 + 电话」（同名客户靠电话区分），所以电话单独取一份。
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

$employees = get_options('users', 'id', 'real_name', 'status=1');

// 预选客户（统一两个来源）：① URL ?customer_id=X（从 CRM 客户详情页「新建报价」跳过来）
//                          ② 原单自身的客户（编辑 / 复制场景）
//   来源都可能不在这个生成后的 $customers 可选范围内 —— 编辑时客户已停用，或管理员在给
//   别人归属的客户开单（$customers 只含自己归属的）。统一补进 $customers + $customerPhones，
//   否则名称回填不出来、隐藏域却带着 id，界面上变成「客户框空白但提交能成功」的隐性错误
$presetCustomerId = 0;
if ($quote) {
    $presetCustomerId = intval($quote['customer_id'] ?? 0);
} else {
    // 仅新建生效：编辑/复制一律以单据自身的客户为准，URL 参数不参与，避免误改单据归属
    $presetCustomerId = intval($_GET['customer_id'] ?? 0);
}
if ($presetCustomerId && !isset($customers[$presetCustomerId])) {
    $stmt = $pdo->prepare("SELECT name, phone FROM customers WHERE id=?");
    $stmt->execute([$presetCustomerId]);
    $oldCustomer = $stmt->fetch();
    if ($oldCustomer) {
        $customers[$presetCustomerId] = $oldCustomer['name'];
        $customerPhones[$presetCustomerId] = $oldCustomer['phone'] ?? '';
    } else {
        $presetCustomerId = 0; // 客户不存在（已删/脏参数）：不要把无效 id 带进隐藏域
    }
}

// 业务员：非管理员只能开自己名下的单。前端把下拉锁死（禁用后不提交，另配隐藏域），
// 保存时 quote_form_save() 里再强制覆盖一次，防止改 POST 挂到别人名下
$currentUid = get_user_id();
$employeeLocked = !$isAdmin;
if ($currentUid && !isset($employees[$currentUid])) {
    // 当前账号若已被停用会不在列表里，补进来，否则锁定后下拉显示不出名字
    $stmt = $pdo->prepare("SELECT real_name FROM users WHERE id=?");
    $stmt->execute([$currentUid]);
    $currentName = $stmt->fetchColumn();
    if ($currentName) $employees[$currentUid] = $currentName;
}
$employeeValue = $quote ? intval($quote['employee_id'] ?? 0) : $currentUid;
if ($employeeLocked) $employeeValue = $currentUid;
// image 字段用于「添加商品」弹窗里显示商品缩略图（products.image 已存在于建表语句，无需迁移）
$products = $pdo->query("SELECT id, sku, name, spec, image, sale_price, purchase_price, category_id, (SELECT name FROM units WHERE id=unit_id) as unit_name FROM products WHERE status=1 ORDER BY sort_order, id")->fetchAll();

// 「添加商品」弹窗里的分类下拉：只取启用的一级分类，顺带统计每个分类下有多少在售商品。
// 用 LEFT JOIN 而不是 JOIN——否则 0 个商品的分类会整个消失，换季时正是要靠它发现
// 新季节还没维护商品。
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

/**
 * 报价单保存
 * @return array ['ok'=>bool,'msg'=>string,'redirect'=>string]
 */
function quote_form_save($pdo, $quote) {
    csrf_verify();
    $qid = intval($_POST['id'] ?? 0);
    $customerId = intval($_POST['customer_id'] ?? 0);
    $quoteDate = $_POST['quote_date'] ?? date('Y-m-d');
    $employeeId = intval($_POST['employee_id'] ?? 0);
    // 非管理员强制记在自己名下：前端只是禁用下拉，这里兜底防止改 POST 把单子挂给别人
    if (($_SESSION['user_role'] ?? '') !== 'admin') {
        $employeeId = get_user_id();
    }
    $remark = $_POST['remark'] ?? '';
    // 场地情况：业务员自由填写，仅系统内显示（不进打印/导出）；转订单时随单带过去
    $siteCondition = trim($_POST['site_condition'] ?? '');
    // 打印模板 / 乙方主体预设（2026-11-13）：0=自动（按默认规则）
    $printTplId   = intval($_POST['print_tpl_id'] ?? 0);
    $signPresetId = intval($_POST['sign_preset_id'] ?? 0);
    $pids = $_POST['product_id'] ?? [];
    $qtys = $_POST['quantity'] ?? [];
    $prices = $_POST['price'] ?? [];
    $deposits = $_POST['deposit_price'] ?? [];
    $itemRemarks = $_POST['item_remark'] ?? [];
    // 带出租：勾了才认押金。未勾选时即便 POST 里混进押金值也一律清零 ——
    // 「勾上→填了押金→又取消勾选」后如果留着，界面上看不见押金列，统计时却会冒出来
    $hasRental = !empty($_POST['has_rental']) ? 1 : 0;
    // 带采购（2026-11-09）：勾了才认采购列。采购价是商品档案定价快照（只读），
    // 仅内部参考，不打印、不进 PDF，Excel 导出（详情页入口）可见
    $hasPurchase = !empty($_POST['has_purchase']) ? 1 : 0;
    $purchases = $_POST['purchase_price'] ?? [];
    // 含税：未勾选时 tax_rate 输入框是 disabled（不会提交），这里再兜一次底
    $includeTax = !empty($_POST['include_tax']) ? 1 : 0;
    $taxRate = $includeTax ? floatval($_POST['tax_rate'] ?? 0) : 0;
    if ($taxRate < 0) $taxRate = 0;
    // 税额算法（2026-11-10）：1=价外税 ×(1+税率) 2=价内税 ÷(1−税率)（"含 X 个点"）。
    // 未勾含税时强制价外（税率 0 两算法等价）；价内税率必须 < 100%，否则后端换算除零
    $taxMode = ($includeTax && intval($_POST['tax_mode'] ?? 1) === 2) ? 2 : 1;
    if ($taxMode === 2 && $taxRate >= 100) $taxRate = 99.99;
    // 费用是否计税（2026-11-10 方案 A）：勾了含税才认，否则费用仍是含税原值直加（老单据口径）
    $feeTax = ($includeTax && !empty($_POST['fee_tax'])) ? 1 : 0;

    if ($customerId <= 0) {
        return ['ok' => false, 'msg' => '请选择客户'];
    }

    // 先算明细与总金额（不涉及数据库）。口径见 calc_doc_amounts()：
    //   行金额 = 数量 × 单价 × (1 + 税率)，押金单独统计、**不计入**总金额
    // 后端是权威计算，前端 JS 的数字只作预览，避免两端浮点误差导致
    // 「明细金额之和」与「主表 total_amount」对不上
    $itemsData = [];
    foreach ($pids as $i => $pid) {
        $qty = floatval($qtys[$i] ?? 0);
        $price = floatval($prices[$i] ?? 0);
        if ($pid && $qty > 0) {
            $itemsData[] = [
                'pid'      => intval($pid),
                'qty'      => $qty,
                'price'    => $price,
                'deposit'  => $hasRental ? floatval($deposits[$i] ?? 0) : 0,
                // 采购价快照：不管「带采购」勾不勾都保留 POST 值（2026-11-09 二次定稿）。
                // 取消勾选只是界面隐藏采购列，快照不能清——清了之后保存再打开采购价全变 0，
                // 重新勾选也只能按当前档案价重带，就不是当年的价了
                'purchase' => floatval($purchases[$i] ?? 0),
                'remark'   => $itemRemarks[$i] ?? '',
            ];
        }
    }
    if (empty($itemsData)) {
        return ['ok' => false, 'msg' => '请至少添加一个商品'];
    }

    // 采购价口径（2026-11-09 定稿）：
    //   新建/复制 → 后端按商品档案当前采购价覆盖（readonly 只是界面约束，这里兜底防篡改）
    //   编辑老单  → 保留 POST 传来的行快照，不随商品档案调价刷新（Q7）
    if ($hasPurchase && $qid <= 0) {
        $pidList = array_values(array_unique(array_column($itemsData, 'pid')));
        $ph = implode(',', array_fill(0, count($pidList), '?'));
        $ppStmt = $pdo->prepare("SELECT id, purchase_price FROM products WHERE id IN ($ph)");
        $ppStmt->execute($pidList);
        $ppMap = [];
        foreach ($ppStmt->fetchAll() as $row) { $ppMap[intval($row['id'])] = floatval($row['purchase_price']); }
        foreach ($itemsData as $k => $it) {
            $itemsData[$k]['purchase'] = $ppMap[$it['pid']] ?? 0;
        }
    }

    // 费用行与整单优惠（2026-11-04）：费用只进合计，不进商品明细
    $feePost = doc_fees_from_post();
    if ($feePost['error'] !== '') return ['ok' => false, 'msg' => $feePost['error']];
    $feeRows = $feePost['rows'];
    $feesTotal = doc_fees_total($feeRows);

    $discount = doc_discount_from_post();
    $discountReason = trim((string)($_POST['discount_reason'] ?? ''));
    if (function_exists('mb_substr')) $discountReason = mb_substr($discountReason, 0, 100, 'UTF-8');
    // 优惠只能减商品部分，最多把商品价税合计减到 0（费用不参与优惠）
    $goodsTax = calc_doc_amounts($itemsData, $taxRate, 0, 0, $taxMode, $feeTax)['subtotal'];
    if ($discount > $goodsTax + 0.001) {
        return ['ok' => false, 'msg' => '整单优惠不能超过商品价税合计 ¥' . number_format($goodsTax, 2, '.', '')];
    }
    $feePrintMode = intval($_POST['fee_print_mode'] ?? 1) === 0 ? 0 : 1;

    $sum = calc_doc_amounts($itemsData, $taxRate, $feesTotal, $discount, $taxMode, $feeTax, doc_fees_cost_total($feeRows));
    foreach ($itemsData as $k => $it) {
        $itemsData[$k]['amount'] = calc_doc_row_amount($it['qty'], $it['price'], $taxRate, $taxMode);
    }
    $totalAmount = $sum['total'];

    $pdo->beginTransaction();
    try {
        if ($qid > 0) {
            $billNo = $quote['bill_no'] ?? '';
            $pdo->prepare("UPDATE sales_quotes SET customer_id=?,total_amount=?,has_rental=?,has_purchase=?,tax_rate=?,tax_mode=?,fee_tax=?,discount_amount=?,discount_reason=?,fee_print_mode=?,quote_date=?,employee_id=?,site_condition=?,print_tpl_id=?,sign_preset_id=?,remark=?,user_id=? WHERE id=?")
                ->execute([$customerId, $totalAmount, $hasRental, $hasPurchase, $taxRate, $taxMode, $feeTax, $discount, $discountReason, $feePrintMode, $quoteDate, $employeeId, $siteCondition, ($printTplId ?: null), ($signPresetId ?: null), $remark, doc_owner_id($employeeId), $qid]);
            $pdo->prepare("DELETE FROM sales_quote_items WHERE quote_id=?")->execute([$qid]);
            add_log(get_user_id(), 'update', 'sales_quote', "编辑销售报价单: $billNo");
            $msg = '报价单已保存';
        } else {
            $billNo = generate_bill_no('BJ');
            $pdo->prepare("INSERT INTO sales_quotes (bill_no,customer_id,total_amount,has_rental,has_purchase,tax_rate,tax_mode,fee_tax,discount_amount,discount_reason,fee_print_mode,quote_date,employee_id,site_condition,print_tpl_id,sign_preset_id,remark,user_id,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$billNo, $customerId, $totalAmount, $hasRental, $hasPurchase, $taxRate, $taxMode, $feeTax, $discount, $discountReason, $feePrintMode, $quoteDate, $employeeId, $siteCondition, ($printTplId ?: null), ($signPresetId ?: null), $remark, doc_owner_id($employeeId), date('Y-m-d H:i:s')]);
            $qid = $pdo->lastInsertId();
            $copyFrom = trim($_POST['copy_from'] ?? '');
            add_log(get_user_id(), 'create', 'sales_quote', $copyFrom ? "复制销售报价单: {$billNo}（来源 {$copyFrom}）" : "新建销售报价单: {$billNo}");
            $msg = $copyFrom ? '报价单已复制创建' : '报价单已创建';
        }

        // amount 是含税行金额；deposit_price 只作展示与押金合计，不并进 amount；
        // purchase_price 是商品档案采购价快照（新建按档案现价、编辑保留历史快照）
        $insStmt = $pdo->prepare("INSERT INTO sales_quote_items (quote_id,product_id,quantity,price,amount,deposit_price,purchase_price,remark) VALUES (?,?,?,?,?,?,?,?)");
        foreach ($itemsData as $it) {
            $insStmt->execute([$qid, $it['pid'], $it['qty'], $it['price'], $it['amount'], $it['deposit'], $it['purchase'], $it['remark']]);
        }

        // 费用行整组覆盖（先删后插），不进 sales_quote_items
        doc_fees_save('quote', $qid, $feeRows);

        // 归属人 = 指定业务员（管理员代建/移交），与客户归属人不一致时在返回消息里带一句提醒
        $notice = doc_owner_mismatch_notice($pdo, doc_owner_id($employeeId), $customerId);
        if ($notice !== '') { $msg .= '（' . $notice . '）'; }
        $pdo->commit();
        return ['ok' => true, 'msg' => $msg, 'redirect' => 'quote.php'];
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log('Quote save error: ' . $e->getMessage());
        return ['ok' => false, 'msg' => '保存失败：' . $e->getMessage()];
    }
}

// ===== POST 处理：AJAX 返回 JSON（前端提示后回列表），普通提交走 PRG =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postResult = null;
    try {
        $postResult = quote_form_save($pdo, $quote);
    } catch (Exception $e) {
        error_log('Quote save error: ' . $e->getMessage());
        $postResult = ['ok' => false, 'msg' => '保存失败：' . $e->getMessage()];
    }

    if ($isAjax) {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($postResult, JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!$postResult['ok']) {
        $error = $postResult['msg'];
    } else {
        flash_set($postResult['msg'], 'success');
        if (!empty($postResult['redirect'])) {
            redirect($postResult['redirect']);
        }
    }
}

if (!$isAjax) {
    require_once __DIR__ . '/../../includes/header.php';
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
        // 采购价：商品档案定价，添加商品时自动带出（只读，不可改），不进打印
        'purchase_price' => floatval($p['purchase_price'] ?? 0),
        'unit_name' => $p['unit_name'],
        // 分类筛选用：弹窗里的分类下拉按这个字段过滤（纯前端，不额外发请求）
        'category_id' => intval($p['category_id'] ?? 0),
    ];
}
?>
<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-<?= $saveId>0?'pen-to-square':($isCopy?'clone':'plus') ?>"></i> <?= $saveId>0?'编辑':($isCopy?'复制':'新增') ?>销售报价</h1>
    <a href="quote.php" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> 返回列表</a>
</div>
<?php if ($isCopy): ?><div class="alert alert-info"><i class="fa-solid fa-circle-info"></i> 正在复制报价单 <strong><?= htmlspecialchars($quote['bill_no']) ?></strong>。修改客户、业务员、报价日期等信息后保存，将生成一份<strong>全新单号</strong>的报价单，原单据不受影响。</div><?php endif; ?>
<?php if (!empty($error)): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
<?php if (function_exists('flash_show')) { flash_show(); } ?>

<div class="card">
    <form method="post" id="quoteForm" action="quote_form.php<?= $saveId > 0 ? '?id='.$saveId : '' ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $saveId ?>">
        <?php if ($isCopy): ?><input type="hidden" name="copy_from" value="<?= htmlspecialchars($quote['bill_no']) ?>"><?php endif; ?>
        <div id="quoteFormMsg"></div>
        <div class="card-body">
            <div class="form-row">
                <div class="form-group" style="position:relative;">
                    <label class="form-label">客户 <span class="required">*</span></label>
                    <input type="text" id="customerSearch" class="form-control" placeholder="输入客户名称或电话搜索..." autocomplete="off" onfocus="showCustomerDropdown()" oninput="filterCustomers()" onkeydown="handleCustomerKey(event)" value="<?= $presetCustomerId ? htmlspecialchars($customers[$presetCustomerId] ?? '') : '' ?>">
                    <input type="hidden" name="customer_id" id="customerId" value="<?= $presetCustomerId ?: '' ?>" required>
                    <div class="search-dropdown" id="customerDropdown" style="display:none;position:absolute;top:100%;left:0;right:0;max-height:260px;overflow-y:auto;background:#fff;border:1px solid var(--gray-300);border-radius:6px;z-index:100;box-shadow:0 4px 12px rgba(0,0,0,0.1);"></div>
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
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">报价日期</label>
                    <input type="date" name="quote_date" class="form-control" value="<?= $isCopy ? date('Y-m-d') : ($quote['quote_date']??date('Y-m-d')) ?>">
                </div>
            </div>
            <?php // 打印模板 / 乙方主体预设（2026-11-13）：随单保存，详情页打印与转合同后的附件都按它来 ?>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">打印模板（打印 / 导出PDF）</label>
                    <select name="print_tpl_id" class="form-control">
                        <option value="0">自动（默认报价模板）</option>
                        <?php foreach ($quoteTpls as $qt): ?>
                        <option value="<?= intval($qt['id']) ?>" <?= $curPrintTplId === intval($qt['id']) ? 'selected' : '' ?>><?= htmlspecialchars($qt['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small style="color:var(--gray-500);">报价单打印/PDF 的版式；转合同后附件沿用同一模板</small>
                </div>
                <div class="form-group">
                    <label class="form-label">乙方主体预设（报价单抬头）</label>
                    <select name="sign_preset_id" class="form-control">
                        <option value="0">自动（默认预设 / 系统设置）</option>
                        <?php foreach ($signPresets as $sp): ?>
                        <option value="<?= intval($sp['id']) ?>" <?= $curSignPresetId === intval($sp['id']) ? 'selected' : '' ?>><?= htmlspecialchars($sp['name']) ?><?= $sp['company_name'] !== '' ? '（' . htmlspecialchars($sp['company_name']) . '）' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small style="color:var(--gray-500);">报价单右上角<b>只显示公司名+地址</b>；合同签章用该预设的完整文本（<a href="sign_preset.php" target="_blank">管理预设</a>）</small>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label">场地情况</label>
                <textarea name="site_condition" rows="2" class="form-control" placeholder="该报价单对应的客户场地基本情况，自由填写（仅系统内显示，不打印给客户）"><?= htmlspecialchars($quote['site_condition'] ?? '') ?></textarea>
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
                    <div class="form-group" style="display:flex;align-items:center;height:38px;">
                        <label style="display:inline-flex;align-items:center;gap:6px;font-weight:400;margin:0;cursor:pointer;"
                               title="内部核算参考：勾选后明细显示「采购价 / 采购金额」列（自动带出商品档案采购价，只读），合计区显示采购合计与预计毛利。不打印、不导出 PDF，仅详情页导出 Excel 时可见">
                            <input type="checkbox" name="has_purchase" id="hasPurchase" value="1" <?= $isPurchase ? 'checked' : '' ?> onchange="togglePurchase()" style="width:auto;">
                            带采购
                        </label>
                    </div>
                    <button type="button" class="btn btn-primary btn-sm" onclick="openProductModal()"><i class="fa-solid fa-plus"></i> 添加商品</button>
                </div>
                <div class="table-container">
                    <table>
                        <?php // 押金列只在勾了「带出租」时出现（含打印），列数会变，
                              // 所以表头/数据行统一带 .col-deposit，由 JS 的 toggleRental() 一起显隐 ?>
                        <thead><tr><th style="width:78px">序号</th><th style="width:52px;">图片</th><th>商品名称</th><th style="width:130px">数量</th><th style="width:110px">单价(¥)</th><th class="col-taxprice" style="width:110px;<?= $includeTax ? '' : 'display:none;' ?>" title="含税单价 = 单价 × (1+税率)（价外）或 单价 ÷ (1−税率)（价内），由系统按本单税率换算，只读。勾选含税时显示，让「含税单价 × 数量」能对上金额">含税单价(¥)</th><?php // 录入的是【单位】押金。打印与详情页显示的是「数量 × 单位押金」的**总额**，
                              // 表头必须写清「单位」二字，否则录入的人也分不清填的是哪个数 ?>
                        <th class="col-deposit" style="width:100px;<?= $isRental ? '' : 'display:none;' ?>" title="单位押金。打印与详情页显示的是「数量 × 单位押金」的押金总额">单位押金(¥)</th><th class="col-purchase" style="width:100px;<?= $isPurchase ? '' : 'display:none;' ?>" title="商品档案采购价，自动带出、只读。仅内部核算参考，不打印">采购价(¥)</th><th class="col-purchase" style="width:100px;<?= $isPurchase ? '' : 'display:none;' ?>" title="数量 × 采购价。仅内部核算参考，不打印">采购金额(¥)</th><th style="width:120px">金额(¥)</th><th style="width:140px">备注</th><th style="width:130px">操作</th></tr></thead>
                        <tbody id="itemsBody">
                            <?php if ($items): foreach ($items as $idx => $item): ?>
                            <tr class="editable-row">
                                <td><input type="number" class="form-control sort-input" value="<?=$idx+1?>" min="1" onchange="sortByNumber(this)" style="text-align:center;" title="输入序号可直接调整排列"></td>
                                <td><?= quote_item_thumb($item['product_image'] ?? '') ?></td>
                                <td>
                                    <input type="hidden" name="product_id[]" value="<?=$item['product_id']?>">
                                    <?php
                                    // LEFT JOIN 后商品可能已被删除，这里做名称兜底，保证数量/单价仍完整保留
                                    $itemName = $item['product_name'] !== null && $item['product_name'] !== '' ? $item['product_name'] : ('商品已删除(ID:' . intval($item['product_id']) . ')');
                                    $itemMeta = trim(($item['sku'] ? '[' . $item['sku'] . '] ' : '') . ($item['spec'] ?? ''));
                                    ?>
                                    <span class="product-display"><?=htmlspecialchars($itemName)?><?= $itemMeta !== '' ? ' <small style="color:var(--gray-500)">'.htmlspecialchars($itemMeta).'</small>' : '' ?></span>
                                </td>
                                <td><div class="qty-stepper"><button type="button" class="stepper-btn" onclick="qtyDown(this)">−</button><input type="number" name="quantity[]" class="form-control qty-input" value="<?=$item['quantity']?>" min="1" step="1" onchange="calcRow(this)" style="text-align:center;" required><button type="button" class="stepper-btn" onclick="qtyUp(this)">+</button></div></td>
                                <td><input type="number" step="0.01" name="price[]" class="form-control number-input price-input" value="<?=$item['price']?>" onchange="calcRow(this)" required></td>
                                <?php // 含税单价（2026-11-11，方案 c）：只读展示列，不提交任何数据；勾含税才显示。
                                      // 输入框里的单价始终是【不含税】口径（存库与毛利都用它），含税价由系统算出来给人看 ?>
                                <td class="col-taxprice" style="<?= $includeTax ? '' : 'display:none;' ?>"><input type="text" class="form-control number-input tax-price-display" value="<?=number_format(calc_tax_row_amount(floatval($item['price']), 1, $curTaxRate, $curTaxMode), 2, '.', '')?>" readonly title="系统按本单税率换算的含税单价，只读"></td>
                                <td class="col-deposit" style="<?= $isRental ? '' : 'display:none;' ?>"><input type="number" step="0.01" min="0" name="deposit_price[]" class="form-control number-input deposit-input" value="<?=floatval($item['deposit_price'] ?? 0)?>" onchange="calcRow(this)" title="单位押金：不计入金额与合计"></td>
                                <?php // 采购价：商品档案定价快照，只读不可改（Q1）；编辑老单显示保存时的快照（Q7） ?>
                                <td class="col-purchase" style="<?= $isPurchase ? '' : 'display:none;' ?>"><input type="text" name="purchase_price[]" class="form-control number-input purchase-input" value="<?=floatval($item['purchase_price'] ?? 0)?>" readonly title="商品档案采购价，自动带出不可修改"></td>
                                <td class="col-purchase" style="<?= $isPurchase ? '' : 'display:none;' ?>"><input type="text" class="form-control number-input purchase-amount-display" value="<?=number_format(floatval($item['quantity']) * floatval($item['purchase_price'] ?? 0), 2, '.', '')?>" readonly></td>
                                <td><input type="text" class="form-control amount-display" value="<?=$item['amount']?>" readonly></td>
                                <td><input type="text" name="item_remark[]" class="form-control" value="<?=htmlspecialchars($item['remark']??'')?>" placeholder="行备注"></td>
                                <td style="white-space:nowrap;">
                                    <button type="button" class="btn btn-sm btn-outline move-up" onclick="moveRow(this,-1)" title="上移">↑</button>
                                    <button type="button" class="btn btn-sm btn-outline move-down" onclick="moveRow(this,1)" title="下移">↓</button>
                                    <button type="button" class="btn btn-sm btn-danger" onclick="this.closest('tr').remove();renumber();calcTotal();" title="删除">×</button>
                                </td>
                            </tr>
                            <?php endforeach; else: ?>
                            <tr id="emptyRow" class="editable-row" style="display:none;">
                                <td><input type="number" class="form-control sort-input" value="1" min="1" onchange="sortByNumber(this)" style="text-align:center;" title="输入序号可直接调整排列"></td>
                                <?php // #emptyRow 永远不显示（display:none），但列数必须和真实行一致，
                                      // 否则未来万一显示出来，整行内容会整体左移一列 ?>
                                <td></td>
                                <td><input type="hidden" name="product_id[]" value=""><span class="product-display"></span></td>
                                <td><div class="qty-stepper"><button type="button" class="stepper-btn" onclick="qtyDown(this)">−</button><input type="number" name="quantity[]" class="form-control qty-input" value="1" min="1" step="1" onchange="calcRow(this)" style="text-align:center;" required><button type="button" class="stepper-btn" onclick="qtyUp(this)">+</button></div></td>
                                <td><input type="number" step="0.01" name="price[]" class="form-control number-input price-input" value="0" onchange="calcRow(this)" required></td>
                                <td class="col-taxprice" style="display:none;"><input type="text" class="form-control number-input tax-price-display" value="0" readonly></td>
                                <?php // #emptyRow 永远不显示，但列数必须和真实行一致（含押金列），
                                      // 否则万一显示出来整行内容会左移一列 ?>
                                <td class="col-deposit" style="display:none;"><input type="number" step="0.01" min="0" name="deposit_price[]" class="form-control number-input deposit-input" value="0"></td>
                                <td class="col-purchase" style="display:none;"><input type="text" name="purchase_price[]" class="form-control number-input purchase-input" value="0" readonly></td>
                                <td class="col-purchase" style="display:none;"><input type="text" class="form-control number-input purchase-amount-display" value="0.00" readonly></td>
                                <td><input type="text" class="form-control amount-display" value="0" readonly></td>
                                <td><input type="text" name="item_remark[]" class="form-control" placeholder="行备注"></td>
                                <td style="white-space:nowrap;">
                                    <button type="button" class="btn btn-sm btn-outline move-up" onclick="moveRow(this,-1)" title="上移">↑</button>
                                    <button type="button" class="btn btn-sm btn-outline move-down" onclick="moveRow(this,1)" title="下移">↓</button>
                                    <button type="button" class="btn btn-sm btn-danger" onclick="this.closest('tr').remove();renumber();calcTotal();" title="删除">×</button>
                                </td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                        <?php // 合计区：标签列跨到「金额」列之前，后面固定跟
                              // 「金额 + 备注占位 + 操作占位」3 个 td。
                              // 列数会变（押金列显隐）：无押金时表头 8 列 → colspan=5，
                              // 有押金时 9 列 → colspan=6，由 JS 的 syncSumColspan() 统一改。
                              // ⚠️ 原先这里写死 colspan=6 但只跟 2 个 td（共 8 列），
                              //    表头也是 8 列，于是「合计金额」实际落在**备注列**下方 ——
                              //    多跨了「金额」列。这次按真实列数校正，金额回到金额列下面 ?>
                        <?php // 合计区顺序（2026-10-26 定稿，用户拍板）：
                              //   货款小计 → 押金合计 → 税额 → 价税合计 → 本单合计总金额
                              // 显隐规则：
                              //   本单合计总金额 → **始终显示**（它是给客户的应付总数，也是合同/打印口径）
                              //   货款小计 / 税额 / 价税合计 → 仅**含税**时显示（不含税时它们 = 本单合计，重复）
                              //   押金合计 → 仅**带出租**时显示
                              // 所以无税无押金的老单据只显示一行「本单合计总金额」，与改造前观感一致 ?>
                        <tfoot>
                            <tr id="rowGoods" style="<?= $includeTax ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $sumSpan ?>">货款小计：</td>
                                <td><span id="sumGoods">¥<?= format_money($initSum['goods']) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <?php // 押金要插在税额前面（用户指定的顺序）。它不计入「价税合计」，
                                  // 但计入「本单合计总金额」——退回时从预收池出，不冲减货款 ?>
                            <tr id="rowDeposit" style="<?= $isRental ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $sumSpan ?>">押金合计 <small style="color:var(--gray-500);font-weight:400;">（押金需退还）</small>：</td>
                                <td><span id="sumDeposit">¥<?= format_money($initSum['deposit']) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <tr id="rowPurchase" style="<?= $isPurchase ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $sumSpan ?>">采购合计 <small style="color:var(--gray-500);font-weight:400;">（内部参考）</small>：</td>
                                <td><span id="sumPurchase">¥<?= format_money($initSum['purchase'] ?? 0) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <tr id="rowTax" style="<?= $includeTax ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $sumSpan ?>">税额（<span id="taxRateText"><?= htmlspecialchars($curTaxRateText) ?></span>%<span id="taxModeText"><?= $includeTax ? ($curTaxMode === 2 ? '·价内' : '·价外') : '' ?></span>）：</td>
                                <td><span id="sumTax">¥<?= format_money($initSum['tax']) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <?php // 价税合计（商品）：不含费用、未扣优惠。fees/discount 都为 0 时它就是应收总计 ?>
                            <tr id="rowTotal" style="<?= ($includeTax || $initSum['fees'] > 0 || $initSum['discount'] > 0) ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $sumSpan ?>">价税合计（商品）：</td>
                                <td><span id="sumSubtotal">¥<?= format_money($initSum['subtotal']) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <?php // 费用合计：运费/安装费等，含税直接加总，不再乘税率；没有费用时整行隐藏 ?>
                            <tr id="rowFees" style="<?= $initSum['fees'] > 0 ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $sumSpan ?>">费用合计<span id="feeTaxHint"><?= $curFeeTax ? '（含税）' : '' ?></span>：</td>
                                <td><span id="sumFees">¥<?= format_money($initSum['fees']) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <?php // 整单优惠：只减商品部分，没有优惠时整行隐藏（详情页与打印同理） ?>
                            <tr id="rowDiscount" style="<?= $initSum['discount'] > 0 ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $sumSpan ?>">整单优惠：</td>
                                <td><span id="sumDiscount" style="color:var(--danger)">−¥<?= format_money($initSum['discount']) ?></span></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <?php // 本单合计总金额 = 应收总计（商品价税合计 + 费用 − 优惠）+ 押金（对客口径） ?>
                            <tr>
                                <td class="sumLabel text-right" colspan="<?= $sumSpan ?>"><strong>本单合计总金额：</strong></td>
                                <td><strong id="grandAmount" style="color:var(--danger)">¥<?= format_money($initSum['grand']) ?></strong></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <?php // 预计毛利（2026-11-09 定稿，2026-12-01 口径B升级）= 不含税货款 − 整单优惠 − 采购合计 + 费用差价（费用收入−费用成本）。
                                  // ⚠️ 销项税不是收入，必须从货款里剔掉（= 价税合计 − 税额）；押金不是收入不计。
                                  // 敏感信息：仅单据归属人和管理员可见（Q3）；不打印、不导出 PDF，Excel 导出同口径 ?>
                            <?php if ($canSeeProfit): ?>
                            <tr id="rowProfit" style="<?= $isPurchase ? '' : 'display:none;' ?>">
                                <td class="sumLabel text-right" colspan="<?= $sumSpan ?>"><strong>预计毛利 <small style="color:var(--gray-500);font-weight:400;">（货款−优惠−采购+费用差价）</small>：</strong></td>
                                <td><strong id="profitAmount" style="color:var(--success)">¥<span id="sumProfit"><?= format_money($initSum['goods'] - $initSum['discount'] - ($initSum['purchase'] ?? 0) + ($initSum['fees_net'] ?? 0)) ?></span></strong></td>
                                <td></td>
                                <td></td>
                            </tr>
                            <?php endif; ?>
                        </tfoot>
                    </table>
                </div>
                <?php if (!$items): ?>
                <div class="empty-state" id="emptyHint" style="padding:24px;"><i class="fa-solid fa-cart-plus"></i><p>点击"添加商品"选择商品</p></div>
                <?php endif; ?>
            </div>

            <!-- 含税设置：勾选后行金额按税额算法自动核算，不用逐行手改单价。押金不参与计税 -->
            <div class="form-row mt-2" style="align-items:flex-end;">
                <div class="form-group" style="display:flex;align-items:center;height:38px;">
                    <label style="display:inline-flex;align-items:center;gap:6px;font-weight:400;margin:0;cursor:pointer;"
                           title="勾选后，明细金额按税额算法自动核算">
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
                <?php // 税额算法（2026-11-10）：价外=法定发票口径；价内="含 X 个点"，税额按含税价计。
                      // 跟随单据保存（tax_mode），转订单/合同转订单都继承它，全链金额一致。
                      // 未勾含税时 disabled 不提交（后端强制 1，两算法在税率为 0 时等价） ?>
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
                <?php // 费用计税（2026-11-10 方案 A，Q1~Q4 定稿）：勾上后费用行填【不含税价】，
                      // 按本单税率+算法算成含税，费用税额并入税额行（合并一行显示）；
                      // 不勾 = 现行口径（费用是含税原值直加，老单据全在此口径，金额永不变化）。
                      // 打印/Excel 的费用行会显示含税金额（与费用合计一致） ?>
                <div class="form-group" id="feeTaxGroup" style="<?= $includeTax ? '' : 'opacity:.5;' ?>">
                    <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:400;margin:0;cursor:pointer;height:38px;"
                           title="勾选后费用行填不含税价，系统按税率算含税并把费用税额并入税额；不勾则费用填多少算多少（老单据口径）">
                        <input type="checkbox" name="fee_tax" id="feeTax" value="1" <?= $curFeeTax ? 'checked' : '' ?> <?= $includeTax ? '' : 'disabled' ?> onchange="onFeeTaxChange()" style="width:auto;">
                        费用也计税
                    </label>
                </div>
                <div class="form-group" style="flex:1;min-width:220px;">
                    <small style="color:var(--gray-500);display:block;padding-bottom:9px;">
                        价外：含税 = 不含税 ×（1+税率）；价内：含税 = 不含税 ÷（1−税率）。<strong>押金不计税、也不计入合计金额</strong>（押金需退还，不属于收入）
                    </small>
                </div>
            </div>

            <?php // 费用明细（2026-11-04）：独立表 doc_fees，不进商品明细，所以不影响库存/出库/商品排行 ?>
            <?= doc_fees_form_html($curFees, $feeItemNames) ?>

            <?php // 整单优惠：只减商品部分，不能超过「商品价税合计」；金额 0 时打印/详情页不显示这一行 ?>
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
                           value="<?= htmlspecialchars($curDiscountReason, ENT_QUOTES, 'UTF-8') ?>" placeholder="选填，会打印在「整单优惠」后面">
                </div>
                <div class="form-group" style="max-width:260px;">
                    <label class="form-label">费用打印方式</label>
                    <select name="fee_print_mode" class="form-control">
                        <option value="1" <?= $curFeePrintMode ? 'selected' : '' ?>>逐项列出（运费 / 安装费…）</option>
                        <option value="0" <?= $curFeePrintMode ? '' : 'selected' ?>>只显示「其他费用」合计一行</option>
                    </select>
                </div>
            </div>

            <div class="form-group mt-2">
                <label class="form-label">总备注</label>
                <textarea name="remark" class="form-control" rows="2" placeholder="整单备注信息"><?= htmlspecialchars($quote['remark']??'') ?></textarea>
            </div>
        </div>
        <div class="modal-footer" style="border-top:1px solid var(--gray-200);padding:16px 20px;">
            <a href="quote.php" class="btn btn-outline">取消</a>
            <button type="submit" class="btn btn-primary">保存报价单</button>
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
                      // 选项后面带该分类的在售商品数，换季时一眼看出新季节有没有维护商品 ?>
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
.qty-stepper { display:flex; align-items:center; gap:0; border:1px solid var(--gray-300); border-radius:6px; overflow:hidden; width:100%; }
.qty-stepper .stepper-btn { width:32px; height:32px; border:none; background:var(--gray-50); color:var(--gray-700); font-size:16px; cursor:pointer; display:flex; align-items:center; justify-content:center; transition:background 0.15s; flex-shrink:0; }
.qty-stepper .stepper-btn:hover { background:var(--gray-200); }
.qty-stepper .qty-input { border:none !important; border-radius:0 !important; width:100%; min-width:40px; height:32px; padding:0 4px; font-size:13px; -moz-appearance:textfield; }
.qty-stepper .qty-input::-webkit-inner-spin-button, .qty-stepper .qty-input::-webkit-outer-spin-button { -webkit-appearance:none; margin:0; }
.search-dropdown-item:hover { background:var(--primary-light); }
.search-dropdown-item.active { background:var(--primary-light); }
/* 序号列：隐藏 number 的上下微调箭头并收窄内距，否则列宽里数字会被箭头和内距挤没了。
   微调箭头在这里也用不上（改序号靠直接输入或 ↑↓ 按钮）。写法同上方 .qty-input */
.sort-input { padding-left:8px; padding-right:8px; -moz-appearance:textfield; }
.sort-input::-webkit-inner-spin-button, .sort-input::-webkit-outer-spin-button { -webkit-appearance:none; margin:0; }
</style>

<?php // 金额计算公共实现（口径与后端 calc_doc_amounts() 一致，销售订单表单也用这一份）。
      // 必须在本页脚本之前加载，否则下面的 docCollectRows / docCalcAmounts 会未定义。
      // ?v=filemtime 防浏览器缓存（与 footer.php 的 main.js 同口径）——不带版本号时，
      // 改了 doc-amount.js 浏览器仍用旧缓存，会出现「行数据正常但采购合计/毛利是 0」 ?>
<?php $docAmountJs = __DIR__ . '/../../assets/js/doc-amount.js'; ?>
<?php $docFeesJs   = __DIR__ . '/../../assets/js/doc-fees.js'; ?>
<script src="../../assets/js/doc-amount.js?v=<?= file_exists($docAmountJs) ? filemtime($docAmountJs) : time() ?>"></script>
<?php // 费用明细行的增删与合计：三张单据表单共用同一份 ?>
<script src="../../assets/js/doc-fees.js?v=<?= file_exists($docFeesJs) ? filemtime($docFeesJs) : time() ?>"></script>

<script>
var allCustomers = <?= json_encode($customers, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
var allCustomerPhones = <?= json_encode($customerPhones, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;

/**
 * 客户下拉渲染：每行显示「客户名称 + 电话」。
 * 同名客户很多，只看名称分不清是谁；同时支持按电话反查。
 */
function customerRowHtml(id, name) {
    var phone = allCustomerPhones[id] || '';
    var html = '<div class="search-dropdown-item" data-id="'+id+'" data-name="'+escapeHtml(name)+'" onclick="selectCustomer(this)" style="padding:8px 12px;cursor:pointer;font-size:13px;border-bottom:1px solid var(--gray-100);transition:background 0.15s;">';
    html += '<div>'+escapeHtml(name)+'</div>';
    if (phone) {
        html += '<div style="font-size:12px;color:var(--gray-500);margin-top:2px;"><i class="fa-solid fa-phone" style="margin-right:4px;"></i>'+escapeHtml(phone)+'</div>';
    }
    return html + '</div>';
}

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
        html += customerRowHtml(id, name);
    }
    if (count === 0) html = '<div style="padding:12px;text-align:center;color:var(--gray-400);font-size:13px;">未找到匹配的客户</div>';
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
    if (current) { for (var i = 0; i < items.length; i++) { if (items[i] === current) { idx = i; break; } } }
    if (e.key === 'ArrowDown') {
        e.preventDefault(); idx = (idx + 1) % items.length;
        items.forEach(function(it){ it.classList.remove('active'); it.style.background=''; });
        items[idx].classList.add('active'); items[idx].style.background = 'var(--primary-light)'; items[idx].scrollIntoView({block:'nearest'});
    } else if (e.key === 'ArrowUp') {
        e.preventDefault(); idx = idx <= 0 ? items.length - 1 : idx - 1;
        items.forEach(function(it){ it.classList.remove('active'); it.style.background=''; });
        items[idx].classList.add('active'); items[idx].style.background = 'var(--primary-light)'; items[idx].scrollIntoView({block:'nearest'});
    } else if (e.key === 'Enter') { e.preventDefault(); if (current) current.click(); }
    else if (e.key === 'Escape') { dropdown.style.display = 'none'; }
}

document.addEventListener('click', function(e) {
    var input = document.getElementById('customerSearch');
    var dropdown = document.getElementById('customerDropdown');
    if (input && dropdown && !input.contains(e.target) && !dropdown.contains(e.target)) dropdown.style.display = 'none';
});

var allProducts = <?= json_encode($productsJson, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;

// 已勾选商品的数量：{商品ID: 数量}
// filterProducts() 每次输入关键词都会重建整个 tbody，若不在这里留存，
// 用户换一个搜索词再切回来，之前勾选的行和填好的数量就被清空了。
var pickedQty = {};

// ===== 商品分类筛选 =====
// 记住上次选的分类：开单往往连着开同一季的单，每次重新选一遍很烦。
// 空串 = 全部分类。
var PICKER_CAT_COOKIE = 'sales_quote_product_cat';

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
    var tr = input.closest('tr'), cb = tr.querySelector('.product-check');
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
    document.getElementById('selectAll').checked = false;
    var rows = '';
    allProducts.forEach(function(p) {
        // 分类与关键词取交集：先按分类筛掉，再在剩下的里面搜关键词
        if (cat !== '' && String(p.category_id || 0) !== cat) return;
        var text = (p.sku + ' ' + p.name + ' ' + (p.spec||'') + ' ' + (p.unit_name||'')).toLowerCase();
        if (q && text.indexOf(q) === -1) return;
        var spec = p.spec || '-';
        var picked = pickedQty.hasOwnProperty(p.id);
        var qty = picked ? pickedQty[p.id] : 1;
        rows += '<tr'+(picked?' class="selected"':'')+' data-id="'+p.id+'" data-price="'+p.sale_price+'" data-name="'+escapeHtml(p.name)+'" data-sku="'+escapeHtml(p.sku)+'" data-spec="'+escapeHtml(spec)+'" data-unit="'+(p.unit_name||'')+'" onclick="toggleProductRow(this)">'
            + '<td><input type="checkbox" class="product-check"'+(picked?' checked':'')+' onclick="event.stopPropagation();syncRowCheck(this);"></td>'
            + '<td>'+productThumbHtml(p.image_url, 40)+'</td>'
            + '<td>'+escapeHtml(p.sku)+'</td><td><strong>'+escapeHtml(p.name)+'</strong></td>'
            + '<td>'+escapeHtml(spec)+'</td><td>'+(p.unit_name||'-')+'</td><td>¥'+p.sale_price.toFixed(2)+'</td>'
            + '<td><input type="number" class="form-control sel-qty" value="'+qty+'" min="1" step="1" style="width:80px;text-align:center;"'
            + ' onclick="event.stopPropagation()" oninput="pickQty(this,'+p.id+')" title="输入本次数量，自动勾选"></td></tr>';
    });
    tbody.innerHTML = rows || '';
    noResult.style.display = rows ? 'none' : '';
    // 切分类/改关键词后要重算已选计数：有勾选的行可能已经不在结果里了
    updatePickedCount();
}

function escapeHtml(str) { var div = document.createElement('div'); div.textContent = str; return div.innerHTML; }

// 商品缩略图：无图时返回灰色占位方块，避免该列塌缩导致每次搜索都抖动。
// 返回的 HTML 已自行转义，不要再对它二次 escapeHtml。
// 点击图片调用 previewImage() 放大 —— 该函数由 assets/js/print-image.js 提供，
// includes/footer.php 已全局引入，本页 :486 处 require 了 footer.php，可直接用。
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

function toggleProductRow(tr) { var cb = tr.querySelector('.product-check'); cb.checked = !cb.checked; tr.classList.toggle('selected', cb.checked); syncPick(tr, cb.checked); updateSelectAll(); }
function syncRowCheck(cb) { var tr = cb.closest('tr'); tr.classList.toggle('selected', cb.checked); syncPick(tr, cb.checked); updateSelectAll(); }
function toggleSelectAll(cb) { document.querySelectorAll('#productList .product-check').forEach(function(c){c.checked=cb.checked;}); document.querySelectorAll('#productList tr').forEach(function(r){r.classList.toggle('selected',cb.checked);syncPick(r,cb.checked);}); updateSelectAll(); }
function updateSelectAll() { var checks = document.querySelectorAll('#productList .product-check'); document.getElementById('selectAll').checked = checks.length > 0 && Array.from(checks).every(function(c){return c.checked;}); updatePickedCount(); }
// 每次打开弹窗都清空已选数量：本次选择是新一轮操作，不应残留上一次的数据
// 注意顺序：先清空搜索框再渲染列表。原来反着来（先 filterProducts 再清空），
// 结果是列表按上一次的关键词过滤了，输入框却显示为空，看着像"商品少了一半"。
// 分类下拉则保持上次的选择不动——那是特意记住的，不清。
function openProductModal() { pickedQty = {}; openModal('productModal'); document.getElementById('productSearch').value = ''; filterProducts(); setTimeout(function(){document.getElementById('productSearch').focus();},150); }

// 按 id 在 allProducts 里找商品。确认添加以 pickedQty 为准（见下方 addSelectedProducts），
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

function addSelectedProducts() {
    // 以 pickedQty（{商品ID:数量}）为准，而不是只取当前列表里看得见的勾选行。
    // 在「冬季」勾了 3 个、切到「夏季」再勾 2 个，点确认时 5 个要一起加进来；
    // 只看 DOM 的话，切过分类就会静默漏掉之前勾的商品。
    var ids = Object.keys(pickedQty);
    if (ids.length === 0) { alert('请至少选择一个商品'); return; }
    var tbody = document.getElementById('itemsBody');
    var emptyHint = document.getElementById('emptyHint');
    if (emptyHint) emptyHint.style.display = 'none';
    var existingIds = {};
    tbody.querySelectorAll('input[name="product_id[]"]').forEach(function(inp){ if(inp.value)existingIds[inp.value]=true; });
    ids.forEach(function(pid){
        if (existingIds[pid]) return;
        var p = findProductById(pid);
        if (!p) return;   // 理论上不会发生：allProducts 与弹窗列表同源
        existingIds[pid] = true;
        var name = escapeHtml(p.name), sku = escapeHtml(p.sku), spec = escapeHtml(p.spec || '-');
        var price = parseFloat(p.sale_price) || 0;
        // 取勾选时记下的数量（默认 1）；非法值兜底为 1
        var qty = parseFloat(pickedQty[pid]);
        if (!isFinite(qty) || qty <= 0) qty = 1;
        // 小计不能再用原来的 value="'+price+'"（那是写死的「单价×1」）。
        // calcTotal() 是累加 .amount-display 的值，不填对这里，行小计和总合计都会显示成单价×1。
        // 后端保存时会用 数量×单价 重新计算，不受影响，但用户保存前看到的金额必须是正确的。
        // 行金额要含税（口径与后端 calc_doc_amounts() 一致）；押金单独统计，不算进这里
        var amount = docRowAmount(qty, price, getTaxRate(), getTaxMode()).toFixed(2);
        // 押金列跟随「带出租」勾选显隐，新增的行也要跟着当前勾选状态，
        // 否则先勾「带出租」再添加商品，新行的押金列是藏着的
        var depCell = '<td class="col-deposit"' + (isRentalOn() ? '' : ' style="display:none;"') + '>'
            + '<input type="number" step="0.01" min="0" name="deposit_price[]" class="form-control number-input deposit-input" value="0" onchange="calcRow(this)" title="单位押金：不计入金额与合计"></td>';
        // 采购价：商品档案定价，自动带出只读（Q1）；跟随「带采购」勾选显隐
        var purPrice = parseFloat(p.purchase_price) || 0;
        var purCells = '<td class="col-purchase"' + (isPurchaseOn() ? '' : ' style="display:none;"') + '>'
            + '<input type="text" name="purchase_price[]" class="form-control number-input purchase-input" value="' + purPrice.toFixed(2) + '" readonly title="商品档案采购价，自动带出不可修改"></td>'
            + '<td class="col-purchase"' + (isPurchaseOn() ? '' : ' style="display:none;"') + '>'
            + '<input type="text" class="form-control number-input purchase-amount-display" value="' + (purPrice * qty).toFixed(2) + '" readonly></td>';
        var rowHtml = '<tr class="editable-row">'
            + '<td><input type="number" class="form-control sort-input" value="1" min="1" onchange="sortByNumber(this)" style="text-align:center;" title="输入序号可直接调整排列"></td>'
            // 商品缩略图：复用「添加商品」弹窗的 productThumbHtml()，尺寸/占位/点击放大三处完全一致
            + '<td>'+productThumbHtml(p.image_url, 40)+'</td>'
            + '<td><input type="hidden" name="product_id[]" value="'+pid+'"><span class="product-display">'+name+' <small style="color:var(--gray-500)">['+sku+'] '+spec+'</small></span></td>'
            + '<td><div class="qty-stepper"><button type="button" class="stepper-btn" onclick="qtyDown(this)">−</button><input type="number" name="quantity[]" class="form-control qty-input" value="'+qty+'" min="1" step="1" onchange="calcRow(this)" style="text-align:center;" required><button type="button" class="stepper-btn" onclick="qtyUp(this)">+</button></div></td>'
            + '<td><input type="number" step="0.01" name="price[]" class="form-control number-input price-input" value="'+price+'" onchange="calcRow(this)" required></td>'
            // 含税单价列（2026-11-11 方案 c）：随当前含税勾选状态显隐，值由 calcRow 统一算（行拼完就调）
            + '<td class="col-taxprice" style="'+(getTaxRate()>0?'':'display:none;')+'"><input type="text" class="form-control number-input tax-price-display" value="0" readonly></td>'
            + depCell
            + purCells
            + '<td><input type="text" class="form-control amount-display" value="'+amount+'" readonly></td>'
            + '<td><input type="text" name="item_remark[]" class="form-control" placeholder="行备注"></td>'
            + '<td style="white-space:nowrap;">'
            + '<button type="button" class="btn btn-sm btn-outline move-up" onclick="moveRow(this,-1)" title="上移">↑</button>'
            + '<button type="button" class="btn btn-sm btn-outline move-down" onclick="moveRow(this,1)" title="下移">↓</button>'
            + '<button type="button" class="btn btn-sm btn-danger" onclick="this.closest(\'tr\').remove();renumber();calcTotal();" title="删除">×</button>'
            + '</td></tr>';
        tbody.insertAdjacentHTML('beforeend', rowHtml);
    });
    closeModal('productModal'); recalcAllRows(); calcTotal(); renumber();
}
// ===== 金额计算 =====
// 口径与后端 calc_doc_amounts() 严格一致：行金额 = 数量×单价×(1+税率)，
// 押金单独统计、**不计入**合计。公共实现在 assets/js/doc-amount.js（销售订单表单共用一份），
// 这里只负责把结果渲染到界面上，别在本页另写一套公式。
function isRentalOn() {
    var cb = document.getElementById('hasRental');
    return !!(cb && cb.checked);
}
// 「带采购」勾选状态（采购列显隐用）
function isPurchaseOn() {
    var cb = document.getElementById('hasPurchase');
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
    // 含税单价（2026-11-11 方案 c）：数量取 1 = 纯单价换算，与行金额同一套公式（docRowAmount）。
    // 它只是给人看的参考值；金额列仍是权威（四舍五入顺序不同极少数情况差 1 分，以金额为准）
    var tp = row.querySelector('.tax-price-display');
    if (tp) tp.value = docRowAmount(price, 1, getTaxRate(), getTaxMode()).toFixed(2);
    // 采购金额 = 数量 × 采购价（不含税：采购价是进货口径）
    var pu = row.querySelector('.purchase-input');
    var pa = row.querySelector('.purchase-amount-display');
    if (pu && pa) pa.value = ((parseFloat(pu.value)||0) * qty).toFixed(2);
    calcTotal();
}
function qtyDown(btn){var inp=btn.parentElement.querySelector('.qty-input'),v=parseInt(inp.value)||1;if(v>1){inp.value=v-1;calcRow(inp);}}
function qtyUp(btn){var inp=btn.parentElement.querySelector('.qty-input'),v=parseInt(inp.value)||0;inp.value=v+1;calcRow(inp);}
function calcTotal(){
    // 费用/优惠由 assets/js/doc-fees.js 提供（费用行是独立表 doc_fees，不进商品明细）
    var s = docCalcAmounts(docCollectRows(), getTaxRate(), docFeeSum(), docDiscountValue(), getTaxMode(), getFeeTax(), docFeeCostSum());
    var set = function(id, txt){ var el = document.getElementById(id); if (el) el.textContent = txt; };
    set('sumGoods',    '¥' + docMoney(s.goods));
    set('sumDeposit',  '¥' + docMoney(s.deposit)); // 押金合计，单独列示
    set('sumPurchase', '¥' + docMoney(s.purchase));// 采购合计（内部参考，不进 total/grand）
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

    // 预计毛利（2026-11-09 定稿，2026-12-01 口径B升级）= 不含税货款 − 优惠 − 采购合计 + 费用差价；
    // 销项税不是收入，必须剔掉（s.goods = 价税合计 − 税额，与后端 calc_doc_amounts 同源）；
    // 费用差价 = 费用收入 − 实际成本（s.fees_net），运费收 2000 花 1600 就贡献 +400；为负显示红色
    var profitEl = document.getElementById('sumProfit');
    if (profitEl) {
        var profit = docRound2(s.goods - s.discount - s.purchase + (s.fees_net || 0));
        profitEl.textContent = docMoney(profit);
        var pa = document.getElementById('profitAmount');
        if (pa) pa.style.color = profit < 0 ? 'var(--danger)' : 'var(--success)';
    }

    // 没有费用/优惠时对应行整行隐藏，避免页面上多出 0.00 的行（打印同理）
    var show = function(id, on){ var el = document.getElementById(id); if (el) el.style.display = on ? '' : 'none'; };
    show('rowFees', s.fees > 0);
    show('rowDiscount', s.discount > 0);
    // 价税合计（商品）在含税、或有费用、或有优惠时才需要显示
    show('rowTotal', getTaxRate() > 0 || s.fees > 0 || s.discount > 0);
}
// 供 doc-fees.js 调用：费用行/优惠输入变化后重算合计
window.docRecalc = calcTotal;

// ===== 带出租 / 含税 两个开关 =====
// 含税是否勾选（2026-11-11 方案 c）：含税单价列与合计区 colspan 都跟着它走
function isTaxOn() {
    var cb = document.getElementById('includeTax');
    return !!(cb && cb.checked);
}
function syncSumColspan() {
    // 押金列、采购列、含税单价列（2026-11-11 方案 c）都随勾选显隐，合计行的 colspan 必须跟着变，
    // 否则「合计」会错位到备注列下面
    var span = 5 + (isRentalOn() ? 1 : 0) + (isPurchaseOn() ? 2 : 0) + (isTaxOn() ? 1 : 0);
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
// 「带采购」勾选框联动（对照 toggleRental）：显隐采购两列 + 采购合计行 + 预计毛利行。
// 取消勾选时不清采购价：它是商品档案定价快照（只读），清了下次勾选还得重新带出；
// 后端也保留 POST 里的值（2026-11-09 改：取消勾选保存不再清零，重开单据快照还在）
function togglePurchase() {
    var on = isPurchaseOn();
    document.querySelectorAll('.col-purchase').forEach(function(el){ el.style.display = on ? '' : 'none'; });
    var rp = document.getElementById('rowPurchase');
    if (rp) rp.style.display = on ? '' : 'none';
    var rf = document.getElementById('rowProfit');
    if (rf) rf.style.display = on ? '' : 'none';
    syncSumColspan();
    calcTotal();
}
function toggleTax() {
    var on = document.getElementById('includeTax').checked;
    var inp = document.getElementById('taxRate');
    inp.disabled = !on;          // 未勾选时输入框禁用 → 不提交，后端再兜底判一次 include_tax
    if (!on) inp.value = 0;
    var g = document.getElementById('taxRateGroup');
    if (g) g.style.opacity = on ? '' : '.5';
    // 税额算法单选（2026-11-10）跟随含税开关：未勾含税时 disabled 不提交（后端强制价外，税率为 0 时两算法等价）
    var mg = document.getElementById('taxModeGroup');
    if (mg) mg.style.opacity = on ? '' : '.5';
    document.querySelectorAll('input[name="tax_mode"]').forEach(function(r){ r.disabled = !on; });
    // 费用计税（2026-11-10）跟随含税开关：未含税时费用计税没有意义（税率为 0，乘不乘一样），禁用并取消勾选
    var ft = document.getElementById('feeTax');
    if (ft) { ft.disabled = !on; if (!on) ft.checked = false; }
    var fg = document.getElementById('feeTaxGroup');
    if (fg) fg.style.opacity = on ? '' : '.5';
    // 含税单价列（2026-11-11 方案 c）：勾含税才显示，让「含税单价 × 数量」对得上金额；
    // 列显隐影响合计区 colspan，须同步。值由 recalcAllRows() → calcRow() 统一重算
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

// ===== 明细行排序（↑↓ 按钮 / 序号输入框）=====
// 注意：#emptyRow 是 display:none 的占位行，也带 editable-row，必须排除，
// 否则新增场景下它会被算进行数，序号从 2 开始、↑↓ 禁用状态也会错。
function getItemRows(){
    return Array.prototype.filter.call(
        document.querySelectorAll('#itemsBody tr.editable-row'),
        function(r){ return r.id !== 'emptyRow' && r.style.display !== 'none'; }
    );
}
// 重排序号，并刷新 ↑↓ 可用态（首行禁用↑，末行禁用↓）
function renumber(){
    var rows = getItemRows();
    rows.forEach(function(row, i){
        var s = row.querySelector('.sort-input'); if (s) s.value = i + 1;
        var u = row.querySelector('.move-up');    if (u) u.disabled = (i === 0);
        var d = row.querySelector('.move-down');  if (d) d.disabled = (i === rows.length - 1);
    });
}
// 上移/下移   dir: -1 上移 / 1 下移
function moveRow(btn, dir){
    var row = btn.closest('tr');
    var sib = dir < 0 ? row.previousElementSibling : row.nextElementSibling;
    if (!sib || sib.id === 'emptyRow' || sib.style.display === 'none' || !sib.classList.contains('editable-row')) return;
    if (dir < 0) { row.parentNode.insertBefore(row, sib); }
    else         { row.parentNode.insertBefore(sib, row); }
    renumber();
}
// 在序号框里直接输入目标序号跳位；越界值自动收敛到首/末行
function sortByNumber(input){
    var rows = getItemRows(), row = input.closest('tr'), from = rows.indexOf(row);
    if (from < 0) return;
    var n = parseInt(input.value, 10);
    if (isNaN(n) || n < 1) n = 1;
    if (n > rows.length) n = rows.length;
    if (n === from + 1) { renumber(); return; }   // 位置没变，只校正显示
    if (n - 1 < from) { row.parentNode.insertBefore(row, rows[n - 1]); }
    else              { row.parentNode.insertBefore(row, rows[n - 1].nextSibling); }
    renumber();
}

// ===== AJAX 保存：成功后整页跳转回列表，失败在表单内提示，不再出现空白页 =====
function bindQuoteForm(){
    var form = document.getElementById('quoteForm');
    if (!form || form.__bound) return;
    form.__bound = true;
    form.addEventListener('submit', function(e){
        e.preventDefault();
        if (!document.getElementById('customerId').value) { alert('请选择客户'); return false; }
        if (!document.querySelectorAll('#itemsBody input[name="product_id[]"]').length) { alert('请至少添加一个商品'); return false; }

        var btn = form.querySelector('button[type="submit"]');
        submitQuoteForm(form, btn, 0);
        return false;
    });
}
// 把服务端下发的新令牌写回页面所有隐藏域（不依赖 main.js，兼容旧缓存脚本）
function setQuoteCsrf(token){
    if (!token) return;
    if (window.refreshCsrfToken) { window.refreshCsrfToken(token); return; }
    document.querySelectorAll('input[name="_csrf_token"]').forEach(function(inp){ inp.value = token; });
}
// retried：令牌失效后自动重试的标记，最多重试一次，避免死循环
function submitQuoteForm(form, btn, retried){
    var oldText = btn ? btn.innerHTML : '';
    if (btn) { btn.disabled = true; btn.innerHTML = '保存中…'; }

    var fd = new FormData(form);
    fd.append('_ajax', '1');
    fetch(form.getAttribute('action') || 'quote_form.php', {
        method: 'POST',
        // 必须显式声明表单编码：body 用字符串时浏览器不会自动补 Content-Type，
        // 否则 PHP 按 text/plain 处理，$_POST 为空，令牌也就“提交长度=0”
        headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest'},
        credentials: 'same-origin',
        body: new URLSearchParams(fd).toString()
    }).then(function(r){ return r.json(); })
      .then(function(res){
          // 令牌过期：用服务端下发的新令牌写回隐藏域并自动重试一次，避免丢失已填内容
          if (res && res.csrf_expired && !retried) {
              setQuoteCsrf(res.csrf_token);
              submitQuoteForm(form, btn, 1);
              return;
          }
          if (res.ok) {
              if (window.showToast) window.showToast(res.msg, 'success');
              window.location.href = res.redirect || 'quote.php';
          } else {
              var msg = res.msg || res.message || '保存失败';
              if (res && res.csrf_expired) {
                  msg += '（已用新令牌自动重试一次仍失败，请刷新页面后重试）';
                  if (res.csrf_debug) console.warn('CSRF 诊断：', res.csrf_debug);
              }
              showQuoteMsg(msg);
              if (btn) { btn.disabled = false; btn.innerHTML = oldText; }
          }
      })
      .catch(function(err){
          showQuoteMsg('请求失败：' + err.message);
          if (btn) { btn.disabled = false; btn.innerHTML = oldText; }
      });
}
function showQuoteMsg(msg){
    var box = document.getElementById('quoteFormMsg');
    if (box) box.innerHTML = '<div class="alert alert-danger">' + String(msg).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;') + '</div>';
    else alert(msg);
    window.scrollTo(0, 0);
}
// 页面加载后按明细行重算合计，保证显示的金额与实际明细一致（复制场景下以明细为准）。
// syncSumColspan() 兜底：浏览器可能恢复刷新前的勾选状态（Firefox 会保留），
// 这时 PHP 输出的 colspan 与实际列数不符，合计行会整体错位
syncSumColspan();
calcTotal();
renumber();
bindQuoteForm();
window.rebindPageForms = bindQuoteForm;
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
