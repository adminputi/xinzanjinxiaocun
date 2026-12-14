<?php
/**
 * 报价单导出 Excel（方案A，2026-11-04）
 *
 * 产出的 .xlsx 版式仿照打印模板「产品项目方案单」：
 *   黑色抬头带（标题+公司名/地址）→ TO 客户 → 日期/电话/联系人 → 橙色导语
 *   → 明细表（蓝表头、商品图内嵌）→ 合计区（货款小计/押金/税额，口径与详情页一致）
 *   → 橙色大小写合计条 → 橙色备注块
 *
 * 权限/归属口径与 quote_view.php 完全一致：sales_quote + 非管理员只能导自己的单。
 * 注意：打印模板是用户可改的 HTML，Excel 版式是固定复刻"当前默认版式"，
 *      用户在打印模板里做的自定义修改不会带到 Excel（做不到通用解析 HTML→Excel）。
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/migration.php';
require_once __DIR__ . '/../../includes/xlsx_rich.php';
require_permission('sales_quote');
$pdo = getDB();
run_migrations();
$id = intval($_GET['id'] ?? 0);

// ---- 取数与 quote_view.php 同款 ----
$stmt = $pdo->prepare("SELECT q.*, c.name as customer_name, c.phone as customer_phone, c.address as customer_address, c.contact as customer_contact, u.real_name as employee_name, u.phone as employee_phone FROM sales_quotes q LEFT JOIN customers c ON q.customer_id=c.id LEFT JOIN users u ON q.employee_id=u.id WHERE q.id=?");
$stmt->execute([$id]);
$quote = $stmt->fetch();
if (!$quote) { die('报价单不存在'); }
// 非admin用户只能导出自己的记录
if ($_SESSION['user_role'] !== 'admin' && ($quote['user_id'] ?? 0) != get_user_id()) { die('无权导出此记录'); }

$stmt2 = $pdo->prepare("SELECT i.*, p.name as product_name, p.sku, p.spec, p.image as product_image, p.description as product_description, u.name as unit_name FROM sales_quote_items i LEFT JOIN products p ON i.product_id=p.id LEFT JOIN units u ON p.unit_id=u.id WHERE i.quote_id=? ORDER BY i.id");
$stmt2->execute([$id]);
$items = $stmt2->fetchAll();
// 押金按「行总额」展示（数量×单位押金），口径见 quote_view.php:19-28
foreach ($items as $k => $it) {
    $items[$k]['deposit_row_total'] = round(
        floatval($it['quantity']) * floatval($it['deposit_price'] ?? 0), 2
    );
}
// 商品被物理删除的历史明细兜底名称，保证行不消失、金额对得上
foreach ($items as $k => $it) {
    if ($it['product_name'] === null || $it['product_name'] === '') {
        $items[$k]['product_name'] = '商品已删除(ID:' . intval($it['product_id']) . ')';
    }
}

$isRental = intval($quote['has_rental'] ?? 0);
// 「带采购」（2026-11-09）：采购价是商品档案定价快照（只读），仅内部参考。
// 打印/PDF 不带采购列；Excel 导出（本页）由详情页下拉决定：?purchase=1 带采购价+毛利，
// ?purchase=0 出对客版；不传参数时沿用单据的 has_purchase（兼容旧链接/收藏）
$isPurchase = isset($_GET['purchase'])
    ? (intval($_GET['purchase']) === 1 ? 1 : 0)
    : intval($quote['has_purchase'] ?? 0);
$taxRate  = floatval($quote['tax_rate'] ?? 0);
// 费用明细 + 整单优惠（2026-11-04）：Excel 版必须与详情页/PDF 同口径，否则两个文件数字打架
require_once __DIR__ . '/../../includes/doc_fees.php';
$fees         = doc_fees_get('quote', $id);
$feesTotal    = doc_fees_total($fees);
$discount     = floatval($quote['discount_amount'] ?? 0);
$feePrintMode = intval($quote['fee_print_mode'] ?? 1) === 0 ? 'total' : 'detail';
$sum = calc_doc_amounts(array_map(function ($it) {
    return [
        'qty'     => $it['quantity'],
        'price'   => $it['price'],
        'deposit' => $it['deposit_price'] ?? 0,
        'purchase' => $it['purchase_price'] ?? 0,
    ];
}, $items), $taxRate, $feesTotal, $discount, intval($quote['tax_mode'] ?? 1), intval($quote['fee_tax'] ?? 0), doc_fees_cost_total($fees));
$taxRateText = rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.');
// 税额算法标注（2026-11-10）：价内税在合计区标出，避免与打印/发票口径对不上时无从排查
$taxModeLabel = (intval($quote['tax_mode'] ?? 1) === 2) ? '·价内' : '';

$companyName = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_name'")->fetchColumn() ?: SITE_NAME;
$companyAddress = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_address'")->fetchColumn() ?: '';

/** 人民币大写（与打印 JS 的 numToCny 同口径） */
function rmb_upper($num) {
    $num = round(floatval($num), 2);
    if (abs($num) < 0.005) return '零元整';
    $sign = $num < 0 ? '负' : '';
    $num = abs($num);
    $int = (int)floor($num);
    $fen = (int)round(($num - $int) * 100);
    $digits = ['零','壹','贰','叁','肆','伍','陆','柒','捌','玖'];
    $units  = ['','拾','佰','仟'];
    $groups = ['','万','亿'];
    $res = $sign;
    if ($int > 0) {
        $secs = [];
        $v = $int;
        while ($v > 0) { $secs[] = $v % 10000; $v = intdiv($v, 10000); }
        $parts = [];
        for ($i = count($secs) - 1; $i >= 0; $i--) {
            $s = $secs[$i];
            if ($s == 0) continue;
            $str = '';
            $needZero = false;
            for ($p = 3; $p >= 0; $p--) {
                $d = intdiv($s, 10 ** $p) % 10;
                if ($d == 0) {
                    if ($str !== '') $needZero = true;
                } else {
                    if ($needZero) { $str .= '零'; $needZero = false; }
                    $str .= $digits[$d] . $units[$p];
                }
            }
            // 组间补零：如 10001 → 壹万零壹
            if ($parts && $s < 1000) $str = '零' . $str;
            $parts[] = $str . $groups[$i];
        }
        $res .= implode('', $parts) . '元';
    }
    if ($fen == 0) {
        $res .= '整';
    } else {
        $jiao = intdiv($fen, 10);
        $f = $fen % 10;
        if ($jiao > 0) $res .= $digits[$jiao] . '角';
        elseif ($int > 0) $res .= '零';
        if ($f > 0) $res .= $digits[$f] . '分';
        else $res .= '整';
    }
    return $res;
}

