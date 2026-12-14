<?php
/**
 * 单据费用明细（运费 / 安装费 / 调试费 / 培训费…）+ 整单优惠 的公共层
 *
 * 口径（务必与 calc_doc_amounts() 保持一致）：
 *   货款小计 goods    = Σ(数量 × 单价)                ← 不含任何费用
 *   商品税额 tax      = Σ round(数量×单价×(1+税率)) − goods
 *   商品价税合计      = goods + tax                    ← 原 sum['total']
 *   费用合计 fees     = Σ 费用行金额                   ← 默认含税原值直加（fee_tax=0，老单据口径）；
 *                       fee_tax=1 时费用行是不含税价，按单据税率/算法算成含税、费用税额并入税额行
 *   整单优惠 discount = discount_amount                ← 只减商品部分，不超过 goods+tax
 *   应收总计 total    = goods + tax + fees − discount   ← 写进 *_amount 字段（收款核销读它）
 *   押金合计 deposit  = Σ(数量 × 单位押金)              ← 不参与费用、不参与优惠
 *   本单合计 grand    = total + deposit
 *
 * 费用行存在独立表 doc_fees，**不进商品明细**，所以对库存/出库/商品排行零影响。
 */

/** 取费用项目预设（管理员在「系统设置 → 费用项目」维护），返回名称数组 */
function get_fee_item_names($onlyActive = true)
{
    static $cache = [];
    $key = $onlyActive ? '1' : '0';
    if (isset($cache[$key])) return $cache[$key];

    $names = [];
    try {
        $sql = "SELECT name FROM fee_items" . ($onlyActive ? " WHERE status=1" : "") . " ORDER BY sort, id";
        foreach (getDB()->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $names[] = (string)$n;
        }
    } catch (Exception $e) {
        // 表还没建（迁移未跑）时退回内置默认，保证页面不炸
        $names = ['运费', '安装费', '调试费', '培训费', '吊装费', '备件费', '其他费用'];
    }
    return $cache[$key] = $names;
}

/** 读某张单据的费用行 */
function doc_fees_get($docType, $docId)
{
    $docId = intval($docId);
    if ($docId <= 0) return [];
    try {
        $st = getDB()->prepare("SELECT * FROM doc_fees WHERE doc_type=? AND doc_id=? ORDER BY sort, id");
        $st->execute([(string)$docType, $docId]);
        return $st->fetchAll();
    } catch (Exception $e) {
        return [];
    }
}

/** 费用合计 */
function doc_fees_total($rows)
{
    $sum = 0.0;
    foreach ((array)$rows as $r) $sum += floatval($r['amount'] ?? 0);
    return round($sum, 2);
}

/**
 * 费用实际成本合计（2026-12-01 口径B升级）：毛利 = 不含税货款 − 优惠 − 采购 + (费用收入 − 费用成本)。
 * 成本填的是付出去的真实金额（如实际运费），与 amount（向客户收的）分开记
 */
function doc_fees_cost_total($rows)
{
    $sum = 0.0;
    foreach ((array)$rows as $r) $sum += floatval($r['cost'] ?? 0);
    return round($sum, 2);
}

/**
 * 从 POST 收集费用行。约定表单字段：fee_name[] / fee_amount[] / fee_cost[] / fee_remark[]
 * 返回 ['rows'=>[['name','amount','cost','remark'],...], 'error'=>''] —— 空行自动丢弃，金额必须 > 0；
 * cost 选填，空/0/非法值一律按 0（不填成本 = 该项费用差价按 0 核算，毛利不会虚增）
 */
function doc_fees_from_post()
{
    $names   = isset($_POST['fee_name']) ? (array)$_POST['fee_name'] : [];
    $amounts = isset($_POST['fee_amount']) ? (array)$_POST['fee_amount'] : [];
    $costs   = isset($_POST['fee_cost']) ? (array)$_POST['fee_cost'] : [];
    $remarks = isset($_POST['fee_remark']) ? (array)$_POST['fee_remark'] : [];

    $rows = [];
    $count = max(count($names), count($amounts));
    for ($i = 0; $i < $count; $i++) {
        $name   = trim((string)($names[$i] ?? ''));
        $amount = trim((string)($amounts[$i] ?? ''));
        $cost   = trim((string)($costs[$i] ?? ''));
        $remark = trim((string)($remarks[$i] ?? ''));

        // 整行都空 → 用户删行留下的空位，直接跳过
        if ($name === '' && ($amount === '' || floatval($amount) == 0.0)) continue;

        if ($name === '') return ['rows' => [], 'error' => '第 ' . ($i + 1) . ' 项费用没有填写名称'];
        if (function_exists('mb_substr')) $name = mb_substr($name, 0, 50, 'UTF-8');
        if ($amount === '' || !is_numeric($amount)) return ['rows' => [], 'error' => '费用「' . $name . '」的金额填写不正确'];
        if (floatval($amount) <= 0) return ['rows' => [], 'error' => '费用「' . $name . '」的金额必须大于 0'];
        if (floatval($amount) > 99999999) return ['rows' => [], 'error' => '费用「' . $name . '」的金额超出上限'];

        if (function_exists('mb_substr')) $remark = mb_substr($remark, 0, 200, 'UTF-8');
        $costVal = ($cost !== '' && is_numeric($cost) && floatval($cost) > 0) ? round(floatval($cost), 2) : 0.0;
        $rows[] = ['name' => $name, 'amount' => round(floatval($amount), 2), 'cost' => $costVal, 'remark' => $remark];
    }
    return ['rows' => $rows, 'error' => ''];
}

