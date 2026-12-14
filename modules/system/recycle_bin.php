<?php
/**
 * 业务回收站（一期：CRM 客户 + 跟进记录）
 * 仅管理员可查看/恢复/彻底删除；不新增权限码。
 */
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
ini_set('display_errors', '0');
if (!ob_get_level()) { ob_start(); }

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/migration.php';
require_once __DIR__ . '/../../includes/recycle_bin.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../index.php');
    exit;
}
if (get_user_role() !== 'admin') {
    die('无权限：回收站仅管理员可操作。');
}

$pdo = getDB();
run_migrations();

$err = '';
$precheck = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    $id = intval($_POST['id'] ?? 0);

    if ($action === 'precheck') {
        try {
            $precheck = recycle_bin_precheck($pdo, $id);
        } catch (Exception $e) {
            $err = '预检失败：' . $e->getMessage();
        }
    } elseif ($action === 'restore') {
        try {
            $report = recycle_bin_restore($pdo, $id);
            $tail = !empty($report['warnings']) ? '（' . count($report['warnings']) . ' 条提示，见恢复报告）' : '';
            flash_set('已恢复回收站记录 #' . $id . $tail, 'success');
        } catch (Exception $e) {
            flash_set('恢复失败：' . $e->getMessage());
        }
        redirect('recycle_bin.php');
    } elseif ($action === 'restore_downgrade') {
        if (($_POST['confirm_text'] ?? '') !== 'DOWNGRADE') {
            flash_set('降级恢复失败：请输入 DOWNGRADE 确认');
        } else {
            try {
                $report = recycle_bin_restore($pdo, $id, 'downgrade');
                $tail = !empty($report['warnings']) ? '（' . count($report['warnings']) . ' 条提示，见恢复报告）' : '';
                flash_set('已降级恢复回收站记录 #' . $id . '，新单号 ' . ($report['new_no'] ?? '—') . $tail, 'success');
            } catch (Exception $e) {
                flash_set('降级恢复失败：' . $e->getMessage());
            }
        }
        redirect('recycle_bin.php');
    } elseif ($action === 'purge') {
        if (($_POST['confirm_text'] ?? '') !== 'DELETE') {
            flash_set('彻底删除失败：请输入 DELETE 确认');
        } else {
            try {
                recycle_bin_purge($pdo, $id);
                flash_set('已彻底删除回收站记录 #' . $id, 'success');
            } catch (Exception $e) {
                flash_set('彻底删除失败：' . $e->getMessage());
            }
        }
        redirect('recycle_bin.php');
    } elseif ($action === 'batch_purge') {
        if (($_POST['confirm_text'] ?? '') !== 'DELETE') {
            flash_set('批量彻底删除失败：请输入 DELETE 确认');
        } else {
            $rawIds = $_POST['ids'] ?? [];
            if (!is_array($rawIds)) $rawIds = [];
            $result = recycle_bin_batch_purge($pdo, $rawIds);
            if (!$result['total']) {
                flash_set('批量彻底删除失败：未选择待恢复记录');
            } else {
                $msg = '批量彻底删除完成：成功 ' . count($result['ok']) . ' 条';
                if ($result['failed']) {
                    $parts = [];
                    foreach (array_slice($result['failed'], 0, 10) as $f) {
                        $parts[] = '#' . intval($f['id']) . '（' . $f['msg'] . '）';
                    }
                    if (count($result['failed']) > 10) $parts[] = '等 ' . count($result['failed']) . ' 条';
                    $msg .= '，失败 ' . count($result['failed']) . ' 条：' . implode('、', $parts);
                }
                flash_set($msg, $result['failed'] ? 'warning' : 'success');
            }
        }
        redirect('recycle_bin.php');
    } elseif ($action === 'clear_history') {
        if (($_POST['confirm_text'] ?? '') !== 'CLEAR HISTORY') {
            flash_set('清理历史记录失败：请输入 CLEAR HISTORY 确认');
        } else {
            try {
                $n = recycle_bin_clear_history($pdo);
                flash_set($n > 0 ? "已清理历史记录 {$n} 条（待恢复记录未动）" : '没有可清理的历史记录', 'success');
            } catch (Exception $e) {
                flash_set('清理历史记录失败：' . $e->getMessage());
            }
        }
        redirect('recycle_bin.php');
    }
}

