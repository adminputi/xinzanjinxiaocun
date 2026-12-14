<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/migration.php';
require_permission('sales_quote');
$pdo = getDB();
run_migrations();
$id = intval($_GET['id'] ?? 0);

// 打印偏好即时保存（2026-11-13）：详情页改「模板 / 乙方主体预设」下拉后立刻落库，
// 不用回编辑页重存。必须放在 require header.php 之前，否则 JSON 响应前面会混入页面 HTML。
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_print_pref') {
    csrf_verify();
    header('Content-Type: application/json; charset=utf-8');
    try {
        // 归属校验：非管理员只能改自己名下的报价单（与页面查看权限同一口径）
        $stOwn = $pdo->prepare("SELECT user_id FROM sales_quotes WHERE id=?");
        $stOwn->execute([$id]);
        $ownerId = $stOwn->fetchColumn();
        if ($ownerId === false) {
            echo json_encode(['ok' => false, 'msg' => '报价单不存在']);
            exit;
        }
        if (($_SESSION['user_role'] ?? '') !== 'admin' && intval($ownerId) !== get_user_id()) {
            echo json_encode(['ok' => false, 'msg' => '无权操作此报价单']);
            exit;
        }
        $tplId = intval($_POST['print_tpl_id'] ?? 0);
        $spId  = intval($_POST['sign_preset_id'] ?? 0);
        // 0 存 NULL：NULL 表示「按默认规则」，与改造前完全一致（老单据也是 NULL）
        $pdo->prepare("UPDATE sales_quotes SET print_tpl_id=?, sign_preset_id=? WHERE id=?")
            ->execute([$tplId ?: null, $spId ?: null, $id]);
        echo json_encode(['ok' => true]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

require_once __DIR__ . '/../../includes/header.php';

$stmt = $pdo->prepare("SELECT q.*, c.name as customer_name, c.owner_id as customer_owner_id, c.type as customer_type, c.company as customer_company, c.phone as customer_phone, c.address as customer_address, c.contact as customer_contact, u.real_name as employee_name, u.phone as employee_phone FROM sales_quotes q LEFT JOIN customers c ON q.customer_id=c.id LEFT JOIN users u ON q.employee_id=u.id WHERE q.id=?");
$stmt->execute([$id]);
$quote = $stmt->fetch();
if (!$quote) { die('报价单不存在'); }
// 单条归属校验（2026-11-25 与列表同口径）：勾了 sales_view_all 看全部；
// 否则本人创建 或 客户归属本人（此前只认创建人）
if (!sales_doc_owner_ok(intval($quote['user_id'] ?? 0), intval($quote['customer_owner_id'] ?? 0))) { die('无权查看此记录'); }

// 导出 PDF 的默认文件名（2026-11-14）：与合同导出同一套命名规则（doc_pdf_filename 公共函数）
// 个人「丁毅丁总报价-编号」；企业「公司全名+客户名称报价-编号」；全空回落「报价 - 编号」
$pdfFileName = doc_pdf_filename('报价', $quote['customer_name'] ?? '', $quote['customer_type'] ?? '', $quote['customer_company'] ?? '', $quote['bill_no']);

$stmt2 = $pdo->prepare("SELECT i.*, p.name as product_name, p.sku, p.spec, p.image as product_image, p.description as product_description, u.name as unit_name FROM sales_quote_items i LEFT JOIN products p ON i.product_id=p.id LEFT JOIN units u ON p.unit_id=u.id WHERE i.quote_id=? ORDER BY i.id");
$stmt2->execute([$id]);
$items = $stmt2->fetchAll();
// 每行的「押金总额」= 数量 × 单位押金（2026-10-26 用户要求）
// ⚠️ 明细行要显示总额而不是单位押金：库里的 deposit_price 是**单位**押金，
//    直接摆出来客户会误读成「数量 10、押金 ¥500」总共只收 500，实际要收 5000。
//    详情页与打印都显示总额，下方「押金合计」也是按总额累加的，彼此能对上。
//    库里的 deposit_price 仍然是单位押金，不要改它——编辑表单录入的也是单位押金
foreach ($items as $k => $it) {
    $items[$k]['deposit_row_total'] = round(
        floatval($it['quantity']) * floatval($it['deposit_price'] ?? 0), 2
    );
}
// LEFT JOIN 后商品可能已被物理删除（历史单据会留下悬空明细），这里补名称兜底，与 quote_form.php 保持一致：
// 保证详情页与打印时该行不会凭空消失，明细金额之和也才能与主表的 total_amount 对得上
foreach ($items as $k => $it) {
    if ($it['product_name'] === null || $it['product_name'] === '') {
        $items[$k]['product_name'] = '商品已删除(ID:' . intval($it['product_id']) . ')';
    }
}

// 带出租 / 含税（2026-10-26 新增）：详情页的展示口径必须与 quote_form.php 完全一致。
// 用 ?? 兜底：迁移未执行时 has_rental / tax_rate、以及明细的 deposit_price 都还不存在
$isRental = intval($quote['has_rental'] ?? 0);
$taxRate  = floatval($quote['tax_rate'] ?? 0);
// 费用明细 + 整单优惠（2026-11-04）：费用走独立表 doc_fees，不进商品明细，不影响库存/排行
require_once __DIR__ . '/../../includes/doc_fees.php';
$fees          = doc_fees_get('quote', $id);
$discount      = floatval($quote['discount_amount'] ?? 0);
$discountReason = (string)($quote['discount_reason'] ?? '');
// 费用打印方式：1=逐项列 0=只显示合计一行（按单存，报价表单里可选）
$feePrintMode  = intval($quote['fee_print_mode'] ?? 1) === 0 ? 'total' : 'detail';
$feePrintHtml  = doc_fees_print_html($fees, $feePrintMode, '费用明细', $taxRate, intval($quote['tax_mode'] ?? 1), intval($quote['fee_tax'] ?? 0));
$discountHtml  = doc_discount_print_html($discount, $discountReason);

// 合计区三行（货款小计/税额/押金合计）在这里算好，避免模板里散落算术逻辑。
// 口径见 calc_doc_amounts()：押金单独统计，不计入 total_amount
$sum = calc_doc_amounts(array_map(function ($it) {
    return [
        'qty'     => $it['quantity'],
        'price'   => $it['price'],
        'deposit' => $it['deposit_price'] ?? 0,
        'purchase' => $it['purchase_price'] ?? 0,
    ];
}, $items), $taxRate, doc_fees_total($fees), $discount, intval($quote['tax_mode'] ?? 1), intval($quote['fee_tax'] ?? 0), doc_fees_cost_total($fees));
// 「带采购」（2026-11-09）：内部核算参考，不打印、不导出 PDF，Excel 导出（详情页入口）可见。
// 详情页本就只有归属人/管理员能进（第 14 行归属校验），毛利行无需再单独判权限
$isPurchase = intval($quote['has_purchase'] ?? 0) === 1;
// 参考毛利（2026-11-30）：没勾「带采购」的历史报价单不存采购价快照，
// 对账时按商品档案【当前采购价】现算——纯查看层，不写单据、不改报价。
// 局限：算的是现在的成本（商品后来调价会跟着变）；商品已删除/未维护采购价的行取不到，不计入并提示
$refShow = false; $refPriceMap = []; $refPurchaseTotal = 0.0; $refMissing = 0;
if (!$isPurchase && $items) {
    $refPids = array_values(array_unique(array_filter(array_map(function ($it) {
        return intval($it['product_id'] ?? 0);
    }, $items))));
    if ($refPids) {
        $stRef = $pdo->prepare("SELECT id, purchase_price FROM products WHERE id IN (" . implode(',', $refPids) . ")");
        $stRef->execute();
        foreach ($stRef->fetchAll(PDO::FETCH_ASSOC) as $rRef) {
            $refPriceMap[intval($rRef['id'])] = floatval($rRef['purchase_price']);
        }
    }
    foreach ($items as $it) {
        $refPrice = $refPriceMap[intval($it['product_id'] ?? 0)] ?? 0;
        if ($refPrice > 0) {
            $refPurchaseTotal += floatval($it['quantity']) * $refPrice;
        } else {
            $refMissing++;
        }
    }
    $refPurchaseTotal = round($refPurchaseTotal, 2);
    // 至少有一行取得到当前采购价才显示参考列/参考毛利，全是空价就不打扰
    $refShow = $refPurchaseTotal > 0;
}
$sumSpan = 7 + ($isRental ? 1 : 0) + ($isPurchase ? 2 : 0) + ($refShow ? 1 : 0);   // 合计区标签 colspan：押金/采购/参考采购列可选
// 税率回显：13.00 → 13、13.50 → 13.5
$taxRateText = rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.');
// 注意：商品图片【不在服务端转 base64】。
// 以前的做法是逐行读取图片文件并 base64 内联到页面的 printData 里，
// 图片多/大时单页 HTML 会膨胀到几十上百 MB，浏览器必须下载并解析完才会结束加载，
// 表现为打开详情页时标签一直转圈、无法操作。
// 现在首屏只输出图片路径（缩略图由浏览器异步加载），
// 只有点击「打印 / 导出PDF」时才在前端按需把图片转成（压缩后的）dataURL。

$statusLabels = ['draft'=>'可编辑','quoted'=>'已转订单','contracted'=>'已转合同','withdrawn'=>'已撤回'];
$statusBadges = ['draft'=>'warning','quoted'=>'info','contracted'=>'primary','withdrawn'=>'gray'];

// 打印明细数据（2026-11-11 替换式）：勾含税时把每行 price 换成含税单价，专供 printData.items；
// $items 本身不动（详情表/合计/毛利都还用它）。模板列头文字在 renderPrintContent() 里替换
$printItems = $items;
if ($taxRate > 0) {
    foreach ($printItems as $k => $pi) {
        $printItems[$k]['price'] = calc_tax_row_amount(floatval($pi['price']), 1, $taxRate, intval($quote['tax_mode'] ?? 1));
    }
}

// 默认模板自愈（2026-11-12 收编）：确保表结构 + 「产品项目方案单」模板存在
// （内容唯一来源在 functions.php 的 default_print_template_html()）
ensure_default_print_templates($pdo);

// 报价模板列表 + 当前选中（2026-11-13）：
// 单据上存了 print_tpl_id 就用它 → 否则沿用改造前规则（按名称取「产品项目方案单」）→ 再退到默认模板。
// 老单据 print_tpl_id 为 NULL，走的正是中间那条，打印效果与改造前逐字节一致。
$quoteTpls = $pdo->query("SELECT id, name, content FROM print_templates WHERE type='quote' ORDER BY is_default DESC, id")->fetchAll();
$curTplId = intval($quote['print_tpl_id'] ?? 0);
$tpl = null;
foreach ($quoteTpls as $qt) {
    if ($curTplId > 0 && intval($qt['id']) === $curTplId) { $tpl = $qt; break; }
}
if (!$tpl) {
    foreach ($quoteTpls as $qt) {
        if ($qt['name'] === '产品项目方案单（含图片+描述）') { $tpl = $qt; break; }
    }
}
if (!$tpl && $quoteTpls) { $tpl = $quoteTpls[0]; }
if (!$tpl) {
    // 极端兜底：插入失败时仍能渲染（id=0 让模板下拉无选中项，不产生 Undefined array key）
    $tpl = ['id' => 0, 'name' => '默认模板', 'content' => default_print_template_html('quote')];
}

// 乙方主体预设（2026-11-13）：报价单右上角只有 {company_name}/{company_address} 两个占位符，
// 所以只取预设的公司名+地址；户名/账号/开户行只进合同签章区。
// 没选预设（NULL）→ 系统设置，老单据行为不变。
$signPresets = $pdo->query("SELECT id, name, company_name, company_address, is_default FROM contract_sign_presets WHERE status=1 ORDER BY sort, id")->fetchAll();
$curSpId = intval($quote['sign_preset_id'] ?? 0);
$activePreset = null;
foreach ($signPresets as $sp) {
    if ($curSpId > 0 && intval($sp['id']) === $curSpId) { $activePreset = $sp; break; }
}

$sysCompanyName    = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_name'")->fetchColumn() ?: SITE_NAME;
$sysCompanyAddress = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_address'")->fetchColumn() ?: '';
$companyPhone      = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='company_phone'")->fetchColumn() ?: '';
$companyName    = $sysCompanyName;
$companyAddress = $sysCompanyAddress;
// 预设抬头为空（老预设没补 company_name）时不覆盖系统设置，避免报价单右上角变成空白
if ($activePreset && trim((string)$activePreset['company_name']) !== '') {
    $companyName    = trim((string)$activePreset['company_name']);
    $companyAddress = trim((string)$activePreset['company_address']);
}

// 检查关联订单状态
$orderShipped = false;
$orderInfo = null;
if ($quote['order_id']) {
    $stmt3 = $pdo->prepare("SELECT * FROM sales_orders WHERE id=?");
    $stmt3->execute([$quote['order_id']]);
    $orderInfo = $stmt3->fetch();
    $orderShipped = ($orderInfo && $orderInfo['status'] === 'shipped');
}

?>

<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-file-invoice-dollar"></i> 销售报价详情</h1>
    <div class="page-actions">
        <button class="btn btn-primary" id="btnPrint" onclick="printQuote()"><i class="fa-solid fa-print"></i> 打印</button>
        <button class="btn btn-success" id="btnExport" onclick="exportPDF()"><i class="fa-solid fa-file-pdf"></i> 导出PDF</button>
        <span style="position:relative;display:inline-block;">
            <button type="button" class="btn btn-outline" id="btnExportExcel" onclick="toggleExcelMenu(event)"><i class="fa-solid fa-file-excel"></i> 导出Excel <i class="fa-solid fa-caret-down" style="font-size:11px;opacity:.65;"></i></button>
            <span id="excelMenu" style="display:none;position:absolute;right:0;top:calc(100% + 6px);background:#fff;border:1px solid var(--gray-200);border-radius:8px;box-shadow:0 12px 28px rgba(15,23,42,.16);min-width:236px;z-index:80;overflow:hidden;text-align:left;">
                <a href="quote_export.php?id=<?=intval($quote['id'])?>&purchase=0" style="display:block;padding:10px 14px;font-size:13px;color:#334155;text-decoration:none;"><i class="fa-solid fa-file-lines" style="margin-right:6px;color:var(--gray-400);"></i>不含采购价 <span style="color:var(--gray-400);">（对客版）</span></a>
                <a href="quote_export.php?id=<?=intval($quote['id'])?>&purchase=1" style="display:block;padding:10px 14px;font-size:13px;color:#334155;text-decoration:none;border-top:1px solid var(--gray-100);"><i class="fa-solid fa-eye" style="margin-right:6px;color:var(--gray-400);"></i>含采购价 + 预计毛利 <span style="color:var(--gray-400);">（内部）</span></a>
            </span>
        </span>
        <?php // 打印模板 / 乙方主体预设（2026-11-13）：选择即时保存到单据，转合同后附件沿用 ?>
        <span style="display:flex;align-items:center;gap:6px;">
            <select id="qTplSelect" class="form-control" style="width:auto;display:inline-block;" title="打印 / 导出PDF 使用的模板；转合同后附件沿用同一模板" onchange="onTplChange()">
                <?php if (empty($quoteTpls)): ?>
                <option value="0">默认模板</option>
                <?php else: foreach ($quoteTpls as $qt): ?>
                <option value="<?=intval($qt['id'])?>" <?=(intval($tpl['id'])===intval($qt['id']))?'selected':''?>><?=htmlspecialchars($qt['name'])?></option>
                <?php endforeach; endif; ?>
            </select>
            <select id="qSpSelect" class="form-control" style="width:auto;display:inline-block;" title="报价单右上角的公司名+地址；合同签章用同一预设的完整文本" onchange="onSpChange()">
                <option value="0" <?=$curSpId===0?'selected':''?>>系统设置（不指定）</option>
                <?php foreach ($signPresets as $sp): ?>
                <option value="<?=intval($sp['id'])?>" <?=($curSpId===intval($sp['id']))?'selected':''?>><?=htmlspecialchars($sp['name'])?><?=$sp['company_name']!=='' ? '（'.htmlspecialchars($sp['company_name']).'）' : ''?></option>
                <?php endforeach; ?>
            </select>
        </span>
        <?php if (!empty($quote['contract_id'])): ?>
        <a href="contract_view.php?id=<?=intval($quote['contract_id'])?>" class="btn btn-outline"><i class="fa-solid fa-file-signature"></i> 查看合同</a>
        <?php elseif (in_array($quote['status'], ['draft','withdrawn'], true)): ?>
        <form method="post" action="quote.php" style="display:inline;" onsubmit="return confirm('确定将该报价单转为销售合同吗？将生成一份草稿合同，明细沿用本报价单。');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="to_contract">
            <input type="hidden" name="id" value="<?=$quote['id']?>">
            <button type="submit" class="btn btn-outline"><i class="fa-solid fa-file-signature"></i> 转合同</button>
        </form>
        <?php endif; ?>
        <a href="quote.php" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> 返回列表</a>
    </div>
</div>

<div class="card"><div class="card-body">
    <div class="detail-grid">
        <div class="detail-group">
            <label>报价单号</label>
            <span><strong><?= htmlspecialchars($quote['bill_no']) ?></strong></span>
        </div>
        <div class="detail-group">
            <label>客户</label>
            <span><?= customer_link($quote['customer_id'] ?? 0, $quote['customer_name']) ?></span>
        </div>
        <div class="detail-group">
            <label>电话</label>
            <span><?= htmlspecialchars($quote['customer_phone']?:'-') ?></span>
        </div>
        <div class="detail-group">
            <label>联系人</label>
            <span><?= htmlspecialchars($quote['customer_contact']?:'-') ?></span>
        </div>
        <div class="detail-group">
            <label>地址</label>
            <span><?= htmlspecialchars($quote['customer_address']?:'-') ?></span>
        </div>
        <div class="detail-group">
            <label>金额</label>
            <span><strong style="color:var(--danger)">¥<?= format_money($quote['total_amount']) ?></strong></span>
        </div>
        <div class="detail-group">
            <label>业务员</label>
            <span><?= htmlspecialchars($quote['employee_name']?:'-') ?></span>
        </div>
        <div class="detail-group">
            <label>报价日期</label>
            <span><?= htmlspecialchars($quote['quote_date']) ?></span>
        </div>
        <div class="detail-group">
            <label>状态</label>
            <span><span class="badge badge-<?= $statusBadges[$quote['status']]??'gray' ?>"><?= $statusLabels[$quote['status']]??$quote['status'] ?></span></span>
        </div>
        <?php if ($quote['order_id'] && $orderInfo): ?>
        <div class="detail-group">
            <label>关联订单</label>
            <span><a href="order_view.php?id=<?=$quote['order_id']?>"><strong><?= htmlspecialchars($orderInfo['bill_no']) ?></strong></a>
            <span class="badge badge-<?= $orderInfo['status']==='shipped'?'success':($orderInfo['status']==='draft'?'warning':'info') ?>"><?= $orderInfo['status'] ?></span></span>
        </div>
        <?php endif; ?>
        <?php if (trim($quote['site_condition'] ?? '') !== ''): ?>
        <div class="detail-group" style="grid-column:1/-1;">
            <label>场地情况</label>
            <span class="pre-wrap"><?= nl2br(htmlspecialchars($quote['site_condition'])) ?></span>
        </div>
        <?php endif; ?>
        <div class="detail-group" style="grid-column:1/-1;">
            <label>备注</label>
            <span class="pre-wrap"><?= nl2br(htmlspecialchars($quote['remark']?:'无')) ?></span>
        </div>
    </div>
</div></div>

<?php if ($refShow): ?>
<?php // 参考毛利开关（2026-11-30）：默认隐藏，需要核算时点一下才显示——平时不干扰对客浏览 ?>
<div style="text-align:right;padding:6px 14px 0;">
    <a href="javascript:void(0)" id="refToggle" onclick="toggleRef()" style="font-size:13px;color:var(--primary);"><i class="fa-solid fa-eye"></i> 显示采购价参考</a>
</div>
<style>.ref-col,.ref-row{display:none;}</style>
<script>
var refOn = false;
function toggleRef() {
    refOn = !refOn;
    // ⚠️ 必须显式设 'table-cell'：样式表里 .ref-col 常驻 display:none，
    // 内联样式置空会被样式表重新盖掉（毛利行显式设 table-row 所以正常，列就不显示——就是这个坑）
    Array.prototype.forEach.call(document.querySelectorAll('.ref-col'), function (el) { el.style.display = refOn ? 'table-cell' : 'none'; });
    var row = document.querySelector('.ref-row');
    if (row) { row.style.display = refOn ? 'table-row' : 'none'; }
    var t = document.getElementById('refToggle');
    if (t) { t.innerHTML = (refOn ? '<i class="fa-solid fa-eye-slash"></i> 隐藏采购价参考' : '<i class="fa-solid fa-eye"></i> 显示采购价参考'); }
}
</script>
<?php endif; ?>
<div class="card mt-2"><div class="card-body" style="padding:0;"><div class="table-container">
<table>
<thead><tr><th style="width:52px;">图片</th><th>SKU</th><th>商品名称</th><th>规格</th><th>单位</th><th><?= $taxRate > 0 ? '含税单价' : '单价' ?></th><th>数量</th><?php if ($isRental): ?><th>押金(¥)</th><?php endif; ?><?php if ($isPurchase): ?><th title="商品档案采购价快照，仅内部参考不打印">采购价(¥)</th><th title="数量 × 采购价，仅内部参考不打印">采购金额(¥)</th><?php endif; ?><?php if ($refShow): ?><th class="ref-col" title="商品档案【当前】采购价，非报价时点快照，仅内部参考不打印">采购价(参考)</th><?php endif; ?><th>金额</th><th>备注</th></tr></thead>
<tbody>
<?php if ($items): foreach ($items as $it): ?>
<tr>
    <td>
    <?php if (!empty($it['product_image'])): ?>
    <img src="../../<?= htmlspecialchars($it['product_image']) ?>" loading="lazy" decoding="async" style="width:40px;height:40px;object-fit:cover;border-radius:4px;cursor:pointer;" onclick="previewImage('../../<?= htmlspecialchars($it['product_image']) ?>')" title="点击放大" alt="">
    <?php else: ?>
    <span style="display:inline-block;width:40px;height:40px;background:var(--gray-100);border-radius:4px;text-align:center;line-height:40px;color:var(--gray-400);"><i class="fa-solid fa-box"></i></span>
    <?php endif; ?>
    </td>
    <td><?= htmlspecialchars($it['sku']?:'-') ?></td>
    <td><strong><?= htmlspecialchars($it['product_name']) ?></strong></td>
    <td><?= htmlspecialchars($it['spec']?:'-') ?></td>
    <td><?= htmlspecialchars($it['unit_name']?:'-') ?></td>
    <?php // 单价列（2026-11-11 替换式）：勾含税时整列换成含税单价（与打印/Excel 同口径），
          // 让客户「含税单价 × 数量」能对上金额列；不勾则原样。存库 price 始终是不含税口径，纯展示换算 ?>
    <td>¥<?= format_money($taxRate > 0 ? calc_tax_row_amount(floatval($it['price']), 1, $taxRate, intval($quote['tax_mode'] ?? 1)) : $it['price']) ?></td>
    <td><?= $it['quantity'] ?></td>
    <?php // 显示该行的押金【总额】（数量 × 单位押金），与下面的「押金合计」同口径 ?>
    <?php if ($isRental): ?><td><?= floatval($it['deposit_row_total'] ?? 0) > 0 ? '¥' . format_money($it['deposit_row_total']) : '<span style="color:var(--gray-400);">—</span>' ?></td><?php endif; ?>
    <?php // 采购价是商品档案定价快照（只读）；采购金额 = 数量 × 采购价（不含税）。仅内部参考不打印 ?>
    <?php if ($isPurchase): ?><td style="color:var(--gray-600);"><?= floatval($it['purchase_price'] ?? 0) > 0 ? '¥' . format_money($it['purchase_price']) : '<span style="color:var(--gray-400);">—</span>' ?></td>
    <td style="color:var(--gray-600);"><?= floatval($it['purchase_price'] ?? 0) > 0 ? '¥' . format_money(floatval($it['quantity']) * floatval($it['purchase_price'])) : '<span style="color:var(--gray-400);">—</span>' ?></td><?php endif; ?>
    <?php if ($refShow): ?><?php $refPrice = $refPriceMap[intval($it['product_id'] ?? 0)] ?? 0; ?>
    <td class="ref-col" style="color:var(--gray-600);"><?= $refPrice > 0 ? '¥' . format_money($refPrice) : '<span style="color:var(--gray-400);" title="商品已删除或未维护采购价">—</span>' ?></td><?php endif; ?>
    <td><strong>¥<?= format_money($it['amount']) ?></strong></td>
    <td><?= htmlspecialchars($it['remark']?:'') ?></td>
</tr>
<?php endforeach; else: ?>
<tr><td colspan="<?= $sumSpan + 2 ?>"><div class="empty-state"><i class="fa-solid fa-box"></i><p>暂无明细</p></div></td></tr>
<?php endif; ?>
</tbody>
<?php // 合计区顺序与显隐规则，与 quote_form.php【完全一致】（2026-10-26 定稿，2026-11-04 加费用/优惠）：
      //   货款小计 → 押金合计 → 税额 → 价税合计（商品） → 费用合计 → 整单优惠 → 本单合计总金额
      //   本单合计总金额始终显示；货款小计/税额仅含税时显示；押金合计仅带出租时显示；
      //   价税合计（商品）含税或有费用/优惠时显示；费用合计/整单优惠为 0 时整行不出现。
      //   无税无押金无费用无优惠的老报价单只显示一行「本单合计总金额」，与改造前观感一致 ?>
<tfoot>
    <?php if ($taxRate > 0): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">货款小计：</td><td>¥<?= format_money($sum['goods']) ?></td><td></td></tr>
    <?php endif; ?>
    <?php if ($isRental): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">押金合计 <small style="color:var(--gray-500);font-weight:400;">（押金需退还）</small>：</td><td>¥<?= format_money($sum['deposit']) ?></td><td></td></tr>
    <?php endif; ?>
    <?php if ($isPurchase): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">采购合计：</td><td style="color:var(--gray-600)">¥<?= format_money($sum['purchase']) ?></td><td></td></tr>
    <?php endif; ?>
    <?php if ($taxRate > 0): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">税额（<?= htmlspecialchars($taxRateText) ?><?= intval($quote['tax_mode'] ?? 1) === 2 ? '·价内' : '·价外' ?>%）：</td><td>¥<?= format_money($sum['tax']) ?></td><td></td></tr>
    <?php endif; ?>
    <?php if ($taxRate > 0 || $sum['fees'] > 0 || $sum['discount'] > 0): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">价税合计（商品）：</td><td>¥<?= format_money($sum['subtotal']) ?></td><td></td></tr>
    <?php endif; ?>
    <?php if ($sum['fees'] > 0): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">费用合计<?= intval($quote['fee_tax'] ?? 0) === 1 ? '（含税）' : '' ?>：</td><td>¥<?= format_money($sum['fees']) ?></td><td></td></tr>
    <?php endif; ?>
    <?php if ($sum['discount'] > 0): ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right">整单优惠<?= $discountReason !== '' ? '（' . htmlspecialchars($discountReason, ENT_QUOTES, 'UTF-8') . '）' : '' ?>：</td><td style="color:var(--danger)">−¥<?= format_money($sum['discount']) ?></td><td></td></tr>
    <?php endif; ?>
    <?php // 本单合计总金额 = 价税合计 + 押金（对客口径），是客户要付的总数、也是合同总金额。
          // ⚠️ 财务口径是上面的「价税合计」（不含押金）：收款核销、应收、业绩统计都用它 ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right"><strong>本单合计总金额：</strong></td><td><strong style="color:var(--danger)">¥<?= format_money($sum['grand']) ?></strong></td><td></td></tr>
    <?php if ($isPurchase): ?>
    <?php // 预计毛利（2026-12-01 口径B升级）= 不含税货款 − 整单优惠 − 采购合计 + 费用差价（收入−成本）；
          // 销项税不是收入必须剔掉；押金不是收入不计 ?>
    <tr><td colspan="<?= $sumSpan ?>" class="text-right"><strong>预计毛利 <small style="color:var(--gray-500);font-weight:400;">（货款−优惠−采购+费用差价）</small>：</strong></td><td><strong style="color:var(--success)">¥<?= format_money(($sum['goods'] ?? ($sum['subtotal'] - $sum['tax'])) - $sum['discount'] - ($sum['purchase'] ?? 0) + ($sum['fees_net'] ?? 0)) ?></strong></td><td></td></tr>
    <?php elseif ($refShow): ?>
    <?php // 参考毛利（2026-11-30）：没勾带采购的历史单按商品【当前】采购价现算，纯对账参考、不改单据；默认隐藏，点上方开关显示 ?>
    <tr class="ref-row"><td colspan="<?= $sumSpan ?>" class="text-right"><strong>参考毛利 <small style="color:var(--gray-500);font-weight:400;">（不含税货款−优惠−商品当前采购价<?= $refMissing > 0 ? '，' . $refMissing . ' 行无采购价未计入' : '' ?>）</small>：</strong></td><td><strong style="color:var(--success)">¥<?= format_money(($sum['goods'] ?? ($sum['subtotal'] - $sum['tax'])) - $sum['discount'] - $refPurchaseTotal) ?></strong></td><td></td></tr>
    <?php endif; ?>
</tfoot>
</table>
<?php // 费用明细逐项列出（2026-11-04）：合计行只给总数，具体收了哪几笔在这里看 ?>
<?php if ($fees): ?>
<div style="padding:10px 14px;font-size:13px;color:#334155;border-top:1px dashed var(--gray-200);">
    <strong>费用明细：</strong>
    <?php
        $feeParts = [];
        foreach ($fees as $f) {
            $feeParts[] = htmlspecialchars($f['fee_name'], ENT_QUOTES, 'UTF-8') . ' ¥' . format_money($f['amount'])
                . (floatval($f['cost'] ?? 0) > 0 ? '<span style="color:var(--gray-500);">（成本 ¥' . format_money($f['cost']) . '）</span>' : '')
                . (!empty($f['remark']) ? '（' . htmlspecialchars($f['remark'], ENT_QUOTES, 'UTF-8') . '）' : '');
        }
        echo implode('　', $feeParts);
    ?>
    <span style="color:var(--gray-500);">（已计入合计，不占商品明细、不影响库存）</span>
</div>
<?php endif; ?>
</div></div></div>

<style>
.detail-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(220px,1fr)); gap:12px 24px; }
.detail-group label { display:block; font-size:12px; color:var(--gray-500); margin-bottom:2px; }
.detail-group span { font-size:14px; }
.pre-wrap { white-space:pre-wrap; }
</style>