/** 整单优惠金额（正数=减免额） */
function doc_discount_from_post()
{
    $v = isset($_POST['discount_amount']) ? trim((string)$_POST['discount_amount']) : '';
    if ($v === '') return 0.0;
    if (!is_numeric($v) || floatval($v) < 0) return 0.0;
    return round(floatval($v), 2);
}

/** 保存费用行（先删后插，整组覆盖） */
function doc_fees_save($docType, $docId, $rows)
{
    $docId = intval($docId);
    if ($docId <= 0) return;
    $pdo = getDB();
    $pdo->prepare("DELETE FROM doc_fees WHERE doc_type=? AND doc_id=?")->execute([(string)$docType, $docId]);
    if (!$rows) return;
    $st = $pdo->prepare("INSERT INTO doc_fees (doc_type, doc_id, fee_name, amount, cost, remark, sort) VALUES (?,?,?,?,?,?,?)");
    $sort = 0;
    foreach ($rows as $r) {
        $st->execute([(string)$docType, $docId, $r['name'], $r['amount'], floatval($r['cost'] ?? 0), $r['remark'] ?? '', $sort += 10]);
    }
}

/** 单据间复制费用行（报价→订单→出库、报价→合同） */
function doc_fees_copy($fromType, $fromId, $toType, $toId)
{
    $rows = doc_fees_get($fromType, $fromId);
    if (!$rows) return 0;
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['name' => $r['fee_name'], 'amount' => floatval($r['amount']), 'cost' => floatval($r['cost'] ?? 0), 'remark' => (string)$r['remark']];
    }
    doc_fees_save($toType, $toId, $out);
    return count($out);
}

/* ============================================================
 *  表单渲染（报价 / 订单 / 出库共用）
 * ============================================================ */

/**
 * 费用明细录入块。$rows 为已保存的费用行（编辑时回填），$names 为预设项目。
 * 返回 HTML 字符串；配套 JS 在 assets/js/doc-fees.js
 */
function doc_fees_form_html($rows = [], $names = null)
{
    if ($names === null) $names = get_fee_item_names();
    $rows = array_values((array)$rows);

    $h = '';
    $h .= '<div class="fee-block" style="margin-top:16px;">';
    $h .= '  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;">';
    $h .= '    <div><strong>费用明细</strong> <span style="color:#888;font-size:12px;">运费 / 安装费 / 调试费等，只计入合计，不进商品明细、不影响库存</span></div>';
    $h .= '    <button type="button" class="btn btn-sm btn-outline" onclick="docFeeAddRow()">+ 添加费用</button>';
    $h .= '  </div>';
    $h .= '  <datalist id="docFeeItemList">';
    foreach ($names as $n) {
        $h .= '<option value="' . htmlspecialchars($n, ENT_QUOTES, 'UTF-8') . '">';
    }
    $h .= '  </datalist>';
    $h .= '  <div class="table-container"><table>';
    $h .= '    <thead><tr><th style="width:240px;">费用项目</th><th style="width:150px;">金额(¥)</th><th style="width:150px;">成本(¥)</th><th>备注</th><th style="width:60px;">操作</th></tr></thead>';
    $h .= '    <tbody id="feeBody">';
    if (!$rows) {
        $h .= doc_fees_form_row_html('', '', 0, '');
    } else {
        foreach ($rows as $r) {
            $h .= doc_fees_form_row_html($r['fee_name'] ?? '', $r['amount'] ?? '', $r['cost'] ?? 0, $r['remark'] ?? '');
        }
    }
    $h .= '    </tbody>';
    $h .= '  </table></div>';
    $h .= '  <div style="text-align:right;margin-top:6px;font-size:13px;">费用合计：<strong id="feeSumLabel">¥0.00</strong></div>';
    $h .= '</div>';
    return $h;
}