// ================= 版面搭建 =================
$x = new xlsx_rich();

// 列布局（字符宽度）。有出租时在「价格」后插一列「押金」
// 0编码 1产品图片 2产品名称 3描述 4价格 [5押金] 数量 金额
$colW = [10, 16, 16, 45, 12];
if ($isRental) $colW[] = 12;
if ($isPurchase) { $colW[] = 12; $colW[] = 12; } // 采购价/采购金额（内部参考）
$colW[] = 8;   // 数量
$colW[] = 12;  // 金额
$last = count($colW) - 1;         // 金额列下标
$qtyCol = $last - 1;
foreach ($colW as $ci => $w) $x->colWidth($ci, $w);

// ---- 样式（颜色与打印模板一致：黑抬头 / 橙导语 #FFC000 / 蓝表头 #1E6BB8）----
$stTitle    = $x->style(['size' => 22, 'bold' => 1, 'color' => 'FFFFFF', 'bg' => '000000', 'halign' => 'left']);
$stCompany  = $x->style(['size' => 14, 'bold' => 1, 'color' => 'FFFFFF', 'bg' => '000000', 'halign' => 'right']);
$stCompany2 = $x->style(['size' => 10, 'color' => 'FFFFFF', 'bg' => '000000', 'halign' => 'right']);
$stTo       = $x->style(['size' => 12, 'bold' => 1, 'halign' => 'left']);
$stInfo     = $x->style(['size' => 11, 'halign' => 'left']);
$stLead     = $x->style(['size' => 12, 'bold' => 1, 'bg' => 'FFC000', 'border' => 'all', 'halign' => 'left']);
$stHead     = $x->style(['size' => 12, 'bold' => 1, 'color' => 'FFFFFF', 'bg' => '1E6BB8', 'border' => 'all', 'halign' => 'center']);
$stCell     = $x->style(['size' => 11, 'border' => 'all', 'halign' => 'center', 'valign' => 'center', 'wrap' => 1]);
$stName     = $x->style(['size' => 11, 'border' => 'all', 'halign' => 'left', 'valign' => 'center', 'wrap' => 1]);
$stDesc     = $x->style(['size' => 10, 'border' => 'all', 'halign' => 'left', 'valign' => 'top', 'wrap' => 1]);
$stMoney    = $x->style(['size' => 11, 'border' => 'all', 'halign' => 'center', 'valign' => 'center', 'fmt' => 'money']);
$stLabel    = $x->style(['size' => 11, 'border' => 'all', 'halign' => 'right', 'valign' => 'center']);
$stLabelB   = $x->style(['size' => 11, 'border' => 'all', 'halign' => 'right', 'valign' => 'center', 'bold' => 1]);
$stSum      = $x->style(['size' => 11, 'border' => 'all', 'halign' => 'center', 'valign' => 'center', 'fmt' => 'money', 'bold' => 1]);
$stGrand    = $x->style(['size' => 12, 'border' => 'all', 'halign' => 'center', 'valign' => 'center', 'fmt' => 'money', 'bold' => 1, 'color' => 'C00000']);
$stLower    = $x->style(['size' => 12, 'bold' => 1, 'bg' => 'FFC000', 'border' => 'all', 'halign' => 'left', 'valign' => 'center']);
$stUpper    = $x->style(['size' => 12, 'bold' => 1, 'bg' => 'FFC000', 'border' => 'all', 'halign' => 'left', 'valign' => 'center']);
$stRemark   = $x->style(['size' => 11, 'bg' => 'FFC000', 'border' => 'all', 'halign' => 'left', 'valign' => 'top', 'wrap' => 1]);

