/**
 * 单据金额计算（销售报价单 / 销售订单 共用）
 *
 * ⚠️ 口径与后端 includes/functions.php 的 calc_doc_amounts() 【严格一致】，
 *    改了这边必须同步改那边，否则前端预览的数字和保存后回显的数字会差几分钱：
 *      行金额   = 数量 × 单价 × (1 + 税率)     ← 押金不参与；价内税（taxMode=2）时改为 ÷(1−税率)
 *      总金额   = Σ 行金额（价税合计）
 *      押金合计 = Σ (数量 × 单位押金)          ← 单独列示，不计入总金额
 *      本单合计 = 总金额 + 押金合计            ← 对客户的应收总数（grand）
 *
 * ⚠️ 两套口径并存（2026-10-26 拍板）：
 *      total = 财务口径 → 写入 total_amount、收款核销、应收、业绩统计
 *      grand = 对客口径 → 展示、打印小写大写、合同金额、合同转订单额度
 *
 * 后端保存时会重算一遍并以库里的为准，这里算出来的只用于界面实时预览。
 * 使用方：modules/sales/quote_form.php、modules/sales/order_form.php
 */
if (typeof DOC_TAX_PRESETS === 'undefined') {
    var DOC_TAX_PRESETS = [1, 3, 6, 9, 13, 15];
}

/** 四舍五入到 2 位。JS 没有 PHP 的 round($x, 2)，统一走这里避免各处写法不同 */
function docRound2(n) {
    return Math.round((parseFloat(n) || 0) * 100) / 100;
}

/**
 * 收集明细行数据
 * 依赖的 class：.editable-row（行）、.qty-input（数量）、.price-input（单价）、.deposit-input（押金）
 * #emptyRow 是 display:none 的占位行但也带 .editable-row，必须排除，否则多算一行 0 值
 */
function docCollectRows() {
    var rows = [];
    document.querySelectorAll('.editable-row').forEach(function (tr) {
        if (tr.style && tr.style.display === 'none') return;
        var q = tr.querySelector('.qty-input');
        var p = tr.querySelector('.price-input');
        if (!q || !p) return;
        var d = tr.querySelector('.deposit-input');
        // purchase：采购价快照（报价单「带采购」用，订单表单没有该输入框，恒为 0，无影响）
        var pu = tr.querySelector('.purchase-input');
        rows.push({
            qty: parseFloat(q.value) || 0,
            price: parseFloat(p.value) || 0,
            deposit: d ? (parseFloat(d.value) || 0) : 0,
            purchase: pu ? (parseFloat(pu.value) || 0) : 0
        });
    });
    return rows;
}

/**
 * 汇总，与 calc_doc_amounts() 一一对应
 * @param {Array} rows 明细行
 * @param {number} taxRate 税率%
 * @param {number} [fees] 费用合计【原值】（费用计税时为不含税价，由本函数算含税；否则为含税原值直加）
 * @param {number} [discount] 整单优惠（正数=减免额，只减商品部分）
 * @param {number} [taxMode] 税额算法：1=价外税 ×(1+税率)（默认）2=价内税 ÷(1−税率)
 * @param {number} [feeTax] 费用是否计税：1=费用按税率/算法算含税、费用税并入税额（2026-11-10）
 * 返回 {goods, tax, subtotal, fees, fees_raw, discount, total, deposit, grand}
 * fees/discount/taxMode/feeTax 省略时行为与改造前完全一致（subtotal === 老的 total）
 */
function docCalcAmounts(rows, taxRate, fees, discount, taxMode, feeTax, feesCost) {
    var rate = (parseFloat(taxRate) || 0) / 100;
    if (rate < 0) rate = 0;
    var goods = 0, subtotal = 0, deposit = 0, purchase = 0;
    feesCost = docRound2(parseFloat(feesCost) || 0);
    if (feesCost < 0) feesCost = 0;
    rows.forEach(function (r) {
        goods += r.qty * r.price;
        // 行金额与 PHP 的 calc_tax_row_amount() 同一套公式：价外 ×(1+r) / 价内 ÷(1−r)
        subtotal += docRowAmount(r.qty, r.price, taxRate, taxMode); // 逐行保留 2 位再累加，与 PHP 顺序一致
        deposit += r.qty * r.deposit;
        purchase += (parseFloat(r.purchase) || 0) * r.qty;
    });
    goods = docRound2(goods);
    subtotal = docRound2(subtotal);   // 商品价税合计
    deposit = docRound2(deposit);
    purchase = docRound2(purchase);   // 采购合计（内部参考，不进 total/grand）

    fees = docRound2(fees || 0);
    if (fees < 0) fees = 0;
    var feesRaw = fees;   // 费用原值（不含税输入）
    if (parseInt(feeTax, 10) === 1 && fees > 0) {
        fees = docRowAmount(fees, 1, taxRate, taxMode);   // 费用按税率/算法算成含税，与 PHP 同一套公式
    }
    discount = docRound2(discount || 0);
    if (discount < 0) discount = 0;
    if (discount > subtotal) discount = subtotal;   // 优惠最多把货款含税额减到 0

    var totalAll = docRound2(subtotal + fees - discount);   // 应收总计
    return {
        goods: goods,
        // 税额 = 商品税 + 费用税（费用计税时），倒挤保证「价税合计 + 费用含税」= 应收总计
        tax: docRound2(subtotal - goods + (fees - feesRaw)),
        subtotal: subtotal,
        fees: fees,           // 费用合计（计税时=含税值）
        fees_raw: feesRaw,    // 费用原值（不含税输入）
        discount: discount,
        total: totalAll,
        deposit: deposit,
        purchase: purchase, // 采购合计（内部参考，不进 total/grand）
        // 费用差价（2026-12-01 口径B升级）：不含税收入 − 实际成本。
        // 毛利 = goods − discount − purchase + fees_net（与后端 calc_doc_amounts() 同口径）
        fees_net: docRound2(feesRaw - feesCost),
        grand: docRound2(totalAll + deposit) // 本单合计总金额 = 应收总计 + 押金（对客口径）
    };
}

/**
 * 单行金额（含税、不含押金）
 * taxMode 1=价外税 ×(1+税率)（默认，兼容所有现有调用）2=价内税 ÷(1−税率)。
 * 与后端 calc_tax_row_amount() 同一套公式；价内税率 ≥100% 按 99.99% 兜底防除零
 */
function docRowAmount(qty, price, taxRate, taxMode) {
    var rate = (parseFloat(taxRate) || 0) / 100;
    if (rate < 0) rate = 0;
    var base = (parseFloat(qty) || 0) * (parseFloat(price) || 0);
    if (parseInt(taxMode, 10) === 2) {
        if (rate >= 1) rate = 0.9999;
        return docRound2(base / (1 - rate));
    }
    return docRound2(base * (1 + rate));
}

/** 千分位金额显示，与 PHP 的 format_money() 观感保持一致 */
function docMoney(n) {
    var v = docRound2(n);
    var s = v.toFixed(2).split('.');
    s[0] = s[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return s.join('.');
}
