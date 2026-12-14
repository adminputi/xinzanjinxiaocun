<?php
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
ini_set('display_errors', '0');
if (!ob_get_level()) { ob_start(); }

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/migration.php';
require_permission('sales_contract');
$pdo = getDB();
run_migrations();

$id = intval($_GET['id'] ?? $_POST['id'] ?? 0);
$st = $pdo->prepare("SELECT ct.*, c.owner_id AS customer_owner_id FROM sales_contracts ct LEFT JOIN customers c ON c.id=ct.customer_id WHERE ct.id=?");
$st->execute([$id]);
$contract = $st->fetch();
if (!$contract) { flash_set('合同不存在', 'danger'); redirect('contract.php'); }
// 单条归属校验（2026-11-25 与列表同口径）：此前详情页完全无校验，知道 id 就能看任何合同
if (!sales_doc_owner_ok(intval($contract['user_id'] ?? 0), intval($contract['customer_owner_id'] ?? 0))) {
    flash_set('无权查看此合同', 'danger');
    redirect('contract.php');
}

// 来源报价单与其明细（合同明细即报价明细，打印时作为附件）
$st = $pdo->prepare("SELECT q.*, c.name as customer_name, c.type as customer_type, c.company as customer_company, c.phone as customer_phone, c.address as customer_address, c.contact as customer_contact
    FROM sales_quotes q LEFT JOIN customers c ON q.customer_id=c.id WHERE q.id=?");
$st->execute([$contract['quote_id']]);
$quote = $st->fetch();

// 导出 PDF 的默认文件名（2026-11-14 v3）：命名规则收口到公共函数 doc_pdf_filename()，
// 与报价单导出同一套规则，改规则只动一处
$pdfFileName = doc_pdf_filename('合同', $quote['customer_name'] ?? '', $quote['customer_type'] ?? '', $quote['customer_company'] ?? '', $contract['contract_no']);

// 详情页「编辑」按钮（2026-11-14）：口径与 contract.php 列表完全一致——
// 没出库（经有效订单出库发货）且状态在 draft/confirmed/executing 才放编辑
$contractEditable = in_array($contract['status'], ['draft', 'confirmed', 'executing'], true);
if ($contractEditable) {
    $stDel = $pdo->prepare("SELECT COUNT(*) FROM sales_outstocks o
        JOIN sales_orders so ON so.id = o.order_id
        WHERE so.contract_id = ? AND so.status<>'cancelled' AND o.status='confirmed'");
    $stDel->execute([intval($contract['id'])]);
    if (intval($stDel->fetchColumn()) > 0) { $contractEditable = false; }
}

$st = $pdo->prepare("SELECT i.*, p.name as product_name, p.sku, p.spec, p.image as product_image, p.description as product_description, u.name as unit_name
    FROM sales_quote_items i
    LEFT JOIN products p ON i.product_id=p.id
    LEFT JOIN units u ON p.unit_id=u.id
    WHERE i.quote_id=? ORDER BY i.id");
$st->execute([$contract['quote_id']]);
$items = $st->fetchAll();
// 每行的「押金总额」= 数量 × 单位押金（口径与 quote_view.php / order_view.php 完全一致）
// ⚠️ 明细行显示总额而不是单位押金：库里的 deposit_price 是**单位**押金，
//    直接摆出来客户会误读成「数量 10、押金 ¥500」总共只收 500，实际要收 5000。
//    库里的 deposit_price 仍是单位押金，别改它——合同明细即报价明细，报价表单录入的也是单位押金
foreach ($items as $k => $it) {
    $items[$k]['deposit_row_total'] = round(
        floatval($it['quantity']) * floatval($it['deposit_price'] ?? 0), 2
    );
}

// 已转订单：金额汇总（合同按金额控制履约，不逐商品记录已转数量）
// ⚠️ 按订单的【本单合计总金额】（价税合计 + 押金）汇总，与合同金额同一口径（2026-10-26 拍板）。
//    订单的 total_amount 是财务口径、**不含**押金，直接拿它汇总会让合同额度少扣押金那部分：
//    合同 12 万、已转只算 10 万 → 还剩 2 万额度，可货早就转完了，还能继续转出一单押金。
//    结果就是合同永远转不完、金额永远对不上
$st = $pdo->prepare("SELECT o.id, o.bill_no, o.total_amount, o.status,
        COALESCE((SELECT SUM(oi.quantity * oi.deposit_price) FROM sales_order_items oi WHERE oi.order_id=o.id), 0) AS deposit_total
    FROM sales_orders o WHERE o.contract_id=? AND o.status<>'cancelled' ORDER BY o.id");
$st->execute([$id]);
$orders = $st->fetchAll();
$orderedAmount = 0;
foreach ($orders as $o) {
    $orderedAmount += floatval($o['total_amount']) + floatval($o['deposit_total']);
}
$remainAmount = floatval($contract['total_amount']) - $orderedAmount;
if ($remainAmount < 0) $remainAmount = 0;

// 带出租 / 含税（2026-10-26 新增）：合同明细**就是**报价明细（sales_quote_items），
// 合同没有自己的明细表，所以押金与税率直接取自来源报价单即可，天然同步、不存在对不上的问题。
// 用 ?? 兜底：迁移未执行时 has_rental / tax_rate、明细的 deposit_price 都还不存在
$quoteIsRental = intval($quote['has_rental'] ?? 0);
$quoteTaxRate  = floatval($quote['tax_rate'] ?? 0);
// 税额算法（2026-11-10）：合同没有独立金额口径（明细/金额都来自报价单），
// 合同转订单时经它把报价的算法带给订单，保证全链金额一致
$quoteTaxMode  = (intval($quote['tax_mode'] ?? 1) === 2) ? 2 : 1;
// 「本次转出数量」列只在可转订单时出现，列数会变。提成变量，
// 免得同一个长条件在表头/数据行/空态三处重复写，以后改了条件容易漏一处
$canTransfer = in_array($contract['status'], ['confirmed', 'executing'], true) && $remainAmount > 0.009;
// 费用明细 + 整单优惠（2026-11-04）：合同明细就是报价明细，费用跟着报价走
require_once __DIR__ . '/../../includes/doc_fees.php';
$quoteFees           = doc_fees_get('quote', intval($quote['id'] ?? 0));
$quoteFeesTotal      = doc_fees_total($quoteFees);
$quoteDiscount       = floatval($quote['discount_amount'] ?? 0);
$quoteDiscountReason = (string)($quote['discount_reason'] ?? '');
$quoteFeePrintMode   = intval($quote['fee_print_mode'] ?? 1) === 0 ? 'total' : 'detail';
// 费用计税（2026-11-10）：跟随来源报价单，合同正文/附件的费用块显示含税金额（与合同金额一致）
$quoteFeeTax         = (intval($quote['fee_tax'] ?? 0) === 1 && $quoteTaxRate > 0) ? 1 : 0;
$quoteFeeHtml        = doc_fees_print_html($quoteFees, $quoteFeePrintMode, '费用明细', $quoteTaxRate, $quoteTaxMode, $quoteFeeTax);
$quoteDiscountHtml   = doc_discount_print_html($quoteDiscount, $quoteDiscountReason);

// 报价明细汇总（货款小计/税额/押金合计），附件页与合同正文的税率摘要要用。
// 口径见 calc_doc_amounts()：押金单独统计、不计入 total_amount
$quoteSum = calc_doc_amounts(array_map(function ($it) {
    return [
        'qty'     => $it['quantity'],
        'price'   => $it['price'],
        'deposit' => $it['deposit_price'] ?? 0,
    ];
}, $items), $quoteTaxRate, $quoteFeesTotal, $quoteDiscount, $quoteTaxMode, intval($quote['fee_tax'] ?? 0));

$employeePhone = '';
$st = $pdo->prepare("SELECT real_name, phone FROM users WHERE id=?");
$st->execute([$contract['employee_id']]);
if ($row = $st->fetch()) {
    $employeeName  = $row['real_name'] ?: '';
    $employeePhone = $row['phone'] ?: '';
} else {
    $employeeName = '';
}

$companyName = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_name'")->fetchColumn() ?: SITE_NAME;
$companyAddress = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_address'")->fetchColumn() ?: '';
$companyPhone = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_phone'")->fetchColumn() ?: '';

// 乙方主体预设（2026-11-13）：报价单选了预设的，合同正文与附件页的公司名/地址都用同一套，
// 避免「报价单上是 A 公司、合同打开变成系统设置 B 公司」。老单据（sign_preset_id 为 NULL）不覆盖。
$contractPreset = null;
$cspId = intval($quote['sign_preset_id'] ?? 0);
if ($cspId > 0) {
    try {
        $stCsp = $pdo->prepare("SELECT * FROM contract_sign_presets WHERE id=? AND status=1");
        $stCsp->execute([$cspId]);
        $contractPreset = $stCsp->fetch();
    } catch (Exception $e) {
        // 老库还没跑迁移时表不存在，忽略即可（继续用系统设置）
        $contractPreset = null;
    }
}
if ($contractPreset && trim((string)$contractPreset['company_name']) !== '') {
    $companyName    = trim((string)$contractPreset['company_name']);
    $companyAddress = trim((string)$contractPreset['company_address']);
}

// 生成「标签：值」多行文本；值为空则整行不输出，避免出现「地址：」这种空行
function contract_party_lines($pairs) {
    $out = [];
    foreach ($pairs as $label => $val) {
        $val = trim((string)($val ?? ''));
        if ($val === '') continue;
        $out[] = $label . '：' . $val;
    }
    return implode("\n", $out);
}

// 签章块：首行是「甲方（签章）：」这类标题，其余按「标签：值」输出。
// 标题放进文本块里，模板就不必再写一遍，否则会重复显示两行标题
function contract_party_sign($party, $pairs) {
    $body = contract_party_lines($pairs);
    return $party . '（签章）：' . ($body === '' ? '' : "\n" . $body);
}

// 这四个块是后加的字段，老合同里必然为空。为空时按现有资料就地生成默认内容，
// 否则打印出来顶部双方信息和签章区会是一片空白
if (trim((string)($contract['party_a_info'] ?? '')) === '') {
    // 甲方名（2026-11-13）：优先用合同存的签约主体（企业客户可能是公司名称），回落客户名称
    $contract['party_a_info'] = contract_party_lines([
        '甲方'   => trim((string)($contract['party_a_name'] ?? '')) ?: ($quote['customer_name'] ?? ''),
        '地址'   => $quote['customer_address'] ?? '',
        '联系人' => $quote['customer_contact'] ?? '',
        '电话'   => $quote['customer_phone'] ?? '',
    ]);
}
if (trim((string)($contract['party_b_info'] ?? '')) === '') {
    $contract['party_b_info'] = contract_party_lines([
        '乙方' => $companyName,
        '地址' => $companyAddress,
        '电话' => $companyPhone,
    ]);
}
if (trim((string)($contract['party_a_sign'] ?? '')) === '') {
    $contract['party_a_sign'] = contract_party_sign('甲方', [
        '地址'     => $quote['customer_address'] ?? '',
        '联系人'   => $quote['customer_contact'] ?? '',
        '联系电话' => $quote['customer_phone'] ?? '',
        '签约日期' => $contract['sign_date'] ?? '',
    ]);
}
// 乙方签章为空时兜底生成。账号/开户行不再单独存字段（已由「签章预设」整体带进 party_b_sign），
// 这里只补联系电话和签约日期。联系电话（2026-11-13）对齐合同表单语义：乙方经办人（业务员）电话优先，空了回落公司电话
$empPhone = '';
if (!empty($contract['employee_id'])) {
    $stEp = $pdo->prepare("SELECT phone FROM users WHERE id=?");
    $stEp->execute([intval($contract['employee_id'])]);
    $empPhone = (string)$stEp->fetchColumn();
}
if (trim((string)($contract['party_b_sign'] ?? '')) === '') {
    $contract['party_b_sign'] = contract_party_sign('乙方', [
        '联系电话' => $empPhone ?: $companyPhone,
        '签约日期' => $contract['sign_date'] ?? '',
    ]);
}

$statusLabels = ['draft'=>'草稿','confirmed'=>'已生效','executing'=>'执行中','completed'=>'已完成','terminated'=>'已终止'];
$statusBadges = ['draft'=>'warning','confirmed'=>'info','executing'=>'primary','completed'=>'success','terminated'=>'gray'];

$err = ''; $ok = '';

// ===== 转订单：按剩余额度控制，支持一份合同分多次下单 =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'to_order') {
    csrf_verify();
    if (!in_array($contract['status'], ['confirmed', 'executing'], true)) {
        $err = '仅「已生效」或「执行中」的合同可转订单';
    } else {
        $qtyPost = $_POST['qty'] ?? [];
        $orderItems = [];
        $thisGoodsAmount   = 0.0; // 价税合计 → 写进订单 total_amount（财务口径，收款核销用它）
        $thisDepositAmount = 0.0; // 押金合计
        foreach ($items as $it) {
            $q = floatval($qtyPost[$it['id']] ?? 0);
            if ($q <= 0) continue;
            // ⚠️ 必须按含税口径算（2026-10-26 修正）：合同额度来自价税合计，
            //    这里若还按「数量×单价」算，订单金额会比它对应的额度小一个税额，
            //    分多次转出时累计能转出超过合同总额，履约额度控制就失效了
            $amt = calc_doc_row_amount($q, $it['price'], $quoteTaxRate, $quoteTaxMode);
            $dep = $q * floatval($it['deposit_price'] ?? 0);
            $orderItems[] = [
                'product_id'    => $it['product_id'],
                'quantity'      => $q,
                'price'         => $it['price'],
                'amount'        => $amt,
                'deposit_price' => floatval($it['deposit_price'] ?? 0),
                'remark'        => $it['remark'],
            ];
            $thisGoodsAmount   += $amt;
            $thisDepositAmount += $dep;
        }
        // 本次转出的【本单合计】= 价税合计 + 押金。合同额度按它扣（与合同金额同口径，Q4'=A），
        // 费用与整单优惠（2026-11-04）：运费/安装费这类费用整单只发生一次，所以只在**首次**转订单时
        // 全额带过去，后续部分转出不再重复带。这样所有订单金额加起来正好等于合同总额，额度不会错。
        // ⚠️ 费用计税（2026-11-10）：费用行存的是不含税原值，报价金额里是【含税费用】——
        //    这里必须同样算成含税，否则转出的订单金额比合同额度少一块费用税额，最后一次转出会转不完
        $isFirstTransfer = (intval($pdo->query("SELECT COUNT(*) FROM sales_orders WHERE contract_id=" . intval($id))->fetchColumn()) === 0);
        $carryFees     = $isFirstTransfer ? $quoteFeesTotal : 0.0;
        $carryDiscount = $isFirstTransfer ? $quoteDiscount : 0.0;
        if ($quoteFeeTax && $carryFees > 0) {
            $carryFees = calc_tax_row_amount($carryFees, 1, $quoteTaxRate, $quoteTaxMode);
        }
        $thisGoodsAmount = round($thisGoodsAmount + $carryFees - $carryDiscount, 2);

        // 但订单存的是下面的「价税合计」——押金进订单只是跟着走，不进应收
        $thisAmount = round($thisGoodsAmount + $thisDepositAmount, 2);
        if (!$orderItems) {
            $err = '请至少填写一项转出数量';
        } elseif ($remainAmount <= 0.009) {
            $err = '合同额度已全部转出，无法再生成订单';
        } elseif ($thisAmount > $remainAmount + 0.01) {
            $err = '本次金额 ¥' . number_format($thisAmount, 2) . ' 超出合同剩余额度 ¥' . number_format($remainAmount, 2) . '，请调减数量';
        } else {
            $wh = $pdo->query("SELECT id FROM warehouses WHERE status=1 LIMIT 1")->fetch();
            $warehouseId = $wh ? $wh['id'] : 0;
            if (!$warehouseId) {
                $err = '系统未设置仓库，请先在仓库管理中添加仓库';
            } else {
                $pdo->beginTransaction();
                try {
                    $orderBillNo = generate_bill_no('XS');
                    // has_rental / tax_rate 继承来源报价单：订单明细要能显示押金构成与税率，
                    // 否则从合同转出来的订单只有一个和明细对不上来路的总额
                    // ⚠️ total_amount 存【价税合计】（$thisGoodsAmount，不含押金），不是 $thisAmount：
                    //    这是财务口径，收款核销、应收余额、业绩统计都按它。押金只跟着明细走、进预收池
                    $pdo->prepare("INSERT INTO sales_orders (bill_no,customer_id,warehouse_id,total_amount,has_rental,tax_rate,tax_mode,fee_tax,discount_amount,discount_reason,status,order_date,employee_id,site_condition,remark,contract_id,user_id,created_at)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                        ->execute([
                            $orderBillNo, $contract['customer_id'], $warehouseId, round($thisGoodsAmount, 2),
                            $quoteIsRental, $quoteTaxRate, $quoteTaxMode, intval($quote['fee_tax'] ?? 0) === 1 ? 1 : 0, $carryDiscount, $isFirstTransfer ? $quoteDiscountReason : '',
                            'draft', date('Y-m-d'), $contract['employee_id'], (string)($quote['site_condition'] ?? ''), $contract['remark'], $id, $contract['user_id'], date('Y-m-d H:i:s')
                        ]);
                    $orderId = $pdo->lastInsertId();
                    // deposit_price 只作展示，不计入 amount 与订单总额（押金需退还，不进应收）
                    $insStmt = $pdo->prepare("INSERT INTO sales_order_items (order_id,product_id,quantity,price,amount,deposit_price,remark) VALUES (?,?,?,?,?,?,?)");
                    foreach ($orderItems as $oi) {
                        $insStmt->execute([$orderId, $oi['product_id'], $oi['quantity'], $oi['price'], $oi['amount'], $oi['deposit_price'], $oi['remark']]);
                    }
                    // 首次转出：把报价的费用行原样复制到订单（与上面 $carryFees 一一对应）
                    if ($isFirstTransfer && $quoteFees) {
                        doc_fees_copy('quote', intval($quote['id']), 'order', $orderId);
                    }
                    // 额度转完置 completed，否则 executing
                    $newStatus = ($thisAmount >= $remainAmount - 0.01) ? 'completed' : 'executing';
                    $pdo->prepare("UPDATE sales_contracts SET status=? WHERE id=?")->execute([$newStatus, $id]);
                    add_log(get_user_id(), 'create', 'sales_contract', "合同转订单: {$contract['contract_no']} → {$orderBillNo}");
                    $pdo->commit();
                    flash_set("已生成销售订单 {$orderBillNo}", 'success');
                    redirect('contract_view.php?id=' . $id);
                } catch (Exception $e) {
                    $pdo->rollBack();
                    error_log('Contract to_order error: ' . $e->getMessage());
                    $err = '转订单失败：' . $e->getMessage();
                }
            }
        }
    }
}

// ===== 打印模板：优先用合同指定模板，否则取 sales_contract 默认模板 =====
ensure_print_templates_table($pdo);

// ===== 附件页模板 =====
// 合同正文之后另起一页，按「报价单」的完整版式渲染（黑底标题 / TO 客户 / 商品表 / 合计 / 备注），
// 而不是把明细表内嵌进合同正文。取模板规则与 quote_view.php 保持一致：
// 用户在「打印模板」里改报价单版式，合同附件页同步生效。
$quoteTpl = null;
// ① 报价单上选的模板（2026-11-13）：报价详情页选了什么，附件页就用什么，保证「报价单 = 合同附件」
$quoteTplId = intval($quote['print_tpl_id'] ?? 0);
if ($quoteTplId > 0) {
    $st = $pdo->prepare("SELECT * FROM print_templates WHERE id=? AND type='quote'");
    $st->execute([$quoteTplId]);
    $quoteTpl = $st->fetch();
}
// ② 老单据/未选模板：沿用改造前的规则（按名称取），再退到默认报价模板
if (!$quoteTpl) {
    $st = $pdo->prepare("SELECT * FROM print_templates WHERE name=? LIMIT 1");
    $st->execute(['产品项目方案单（含图片+描述）']);
    $quoteTpl = $st->fetch();
}
if (!$quoteTpl) {
    $st = $pdo->prepare("SELECT * FROM print_templates WHERE type='quote' ORDER BY is_default DESC, id LIMIT 1");
    $st->execute();
    $quoteTpl = $st->fetch();
}
$quoteTplContent = $quoteTpl['content'] ?? '';
// 兜底：报价单模板尚未初始化（用户从未访问过「打印模板」页）时，用简化版式保证附件页一定有内容
if ($quoteTplContent === '') {
    $quoteTplContent = '<div style="font-family:SimSun,Arial;padding:10px;color:#000;">'
        . '<div style="background:#000;color:#fff;padding:12px 16px;font-size:22px;font-weight:bold;letter-spacing:4px;">产品报价单</div>'
        . '<div style="font-size:13px;line-height:1.9;padding:8px 0;">'
        . '<div><strong>报价单号：</strong>{bill_no}　<strong>报价日期：</strong>{bill_date}</div>'
        . '<div><strong>TO：</strong>{customer_name}　电话：{customer_phone}　联系人：{customer_contact}</div>'
        . '</div>'
        . '<table style="width:100%;border-collapse:collapse;font-size:12px;"><thead><tr style="background:#1e6bb8;color:#fff;">'
        . '<th style="padding:5px;">序号</th><th style="padding:5px;">商品名称</th><th style="padding:5px;">规格</th>'
        . '<th style="padding:5px;">单位</th><th style="padding:5px;">数量</th><th style="padding:5px;">单价</th>'
        . '<th style="padding:5px;">金额</th><th style="padding:5px;">备注</th>'
        . '</tr></thead><tbody>{items}</tbody></table>'
        . '<div style="font-size:13px;font-weight:bold;padding:8px 0;text-align:right;">合计：{total_amount}（大写：{total_amount_cn}）</div>'
        . '<div style="font-size:12px;line-height:1.9;"><strong>备注：</strong><br>{remark}</div>'
        . '</div>';
}

$tpl = null;
if (!empty($contract['template_id'])) {
    $st = $pdo->prepare("SELECT * FROM print_templates WHERE id=? AND type='sales_contract'");
    $st->execute([$contract['template_id']]);
    $tpl = $st->fetch();
}
if (!$tpl) {
    $st = $pdo->prepare("SELECT * FROM print_templates WHERE type='sales_contract' ORDER BY is_default DESC, id LIMIT 1");
    $st->execute();
    $tpl = $st->fetch();
}
// 兜底：模板尚未初始化时也能打印（结构与 print_tpl.php 中初始化的默认合同模板一致）
if (!$tpl || empty($tpl['content'])) {
    $tpl = ['content' => '<div style="text-align:center;font-size:20px;font-weight:bold;margin-bottom:12px;">供 货 合 同</div>'
        . '<div style="text-align:right;font-size:12px;color:#555;">合同编号：{contract_no}</div>'
        // 逐个 td 写 text-align:left：打印 CSS 有 `table td{text-align:center}`，
        // 只写在 <table> 上靠继承会被该选择器打回（继承优先级低于直接命中元素的规则）
        // 顶部双方信息：纯文本块，甲方在上、乙方在下，不加边框也不用表格。
        // 不用 table 是避开打印 CSS 的 `table td{text-align:center}`，整块需要左对齐
        . '<div style="font-size:12px;line-height:1.9;text-align:left;margin:8px 0;">'
        . '<div style="font-weight:bold;">甲方（需方）</div>'
        . '<div style="margin-bottom:8px;">{party_a_info}</div>'
        . '<div style="font-weight:bold;">乙方（供方）</div>'
        . '<div>{party_b_info}</div>'
        . '</div>'
        . '<div style="font-size:12px;line-height:1.8;">根据《中华人民共和国民法典》及相关法律的规定，就甲方向乙方购买商品事宜签订如下合同：</div>'
        . '<div style="font-size:13px;font-weight:bold;margin:8px 0;">第一条 设备采购清单</div>'
        . '<div style="font-size:12px;line-height:1.8;">{purchase_desc}，{tax_note}；本合同设备备货周期为 {prep_days} 个工作日。</div>'
        . '<div style="font-size:13px;font-weight:bold;margin:8px 0;">第二条 付款方式、步骤</div>'
        . '<div style="font-size:12px;line-height:1.8;">{payment_terms}</div>'
        . '<div style="font-size:13px;font-weight:bold;margin:8px 0;">第三条 收货时间、地点和验收</div>'
        . '<div style="font-size:12px;line-height:1.8;">收货地点：{delivery_place}　甲方授权接货经办人：{receiver_name}　电话：{receiver_phone}<br>'
        . '收到货后甲方验货，对产品质量有异议的，应当在收到货物之日以书面方式向乙方提出异议。逾期未提出的，视为验收合格，乙方完成交付义务。</div>'
        . '<div style="font-size:13px;font-weight:bold;margin:8px 0;">第四条 产品的保修</div>'
        . '<div style="font-size:12px;line-height:1.8;">{warranty}。24小时技术支持热线：{hotline}</div>'
        . '<div style="font-size:13px;font-weight:bold;margin:8px 0;">第五条 争议的解决方式</div>'
        . '<div style="font-size:12px;line-height:1.8;">履行合同过程中发生争议，双方应本着友好协商的态度解决。如协商无效，可向原告所在地人民法院提起相关诉讼。</div>'
        . '<div style="font-size:13px;font-weight:bold;margin:8px 0;">第六条 其他</div>'
        . '<div style="font-size:12px;line-height:1.8;">{terms}<br>本合同自双方授权代表签字之日起生效；本合同一式两份，双方各执一份。</div>'
        . '<div style="text-align:right;font-size:13px;font-weight:bold;padding:6px 0;">合同总金额：￥{total_amount}（大写：{total_amount_cn}）</div>'
        . '<table style="width:100%;border-collapse:collapse;margin-top:12px;"><tr>'
        // 首行标题已包含在 {party_a_sign}/{party_b_sign} 的默认值里，模板不再重复写
        . '<td style="border:1px solid #000;padding:8px;font-size:12px;vertical-align:top;text-align:left;">{party_a_sign}</td>'
        . '<td style="border:1px solid #000;padding:8px;font-size:12px;vertical-align:top;text-align:left;">{party_b_sign}</td></tr></table>'
        // 附件：整份报价单，由 {attachment} 占位替换，打印时自动另起一页
        . '{attachment}'];
}

require_once __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-file-signature"></i> 合同 <?= htmlspecialchars($contract['contract_no']) ?></h1>
    <div style="display:flex;gap:8px;">
        <?php if ($contractEditable): ?><a href="contract_form.php?id=<?= intval($contract['id']) ?>" class="btn btn-outline"><i class="fa-solid fa-pen"></i> 编辑</a><?php endif; ?>
        <button type="button" class="btn btn-primary" onclick="printContract()"><i class="fa-solid fa-print"></i> 打印</button>
        <button type="button" class="btn btn-outline" onclick="exportPDF()"><i class="fa-solid fa-file-pdf"></i> 导出PDF</button>
        <a href="contract.php" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> 返回</a>
    </div>
</div>

<?php if ($err): ?><div class="alert alert-danger"><?= htmlspecialchars($err) ?></div><?php endif; ?>

<div class="card"><div class="card-body">
    <div class="form-row">
        <div class="form-group"><label class="form-label">状态</label>
            <div><span class="badge badge-<?= $statusBadges[$contract['status']] ?? 'gray' ?>"><?= $statusLabels[$contract['status']] ?? $contract['status'] ?></span></div>
        </div>
        <div class="form-group"><label class="form-label">甲方（客户）</label>
            <?php // 2026-11-13：优先显示合同存的签约主体（企业客户可能是公司名称），回落客户名称 ?>
            <div><?= customer_link($quote['customer_id'] ?? 0, trim((string)($contract['party_a_name'] ?? '')) ?: ($quote['customer_name'] ?? '-')) ?></div>
        </div>
        <div class="form-group"><label class="form-label">来源报价单</label>
            <div><a href="quote_view.php?id=<?= $contract['quote_id'] ?>"><?= htmlspecialchars($quote['bill_no'] ?? '-') ?></a></div>
        </div>
        <div class="form-group"><label class="form-label">业务员</label>
            <div><?= htmlspecialchars($employeeName ?: '-') ?></div>
        </div>
    </div>
    <div class="form-row">
        <div class="form-group"><label class="form-label">合同金额</label>
            <div><strong>¥<?= format_money($contract['total_amount']) ?></strong></div>
        </div>
        <div class="form-group"><label class="form-label">已转订单金额</label>
            <div>¥<?= format_money($orderedAmount) ?></div>
        </div>
        <div class="form-group"><label class="form-label">剩余额度</label>
            <div><strong style="color:<?= $remainAmount > 0.009 ? 'var(--success,green)' : 'var(--gray-500)' ?>;">¥<?= format_money($remainAmount) ?></strong></div>
        </div>
        <div class="form-group"><label class="form-label">签约日期</label>
            <div><?= htmlspecialchars($contract['sign_date'] ?: '-') ?></div>
        </div>
        <div class="form-group"><label class="form-label">盖章扫描件</label>
            <?php // 2026-11-14：详情页展示附件列表（原始文件名），删除请进编辑页 ?>
            <div>
                <?php $viewAttList = contract_attachments($contract['attachment'] ?? ''); if ($viewAttList): ?>
                    <?php foreach ($viewAttList as $vf): ?>
                    <div style="margin-bottom:2px;"><i class="fa-solid fa-paperclip" style="color:var(--gray-400);font-size:12px;"></i>
                        <a href="../../<?= htmlspecialchars($vf['path']) ?>" target="_blank"><?= htmlspecialchars($vf['name'] !== '' ? $vf['name'] : basename($vf['path'])) ?></a></div>
                    <?php endforeach; ?>
                <?php else: ?><span style="color:var(--gray-400);">未上传</span><?php endif; ?>
            </div>
        </div>
    </div>
</div></div>

<div class="card"><div class="card-header"><strong>付款方式</strong></div><div class="card-body">
    <div class="form-row">
        <div class="form-group"><label class="form-label">定金(¥)</label><div><?= format_money($contract['deposit_amount']) ?></div></div>
        <div class="form-group"><label class="form-label">尾款(¥)</label><div><?= format_money($contract['balance_amount']) ?></div></div>
        <div class="form-group"><label class="form-label">备货周期</label><div><?= intval($contract['prep_days']) ?> 个工作日</div></div>
        <div class="form-group"><label class="form-label">价格说明</label><div><?= htmlspecialchars($contract['tax_note'] ?: '-') ?></div></div>
    </div>
    <div class="form-group"><label class="form-label">付款条款</label>
        <div class="pre-wrap"><?= nl2br(htmlspecialchars($contract['payment_terms'] ?: '-')) ?></div>
    </div>
</div></div>

<div class="card"><div class="card-header"><strong>交货与验收</strong></div><div class="card-body">
    <div class="form-group"><label class="form-label">采购描述</label><div><?= htmlspecialchars($contract['purchase_desc'] ?: '-') ?></div></div>
    <div class="form-row">
        <div class="form-group"><label class="form-label">收货地点</label><div><?= htmlspecialchars($contract['delivery_place'] ?: '-') ?></div></div>
        <div class="form-group"><label class="form-label">接货经办人</label><div><?= htmlspecialchars($contract['receiver_name'] ?: '-') ?></div></div>
        <div class="form-group"><label class="form-label">接货人电话</label><div><?= htmlspecialchars($contract['receiver_phone'] ?: '-') ?></div></div>
        <div class="form-group"><label class="form-label">质保</label><div><?= htmlspecialchars($contract['warranty'] ?: '-') ?></div></div>
    </div>
    <div class="form-row">
        <div class="form-group"><label class="form-label">技术支持热线</label><div><?= htmlspecialchars($contract['hotline'] ?: '-') ?></div></div>
    </div>
    <?php if ($contract['terms']): ?>
    <div class="form-group"><label class="form-label">其他约定</label><div class="pre-wrap"><?= nl2br(htmlspecialchars($contract['terms'])) ?></div></div>
    <?php endif; ?>
    <?php if ($contract['attachment']): ?>
    <div class="form-group"><label class="form-label">盖章扫描件</label>
        <div><a href="../../<?= htmlspecialchars($contract['attachment']) ?>" target="_blank">查看附件</a></div>
    </div>
    <?php endif; ?>
</div></div>

<div class="card"><div class="card-header"><strong>合同明细（来源报价单，打印时作为附件）</strong></div>
<div class="card-body" style="padding:0;"><div class="table-container">
<?php if (in_array($contract['status'], ['confirmed','executing'], true) && $remainAmount > 0.009): ?>
<form method="post" id="toOrderForm">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="to_order">
    <input type="hidden" name="id" value="<?= $contract['id'] ?>">
<?php endif; ?>
<table>
<thead><tr><th>序号</th><th>商品名称</th><th>规格</th><th>单位</th><th>数量</th><th>单价(¥)</th><?php if ($quoteIsRental): ?><th>押金(¥)</th><?php endif; ?><th>金额(¥)</th>
<?php if ($canTransfer): ?><th>本次转出数量</th><?php endif; ?>
</tr></thead>
<tbody>
<?php if ($items): foreach ($items as $i => $it): ?>
<tr>
    <td><?= $i + 1 ?></td>
    <td><?= htmlspecialchars($it['product_name'] ?: '商品已删除(ID:' . intval($it['product_id']) . ')') ?></td>
    <td><?= htmlspecialchars($it['spec'] ?: '-') ?></td>
    <td><?= htmlspecialchars($it['unit_name'] ?: '-') ?></td>
    <td><?= htmlspecialchars($it['quantity'] + 0) ?></td>
    <td><?= format_money($it['price']) ?></td>
    <?php // 显示该行的押金【总额】（数量 × 单位押金），与打印出来的报价单附表口径一致 ?>
    <?php if ($quoteIsRental): ?><td><?= floatval($it['deposit_row_total'] ?? 0) > 0 ? format_money($it['deposit_row_total']) : '<span style="color:var(--gray-400);">—</span>' ?></td><?php endif; ?>
    <td><?= format_money($it['amount']) ?></td>
    <?php if ($canTransfer): ?>
    <td><input type="number" name="qty[<?= $it['id'] ?>]" class="form-control" style="width:110px;text-align:center;" value="<?= htmlspecialchars($it['quantity'] + 0) ?>" min="0" max="<?= htmlspecialchars($it['quantity'] + 0) ?>" step="0.01"></td>
    <?php endif; ?>
</tr>
<?php endforeach; else: ?>
<tr><td colspan="<?= 8 + ($quoteIsRental ? 1 : 0) ?>"><div class="empty-state"><i class="fa-solid fa-boxes-stacked"></i><p>该报价单暂无明细</p></div></td></tr>
<?php endif; ?>
</tbody>
<?php // 明细合计区（2026-10-26 补）。合同详情页原本没有合计行，只有打印出来的 PDF 里有，
      // 导致网页上看不到押金与合计，只能导出后才看得见 —— 现在两边一致。
      // 口径与 quote_view.php / order_view.php【完全一致】：
      //   货款小计 → 押金合计 → 税额 → 价税合计 → 本单合计总金额
      // 显隐规则也一致：本单合计总金额始终显示；货款小计/税额/价税合计仅**含税**时显示；
      //   押金合计仅**带出租**时显示。无税无押金的老合同只显示一行「本单合计总金额」
      // ⚠️ colspan 要让金额落在「金额(¥)」那一列（前面是 序号/名称/规格/单位/数量/单价 [+押金]）；
      //    $canTransfer 时右边还有「本次转出数量」列，得补一个空单元格，否则整行会少一格错位
      $sumSpan = 6 + ($quoteIsRental ? 1 : 0);
      $extraTd = $canTransfer ? '<td></td>' : '';
      // 13.00 → 13、13.50 → 13.5，免得显示成「税额（13.00%）」这种怪格式
      $taxRateText = rtrim(rtrim(number_format($quoteTaxRate, 2, '.', ''), '0'), '.');
?>
<tfoot>
    <?php if ($quoteTaxRate > 0): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">货款小计：</td><td>¥<?= format_money($quoteSum['goods']) ?></td><?= $extraTd ?></tr>
    <?php endif; ?>
    <?php if ($quoteIsRental): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">押金合计 <small style="color:var(--gray-500);font-weight:400;">（押金需退还）</small>：</td><td>¥<?= format_money($quoteSum['deposit']) ?></td><?= $extraTd ?></tr>
    <?php endif; ?>
    <?php if ($quoteTaxRate > 0): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">税额（<?= htmlspecialchars($taxRateText . ($quoteTaxMode === 2 ? '·价内' : '·价外')) ?>%）：</td><td>¥<?= format_money($quoteSum['tax']) ?></td><?= $extraTd ?></tr>
    <?php endif; ?>
    <?php if ($quoteTaxRate > 0 || $quoteSum['fees'] > 0 || $quoteSum['discount'] > 0): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">价税合计（商品）：</td><td>¥<?= format_money($quoteSum['subtotal']) ?></td><?= $extraTd ?></tr>
    <?php endif; ?>
    <?php if ($quoteSum['fees'] > 0): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">费用合计<?= $quoteFeeTax ? '（含税）' : '' ?>：</td><td>¥<?= format_money($quoteSum['fees']) ?></td><?= $extraTd ?></tr>
    <?php endif; ?>
    <?php if ($quoteSum['discount'] > 0): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">整单优惠<?= $quoteDiscountReason !== '' ? '（' . htmlspecialchars($quoteDiscountReason, ENT_QUOTES, 'UTF-8') . '）' : '' ?>：</td><td style="color:var(--danger)">−¥<?= format_money($quoteSum['discount']) ?></td><?= $extraTd ?></tr>
    <?php endif; ?>
    <?php // 本单合计总金额 = 价税合计 + 押金（对客口径），应等于合同自身记录的合同总金额 ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right"><strong>本单合计总金额：</strong></td><td><strong style="color:var(--danger)">¥<?= format_money($quoteSum['grand']) ?></strong></td><?= $extraTd ?></tr>
</tfoot>
</table>
<?php // 费用明细（2026-11-04）：合同明细即报价明细，费用逐项列出来，别只给个合计 ?>
<?php if ($quoteFees): ?>
<div style="padding:10px 12px;font-size:13px;color:#334155;border-top:1px dashed var(--gray-200);">
    <strong>费用明细：</strong>
    <?php
        $feeParts = [];
        foreach ($quoteFees as $f) {
            $feeParts[] = htmlspecialchars($f['fee_name'], ENT_QUOTES, 'UTF-8') . ' ¥' . format_money($f['amount']);
        }
        echo implode('　', $feeParts);
    ?>
    <span style="color:var(--gray-500);">（已计入合计，不占商品明细、不影响库存）</span>
</div>
<?php endif; ?>
<?php if (in_array($contract['status'], ['confirmed','executing'], true) && $remainAmount > 0.009): ?>
<div style="padding:12px;">
    <button type="submit" class="btn btn-success"><i class="fa-solid fa-file-export"></i> 生成销售订单</button>
    <small style="color:var(--gray-500);margin-left:8px;">剩余额度 ¥<?= format_money($remainAmount) ?>，可分多次转出</small>
</div>
</form>
<?php endif; ?>
</div></div></div>

<?php if ($orders): ?>
<div class="card"><div class="card-header"><strong>已生成销售订单</strong></div>
<div class="card-body" style="padding:0;"><div class="table-container">
<table>
<thead><tr><th>订单号</th><th>金额(¥)</th><th>状态</th><th>操作</th></tr></thead>
<tbody>
<?php foreach ($orders as $o): ?>
<tr>
    <td><a href="order_view.php?id=<?=$o['id']?>"><strong><?= htmlspecialchars($o['bill_no']) ?></strong></a></td>
    <td><?= format_money($o['total_amount']) ?></td>
    <td><?= htmlspecialchars($o['status']) ?></td>
    <td><a href="order_view.php?id=<?=$o['id']?>" class="btn btn-sm btn-outline">详情</a></td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div></div></div>
<?php endif; ?>

<div id="printContent" style="display:none;"></div>

<script>
// numToCny 已抽取为全站唯一实现：assets/js/num-cny.js
// （由 includes/header.php 在页面 head 里引入，本页不再内联定义，避免多份副本算出不同结果）
// 打印/导出依赖这个函数替换 {total_amount_cn}，缺了会导致渲染流程中断

var printData = {
    contract_no: '<?= js_escape($contract['contract_no']) ?>',
    quote_no: '<?= js_escape($quote['bill_no'] ?? '') ?>',
    sign_date: '<?= js_escape($contract['sign_date'] ?? '') ?>',
    customer_name: '<?= js_escape($quote['customer_name'] ?? '') ?>',
    customer_phone: '<?= js_escape($quote['customer_phone'] ?? '') ?>',
    customer_address: '<?= js_escape($quote['customer_address'] ?? '') ?>',
    customer_contact: '<?= js_escape($quote['customer_contact'] ?? '') ?>',
    company_name: '<?= js_escape($companyName) ?>',
    company_address: '<?= js_escape($companyAddress) ?>',
    company_phone: '<?= js_escape($companyPhone) ?>',
    employee_name: '<?= js_escape($employeeName) ?>',
    total_amount: '<?= number_format(floatval($contract['total_amount']), 2, '.', '') ?>',
    deposit_amount: '<?= number_format(floatval($contract['deposit_amount']), 2, '.', '') ?>',
    balance_amount: '<?= number_format(floatval($contract['balance_amount']), 2, '.', '') ?>',
    prep_days: '<?= intval($contract['prep_days']) ?>',
    payment_terms: '<?= js_escape($contract['payment_terms'] ?? '') ?>',
    purchase_desc: '<?= js_escape($contract['purchase_desc'] ?? '') ?>',
    delivery_place: '<?= js_escape($contract['delivery_place'] ?? '') ?>',
    receiver_name: '<?= js_escape($contract['receiver_name'] ?? '') ?>',
    receiver_phone: '<?= js_escape($contract['receiver_phone'] ?? '') ?>',
    warranty: '<?= js_escape($contract['warranty'] ?? '') ?>',
    tax_note: '<?= js_escape($contract['tax_note'] ?? '') ?>',
    party_a_info: '<?= js_escape($contract['party_a_info'] ?? '') ?>',
    party_b_info: '<?= js_escape($contract['party_b_info'] ?? '') ?>',
    party_a_sign: '<?= js_escape($contract['party_a_sign'] ?? '') ?>',
    party_b_sign: '<?= js_escape($contract['party_b_sign'] ?? '') ?>',
    hotline: '<?= js_escape($contract['hotline'] ?? '') ?>',
    terms: '<?= js_escape($contract['terms'] ?? '') ?>',
    remark: '<?= js_escape($contract['remark'] ?? '') ?>',
    // ⚠️ 这是**白名单重建**数组，不是直接 json_encode($items)：
    //    下面每一项都是打印能用到的字段，漏写一项，打印出来的那一整列就是空白的
    //    （页面上的明细表读的是 PHP 的 $items，不受这里影响，所以只有打印会出问题）
    //    附件页的 quotePrintData.items 是共用这个数组的引用，所以两边一起修好
    items: <?= json_encode(array_map(function ($it) {
        return [
            'product_name' => $it['product_name'] ?: '商品已删除(ID:' . intval($it['product_id']) . ')',
            'sku' => $it['sku'] ?: '',
            'spec' => $it['spec'] ?: '',
            'unit_name' => $it['unit_name'] ?: '',
            'quantity' => $it['quantity'],
            'price' => $it['price'],
            'amount' => $it['amount'],
            // 押金：打印模板的「押金」列从它取值（见 colMap 的 '押金' => 'deposit_row_total'）
            // ⚠️ 用【总额】= 数量 × 单位押金，不是 deposit_price：印单位押金客户会误读成整行的押金
            'deposit_row_total' => floatval($it['deposit_row_total'] ?? 0),
            'remark' => $it['remark'] ?: '',
            'product_image' => $it['product_image'] ?: '',
            'product_description' => $it['product_description'] ?: '',
        ];
    }, $items), JSON_UNESCAPED_UNICODE) ?>
};
printData.total_amount_cn = numToCny(<?= floatval($contract['total_amount']) ?>);
printData.deposit_amount_cn = numToCny(<?= floatval($contract['deposit_amount']) ?>);
printData.balance_amount_cn = numToCny(<?= floatval($contract['balance_amount']) ?>);
// 带出租：合同正文的明细表要按它决定「押金」列是否出现（Q8：不勾则打印也不显示）
printData.has_rental = <?= $quoteIsRental ? 1 : 0 ?>;
printData.tax_rate = <?= $quoteTaxRate ?>;
// 摘要行两项的取值，与附件页同一套：「货款合计」显示商品价税合计（费用/优惠单列，避免重复相加）、
// 「押金合计」显示押金合计
printData.pay_total = '¥<?= format_money($quoteSum['subtotal']) ?>';
printData.deposit_total = '¥<?= format_money($quoteSum['deposit']) ?>';
// 费用明细块与整单优惠行（2026-11-04）：合同正文如加了 {fee_rows} / {discount_row} 就显示，
// 没加也不影响；没有费用/优惠时都是空字符串
printData.fee_rows = <?= json_encode($quoteFeeHtml, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
printData.discount_row = <?= json_encode($quoteDiscountHtml, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
printData.fee_total = '<?= number_format($quoteFeesTotal, 2, '.', '') ?>';
printData.discount_amount = '<?= number_format($quoteDiscount, 2, '.', '') ?>';

// ===== 附件页：整份报价单（合同正文后另起一页）=====
var quoteTplHtml = <?= json_encode($quoteTplContent, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
// 附件页用独立的数据对象：{remark} 在合同与报价单里含义不同（合同备注 vs 报价备注），
// 若共用 printData 会互相污染
var quotePrintData = {
    bill_no: '<?= js_escape($quote['bill_no'] ?? '') ?>',
    bill_date: '<?= js_escape($quote['quote_date'] ?? '') ?>',
    customer_name: '<?= js_escape($quote['customer_name'] ?? '') ?>',
    customer_phone: '<?= js_escape($quote['customer_phone'] ?? '') ?>',
    customer_address: '<?= js_escape($quote['customer_address'] ?? '') ?>',
    customer_contact: '<?= js_escape($quote['customer_contact'] ?? '') ?>',
    employee_name: '<?= js_escape($employeeName) ?>',
    employee_phone: '<?= js_escape($employeePhone) ?>',
    // ⚠️ 附件页的小写合计必须是【本单合计总金额】（价税合计 + 押金），与单独打印的报价单一致。
    //    用 $quote['total_amount']（财务口径、不含押金）的话，合同里夹的这份报价单会写着 10 万，
    //    而报价单详情页打出来是 12 万 —— 同一份报价单两个金额
    total_amount: '¥<?= format_money($quoteSum['grand']) ?>',
    remark: '<?= js_escape($quote['remark'] ?? '') ?>',
    company_name: '<?= js_escape($companyName) ?>',
    company_address: '<?= js_escape($companyAddress) ?>',
    company_phone: '<?= js_escape($companyPhone) ?>',
    // 附件页就是整份报价单，带出租/含税的字段必须和 quote_view.php 打出来的完全一致，
    // 否则「合同里夹的报价单」和「单独打印的报价单」会是两个样子
    has_rental: <?= $quoteIsRental ? 1 : 0 ?>,
    tax_rate: <?= $quoteTaxRate ?>,
    // 摘要行只留两项：「货款合计」显示【商品价税合计】（不含费用、未扣优惠；
    // 费用与优惠在 {fee_rows} / {discount_row} 里单列，避免重复相加）、「押金合计」
    pay_total: '¥<?= format_money($quoteSum['subtotal']) ?>',
    deposit_total: '¥<?= format_money($quoteSum['deposit']) ?>',
    tax_summary: '',
    // 附件页（= 整份报价单）的费用明细与整单优惠（2026-11-04）：没有时为空字符串
    fee_rows: <?= json_encode($quoteFeeHtml, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
    discount_row: <?= json_encode($quoteDiscountHtml, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
    fee_total: '<?= number_format($quoteFeesTotal, 2, '.', '') ?>',
    discount_amount: '<?= number_format($quoteDiscount, 2, '.', '') ?>'
};
// 大写也要跟着变成【本单合计总金额】，否则附件页小写 12 万、大写却是 10 万
quotePrintData.total_amount_cn = numToCny(<?= floatval($quoteSum['grand']) ?>);
quotePrintData.tax_summary = buildTaxSummary(quotePrintData);
// 与合同共用同一个 items 数组引用：preparePrintImages 是就地给元素挂 image_base64，
// 共用引用可保证图片只转换一次，合同正文与附件页都能拿到 base64
quotePrintData.items = printData.items;

// 合同明细即报价明细，首屏只输出图片路径，打印时再按需转 dataURL（公共实现见 assets/js/print-image.js）

function buildItemsHtml(items, templateHtml) {
    if (!items || !items.length) return '<tr><td colspan="10">暂无明细数据</td></tr>';
    var colMap = {
        '序号':'__idx__','SKU':'sku','编码':'sku','商品名称':'product_name','产品名称':'product_name',
        '规格':'spec','单位':'unit_name','数量':'quantity','单价':'price','价格':'price',
        '金额':'amount','备注':'__remark__',
        // 押金：合同明细即报价明细。指向 deposit_row_total（该行押金【总额】= 数量 × 单位押金），
        // 与单独打印的报价单、销售订单保持同一口径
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

// 渲染附件页：整份报价单。外层套 .contract-attachment，由打印 CSS 强制另起一页
/**
 * 摘要行（合同正文与附件页共用；两个数据对象的字段不同，所以传参）
 * ⚠️ 只留「货款合计 / 押金合计」两项，与 quote_view.php / order_view.php 那份**完全一致**（2026-10-26 定稿）：
 *   「货款合计」显示【价税合计】（不是货款小计），与「押金合计」相加正好等于上面的本单合计总金额
 * 不带出租时整行返回空串，老合同打印出来不会凭空多出一行
 */
function buildTaxSummary(data) {
    if (data.has_rental != 1) return '';
    return '货款合计：' + data.pay_total + '　　押金合计：' + data.deposit_total;
}

function renderAttachmentPage() {
    if (!quoteTplHtml) return '';
    var qTpl = quoteTplHtml;
    // 不带出租时删掉报价单模板里的「押金」列（表头写死在模板里，数据行按表头列名生成）
    if (printData.has_rental != 1) {
        qTpl = qTpl.replace(/<th[^>]*>\s*押金\s*<\/th>/gi, '');
    }
    var html = qTpl.replace(/\{items\}/g, buildItemsHtml(printData.items, qTpl));
    var brKeys = ['remark'];
    for (var key in quotePrintData) {
        if (!quotePrintData.hasOwnProperty(key) || key === 'items') continue;
        var val = String(quotePrintData[key] == null ? '' : quotePrintData[key]);
        if (brKeys.indexOf(key) !== -1) val = val.replace(/\n/g, '<br>');
        var re = new RegExp('\\{' + key + '\\}', 'g');
        html = html.replace(re, function(){ return val; });
    }
    return '<div class="contract-attachment">' + html + '</div>';
}

function renderPrintContent() {
    var tpl = <?= json_encode($tpl['content'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    // 这些字段可能含换行：HTML 会折叠换行，转成 <br> 打印才能正常分行
    // 双方信息块是自由文本，可含换行，同样需要转 <br>
    var brKeys = ['remark', 'terms', 'payment_terms', 'purchase_desc',
                  'party_a_info', 'party_b_info', 'party_a_sign', 'party_b_sign'];
    // 不带出租时删掉合同正文模板里的「押金」列：数据行是 buildItemsHtml() 按表头列名生成的，
    // 表头却是模板里写死的，不先删 <th> 就会多出一个空列，整张表错位
    if (printData.has_rental != 1) {
        tpl = tpl.replace(/<th[^>]*>\s*押金\s*<\/th>/gi, '');
    }
    printData.tax_summary = buildTaxSummary(printData);
    tpl = tpl.replace(/\{items\}/g, buildItemsHtml(printData.items, tpl));
    for (var key in printData) {
        if (printData.hasOwnProperty(key) && key !== 'items') {
            var val = String(printData[key] == null ? '' : printData[key]);
            if (brKeys.indexOf(key) !== -1) val = val.replace(/\n/g, '<br>');
            var re = new RegExp('\\{' + key + '\\}', 'g');
            // 用函数形式返回替换值：避免值里的 $& / $1 被当成正则捕获组引用而丢失
            tpl = tpl.replace(re, function(){ return val; });
        }
    }
    // 附件必须最后插入：报价单模板里同样有 {customer_name}/{remark} 等占位，
    // 插早了会被上面合同变量的循环替换掉（尤其 {remark}，合同备注与报价备注含义不同）
    var attachmentHtml = renderAttachmentPage();
    if (attachmentHtml) {
        // 模板写了 {attachment} 就插在指定位置，没写则追加到末尾，保证附件一定会出现
        tpl = /\{attachment\}/.test(tpl)
            ? tpl.replace(/\{attachment\}/g, function(){ return attachmentHtml; })
            : tpl + attachmentHtml;
    } else {
        tpl = tpl.replace(/\{attachment\}/g, '');
    }
    // 外层包 .contract-doc：打印 CSS 里 `table td` 默认居中（报价单、出库单等单据需要），
    // 但合同正文的表格（甲乙双方、签章区）应按阅读习惯左对齐。
    // 用容器类做区分，不依赖数据库里的模板内容是否带内联样式
    document.getElementById('printContent').innerHTML = '<div class="contract-doc">' + tpl + '</div>';
}

var PRINT_CSS = '<style>body{font-family:SimSun,Arial;padding:10px;color:#000;background:#fff;margin:0;}'
    + '*{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important;color-adjust:exact!important;}'
    + 'table{border-collapse:collapse;width:100%;}'
    + 'table th,table td{border:1px solid #000;padding:5px;text-align:center;font-size:12px;vertical-align:middle;}'
    + 'table th{font-weight:bold;}'
    // 合同正文的表格左对齐（甲乙双方表、签章区）。
    // 必须靠 `.contract-doc` 这类容器规则来兜底：模板内容存在数据库里，
    // 给模板加内联样式对"已入库的旧模板"不生效，只有 CSS 能立刻覆盖全部历史模板。
    // 特异性：.contract-doc table td (0,0,1,2) > table td (0,0,0,2)，能压过上面的居中
    + '.contract-doc table td{text-align:left;}'
    // 附件是整份报价单，恢复单据惯用的居中排版（特异性更高，覆盖上一条）
    + '.contract-doc .contract-attachment table td{text-align:center;}'
    // 合同附件（整份报价单）强制另起一页；break-before 是 CSS3 标准写法，兼容新版浏览器
    + '.contract-attachment{page-break-before:always;break-before:page;}'
    // 正文表格（双方信息表、签章表）禁止跨页：页尾放不下就整体挪到下一页，
    // 否则签章表会从中间切开（如乙方"联系电话/签约日期"被切到下一页且边框断裂）。
    // 元素高于一整页时浏览器按规范忽略 avoid 照常分页，不会丢内容
    + '.contract-doc table{page-break-inside:avoid;break-inside:avoid;}'
    // 附件是整份报价单可能很长，必须恢复允许分页（特异性高于上一条）
    + '.contract-doc .contract-attachment table{page-break-inside:auto;break-inside:auto;}'
    + '@media print{body{padding:0;margin:0;}.noprint{display:none;}}</style>';

function printContract() {
    runPrintAction(function () {
        renderPrintContent();
        var win = window.open('', '_blank', 'width=900,height=600');
        win.document.write('<html><head><title>合同打印</title>');
        win.document.write(PRINT_CSS);
        win.document.write('</head><body>');
        win.document.write(document.getElementById('printContent').innerHTML);
        win.document.write('</body></html>');
        win.document.close();
        setTimeout(function(){ win.print(); }, 500);
    }, { items: printData.items });
}

function exportPDF() {
    runPrintAction(function () {
        renderPrintContent();
        var win = window.open('', '_blank', 'width=900,height=600');
        win.document.write('<html><head><title><?= js_escape($pdfFileName) ?></title>');
        win.document.write(PRINT_CSS);
        win.document.write('</head><body>');
        win.document.write(document.getElementById('printContent').innerHTML);
        win.document.write('</body></html>');
        win.document.close();
        setTimeout(function(){
            win.print();
            setTimeout(function(){ win.close(); }, 1000);
        }, 500);
    }, { items: printData.items });
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
