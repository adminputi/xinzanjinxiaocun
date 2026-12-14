<?php
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
ini_set('display_errors', '0');
if (!ob_get_level()) { ob_start(); }

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/migration.php';
require_permission('finance_receive');
// 收款用途是收款单的基础配置，改名会影响所有引用它的收款记录显示，
// 所以新增/编辑/删除只允许管理员。放在 POST 处理之前做页面级拦截，
// 下面 save / delete 两个分支一并覆盖，非管理员连表单都看不到
if (get_user_role() !== 'admin') {
    die('无权限：收款用途仅管理员可维护。<a href="receive.php">返回收款记录</a>');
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

        if ($name === '') $err = '请填写用途名称';
        elseif (!$id && $code === '') $err = '请填写用途代码';
        elseif ($code !== '' && !preg_match('/^[a-zA-Z0-9_]+$/', $code)) $err = '用途代码只能包含字母、数字、下划线';

        if (!$err) {
            try {
                if ($id) {
                    // code 是 receipts 表的外联键，编辑时不允许改动，避免历史收款对不上
                    $pdo->prepare("UPDATE receipt_purposes SET name=?, sort=?, status=? WHERE id=?")
                        ->execute([$name, $sort, $status, $id]);
                    add_log(get_user_id(), 'update', 'receipt_purpose', "编辑收款用途: $name");
                } else {
                    // 代码重复则提示，避免 INSERT 直接抛异常
                    $chk = $pdo->prepare("SELECT id FROM receipt_purposes WHERE code=? LIMIT 1");
                    $chk->execute([$code]);
                    if ($chk->fetch()) {
                        $err = "用途代码「$code」已存在，请换一个";
                    } else {
                        $pdo->prepare("INSERT INTO receipt_purposes (name, code, sort, status) VALUES (?,?,?,?)")
                            ->execute([$name, $code, $sort, $status]);
                        add_log(get_user_id(), 'create', 'receipt_purpose', "新增收款用途: $name");
                    }
                }
                if (!$err) { flash_set('已保存', 'success'); redirect('receive_purpose.php'); }
            } catch (Exception $e) {
                error_log('Receipt purpose save error: ' . $e->getMessage());
                $err = '保存失败：' . $e->getMessage();
            }
        }
    }

    if ($action === 'delete') {
        $id = intval($_POST['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM receipt_purposes WHERE id=?");
        $st->execute([$id]);
        $pt = $st->fetch();
        if (!$pt) {
            $err = '收款用途不存在';
        } else {
            // 允许删除，但 receipts.purpose 里存的是 code，直接删会让历史收款显示不出名称。
            // 所以删除前先把这些历史记录的 purpose **固化成当时的中文名**：
            // 之后 receipt_purpose_label() 在映射表里找不到这个 code，会直接显示原值，
            // 于是历史收款仍然显示「定金」「尾款」等文字，不会变成空白或英文代码。
            // （这与合同付款方式「被引用禁止删除」不同 —— 那边改的是合同条款模板，影响更大）
            $used = $pdo->prepare("SELECT COUNT(*) FROM receipts WHERE purpose=?");
            $used->execute([$pt['code']]);
            $usedCount = intval($used->fetchColumn());
            if ($usedCount > 0) {
                $pdo->prepare("UPDATE receipts SET purpose=? WHERE purpose=?")->execute([$pt['name'], $pt['code']]);
            }
            $pdo->prepare("DELETE FROM receipt_purposes WHERE id=?")->execute([$id]);
            add_log(get_user_id(), 'delete', 'receipt_purpose', "删除收款用途: {$pt['name']}（影响 {$usedCount} 笔收款）");
            flash_set($usedCount > 0
                ? "已删除。{$usedCount} 笔历史收款的用途已保留为「{$pt['name']}」，显示不受影响"
                : '已删除', 'success');
            redirect('receive_purpose.php');
        }
    }
}

$editId = intval($_GET['edit'] ?? 0);
$edit   = null;
if ($editId) {
    $st = $pdo->prepare("SELECT * FROM receipt_purposes WHERE id=?");
    $st->execute([$editId]);
    $edit = $st->fetch();
}
// 顺带统计每条用途被多少笔收款引用：删除时要靠它提示影响范围
$list = $pdo->query("SELECT p.*,
        (SELECT COUNT(*) FROM receipts r WHERE r.purpose=p.code) as used_count
    FROM receipt_purposes p ORDER BY p.sort, p.id")->fetchAll();

require_once __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-tags"></i> 收款用途</h1>
    <a href="receive.php" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> 返回收款记录</a>
</div>

<?php if ($err): ?><div class="alert alert-danger"><?= htmlspecialchars($err) ?></div><?php endif; ?>

<div class="card"><div class="card-header"><strong><?= $edit ? '编辑' : '新增' ?>用途</strong></div><div class="card-body">
<form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= $edit['id'] ?? 0 ?>">
    <div class="form-row">
        <div class="form-group">
            <label class="form-label">名称 <span class="required">*</span></label>
            <input type="text" name="name" class="form-control" required value="<?= htmlspecialchars($edit['name'] ?? '') ?>" placeholder="如：全款">
        </div>
        <div class="form-group">
            <label class="form-label">用途代码</label>
            <?php if ($edit): ?>
            <div class="form-control" style="background:var(--gray-100);"><?= htmlspecialchars($edit['code']) ?></div>
            <small style="color:var(--gray-500);">已被收款记录引用，不支持修改</small>
            <?php else: ?>
            <input type="text" name="code" class="form-control" value="" placeholder="如：full / deposit" pattern="[a-zA-Z0-9_]+">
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
            <small style="color:var(--gray-500);">停用后不出现在收款表单下拉，已有记录照常显示</small>
        </div>
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> 保存</button>
    <?php if ($edit): ?><a href="receive_purpose.php" class="btn btn-outline">取消编辑</a><?php endif; ?>
</form>
</div></div>

<div class="card"><div class="card-header"><strong>已有用途</strong></div>
<div class="card-body" style="padding:0;"><div class="table-container">
<table>
<thead><tr><th>排序</th><th>名称</th><th>代码</th><th>状态</th><th>被引用</th><th>操作</th></tr></thead>
<tbody>
<?php if ($list): foreach ($list as $pt): ?>
<tr>
    <td><?= intval($pt['sort']) ?></td>
    <td><strong><?= htmlspecialchars($pt['name']) ?></strong></td>
    <td><code><?= htmlspecialchars($pt['code']) ?></code></td>
    <td><?= intval($pt['status']) === 1 ? '<span class="badge badge-success">启用</span>' : '<span class="badge badge-gray">停用</span>' ?></td>
    <td><?= intval($pt['used_count']) ?> 笔</td>
    <td>
        <div class="table-actions">
            <a href="receive_purpose.php?edit=<?=$pt['id']?>" class="btn btn-sm btn-outline">编辑</a>
            <form method="post" style="display:inline;" onsubmit="return confirm('确定删除「<?=htmlspecialchars($pt['name'], ENT_QUOTES)?>」吗？<?= intval($pt['used_count']) > 0 ? '\n\n该用途已被 '.intval($pt['used_count']).' 笔收款使用，删除后这些记录仍将显示「'.htmlspecialchars($pt['name'], ENT_QUOTES).'」，不受影响。' : '' ?>');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?=$pt['id']?>">
                <button type="submit" class="btn btn-sm btn-danger">删除</button>
            </form>
        </div>
    </td>
</tr>
<?php endforeach; else: ?>
<tr><td colspan="6"><div class="empty-state"><i class="fa-solid fa-tags"></i><p>暂无收款用途</p></div></td></tr>
<?php endif; ?>
</tbody>
</table></div></div></div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
