/**
 * 单据费用明细 + 整单优惠 的前端交互（报价单 / 销售订单 / 出库单共用）
 *
 * 约定：
 *   - 费用行的名称输入框 name="fee_name[]"，金额 name="fee_amount[]"，备注 name="fee_remark[]"
 *   - 整单优惠输入框 id="docDiscountAmount"
 *   - 页面自己的重算函数注册为 window.docRecalc（没有就尝试 calcTotal / calcTotals）
 */
(function () {
    'use strict';

    function pickRecalc() {
        if (typeof window.docRecalc === 'function') return window.docRecalc;
        if (typeof window.calcTotal === 'function') return window.calcTotal;
        if (typeof window.calcTotals === 'function') return window.calcTotals;
        return null;
    }

    /** 费用合计（元，两位小数） */
    window.docFeeSum = function () {
        var sum = 0;
        var inputs = document.querySelectorAll('#feeBody .fee-amount');
        for (var i = 0; i < inputs.length; i++) {
            var v = parseFloat(inputs[i].value);
            if (!isNaN(v) && v > 0) sum += v;
        }
        return Math.round(sum * 100) / 100;
    };

    /** 费用实际成本合计（2026-12-01 口径B升级：毛利 = 货款 − 优惠 − 采购 + 费用差价） */
    window.docFeeCostSum = function () {
        var sum = 0;
        var inputs = document.querySelectorAll('#feeBody .fee-cost');
        for (var i = 0; i < inputs.length; i++) {
            var v = parseFloat(inputs[i].value);
            if (!isNaN(v) && v > 0) sum += v;
        }
        return Math.round(sum * 100) / 100;
    };

    /** 整单优惠金额（元，正数） */
    window.docDiscountValue = function () {
        var el = document.getElementById('docDiscountAmount');
        if (!el) return 0;
        var v = parseFloat(el.value);
        if (isNaN(v) || v < 0) return 0;
        return Math.round(v * 100) / 100;
    };

    /** 刷新费用小计文案 + 触发页面合计重算 */
    window.docFeeRecalc = function () {
        var label = document.getElementById('feeSumLabel');
        if (label) label.textContent = '¥' + window.docFeeSum().toFixed(2);
        var fn = pickRecalc();
        if (fn) fn();
    };

    /** 追加一行费用 */
    window.docFeeAddRow = function (name, amount) {
        var body = document.getElementById('feeBody');
        if (!body) return;
        var tr = document.createElement('tr');
        tr.className = 'fee-row';
        tr.innerHTML =
            '<td><input type="text" class="form-control" name="fee_name[]" list="docFeeItemList" value="' + esc(name || '') + '" placeholder="选择或输入费用名称" maxlength="50"></td>' +
            '<td><input type="number" class="form-control fee-amount" name="fee_amount[]" value="' + esc(amount || '') + '" step="0.01" min="0" placeholder="0.00" oninput="docFeeRecalc()"></td>' +
            '<td><input type="number" class="form-control fee-cost" name="fee_cost[]" value="" step="0.01" min="0" placeholder="0.00" title="实际付出的成本（如实际运费），选填；用于毛利核算（收入−成本）" oninput="docFeeRecalc()"></td>' +
            '<td><input type="text" class="form-control" name="fee_remark[]" value="" placeholder="选填" maxlength="200"></td>' +
            '<td><button type="button" class="btn btn-sm btn-outline" onclick="docFeeRemoveRow(this)" title="删除此行">×</button></td>';
        body.appendChild(tr);
        window.docFeeRecalc();
    };

    /** 清空所有费用行，只留一行空白（打开"新增"弹窗时复位用） */
    window.docFeeClear = function () {
        var body = document.getElementById('feeBody');
        if (!body) return;
        body.innerHTML = '';
        window.docFeeAddRow();
    };

    /** 删除一行（至少保留一行空行，避免整块消失） */
    window.docFeeRemoveRow = function (btn) {
        var tr = btn.closest('tr');
        if (!tr) return;
        var body = document.getElementById('feeBody');
        tr.parentNode.removeChild(tr);
        if (body && !body.querySelector('.fee-row')) {
            window.docFeeAddRow();
        } else {
            window.docFeeRecalc();
        }
    };

    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    document.addEventListener('DOMContentLoaded', function () {
        var d = document.getElementById('docDiscountAmount');
        if (d) d.addEventListener('input', window.docFeeRecalc);
        window.docFeeRecalc();
    });
})();