function rb_h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function rb_type_name($type) {
    $map = [
        'customer' => 'CRM 客户',
        'followup' => '跟进记录',
        'quote' => '销售报价',
        'contract' => '销售合同',
        'sales_order' => '销售订单',
        'sales_outstock' => '销售出库',
    ];
    return $map[$type] ?? $type;
}

$detailId = intval($_GET['id'] ?? 0);
if ($precheck && empty($detailId)) $detailId = intval($precheck['entry']['id'] ?? 0);

// 列表不读 snapshot_json / file_manifest / restore_report 大字段，避免历史记录多了拖慢页面
$list = $pdo->query("SELECT id, object_type, object_id, object_title, original_no, deleted_by_name,
    deleted_at, status, restored_at, purged_at FROM recycle_bin ORDER BY id DESC LIMIT 200")
    ->fetchAll(PDO::FETCH_ASSOC);
$pendingCount = intval($pdo->query("SELECT COUNT(*) FROM recycle_bin WHERE status='pending'")->fetchColumn());
$historyCount = intval($pdo->query("SELECT COUNT(*) FROM recycle_bin WHERE status IN ('restored','purged')")->fetchColumn());
$detail = null;
if ($detailId > 0) {
    try { $detail = recycle_bin_load_entry($pdo, $detailId); } catch (Exception $e) { $err = $e->getMessage(); }
}

require_once __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-trash"></i> 回收站</h1>
    <a href="settings.php" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> 返回系统设置</a>
</div>

<?php if ($err): ?>
<div class="alert alert-danger"><?= rb_h($err) ?></div>
<?php endif; ?>

<div class="alert alert-info">
    支持 <strong>CRM 客户 / 跟进记录 / 销售报价 / 销售合同 / 销售订单 / 销售出库</strong>。删除时先保存快照，管理员可预检后按原 ID / 原单号恢复；
    冲突会阻止原样恢复，不会自动改名或覆盖。销售单据遇冲突时可显式选择「降级恢复」：生成新单号 + 草稿状态，原单号写入备注，金额/收款/出库等派生字段重置。
    状态重算函数只用于校验报告，不会覆盖快照状态。
</div>

<div class="card">
    <div class="card-body" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
        <div style="color:var(--gray-600);font-size:13px;">
            待恢复 <strong><?= $pendingCount ?></strong> 条 · 历史记录（已恢复/已彻底删除）<strong><?= $historyCount ?></strong> 条
        </div>
        <form method="post" onsubmit="return confirm('只清理“已恢复/已彻底删除”的历史记录，待恢复记录不会动。确定继续吗？');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="clear_history">
            <input type="hidden" name="confirm_text" value="CLEAR HISTORY">
            <button type="submit" class="btn btn-outline" <?= $historyCount === 0 ? 'disabled' : '' ?>>
                <i class="fa-solid fa-broom"></i> 清理历史记录
            </button>
        </form>
        <span style="color:var(--gray-500);font-size:12px;">恢复成功后已自动清空快照大字段，只保留审计摘要。</span>
    </div>
</div>

<?php if ($precheck): ?>
<div class="card">
    <div class="card-header"><strong>预检结果：#<?= intval($precheck['entry']['id']) ?></strong></div>
    <div class="card-body">
        <?php if ($precheck['ok']): ?>
            <div class="alert alert-success">未发现阻断项，可以恢复。</div>
        <?php else: ?>
            <div class="alert alert-danger">
                <strong>发现冲突，不能原样恢复：</strong>
                <ul style="margin:8px 0 0 18px;">
                    <?php foreach ($precheck['conflicts'] as $c): ?><li><?= rb_h($c) ?></li><?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        <?php if ($precheck['warnings']): ?>
        <div class="alert alert-warning">
            <strong>提示：</strong>
            <ul style="margin:8px 0 0 18px;">
                <?php foreach ($precheck['warnings'] as $w): ?><li><?= rb_h($w) ?></li><?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>
        <?php if ($precheck['orphans']): ?>
        <div style="color:var(--gray-600);font-size:13px;">
            孤儿引用：<?php foreach ($precheck['orphans'] as $o): ?><?= rb_h($o['label']) ?>(<?= intval($o['count']) ?>) <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if (in_array($precheck['entry']['object_type'], recycle_bin_sales_types(), true)): ?>
        <div class="alert alert-warning" style="margin-bottom:0;margin-top:10px;">
            销售单据：原样恢复遇冲突时，可在下方使用「降级恢复」（新单号 + 草稿）。该操作不会改动原冲突对象，也不会回写上游合同/报价状态。
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($detail): ?>
<?php
$snap = $detail['_snapshot'];
$obj = $snap['object'] ?? [];
$objRow = $obj['row'] ?? [];
$children = $snap['children'] ?? [];
?>
<div class="card">
    <div class="card-header"><strong>快照详情 #<?= intval($detail['id']) ?> · <?= rb_h(rb_type_name($detail['object_type'])) ?></strong></div>
    <div class="card-body" style="padding:0;">
        <div class="table-container">
        <table>
            <tbody>
            <tr><th style="width:160px;">原对象</th><td><?= rb_h(rb_type_name($detail['object_type'])) ?> ID <?= intval($detail['object_id']) ?></td></tr>
            <tr><th>标题</th><td><?= rb_h($detail['object_title']) ?></td></tr>
            <tr><th>原编码/单号</th><td><?= rb_h($detail['original_no'] ?: '—') ?></td></tr>
            <tr><th>删除人 / 时间</th><td><?= rb_h($detail['deleted_by_name']) ?> · <?= rb_h($detail['deleted_at']) ?></td></tr>
            <tr><th>删除入口</th><td><?= rb_h($detail['source'] ?: '—') ?></td></tr>
            <tr><th>状态</th><td>
                <?php if ($detail['status'] === 'pending'): ?><span class="badge badge-warning">待恢复</span>
                <?php elseif ($detail['status'] === 'restored'): ?><span class="badge badge-success">已恢复</span>
                <?php else: ?><span class="badge badge-gray">已彻底删除</span><?php endif; ?>
            </td></tr>
            <?php if (!empty($detail['restore_report'])): ?>
            <tr><th>恢复报告</th><td><pre style="white-space:pre-wrap;margin:0;font-size:12px;"><?= rb_h($detail['restore_report']) ?></pre></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<?php if (empty($objRow) && $detail['status'] !== 'pending'): ?>
<div class="alert alert-info">
    该记录已<?= $detail['status'] === 'restored' ? '恢复' : '彻底删除' ?>，快照大字段已按策略清理，仅保留上方审计摘要<?= !empty($detail['restore_report']) ? '与恢复报告' : '' ?>。
</div>
<?php endif; ?>

<?php if ($objRow): ?>
<div class="card">
    <div class="card-header"><strong>主记录快照</strong></div>
    <div class="card-body" style="padding:0;"><div class="table-container">
    <table><tbody>
    <?php foreach ($objRow as $k => $v): ?>
        <?php if (is_array($v)) continue; ?>
        <tr><th style="width:180px;"><?= rb_h($k) ?></th><td><?= rb_h($v === null ? 'NULL' : $v) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    </div></div>
</div>
<?php endif; ?>

<?php if ($children): ?>
<div class="card">
    <div class="card-header"><strong>关联快照</strong></div>
    <div class="card-body">
        <?php foreach ($children as $tbl => $rows): ?>
            <div style="margin-bottom:6px;"><strong><?= rb_h($tbl) ?></strong>：<?= count($rows) ?> 条</div>
        <?php endforeach; ?>
        <?php if (!empty($snap['orphans'])): ?>
        <div style="margin-top:10px;color:var(--gray-600);font-size:13px;">
            删除时孤儿引用：<?php foreach ($snap['orphans'] as $o): ?><?= rb_h($o['label']) ?>(<?= intval($o['count']) ?>) <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($snap['upstream'])): ?>