// ---- 黑色抬头带（三行模拟打印模板的黑底横幅）----
$x->mergeCell(0, 0, 0, $last, '产品项目方案单', $stTitle);
$x->rowHeight(0, 30);
$x->mergeCell(1, 0, 1, $last, $companyName, $stCompany);
$x->rowHeight(1, 22);
$r = 2;
if ($companyAddress !== '') {
    $x->mergeCell($r, 0, $r, $last, $companyAddress, $stCompany2);
    $x->rowHeight($r, 16);
    $r++;
}

// ---- 客户信息 ----
$x->mergeCell($r, 0, $r, $last, 'TO：' . ($quote['customer_name'] ?: '—'), $stTo);
$x->rowHeight($r, 20);
$r++;
$x->mergeCell($r, 0, $r, $last,
    // 注意：bill_date 只是打印模板的占位符，表里真正的列叫 quote_date（quote_view.php:265 同口径）
    '报价日期：' . ($quote['quote_date'] ?: substr((string)$quote['created_at'], 0, 10))
    . '　　电话：' . ($quote['customer_phone'] ?: '—')
    . '　　联系人：' . ($quote['customer_contact'] ?: '—'), $stInfo);
$x->rowHeight($r, 18);
$r++;

// ---- 橙色导语 ----
$x->mergeCell($r, 0, $r, $last, '感谢您对本公司的支持与信赖，贵公司所需产品报价如下：', $stLead);
$x->rowHeight($r, 20);
$r++;

