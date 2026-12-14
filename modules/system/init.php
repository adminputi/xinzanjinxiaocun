<?php
require_once __DIR__ . '/../../includes/header.php';
// 系统初始化：会 TRUNCATE 业务表，默认仅管理员（check_permission 里 admin 直通，
// 其他角色需在「角色权限」里显式勾选 system_init 才有）。
// 走权限项而不是硬编码 admin，是为了将来要授权给别人时不用改代码
require_permission('system_init');

$pdo = getDB();
// 回收站表可能还没建（老库升级时）；初始化页计数前先跑幂等迁移
require_once __DIR__ . '/../../includes/migration.php';
require_once __DIR__ . '/../../includes/recycle_bin.php';
run_migrations();

$success = '';
$error = '';

// 初始化分类定义
$categories = [
    'products'       => ['name' => '商品初始化',        'icon' => 'box',           'tables' => ['products', 'product_categories', 'units', 'product_images'], 'reinsert' => true],
    'warehouses'     => ['name' => '仓库初始化',        'icon' => 'warehouse',      'tables' => ['warehouses'], 'reinsert' => true],
    'inventory'      => ['name' => '仓库数据初始化',    'icon' => 'database',       'tables' => ['inventory', 'inventory_logs']],
    // 员工表已废除，改用 users 表管理所有业务人员
    'suppliers'      => ['name' => '供应商初始化',      'icon' => 'truck',          'tables' => ['suppliers']],
    'customers'      => ['name' => '客户初始化',        'icon' => 'users',          'tables' => ['customers', 'customer_followups', 'customer_transfer_logs', 'user_customer_flags']],
    'purchase'       => ['name' => '采购记录清空',      'icon' => 'shopping-cart',  'tables' => ['purchase_orders', 'purchase_order_items', 'purchase_instocks', 'purchase_instock_items', 'purchase_returns', 'purchase_return_items']],
    // 销售族补齐：报价、合同、费用明细、出库收款日志都要随初始化一起清空；第一张表仍作为页面计数表
    'sales'          => ['name' => '销售记录清空',      'icon' => 'shopping-bag',   'tables' => ['sales_orders', 'sales_order_items', 'sales_outstocks', 'sales_outstock_items', 'sales_outstock_paylogs', 'sales_returns', 'sales_return_items', 'sales_quotes', 'sales_quote_items', 'sales_contracts', 'doc_fees']],
    'transfer'       => ['name' => '库存调拨清空',      'icon' => 'refresh-cw',     'tables' => ['transfers', 'transfer_items']],
    'check'          => ['name' => '盘点记录清空',      'icon' => 'clipboard',      'tables' => ['check_orders', 'check_items']],
    'loss'           => ['name' => '库存调整清空',      'icon' => 'alert-triangle', 'tables' => ['loss_orders', 'loss_items']],
    // 财务族补齐：核销明细、折让申请、付款核销明细必须跟着主表清空
    'finance'        => ['name' => '财务记录清空',      'icon' => 'dollar-sign',    'tables' => ['receipts', 'receipt_allocations', 'receipt_rebate_applies', 'payments', 'payment_allocations']],
    // 售后追踪族：主表 + 明细 + 流程 + 售后记录
    'after_sales'    => ['name' => '售后追踪清空',      'icon' => 'qrcode',         'tables' => ['tracking_codes', 'tracking_code_items', 'tracking_processes', 'tracking_after_sales']],
    'logs'           => ['name' => '操作日志清空',      'icon' => 'file-text',      'tables' => ['operation_logs']],
    // 回收站必须随系统初始化一起清空，否则 TRUNCATE 重置自增 ID 后旧快照会挂到新数据上
    'recycle'        => ['name' => '回收站清空',        'icon' => 'trash',          'tables' => ['recycle_bin']],
];

// 重新插入默认数据
function reinsert_defaults($pdo, $cat) {
    if ($cat === 'products') {
        // 重新插入默认单位
        try {
            $pdo->exec("INSERT INTO `units` (`name`) VALUES ('个'),('箱'),('件'),('套'),('千克'),('克'),('吨'),('米'),('升'),('包'),('瓶'),('桶')");
        } catch(Exception $e) {}
    } elseif ($cat === 'warehouses') {
        try {
            $pdo->exec("INSERT INTO `warehouses` (`name`, `code`) VALUES ('主仓库', 'MAIN')");
        } catch(Exception $e) {}
    }
}

