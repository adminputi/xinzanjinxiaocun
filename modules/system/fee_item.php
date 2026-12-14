<?php
/**
 * 费用项目维护（运费 / 安装费 / 调试费 / 培训费 …）
 *
 * 仿「收款用途」那套：
 *   - 存表 fee_items，管理员可增删改，停用不删
 *   - 单据上的费用行存的是**名称快照**（doc_fees.fee_name），所以这里改名/删除
 *     不会影响历史单据的显示，也不需要回写任何数据
 *   - 新增/编辑/删除仅管理员
 */
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
ini_set('display_errors', '0');
if (!ob_get_level()) { ob_start(); }

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/migration.php';
require_permission('system_settings');
if (get_user_role() !== 'admin') {
    die('无权限：费用项目仅管理员可维护。<a href="../sales/order.php">返回销售订单</a>');
}
$pdo = getDB();
run_migrations();

$err = '';

// ===== 新增 / 编辑 / 删除 =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id     = intval($_POST['id'] ?? 0);
        $name   = trim($_POST['name'] ?? '');
        $code   = trim($_POST['code'] ?? '');
        $sort   = intval($_POST['sort'] ?? 0);
        $status = isset($_POST['status']) ? 1 : 0;

        if ($name === '') $err = '请填写费用名称';
        elseif (!$id && $code === '') $err = '请填写费用代码';
        elseif ($code !== '' && !preg_match('/^[a-zA-Z0-9_]+$/', $code)) $err = '费用代码只能包含字母、数字、下划线';

        if (!$err) {
            try {
                if ($id) {
                    // code 只是内部标识，编辑时不允许改，避免与其他地方对不上
                    $pdo->prepare("UPDATE fee_items SET name=?, sort=?, status=? WHERE id=?")
                        ->execute([$name, $sort, $status, $id]);
                    add_log(get_user_id(), 'update', 'fee_item', "编辑费用项目: $name");
                } else {
                    $chk = $pdo->prepare("SELECT id FROM fee_items WHERE code=? LIMIT 1");
                    $chk->execute([$code]);
                    if ($chk->fetch()) {
                        $err = "费用代码「$code」已存在，请换一个";
                    } else {
                        $pdo->prepare("INSERT INTO fee_items (name, code, sort, status) VALUES (?,?,?,?)")
                            ->execute([$name, $code, $sort, $status]);
                        add_log(get_user_id(), 'create', 'fee_item', "新增费用项目: $name");
                    }
                }
                if (!$err) { flash_set('已保存', 'success'); redirect('fee_item.php'); }
            } catch (Exception $e) {
                error_log('Fee item save error: ' . $e->getMessage());
                $err = '保存失败：' . $e->getMessage();
            }
        }
    }

    if ($action === 'delete') {
        $id = intval($_POST['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM fee_items WHERE id=?");
        $st->execute([$id]);
        $ft = $st->fetch();
        if (!$ft) {
            $err = '费用项目不存在';
        } else {
            // 直接删：单据里的费用名是快照（doc_fees.fee_name），历史单据不会变成空白，无需回写
            $pdo->prepare("DELETE FROM fee_items WHERE id=?")->execute([$id]);
            add_log(get_user_id(), 'delete', 'fee_item', "删除费用项目: {$ft['name']}");
            flash_set('已删除，历史单据上的费用名称不受影响', 'success');
            redirect('fee_item.php');
        }
    }
}

$editId = intval($_GET['edit'] ?? 0);
$edit   = null;
if ($editId) {
    $st = $pdo->prepare("SELECT * FROM fee_items WHERE id=?");
    $st->execute([$editId]);
    $edit = $st->fetch();
}
// 每条被多少张单据用过（按名称快照匹配），删除前给个影响面参考
$list = $pdo->query("SELECT p.*,
        (SELECT COUNT(*) FROM doc_fees d WHERE d.fee_name=p.name) as used_count
    FROM fee_items p ORDER BY p.sort, p.id")->fetchAll();

require_once __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-receipt"></i> 费用项目</h1>
    <a href="../system/settings.php" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> 返回系统设置</a>
</div>

<?php if ($err): ?><div class="alert alert-danger"><?= htmlspecialchars($err) ?></div><?php endif; ?>

<div class="alert alert-info">
    这里的项目会出现在报价单 / 销售订单 / 出库单的「费用明细」下拉里。<strong>费用单独记在单据上，不进商品明细</strong>，所以不会影响库存、出库和商品销售排行。
    停用的项目不再出现在下拉中，历史单据仍显示当时的名称。
</div>

<div class="card"><div class="card-header"><strong><?= $edit ? '编辑' : '新增' ?>费用项目</strong></div><div class="card-body">
<form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= $edit['id'] ?? 0 ?>">
    <div class="form-row">
        <div class="form-group">
            <label class="form-label">名称 <span class="required">*</span></label>
            <input type="text" name="name" class="form-control" required value="<?= htmlspecialchars($edit['name'] ?? '') ?>" placeholder="如：安装费">
        </div>
        <div class="form-group">
            <label class="form-label">费用代码</label>
            <?php if ($edit): ?>
            <div class="form-control" style="background:var(--gray-100);"><?= htmlspecialchars($edit['code']) ?></div>
            <small style="color:var(--gray-500);">内部标识，保存后不可修改</small>
            <?php else: ?>
            <input type="text" name="code" class="form-control" value="" placeholder="如：install" pattern="[a-zA-Z0-9_]+">
            <small style="color:var(--gray-500);">字母/数字/下划线，保存后不可修改</small>
            <?php endif; ?>
        </div>
        <div class="form-group">
            <label class="form-label">排序</label>
            <input type="number" name="sort" class="form-control" value="<?= intval($edit['sort'] ?? 0) ?>">
        </div>
        <div class="form-group">
            <label class="form-label">状态</label>
            <div style="padding-top:6px;">
                <label><input type="checkbox" name="status" value="1" <?= !isset($edit['status']) || intval($edit['status']) === 1 ? 'checked' : '' ?>> 启用</label>
            </div>
            <small style="color:var(--gray-500);">停用后不出现在新单据的费用下拉里</small>
        </div>
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> 保存</button>
    <?php if ($edit): ?><a href="fee_item.php" class="btn btn-outline">取消编辑</a><?php endif; ?>
</form>
</div></div>

<div class="card"><div class="card-header"><strong>已有费用项目</strong></div>
<div class="card-body" style="padding:0;"><div class="table-container">
<table>
<thead><tr><th>排序</th><th>名称</th><th>代码</th><th>状态</th><th>已被单据引用</th><th>操作</th></tr></thead>
<tbody>
<?php if ($list): foreach ($list as $ft): ?>
<tr>
    <td><?= intval($ft['sort']) ?></td>
    <td><strong><?= htmlspecialchars($ft['name']) ?></strong></td>
    <td><code><?= htmlspecialchars($ft['code']) ?></code></td>
    <td><?= intval($ft['status']) === 1 ? '<span class="badge badge-success">启用</span>' : '<span class="badge badge-gray">停用</span>' ?></td>
    <td><?= intval($ft['used_count']) ?> 张单据</td>
    <td>
        <div class="table-actions">
            <a href="fee_item.php?edit=<?=$ft['id']?>" class="btn btn-sm btn-outline">编辑</a>
            <form method="post" style="display:inline;" onsubmit="return confirm('确定删除「<?=htmlspecialchars($ft['name'], ENT_QUOTES)?>」吗？<?= intval($ft['used_count']) > 0 ? '\n\n已有 '.intval($ft['used_count']).' 张单据用过它，历史单据上的费用名称会保留，不受影响。' : '' ?>');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?=$ft['id']?>">
                <button type="submit" class="btn btn-sm btn-danger">删除</button>
            </form>
        </div>
    </td>
</tr>
<?php endforeach; else: ?>
<tr><td colspan="6"><div class="empty-state"><i class="fa-solid fa-receipt"></i><p>暂无费用项目</p></div></td></tr>
<?php endif; ?>
</tbody>
</table></div></div></div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