<div class="card">
    <div class="card-header"><strong>上游状态快照</strong></div>
    <div class="card-body" style="padding:0;"><div class="table-container">
    <table><thead><tr><th>上游</th><th>表</th><th>ID</th><th>删除前状态</th><th>删除后状态</th></tr></thead><tbody>
    <?php foreach ($snap['upstream'] as $key => $ref): ?>
        <?php
            $urow = $ref['row'] ?? [];
            $prow = $snap['post_delete'][$key]['row'] ?? [];
            $uState = $urow['status'] ?? '—';
            if (isset($urow['order_id'])) $uState .= ' / order_id=' . ($urow['order_id'] === null ? 'NULL' : intval($urow['order_id']));
            if (isset($urow['contract_id'])) $uState .= ' / contract_id=' . ($urow['contract_id'] === null ? 'NULL' : intval($urow['contract_id']));
            $pState = $prow ? ($prow['status'] ?? '—') : '—';
        ?>
        <tr>
            <td><?= rb_h($key) ?></td>
            <td><?= rb_h($ref['table'] ?? '') ?></td>
            <td><?= intval($ref['id'] ?? 0) ?></td>
            <td><?= rb_h($uState) ?></td>
            <td><?= rb_h($pState) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table>
    </div></div>
</div>
<?php endif; ?>