// ===== 二次确认（2026-10-31 新增）=====
// 初始化会 TRUNCATE 业务表、不可回滚。原来只靠浏览器的 confirm() 拦一下 —— 那是纯前端的，
// 直接构造 POST 请求就能完全绕过。所以真正的拦截至服务端：必须同时通过「确认文字」和
// 「当前登录者的密码」，两样都对才执行，否则一律不动数据。
// 失败按会话计数防爆破：连续 5 次锁 15 分钟（与售后追踪的密码验证同一套思路）。
// 确认文字用英文 DELETE / DELETE ALL，避开中文输入法的全角、半角问题；
// 「一键全部」危害更大，要求更长的词，形成强度分级。
$initAttemptKey = 'init_attempts';
$initAttempts = $_SESSION[$initAttemptKey] ?? ['count' => 0, 'time' => 0];
if ($initAttempts['count'] >= 5 && (time() - $initAttempts['time']) >= 900) {
    // 锁定期已过，重新给机会
    unset($_SESSION[$initAttemptKey]);
    $initAttempts = ['count' => 0, 'time' => 0];
}
$initLocked = ($initAttempts['count'] >= 5);

// 执行初始化
csrf_verify();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $items = $_POST['items'] ?? [];
    $needWord = 'DELETE';

    if ($action === 'all') {
        // 一键初始化：选中所有分类
        $items = array_keys($categories);
        $needWord = 'DELETE ALL';
    }

    if ($initLocked) {
        $error = '确认失败次数过多，请15分钟后再试';
        $items = [];
    } else {
        // 确认文字忽略大小写与首尾空格，避免用户被输入法/大小写卡住
        $confirmWord = strtoupper(trim($_POST['confirm_word'] ?? ''));
        $confirmPwd  = $_POST['confirm_password'] ?? '';

        // 校验的是【当前登录者自己】的密码 —— 谁操作谁负责，
        // 也避免为了做这事而让多人共享 admin 密码
        $pwdStmt = $pdo->prepare("SELECT password FROM users WHERE id=?");
        $pwdStmt->execute([get_user_id()]);
        $curHash = $pwdStmt->fetchColumn();
        $pwdOk = $curHash && $confirmPwd !== '' && password_verify($confirmPwd, $curHash);

        if ($confirmWord !== $needWord || !$pwdOk) {
            $initAttempts['count']++;
            $initAttempts['time'] = time();
            $_SESSION[$initAttemptKey] = $initAttempts;
            // 失败也要记日志：反复尝试清空数据库本身就是需要审计的行为，
            // 只记成功的话，真出事了查不到是谁在试
            add_log(get_user_id(), 'init_denied', 'system',
                '系统初始化二次确认失败（已连续失败 ' . $initAttempts['count'] . ' 次）');
            $left = max(0, 5 - $initAttempts['count']);
            $error = '确认文字或登录密码不正确，未执行任何操作。'
                . ($left > 0 ? '还剩 ' . $left . ' 次尝试机会。' : '尝试次数过多，请15分钟后再试。');
            $items = [];
        }
    }

    if (empty($items)) {
        if (!$error) $error = '请至少选择一个初始化项目';
    } else {
        // 二次确认通过，清空失败计数
        unset($_SESSION[$initAttemptKey]);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $cleared = [];

        foreach ($items as $key) {
            if (!isset($categories[$key])) continue;
            $cat = $categories[$key];
            // 注意：TRUNCATE 在 MySQL 中隐式提交事务，无法回滚
            foreach ($cat['tables'] as $table) {
                try {
                    $pdo->exec("TRUNCATE TABLE `$table`");
                } catch (Exception $e) {
                    error_log('Init truncate error: ' . $e->getMessage());
                    $error = "清空表 $table 失败，请查看系统日志";
                    break 2;
                }
            }
            // 回收站隔离目录一并清理（TRUNCATE 只清表，文件还在会成旧世界残留）
            if ($key === 'recycle') {
                recycle_bin_delete_dir(recycle_bin_quarantine_dir());
            }
            // 重新插入默认数据（幂等操作）
            if (!empty($cat['reinsert'])) {
                try {
                    reinsert_defaults($pdo, $key);
                } catch (Exception $e) {
                    error_log('Init reinsert error: ' . $e->getMessage());
                    $error = "重新插入默认数据失败，请查看系统日志";
                    break;
                }
            }
            $cleared[] = $cat['name'];
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        if (empty($error)) {
            $success = '已成功初始化：' . implode('、', $cleared);
            add_log(get_user_id(), 'init', 'system', '系统初始化：' . implode('、', $cleared));
        } else {
            // 初始化失败时确保外键检查恢复
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}

// 查询各分类的数据记录数
$counts = [];
foreach ($categories as $key => $cat) {
    $counts[$key] = $pdo->query("SELECT COUNT(*) FROM `{$cat['tables'][0]}`")->fetchColumn();
}
?>

<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-rotate-left"></i> 系统初始化</h1>
</div>

<?php if ($success): ?>
<div class="alert alert-success"><i class="fa-solid fa-check-circle"></i> <?= $success ?></div>
<?php endif; ?>
<?php if ($error): ?>
<div class="alert alert-error"><i class="fa-solid fa-circle-exclamation"></i> <?= $error ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-header">
        <h3 class="card-title"><i class="fa-solid fa-list-check"></i> 选择初始化项目</h3>
    </div>
    <div class="card-body">
        <?php // 回车/误触不该直接把表单发出去 —— 真正的提交只走 submitInit()，
              // 它会先弹二次确认。form.submit() 不触发 onsubmit，所以这里 return false 安全 ?>
        <form id="initForm" method="post" onsubmit="return false">
            <?= csrf_field() ?>
            <input type="hidden" name="action" id="initAction" value="selected">

            <div style="margin-bottom:16px;display:flex;gap:10px;flex-wrap:wrap;">
                <button type="button" class="btn btn-sm btn-outline" onclick="selectAll(true)"><i class="fa-solid fa-square-check"></i> 全选</button>
                <button type="button" class="btn btn-sm btn-outline" onclick="selectAll(false)"><i class="fa-solid fa-square"></i> 取消全选</button>
            </div>

            <div style="display:grid;grid-template-columns:repeat(auto-fill, minmax(320px, 1fr));gap:12px;">
                <?php foreach ($categories as $key => $cat): ?>
                <label class="init-item">
                    <input type="checkbox" name="items[]" value="<?= $key ?>" class="init-checkbox">
                    <span class="init-item-icon" style="background:var(--primary-light,#dbeafe);">
                        <i class="fa-solid fa-<?= $cat['icon'] ?>"></i>
                    </span>
                    <span class="init-item-info">
                        <strong><?= $cat['name'] ?></strong>
                        <small>当前 <?= $counts[$key] ?> 条记录</small>
                    </span>
                </label>
                <?php endforeach; ?>
            </div>

            <div style="margin-top:24px;padding-top:20px;border-top:1px solid var(--gray-200);display:flex;gap:12px;flex-wrap:wrap;">
                <?php // 两个按钮都不直接提交：先弹二次确认（确认文字 + 登录密码）。
                      // type 一律是 button —— 用 submit 的话误按回车就把表单发出去了 ?>
                <button type="button" class="btn btn-danger" onclick="openInitConfirm('all')">
                    <i class="fa-solid fa-triangle-exclamation"></i> 一键初始化全部数据
                </button>
                <button type="button" class="btn btn-primary" onclick="openInitConfirm('selected')">
                    <i class="fa-solid fa-rotate-left"></i> 初始化选中项目
                </button>
            </div>

            <?php // 二次确认弹窗：放在 <form> 内部，两个字段随表单一起 POST。
                  // 密码框 autocomplete="off"，且关闭弹窗时清空，不留在 DOM 里 ?>
            <div class="modal-overlay" id="initConfirmModal" style="display:none;">
                <div class="modal modal-md">
                    <div class="modal-header">
                        <h3 class="modal-title" style="color:var(--danger);"><i class="fa-solid fa-triangle-exclamation"></i> 危险操作确认</h3>
                        <button type="button" class="modal-close" onclick="closeInitConfirm()">&times;</button>
                    </div>
                    <div class="modal-body">
                        <p style="color:var(--danger);font-weight:bold;margin-bottom:12px;">此操作将永久清空以下数据，不可恢复！</p>
                        <div id="initConfirmList" style="background:var(--gray-100);border-radius:8px;padding:12px;margin-bottom:12px;font-size:13px;line-height:1.9;"></div>
                        <div class="form-group" style="margin-bottom:12px;">
                            <label class="form-label">确认文字</label>
                            <input type="text" id="initConfirmWord" name="confirm_word" class="form-control" autocomplete="off" spellcheck="false">
                            <small style="color:var(--gray-500);">请输入 <strong id="initNeedWord">DELETE</strong>（不区分大小写）</small>
                        </div>
                        <div class="form-group">
                            <label class="form-label">您的登录密码</label>
                            <input type="password" id="initConfirmPwd" name="confirm_password" class="form-control" autocomplete="off" placeholder="请输入当前登录账号的密码">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline" onclick="closeInitConfirm()">取消</button>
                        <button type="button" class="btn btn-danger" onclick="submitInit()"><i class="fa-solid fa-rotate-left"></i> 确认执行</button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<div class="card" style="margin-top:16px;">
    <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-circle-info"></i> 注意事项</h3></div>
    <div class="card-body" style="color:var(--gray-600);font-size:13px;line-height:1.8;">
        <p><i class="fa-solid fa-warning" style="color:var(--warning);"></i> <strong>初始化操作不可逆！</strong>清空的数据无法恢复，请谨慎操作。</p>
        <p><i class="fa-solid fa-info-circle" style="color:var(--info);"></i> 系统初始化不会影响以下数据：<strong>用户账号、角色权限、系统设置</strong></p>
        <p><i class="fa-solid fa-info-circle" style="color:var(--info);"></i> 商品初始化和仓库初始化后会自动重建默认数据（单位、主仓库）</p>
        <p><i class="fa-solid fa-info-circle" style="color:var(--info);"></i> 仓库数据初始化仅清空库存数量和变动记录，不影响仓库和商品本身</p>
        <p><i class="fa-solid fa-info-circle" style="color:var(--info);"></i> 建议操作前备份数据库</p>
    </div>
</div>

<script>
function selectAll(checked) {
    document.querySelectorAll('.init-checkbox').forEach(function(cb) {
        cb.checked = checked;
    });
}

// ===== 二次确认弹窗 =====
// ⚠️ 这里的校验只是交互体验。真正的拦截至服务端（init.php 的 POST 处理里做密码校验）——
//    浏览器 confirm() 挡不住直接构造的 POST 请求，所以不能用它当保险，这里也不用它了
function escInitHtml(s){ return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

function openInitConfirm(mode) {
    var boxes = (mode === 'all')
        ? document.querySelectorAll('.init-checkbox')
        : document.querySelectorAll('.init-checkbox:checked');
    if (boxes.length === 0) { alert('请至少选择一个初始化项目'); return; }

    // 把即将清空的项目连同各自记录数列出来：只说「不可恢复」的话，
    // 用户其实不知道自己要删掉多少东西，误点全选的概率就高
    var html = '', total = 0;
    boxes.forEach(function(cb) {
        var label = cb.parentElement;
        var name = label.querySelector('strong') ? label.querySelector('strong').textContent : '';
        var small = label.querySelector('small') ? label.querySelector('small').textContent : '';
        var m = String(small).match(/(\d+)/);
        if (m) total += parseInt(m[1], 10);
        html += '<div>' + escInitHtml(name) + ' <small style="color:var(--gray-500);">' + escInitHtml(small) + '</small></div>';
    });
    html += '<div style="margin-top:8px;padding-top:8px;border-top:1px solid var(--gray-300);">'
          + '<strong>合计 ' + boxes.length + ' 个分类、约 ' + total + ' 条记录</strong></div>';

    document.getElementById('initConfirmList').innerHTML = html;
    document.getElementById('initAction').value = mode;

    // 「一键全部」危害更大，要求输入更长的确认词，形成强度分级
    var needWord = (mode === 'all') ? 'DELETE ALL' : 'DELETE';
    document.getElementById('initNeedWord').textContent = needWord;
    document.getElementById('initConfirmWord').placeholder = needWord;
    document.getElementById('initConfirmWord').value = '';
    document.getElementById('initConfirmPwd').value = '';

    document.getElementById('initConfirmModal').style.display = 'flex';
    setTimeout(function(){ document.getElementById('initConfirmWord').focus(); }, 100);
}

function closeInitConfirm() {
    document.getElementById('initConfirmModal').style.display = 'none';
    // 关掉就把密码清掉，别留在 DOM 里
    document.getElementById('initConfirmPwd').value = '';
}

function submitInit() {
    var mode = document.getElementById('initAction').value;
    var needWord = (mode === 'all') ? 'DELETE ALL' : 'DELETE';
    var word = document.getElementById('initConfirmWord').value.trim().toUpperCase();
    var pwd = document.getElementById('initConfirmPwd').value;
    if (word !== needWord) { alert('确认文字不正确，请输入 ' + needWord); return; }
    if (!pwd) { alert('请输入您的登录密码'); return; }
    // form.submit() 不触发 onsubmit（那边是 return false），所以这里能正常提交
    document.getElementById('initForm').submit();
}

// 点遮罩空白处关闭
document.getElementById('initConfirmModal').addEventListener('click', function(e){
    if (e.target === this) closeInitConfirm();
});
</script>

<style>
.init-item {
    display:flex;align-items:center;gap:12px;
    padding:12px 16px;
    border:1px solid var(--gray-200);border-radius:8px;
    cursor:pointer;transition:all 0.2s;
    background:#fff;
}
.init-item:hover { border-color:var(--primary); background:var(--primary-light,#f0f7ff); }
.init-item .init-item-icon {
    width:40px;height:40px;border-radius:8px;
    display:flex;align-items:center;justify-content:center;
    font-size:16px;color:var(--primary);
    flex-shrink:0;
}
.init-item .init-item-info { display:flex;flex-direction:column;gap:2px; }
.init-item .init-item-info small { color:var(--gray-500);font-size:12px; }
.init-item input[type="checkbox"] { width:18px;height:18px;cursor:pointer;flex-shrink:0; }
.alert-error { background:#fef2f2;color:#dc2626;border:1px solid #fecaca;padding:12px 16px;border-radius:8px;margin-bottom:16px;font-size:13px; }
</style>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
