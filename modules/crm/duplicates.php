<?php
/**
 * 客户一键查重（2026-12-02）：录入时的电话查重（ajax.php check_phone）只是提醒不拦截，
 * 历史数据会积累重复。本页给管理员/销售经理全库扫描两类重复：
 *   ① 电话相同 —— 最常见的重复来源，录入提示就是按电话查的
 *   ② 名称完全相同 —— 两个业务员各录了一遍同一家公司（电话可能不同）
 * 精确匹配口径（拍板记录）：不做去空格等宽松匹配，避免误报；将来有需要再放宽。
 * 处理方式：进详情人工核对后删除（被单据引用的客户系统会拦住删不掉）。
 * 合并功能暂不做——要把订单/跟进/收款等十几张表的引用迁走，等查重+手删不够用了再上。
 */
require_once __DIR__ . '/../../includes/header.php';
require_permission('crm_customer_view');
$pdo = getDB();
// 查重是全公司口径的数据扫描，普通业务员只管自己的客户，没必要也无权看全库
if (!check_crm_all()) {
    die('无权限：一键查重面向全公司客户数据，仅管理员和勾选「crm_view_all」的角色可用。');
}

// 每行附带订单数（引用数），提示该客户是否已被业务占用、删除是否有阻力
$rowSql = "SELECT c.id, c.name, c.phone, c.contact, c.created_at, u.real_name AS owner_name,
    (SELECT COUNT(*) FROM sales_orders o WHERE o.customer_id = c.id) AS order_cnt
    FROM customers c LEFT JOIN users u ON u.id = c.owner_id
    WHERE ";

// ① 电话重复：同号出现 ≥2 次（空号不参与）
$phoneRows = $pdo->query($rowSql . "c.phone <> '' AND c.phone IN (
    SELECT phone FROM customers WHERE phone <> '' GROUP BY phone HAVING COUNT(*) > 1
) ORDER BY c.phone, c.id")->fetchAll();

// ② 名称重复：同名出现 ≥2 次
$nameRows = $pdo->query($rowSql . "c.name IN (
    SELECT name FROM customers GROUP BY name HAVING COUNT(*) > 1
) ORDER BY c.name, c.id")->fetchAll();

// PHP 分组：电话按号码一组；名称按名称一组
$phoneGroups = [];
foreach ($phoneRows as $r) { $phoneGroups[$r['phone']][] = $r; }
$nameGroups = [];
foreach ($nameRows as $r) { $nameGroups[$r['name']][] = $r; }

$phoneGrpCnt  = count($phoneGroups);
$nameGrpCnt   = count($nameGroups);
$phoneCustCnt = count($phoneRows);
$nameCustCnt  = count($nameRows);

/** 重复组表格 */
function dup_table(array $rows): string
{
    $h = '<div class="table-container"><table><thead><tr>'
       . '<th>客户名称</th><th>电话</th><th>联系人</th><th>归属人</th><th>创建时间</th><th>订单数</th><th style="width:80px;">操作</th>'
       . '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $h .= '<tr>'
            . '<td><strong>' . htmlspecialchars((string)$r['name'], ENT_QUOTES, 'UTF-8') . '</strong></td>'
            . '<td>' . htmlspecialchars((string)$r['phone'], ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td>' . htmlspecialchars((string)($r['contact'] ?: '—'), ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td>' . htmlspecialchars((string)($r['owner_name'] ?: '未分配'), ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td>' . htmlspecialchars(substr((string)$r['created_at'], 0, 10), ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td>' . intval($r['order_cnt']) . '</td>'
            . '<td><a class="btn btn-sm btn-outline" href="customer_detail.php?id=' . intval($r['id']) . '">详情</a></td>'
            . '</tr>';
    }
    return $h . '</tbody></table></div>';
}
?>

<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-clone"></i> 客户查重</h1>
    <a href="customers.php" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> 返回客户列表</a>
</div>

<?php if ($phoneGrpCnt === 0 && $nameGrpCnt === 0): ?>
<div class="card"><div class="card-body" style="text-align:center;padding:40px;color:var(--gray-500);">
    <i class="fa-solid fa-circle-check" style="font-size:36px;color:var(--success);"></i>
    <p style="margin-top:10px;">没有发现重复客户：全部客户的电话和名称都是唯一的。</p>
</div></div>
<?php else: ?>

<div class="card"><div class="card-body">
    <strong>扫描结果：</strong>
    电话重复 <strong style="color:var(--warning);"><?= $phoneGrpCnt ?></strong> 组（涉及 <?= $phoneCustCnt ?> 个客户），
    名称重复 <strong style="color:var(--warning);"><?= $nameGrpCnt ?></strong> 组（涉及 <?= $nameCustCnt ?> 个客户）。
    <div style="color:var(--gray-500);font-size:13px;margin-top:6px;">
        请逐组人工核对：点「详情」确认是同一家人后，留下信息最全的一条，其余的进详情页删除。
        被单据引用的客户系统会拒绝删除（先处理单据）；「订单数 0」的删起来最干净。
    </div>
</div></div>

<?php if ($phoneGroups): ?>
<div class="card mt-2"><div class="card-body">
    <h3 style="margin:0 0 10px;"><i class="fa-solid fa-phone"></i> 电话重复（同一号码挂在多个客户上）</h3>
    <?php foreach ($phoneGroups as $phone => $rows): ?>
    <div style="margin-bottom:14px;">
        <div style="font-size:13px;color:var(--gray-600);margin-bottom:4px;"><i class="fa-solid fa-tag"></i> 号码 <strong><?= htmlspecialchars((string)$phone, ENT_QUOTES, 'UTF-8') ?></strong>（<?= count($rows) ?> 个客户）</div>
        <?= dup_table($rows) ?>
    </div>
    <?php endforeach; ?>
</div></div>
<?php endif; ?>

<?php if ($nameGroups): ?>
<div class="card mt-2"><div class="card-body">
    <h3 style="margin:0 0 10px;"><i class="fa-solid fa-building"></i> 名称重复（同名客户，电话可能不同）</h3>
    <?php foreach ($nameGroups as $name => $rows): ?>
    <div style="margin-bottom:14px;">
        <div style="font-size:13px;color:var(--gray-600);margin-bottom:4px;"><i class="fa-solid fa-tag"></i> 名称 <strong><?= htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8') ?></strong>（<?= count($rows) ?> 个客户）</div>
        <?= dup_table($rows) ?>
    </div>
    <?php endforeach; ?>
</div></div>
<?php endif; ?>

<?php endif; ?>

<?php // 必须引入 footer：main.js（导航展开 / AJAX 导航 / 页面初始化）与 content-wrapper 闭合都在里面，
      // 漏掉会导致左侧导航点击无反应、页面结构不完整 ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