// ---- 表头 ----
// 价格列（2026-11-11 替换式）：勾含税时换成「含税价格」，与详情页/打印同口径，客户能对上金额
$head = ['编码', '产品图片', '产品名称', '描述', $taxRate > 0 ? '含税价格' : '价格'];
if ($isRental) $head[] = '押金';
if ($isPurchase) { $head[] = '采购价'; $head[] = '采购金额'; }
$head[] = '数量';
$head[] = '金额';
foreach ($head as $ci => $h) $x->cell($r, $ci, $h, $stHead);
$x->rowHeight($r, 24);
$r++;

// ---- 明细行（图片列内嵌商品图，行高按图/描述撑开）----
$root = realpath(__DIR__ . '/../../') . DIRECTORY_SEPARATOR;
if (!$items) {
    $x->mergeCell($r, 0, $r, $last, '暂无明细数据', $stCell);
    $x->rowHeight($r, 22);
    $r++;
} else {
    foreach ($items as $it) {
        // 图片：uploads 相对路径 → 项目根绝对路径；读不到/不识别就留空格（保留边框）
        $imgH = 0;
        if (!empty($it['product_image'])) {
            $abs = $root . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $it['product_image']), DIRECTORY_SEPARATOR);
            $abs = realpath($abs);
            if ($abs && is_file($abs)) {
                // 图片列 16 字符 ≈ 117px，扣掉左右内边距后可用 108px；
                // fit='width' → 所有图片统一 108px 宽，高度按原图比例（行高跟着变）
                $res = $x->image($r, 1, $abs, 108, 0, 'width');
                if ($res) $imgH = $res['h'];
            }
        }
        // 描述行数估算（描述列 45 字符 ≈ 22 个中文字/行），用于撑行高让文字不被裁
        $dLines = 0;
        $desc = (string)($it['product_description'] ?? '');
        foreach (preg_split('/\r\n|\r|\n/', $desc) as $seg) {
            $dLines += max(1, (int)ceil(mb_strlen($seg) / 22));
        }
        $nLines = max(1, (int)ceil(mb_strlen((string)$it['product_name']) / 7));
        $ht = max($imgH ? $imgH * 0.75 + 6 : 0, $dLines * 14 + 6, $nLines * 15 + 6, 26);
        $x->rowHeight($r, $ht);

        $x->cell($r, 0, (string)($it['sku'] ?? ''), $stCell);
        $x->cell($r, 1, '', $stCell);
        $x->cell($r, 2, (string)$it['product_name'], $stName);
        $x->cell($r, 3, $desc, $stDesc);
        // 价格列（2026-11-11 替换式）：勾含税时显示含税单价（金额列仍是存库价税合计，为权威口径）
        $x->cell($r, 4, round($taxRate > 0 ? calc_tax_row_amount(floatval($it['price']), 1, $taxRate, intval($quote['tax_mode'] ?? 1)) : floatval($it['price']), 2), $stMoney);
        $ci = 5;
        if ($isRental) {
            $x->cell($r, $ci++, round(floatval($it['deposit_row_total']), 2), $stMoney);
        }
        if ($isPurchase) {
            $x->cell($r, $ci++, round(floatval($it['purchase_price']), 2), $stMoney);
            $x->cell($r, $ci++, round(floatval($it['quantity']) * floatval($it['purchase_price']), 2), $stMoney);
        }
        $x->cell($r, $ci++, intval($it['quantity']), $stCell);
        $x->cell($r, $ci, round(floatval($it['amount']), 2), $stMoney);
        $r++;
    }
}