<?php if ($detail['_manifest']): ?>
<div class="card">
    <div class="card-header"><strong>附件隔离清单</strong></div>
    <div class="card-body" style="padding:0;"><div class="table-container">
    <table><thead><tr><th>原路径</th><th>隔离路径</th><th>SHA256</th><th>状态</th></tr></thead><tbody>
    <?php foreach ($detail['_manifest'] as $f): ?>
    <tr>
        <td><?= rb_h($f['original'] ?? '') ?></td>
        <td><?= rb_h($f['quarantine'] ?: '—') ?></td>
        <td style="font-size:11px;"><?= rb_h($f['sha256'] ?: '—') ?></td>
        <td><?= !empty($f['moved']) ? '已隔离' : (!empty($f['missing']) ? '删除时文件不存在' : '共享引用，未移动') ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody></table>
    </div></div>
</div>
<?php endif; ?>

<?php if ($detail['status'] === 'pending'): ?>
<div class="card">
    <div class="card-body" style="display:flex;gap:8px;flex-wrap:wrap;">
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="precheck">
            <input type="hidden" name="id" value="<?= intval($detail['id']) ?>">
            <button type="submit" class="btn btn-outline"><i class="fa-solid fa-magnifying-glass"></i> 预检查冲突</button>
        </form>
        <form method="post" onsubmit="return confirm('确定按原 ID / 原编码恢复吗？');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="restore">
            <input type="hidden" name="id" value="<?= intval($detail['id']) ?>">
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-rotate-left"></i> 恢复</button>
        </form>
        <?php if (in_array($detail['object_type'], recycle_bin_sales_types(), true)): ?>
        <form method="post" style="display:inline-flex;align-items:center;gap:6px;border:1px solid var(--warning,#e0a800);border-radius:4px;padding:4px 6px;"
              onsubmit="return confirm('降级恢复会生成新单号和草稿单据，金额/收款/出库派生字段重置，原对象不会被改动。确定继续吗？');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="restore_downgrade">
            <input type="hidden" name="id" value="<?= intval($detail['id']) ?>">
            <input type="text" name="confirm_text" required pattern="DOWNGRADE" placeholder="输入 DOWNGRADE"
                   style="width:130px;" title="手动输入 DOWNGRADE 以二次确认">
            <button type="submit" class="btn btn-warning"><i class="fa-solid fa-rotate-right"></i> 降级恢复</button>
        </form>
        <?php endif; ?>
        <form method="post" onsubmit="return confirm('彻底删除后不可恢复，隔离附件也会被删除。确定继续吗？');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="purge">
            <input type="hidden" name="confirm_text" value="DELETE">
            <input type="hidden" name="id" value="<?= intval($detail['id']) ?>">
            <button type="submit" class="btn btn-danger"><i class="fa-solid fa-trash-can"></i> 彻底删除</button>
        </form>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<div class="card">
    <div class="card-header"><strong>回收站列表（最近 200 条）</strong></div>
    <div class="card-body" style="padding:0;">
    <form method="post" id="rbBatchForm" onsubmit="return rbBatchConfirm();">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="batch_purge">
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 12px;border-bottom:1px solid var(--gray-200,#eee);">
            <label style="font-size:13px;color:var(--gray-600);"><input type="checkbox" id="rbSelectAll"> 全选本页待恢复</label>
            <input type="text" id="rbConfirmText" name="confirm_text" required pattern="DELETE" placeholder="输入 DELETE" style="width:120px;" title="输入 DELETE 以确认批量彻底删除">
            <button type="submit" id="rbBatchBtn" class="btn btn-danger btn-sm" disabled><i class="fa-solid fa-trash-can"></i> 批量彻底删除（<span id="rbBatchCount">0</span>）</button>
            <span style="color:var(--gray-500);font-size:12px;">仅处理待恢复；已恢复/已彻底删除不可勾选。</span>
        </div>
        <div class="table-container">
        <table>
        <thead><tr><th style="width:36px;">选</th><th>ID</th><th>类型</th><th>标题</th><th>原编码</th><th>删除人</th><th>删除时间</th><th>状态</th><th>操作</th></tr></thead>
        <tbody>
        <?php if ($list): foreach ($list as $r): ?>
        <tr>
            <td><input type="checkbox" class="rb-row-check" name="ids[]" value="<?= intval($r['id']) ?>" <?= $r['status'] === 'pending' ? '' : 'disabled' ?>></td>
            <td>#<?= intval($r['id']) ?></td>
            <td><?= rb_h(rb_type_name($r['object_type'])) ?></td>
            <td><?= rb_h($r['object_title']) ?></td>
            <td><?= rb_h($r['original_no'] ?: '—') ?></td>
            <td><?= rb_h($r['deleted_by_name']) ?></td>
            <td><?= rb_h($r['deleted_at']) ?></td>
            <td>
                <?php if ($r['status'] === 'pending'): ?><span class="badge badge-warning">待恢复</span>
                <?php elseif ($r['status'] === 'restored'): ?><span class="badge badge-success">已恢复</span>
                <?php else: ?><span class="badge badge-gray">已彻底删除</span><?php endif; ?>
            </td>
            <td><a class="btn btn-sm btn-outline" href="recycle_bin.php?id=<?= intval($r['id']) ?>">详情</a></td>
        </tr>
        <?php endforeach; else: ?>
        <tr><td colspan="9"><div class="empty-state"><i class="fa-solid fa-trash"></i><p>回收站为空</p></div></td></tr>
        <?php endif; ?>
        </tbody>
        </table>
        </div>
    </form>
    </div>
</div>

<script>
(function () {
    var form = document.getElementById('rbBatchForm');
    if (!form) return;
    var all = document.getElementById('rbSelectAll');
    var btn = document.getElementById('rbBatchBtn');
    var countEl = document.getElementById('rbBatchCount');
    var txt = document.getElementById('rbConfirmText');
    var boxes = [].slice.call(form.querySelectorAll('.rb-row-check:not(:disabled)'));
    function selectedCount() {
        return boxes.filter(function (b) { return b.checked; }).length;
    }
    function refresh() {
        var n = selectedCount();
        btn.disabled = n === 0;
        countEl.textContent = n;
        if (all) {
            all.disabled = boxes.length === 0;
            all.checked = boxes.length > 0 && n === boxes.length;
            all.indeterminate = n > 0 && n < boxes.length;
        }
    }
    boxes.forEach(function (b) { b.addEventListener('change', refresh); });
    if (all) all.addEventListener('change', function () {
        boxes.forEach(function (b) { b.checked = all.checked; });
        refresh();
    });
    refresh();
    window.rbBatchConfirm = function () {
        if (txt.value !== 'DELETE') { alert('请输入 DELETE 确认'); txt.focus(); return false; }
        var n = selectedCount();
        if (!n) { alert('请先选择待恢复记录'); return false; }
        return confirm('确定彻底删除选中的 ' + n + ' 条待恢复记录吗？隔离附件也会被删除，且不可恢复。');
    };
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