<!-- 打印内容区域（隐藏） -->
<div id="printContent" style="display:none;"></div>

<script>
// ===== 打印模板 / 乙方主体预设（2026-11-13）=====
// 模板内容随页面下发：切换下拉即时换版式，不用刷新；选择立刻存到单据，转合同后附件沿用同一份。
// 老单据两项都是 NULL，下拉停在「系统设置」，打印效果与改造前逐字节一致。
var QUOTE_TPLS = <?= json_encode(array_map(function ($qt) {
    return ['id' => intval($qt['id']), 'name' => $qt['name'], 'content' => $qt['content']];
}, $quoteTpls), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
var SIGN_PRESETS = <?= json_encode($signPresets, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
// 当前模板内容（renderPrintContent 用它渲染；打印数据里的 price 等仍由 PHP 侧准备好）
var currentTplContent = <?= json_encode($tpl['content'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
var SYS_COMPANY = {
    name:    <?= json_encode($sysCompanyName, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
    address: <?= json_encode($sysCompanyAddress, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>
};

function savePrintPref() {
    var fd = new FormData();
    fd.append('action', 'save_print_pref');
    fd.append('_ajax', '1'); // 令牌过期时让 csrf_verify() 回 JSON 而不是 302，前端能显示真实原因
    fd.append('_csrf_token', '<?= js_escape(csrf_token()) ?>');
    fd.append('print_tpl_id', document.getElementById('qTplSelect').value);
    fd.append('sign_preset_id', document.getElementById('qSpSelect').value);
    fetch('', { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (d) { if (!d.ok) { alert('保存失败：' + (d.msg || '未知错误')); } })
        .catch(function () { alert('保存失败：网络错误'); });
}

function onTplChange() {
    var id = document.getElementById('qTplSelect').value;
    for (var i = 0; i < QUOTE_TPLS.length; i++) {
        if (String(QUOTE_TPLS[i].id) === String(id)) { currentTplContent = QUOTE_TPLS[i].content; break; }
    }
    savePrintPref();
}

function onSpChange() {
    var id = document.getElementById('qSpSelect').value;
    var preset = null;
    for (var i = 0; i < SIGN_PRESETS.length; i++) {
        if (String(SIGN_PRESETS[i].id) === String(id)) { preset = SIGN_PRESETS[i]; break; }
    }
    // 只改报价单右上角两个占位符；账号/户名等只进合同签章，报价模板里没有对应占位符
    if (preset && preset.company_name) {
        printData.company_name    = preset.company_name;
        printData.company_address = preset.company_address || '';
    } else {
        printData.company_name    = SYS_COMPANY.name;
        printData.company_address = SYS_COMPANY.address;
    }
    savePrintPref();
}

var printData = {
    bill_no: '<?= js_escape($quote['bill_no']) ?>',
    bill_date: '<?= js_escape($quote['quote_date']) ?>',
    customer_name: '<?= js_escape($quote['customer_name']??'') ?>',
    customer_phone: '<?= js_escape($quote['customer_phone']??'') ?>',
    customer_address: '<?= js_escape($quote['customer_address']??'') ?>',
    customer_contact: '<?= js_escape($quote['customer_contact']??'') ?>',
    employee_name: '<?= js_escape($quote['employee_name']??'') ?>',
    employee_phone: '<?= js_escape($quote['employee_phone']??'') ?>',
    // ⚠️ 打印的「小写合计 / 大写合计」刻意用【本单合计总金额】（价税合计 + 押金），不是财务口径的
    //    total_amount：这是客户要付的总数，也是合同总金额，报价单给客户看就该是这个数。
    //    财务口径（价税合计，不含押金）留给收款核销/应收/报表。两套别混用，见 calc_doc_amounts()
    total_amount: '¥<?= format_money($sum['grand']) ?>',
    total_amount_cn: '',
    // 费用明细块与整单优惠行（2026-11-04）：没有费用/优惠时是空字符串，模板里什么都不会出现。
    // ⚠️ 打印模板是用户可编辑的 HTML：默认模板里已放 {fee_rows} / {discount_row}，
    //    老模板（改造前改过的）需要手工把这两行加在明细表后面，否则不会显示
    fee_rows: <?= json_encode($feePrintHtml, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
    discount_row: <?= json_encode($discountHtml, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
    fee_total: '<?= number_format($sum['fees'], 2, '.', '') ?>',
    discount_amount: '<?= number_format($sum['discount'], 2, '.', '') ?>',
    remark: '<?= js_escape($quote['remark']??'') ?>',
    company_name: '<?= js_escape($companyName) ?>',
    company_address: '<?= js_escape($companyAddress) ?>',
    company_phone: '<?= js_escape($companyPhone) ?>',
    // 带出租 / 含税（2026-10-26 新增）：打印模板用它们决定「押金」列与摘要行是否出现
    has_rental: <?= $isRental ? 1 : 0 ?>,
    tax_rate: <?= $taxRate ?>,
    // 摘要行只留两项：「货款合计」显示的是【商品价税合计】（不含费用、未扣优惠——
    // 费用和优惠各自在 {fee_rows} / {discount_row} 里单列，这样加减关系才对得上）
    pay_total: '¥<?= format_money($sum['subtotal']) ?>',
    deposit_total: '¥<?= format_money($sum['deposit']) ?>',
    tax_summary: '',   // 由 buildTaxSummary() 在打印时动态生成
    // 含税单价（2026-11-11 替换式）：勾含税时打印明细的 price 字段换成含税值（金额/合计不动），
    // 表头由 renderPrintContent() 里替换「单价/价格」→「含税单价/含税价格」；不勾则数据原样
    tax_price: <?= $taxRate > 0 ? 1 : 0 ?>,
    items: <?= json_encode($printItems, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>
};

// numToCny 已抽取为全站唯一实现：assets/js/num-cny.js
// （由 includes/header.php 在页面 head 里引入，本页不再内联定义，避免多份副本算出不同结果）
// ⚠️ 大写金额用【本单合计总金额】（价税合计 + 押金），与上面 total_amount 同为对客口径，
//    这样模板里「小写 + 大写」对得上（都是 12 万那个数），而不是财务口径的 10 万
printData.total_amount_cn = numToCny(<?= floatval($sum['grand']) ?>);

// 商品图片：首屏不加载、不编码，只在打印/导出时按需转 dataURL
// （公共实现见 assets/js/print-image.js：absUrl / preparePrintImages / runPrintAction / previewImage）

function buildItemsHtml(items, templateHtml) {
    if (!items || !items.length) return '<tr><td colspan="10">暂无明细数据</td></tr>';
    var colMap = {
        '序号':'__idx__','SKU':'sku','编码':'sku','商品名称':'product_name','产品名称':'product_name',
        '规格':'spec','单位':'unit_name','数量':'quantity','单价':'price','价格':'price',
        // 含税单价（2026-11-11）：勾含税时 renderPrintContent() 已把表头替换成这两种字样，
        // 数据层 price 也已是含税值，这里补上映射，否则该列匹配不到字段会输出空白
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

/**
 * 打印的摘要行（2026-10-26 定稿）：只留「货款合计 / 押金合计」两项
 * ⚠️ 「货款合计」显示的是【价税合计】（不是货款小计）—— 这样「货款合计 + 押金合计」
 *    正好等于上面的「本单合计总金额」，客户看一眼就知道总额是怎么来的
 * 不带出租时整个返回空串：无押金时「货款合计」就等于总额，写出来是重复；
 * 老报价单打印出来必须和改造前一模一样，不能凭空多出一行
 */
function buildTaxSummary() {
    if (printData.has_rental != 1) return '';
    return '货款合计：' + printData.pay_total + '　　押金合计：' + printData.deposit_total;
}

function renderPrintContent() {
    // 用当前选中模板（2026-11-13）：页面顶部下拉切换会改 currentTplContent，无需刷新
    var tpl = currentTplContent;

    // 不带出租时把模板里的「押金」列删掉。明细行是 buildItemsHtml() 按表头列名生成的，
    // 而表头是模板里写死的，所以必须先在这里删 <th>，否则会多出一个空列导致整表错位
    if (printData.has_rental != 1) {
        tpl = tpl.replace(/<th[^>]*>\s*押金\s*<\/th>/gi, '');
    }
    // 含税单价（2026-11-11 替换式）：勾含税时把模板表头的「单价/价格」改成「含税单价/含税价格」。
    // 只认这两种列头字样（用户模板若改过其它字样则不动表头，但数据仍是对的）。
    // 注意要避开「含税单价」被二次替换成「含含税单价」——只在字样前无"含税"时替换
    if (printData.tax_price === 1) {
        tpl = tpl.replace(/>(\s*)(单价|价格)(\s*)</g, '>$1含税$2$3<');
    }
    printData.tax_summary = buildTaxSummary();

    // 替换变量
    tpl = tpl.replace(/\{items\}/g, buildItemsHtml(printData.items, tpl));
    for (var key in printData) {
        if (printData.hasOwnProperty(key) && key !== 'items') {
            var val = String(printData[key] == null ? '' : printData[key]);
            // 总备注可能分行：HTML 会把换行折叠成空格，转成 <br> 打印出来才能正常分行
            if (key === 'remark') val = val.replace(/\n/g, '<br>');
            var re = new RegExp('\\{' + key + '\\}', 'g');
            // 用函数形式返回替换值：避免值里的 $& / $1 被当成正则捕获组引用而丢失
            tpl = tpl.replace(re, function(){ return val; });
        }
    }
    document.getElementById('printContent').innerHTML = tpl;
}

// Excel 导出下拉：含采购价 / 不含采购价，由 quote_export.php 的 purchase 参数决定
function toggleExcelMenu(e) {
    if (e) e.stopPropagation();
    var m = document.getElementById('excelMenu');
    if (!m) return;
    m.style.display = (m.style.display === 'block') ? 'none' : 'block';
}
document.addEventListener('click', function () {
    var m = document.getElementById('excelMenu');
    if (m) m.style.display = 'none';
});

function printQuote() {
    runPrintAction(function () {
    renderPrintContent();
    var win = window.open('', '_blank', 'width=900,height=600');
    win.document.write('<html><head><title>报价单打印</title>');
    win.document.write('<style>body{font-family:SimSun,Arial;padding:10px;color:#000;background:#fff;margin:0;}*{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important;color-adjust:exact!important;}table{border-collapse:collapse;width:100%;}table th,table td{border:1px solid #000;padding:5px;text-align:center;font-size:12px;vertical-align:middle;}table th{font-weight:bold;}@media print{body{padding:0;margin:0;}.noprint{display:none;}}</style>');
    win.document.write('</head><body>');
    win.document.write(document.getElementById('printContent').innerHTML);
    win.document.write('</body></html>');
    win.document.close();
    setTimeout(function(){win.print();}, 500);
    }, { items: printData.items });
}

function exportPDF() {
    runPrintAction(function () {
    renderPrintContent();
    var win = window.open('', '_blank', 'width=900,height=600');
    win.document.write('<html><head><title><?= js_escape($pdfFileName) ?></title>');
    win.document.write('<style>body{font-family:SimSun,Arial;padding:10px;color:#000;background:#fff;margin:0;}*{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important;color-adjust:exact!important;}table{border-collapse:collapse;width:100%;}table th,table td{border:1px solid #000;padding:5px;text-align:center;font-size:12px;vertical-align:middle;}table th{font-weight:bold;}@media print{body{padding:0;margin:0;}.noprint{display:none;}}</style>');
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