// ---- 合计区（口径与详情页/打印一致：押金不计入货款，税额单列）----
$addTotal = function ($label, $value, $stL, $stV) use ($x, &$r, $last) {
    $x->mergeCell($r, 0, $r, $last - 1, $label, $stL);
    $x->cell($r, $last, round(floatval($value), 2), $stV);
    $x->rowHeight($r, 20);
    $r++;
};
if ($taxRate > 0)      $addTotal('货款小计', $sum['goods'], $stLabel, $stSum);
if ($isRental)         $addTotal('押金合计（押金需退还，不计入货款）', $sum['deposit'], $stLabel, $stSum);
if ($isPurchase)       $addTotal('采购合计（内部参考，不计入货款）', $sum['purchase'], $stLabel, $stSum);
if ($taxRate > 0)      $addTotal('税额（税率' . $taxRateText . $taxModeLabel . '%）', $sum['tax'], $stLabel, $stSum);
// 价税合计（商品）：费用/优惠为 0 且不含税时不显示，与打印模板的显隐一致
if ($taxRate > 0 || $sum['fees'] > 0 || $sum['discount'] > 0) {
    $addTotal('价税合计（商品）', $sum['subtotal'], $stLabel, $stSum);
}
// 费用明细：逐项列出 / 只显示合计一行（跟随报价单的「费用打印方式」）。
// 费用计税单（2026-11-10 Q3）：逐行/其他费用也显示含税金额（与费用合计、应收总计一致）
if ($feesTotal > 0) {
    $feeTaxed = intval($quote['fee_tax'] ?? 0) === 1;
    if ($feePrintMode === 'detail') {
        foreach ($fees as $f) {
            $label = '费用：' . $f['fee_name'] . (!empty($f['remark']) ? '（' . $f['remark'] . '）' : '');
            $amt = $feeTaxed ? calc_tax_row_amount(floatval($f['amount']), 1, $taxRate, intval($quote['tax_mode'] ?? 1)) : floatval($f['amount']);
            $addTotal($label, $amt, $stLabel, $stSum);
        }
    } else {
        $addTotal('其他费用', $sum['fees'], $stLabel, $stSum);
    }
    $addTotal('费用合计' . ($feeTaxed ? '（含税）' : ''), $sum['fees'], $stLabel, $stSum);
}
if ($sum['discount'] > 0) {
    $dReason = trim((string)($quote['discount_reason'] ?? ''));
    $addTotal('整单优惠' . ($dReason !== '' ? '（' . $dReason . '）' : ''), -$sum['discount'], $stLabel, $stSum);
}
$addTotal('本单合计总金额', $sum['grand'], $stLabelB, $stGrand);
// 预计毛利（2026-12-01 口径B）= 不含税货款 − 整单优惠 − 采购合计 + 费用差价（费用收入−实际成本）。
// 销项税不是收入，必须从货款里剔掉（= 价税合计 − 税额）；押金不是收入不计入。
// 与 quote_form.php / quote_view.php 同口径；负数用红色大写合计样式标出
if ($isPurchase) {
    $profitGoods = $sum['goods'] ?? ($sum['subtotal'] - $sum['tax']);
    $profit = round($profitGoods - $sum['discount'] - $sum['purchase'] + ($sum['fees_net'] ?? 0), 2);
    $addTotal('预计毛利（货款−优惠−采购+费用差价）', $profit, $stLabelB, $profit < 0 ? $stGrand : $stSum);
}

// ---- 橙色大小写合计条（左小写右大写，与打印一致）----
$half = (int)floor(($last + 1) / 2) - 1;   // 左半段最后列
$x->mergeCell($r, 0, $r, $half, '小写合计（人民币）：¥' . number_format($sum['grand'], 2), $stLower);
$x->mergeCell($r, $half + 1, $r, $last, '大写合计（人民币）：' . rmb_upper($sum['grand']), $stUpper);
$x->rowHeight($r, 22);
$r++;

// ---- 橙色备注块 ----
$remark = trim((string)($quote['remark'] ?? ''));
$rmLines = 1 + substr_count($remark, "\n") + (int)(mb_strlen($remark) / 40);
$x->mergeCell($r, 0, $r, $last, '备注：' . ($remark !== '' ? $remark : '无'), $stRemark);
$x->rowHeight($r, max(24, $rmLines * 15 + 8));

$x->download('报价单_' . $quote['bill_no'] . '.xlsx');