/** 单行费用录入（首行由 PHP 预渲染，其余由 JS 复制模板生成）；cost=实际成本（选填，毛利核算用） */
function doc_fees_form_row_html($name, $amount, $cost, $remark)
{
    $amt = ($amount === '' || $amount === null) ? '' : number_format(floatval($amount), 2, '.', '');
    $cst = (floatval($cost) > 0) ? number_format(floatval($cost), 2, '.', '') : '';
    $h  = '<tr class="fee-row">';
    $h .= '<td><input type="text" class="form-control" name="fee_name[]" list="docFeeItemList" value="' . htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8') . '" placeholder="选择或输入费用名称" maxlength="50"></td>';
    $h .= '<td><input type="number" class="form-control fee-amount" name="fee_amount[]" value="' . $amt . '" step="0.01" min="0" placeholder="0.00" oninput="docFeeRecalc()"></td>';
    $h .= '<td><input type="number" class="form-control fee-cost" name="fee_cost[]" value="' . $cst . '" step="0.01" min="0" placeholder="0.00" title="实际付出的成本（如实际运费），选填；用于毛利核算（收入−成本）" oninput="docFeeRecalc()"></td>';
    $h .= '<td><input type="text" class="form-control" name="fee_remark[]" value="' . htmlspecialchars((string)$remark, ENT_QUOTES, 'UTF-8') . '" placeholder="选填" maxlength="200"></td>';
    $h .= '<td><button type="button" class="btn btn-sm btn-outline" onclick="docFeeRemoveRow(this)" title="删除此行">×</button></td>';
    $h .= '</tr>';
    return $h;
}

/* ============================================================
 *  打印渲染（详情页把 HTML 塞进 printData，模板里用 {fee_rows} / {discount_row}）
 * ============================================================ */

/**
 * @param array  $rows 费用行
 * @param string $mode 'detail' 逐项列出 | 'total' 只显示费用合计一行
 * @param string $title 表头文字。出库单的合计行在费用块上方，传「费用明细（已计入合计）」避免被看成二次相加
 * @param float  $taxRate 单据税率%（费用计税单传，用于把费用行显示成含税金额）
 * @param int    $taxMode 单据税额算法 1=价外 2=价内
 * @param int    $feeTax  费用是否计税：1=每行/合计显示含税金额（与应收合计一致，Q3 定稿）；0=原值直显
 */
function doc_fees_print_html($rows, $mode = 'detail', $title = '费用明细', $taxRate = 0, $taxMode = 1, $feeTax = 0)
{
    $rows = array_values((array)$rows);
    if (!$rows) return '';
    // 费用计税时显示含税金额（2026-11-10 Q3）：与合计区的「费用合计」同口径，否则打印出来对不上
    $taxed = function ($amount) use ($taxRate, $taxMode, $feeTax) {
        return $feeTax ? calc_tax_row_amount(floatval($amount), 1, $taxRate, $taxMode) : floatval($amount);
    };
    $total = 0.0;
    foreach ($rows as $r) $total += $taxed($r['amount'] ?? 0);
    $total = round($total, 2);

    $money = function ($n) {
        return '¥' . number_format(floatval($n), 2, '.', ',');
    };

    $tdL = 'border:1px solid #999;padding:4px 6px;';
    $tdR = 'border:1px solid #999;padding:4px 6px;text-align:right;width:32%;';

    $h  = '<table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:6px;">';
    $h .= '<tr style="background:#1E6BB8;color:#fff;">';
    $h .= '<td colspan="2" style="padding:4px 6px;font-weight:bold;">' . htmlspecialchars((string)$title, ENT_QUOTES, 'UTF-8') . '</td></tr>';

    if ($mode === 'total') {
        $h .= '<tr><td style="' . $tdL . '">其他费用</td><td style="' . $tdR . '">' . $money($total) . '</td></tr>';
    } else {
        foreach ($rows as $r) {
            $name = (string)$r['fee_name'];
            if (!empty($r['remark'])) $name .= '（' . $r['remark'] . '）';
            $h .= '<tr><td style="' . $tdL . '">' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</td>';
            $h .= '<td style="' . $tdR . '">' . $money($taxed($r['amount'])) . '</td></tr>';
        }
        $h .= '<tr><td style="' . $tdL . 'font-weight:bold;">费用合计</td>';
        $h .= '<td style="' . $tdR . 'font-weight:bold;">' . $money($total) . '</td></tr>';
    }
    $h .= '</table>';
    return $h;
}

/** 整单优惠打印行；金额为 0 时返回空字符串（不显示） */
function doc_discount_print_html($discount, $reason = '')
{
    $discount = round(floatval($discount), 2);
    if ($discount <= 0) return '';
    $label = '整单优惠';
    if ((string)$reason !== '') $label .= '（' . $reason . '）';
    return '<div style="text-align:right;font-size:13px;padding:4px 2px;color:#c0392b;">'
        . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '：−¥' . number_format($discount, 2, '.', ',')
        . '</div>';
}
