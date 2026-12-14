<?php
/**
 * CRM Ajax 接口
 * 处理：查重、快速跟进、认领、归池、关联订单、附件上传
 */
require_once __DIR__ . '/../../includes/api_init.php';
require_once __DIR__ . '/../../includes/migration.php';
require_once __DIR__ . '/../../includes/recycle_bin.php';

$pdo = getDB();
$action = $_GET['action'] ?? ($_POST['action'] ?? '');

// CRM 跟进附件允许的扩展名（图片 / 文档 / 演示文稿 / 压缩包）
const CRM_ATTACHMENT_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pdf', 'zip', 'rar'];
// CRM 跟进附件大小上限：50MB
const CRM_ATTACHMENT_MAX_SIZE = 52428800;

header('Content-Type: application/json; charset=utf-8');

// JSON 友好的 CSRF 验证（替代 csrf_verify()，失败返回 JSON 而非 HTML）
function csrf_check() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    require_write_access();
    $token = $_POST['_csrf_token'] ?? '';
    if (!csrf_is_valid($token)) {
        csrf_regenerate();
        // 下发新令牌，前端刷新后可重试（页面脚本里的 CSRF_TOKEN 常量由 main.js 自动更新）
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'message' => '页面已过期（安全验证失败），请刷新页面后重试',
            'csrf_expired' => true,
            'csrf_token' => $_SESSION['csrf_token'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    // 校验通过后不再轮换令牌：轮换会让同一会话其它页面（尤其是把令牌写死在 JS 常量里的页面）
    // 的令牌立刻失效，导致后续所有提交都报“安全验证失败”
}

// ========== 电话查重 ==========
if ($action === 'check_phone') {
    if (!check_permission('crm_customer_view')) json_response(false, '无权限查看客户');
    $phone = trim($_GET['phone'] ?? '');
    if (!$phone) json_response(false, '请输入电话');
    $scope = crm_scope_where(check_crm_all(), 'c');
    $stmt = $pdo->prepare("SELECT c.id, c.name, u.real_name as owner_name FROM customers c LEFT JOIN users u ON c.owner_id=u.id WHERE c.phone=? AND c.status=1 {$scope['where']} LIMIT 5");
    $stmt->execute(array_merge([$phone], $scope['params']));
    $dups = $stmt->fetchAll();
    json_response(true, '', $dups);
}

// ========== 快速添加跟进 ==========
if ($action === 'add_followup') {
    csrf_check();
    run_migrations(); // 确保 attachment_name 字段已存在
    $customerId = intval($_POST['customer_id'] ?? 0);
    $content = trim($_POST['content'] ?? '');
    $followType = $_POST['follow_type'] ?? '电话';
    $result = $_POST['result'] ?? '待跟进';
    $nextFollow = normalize_datetime_input($_POST['next_follow_at'] ?? '');
    if ($nextFollow === false) json_response(false, '计划下次跟进时间格式不正确');
    // 计划下次跟进不允许设在过去（2026-10-21 新增）：过去的时间点存进去，页面会永远判它
    // 「已逾期」，且因为时间点已经过了，业务员没法靠补一次跟进把它变成「已跟进」之外的状态，
    // 是纯粹的脏数据。留空则不受限制（表示暂不计划）
    if ($nextFollow && strtotime($nextFollow) <= time()) {
        json_response(false, '计划下次跟进时间不能早于当前时间');
    }
    $userId = get_user_id();
    if (!$customerId) json_response(false, '缺少客户ID');
    if (!$content) json_response(false, '请填写跟进内容');

    // 处理附件：任何失败都要把原因告知用户，不能静默丢弃
    $attachment = '';
    $attachmentName = '';
    $attachError = '';
    if (!empty($_FILES['attachment']) && ($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $errCode = intval($_FILES['attachment']['error']);
        if ($errCode !== UPLOAD_ERR_OK) {
            $attachError = '文件上传出错（错误码 ' . $errCode . '），通常是文件超过服务器 upload_max_filesize 限制';
        } else {
            $res = upload_file('attachment', CRM_ATTACHMENT_EXT, CRM_ATTACHMENT_MAX_SIZE);
            if ($res['success']) {
                $attachment = $res['path'];
                $attachmentName = $res['original_name'] ?? '';
            } else {
                $attachError = $res['message'];
            }
        }
    }

    $pdo->prepare("INSERT INTO customer_followups (customer_id,user_id,follow_type,content,attachment,attachment_name,next_follow_at,result,created_at) VALUES (?,?,?,?,?,?,?,?,NOW())")
        ->execute([$customerId, $userId, $followType, $content, $attachment, $attachmentName, $nextFollow ?: null, $result]);
    $pdo->prepare("UPDATE customers SET last_followed_at=NOW() WHERE id=?")->execute([$customerId]);
    add_log($userId, 'followup', 'crm', "添加跟进: customer_id={$customerId}");

    if ($attachError) {
        json_response(true, '跟进已添加，但附件上传失败：' . $attachError);
    }
    json_response(true, '跟进已添加');
}

// ========== 修改跟进记录（需 crm_followup_edit 权限，如管理员）==========
if ($action === 'update_followup') {
    csrf_check();
    run_migrations(); // 确保 updated_at / updated_by 字段已存在
    if (!check_permission('crm_followup_edit')) json_response(false, '无权限：仅管理员或被授权角色可修改跟进记录');

    $id = intval($_POST['id'] ?? 0);
    $content = trim($_POST['content'] ?? '');
    $followType = $_POST['follow_type'] ?? '电话';
    $result = $_POST['result'] ?? '待跟进';
    $nextFollow = normalize_datetime_input($_POST['next_follow_at'] ?? '');
    if ($nextFollow === false) json_response(false, '计划下次跟进时间格式不正确');
    $removeAttachment = intval($_POST['remove_attachment'] ?? 0) === 1;
    $userId = get_user_id();

    if (!$id) json_response(false, '缺少记录ID');
    if (!$content) json_response(false, '请填写跟进内容');

    $stmt = $pdo->prepare("SELECT * FROM customer_followups WHERE id=?");
    $stmt->execute([$id]);
    $fw = $stmt->fetch();
    if (!$fw) json_response(false, '记录不存在');

    // 同 add_followup：不允许把计划时间改成过去。但「只改内容/附件、计划时间原样带回来」
    // 必须放行 —— 库里本来就有一大堆过去的计划时间（历史数据），否则这些记录永远改不了
    if ($nextFollow && strtotime($nextFollow) <= time()
        && $nextFollow !== substr((string)$fw['next_follow_at'], 0, 19)) {
        json_response(false, '计划下次跟进时间不能早于当前时间');
    }

    // 白名单校验：follow_type / result 是 ENUM，写入非法值会被截断，这里回退为原值
    $allowTypes = ['电话', '微信', '面谈', '拜访', '短信', '邮件', '其他'];
    $allowResults = ['待跟进', '有意向', '已成交', '无意向'];
    if (!in_array($followType, $allowTypes, true)) $followType = $fw['follow_type'];
    if (!in_array($result, $allowResults, true)) $result = $fw['result'];

    $attachment = $fw['attachment'] ?: '';
    $attachmentName = $fw['attachment_name'] ?: '';
    $attachError = '';

    // 勾选了“删除当前附件”
    if ($removeAttachment && $attachment) {
        @unlink(__DIR__ . '/../../' . $attachment);
        $attachment = '';
        $attachmentName = '';
    }

    // 上传新附件（覆盖旧的）
    if (!empty($_FILES['attachment']) && ($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $errCode = intval($_FILES['attachment']['error']);
        if ($errCode !== UPLOAD_ERR_OK) {
            $attachError = '文件上传出错（错误码 ' . $errCode . '），通常是文件超过服务器 upload_max_filesize 限制';
        } else {
            $res = upload_file('attachment', CRM_ATTACHMENT_EXT, CRM_ATTACHMENT_MAX_SIZE);
            if ($res['success']) {
                if ($attachment) @unlink(__DIR__ . '/../../' . $attachment);
                $attachment = $res['path'];
                $attachmentName = $res['original_name'] ?? '';
            } else {
                $attachError = $res['message'];
            }
        }
    }

    // 不改 user_id / created_at：保留原始跟进人与记录时间，避免归属和统计混乱
    $pdo->prepare("UPDATE customer_followups SET follow_type=?, content=?, attachment=?, attachment_name=?, next_follow_at=?, result=?, updated_at=NOW(), updated_by=? WHERE id=?")
        ->execute([$followType, $content, $attachment, $attachmentName, $nextFollow ?: null, $result, $userId, $id]);

    add_log($userId, 'edit_followup', 'crm', "修改跟进: id={$id}, customer_id={$fw['customer_id']}");

    if ($attachError) {
        json_response(true, '跟进已更新，但附件上传失败：' . $attachError);
    }
    json_response(true, '跟进已更新');
}

// ========== 认领客户 ==========
if ($action === 'claim') {
    csrf_check();
    $customerId = intval($_POST['customer_id'] ?? 0);
    $userId = get_user_id();
    if (!$customerId) json_response(false, '无效客户');

    // 行级锁防并发认领
    $stmt = $pdo->prepare("SELECT * FROM customers WHERE id=? AND in_pool=1 FOR UPDATE");
    $stmt->execute([$customerId]);
    $cust = $stmt->fetch();
    if (!$cust) json_response(false, '该客户不在公海中或已被认领');

    $oldOwner = $cust['owner_id'];
    // 认领时设置last_followed_at=NOW()，避免被公海自动回收规则立即回收
    $affected = $pdo->prepare("UPDATE customers SET owner_id=?, in_pool=0, pooled_at=NULL, last_followed_at=NOW() WHERE id=? AND in_pool=1")
        ->execute([$userId, $customerId]);
    if (!$affected) json_response(false, '认领失败，请刷新重试');
    $pdo->prepare("INSERT INTO customer_transfer_logs (customer_id,from_user_id,to_user_id,action,operator_id,created_at) VALUES (?,?,?,?,?,NOW())")
        ->execute([$customerId, $oldOwner, $userId, 'claim', $userId]);
    add_log($userId, 'claim', 'crm', "认领客户: customer_id={$customerId}");
    json_response(true, '认领成功');
}

// ========== 归入公海 ==========
if ($action === 'to_pool') {
    csrf_check();
    $customerId = intval($_POST['customer_id'] ?? 0);
    $userId = get_user_id();
    $isAdmin = (get_user_role() === 'admin');
    if (!$customerId) json_response(false, '无效客户');

    $stmt = $pdo->prepare("SELECT * FROM customers WHERE id=? AND in_pool=0");
    $stmt->execute([$customerId]);
    $cust = $stmt->fetch();
    if (!$cust) json_response(false, '客户不存在或已在公海');

    // 业务经理只能放弃自己的客户
    if (!$isAdmin && intval($cust['owner_id']) !== $userId) json_response(false, '无权限');

    $oldOwner = $cust['owner_id'];
    $pdo->prepare("UPDATE customers SET owner_id=NULL, in_pool=1, pooled_at=NOW() WHERE id=?")->execute([$customerId]);
    $pdo->prepare("INSERT INTO customer_transfer_logs (customer_id,from_user_id,to_user_id,action,operator_id,created_at) VALUES (?,?,?,?,?,NOW())")
        ->execute([$customerId, $oldOwner, null, 'to_pool', $userId]);
    add_log($userId, 'to_pool', 'crm', "归入公海: customer_id={$customerId}");
    json_response(true, '已归入公海');
}

// ========== 管理员分配 ==========
if ($action === 'assign') {
    csrf_check();
    if (get_user_role() !== 'admin') json_response(false, '无权限');
    $customerId = intval($_POST['customer_id'] ?? 0);
    $toUserId = intval($_POST['to_user_id'] ?? 0);
    if (!$customerId || !$toUserId) json_response(false, '参数错误');

    $stmt = $pdo->prepare("SELECT * FROM customers WHERE id=?");
    $stmt->execute([$customerId]);
    $cust = $stmt->fetch();
    if (!$cust) json_response(false, '客户不存在');

    $oldOwner = $cust['owner_id'];
    $pdo->prepare("UPDATE customers SET owner_id=?, in_pool=0, pooled_at=NULL WHERE id=?")->execute([$toUserId, $customerId]);
    $pdo->prepare("INSERT INTO customer_transfer_logs (customer_id,from_user_id,to_user_id,action,operator_id,created_at) VALUES (?,?,?,?,?,NOW())")
        ->execute([$customerId, $oldOwner, $toUserId, 'assign', get_user_id()]);

    // 同步更新进行中的报价单业务员（draft/quoted 转移，withdrawn 不转）
    $stmtQ = $pdo->prepare("UPDATE sales_quotes SET employee_id=? WHERE customer_id=? AND status IN ('draft','quoted','contracted')");
    $stmtQ->execute([$toUserId, $customerId]);
    $quotesCount = $stmtQ->rowCount();

    // 同步更新该客户未终结的销售合同业务员（已完成/已终止的合同不参与转移）
    $stmtC = $pdo->prepare("UPDATE sales_contracts SET employee_id=? WHERE customer_id=? AND status IN ('draft','confirmed','executing')");
    $stmtC->execute([$toUserId, $customerId]);
    $contractsCount = $stmtC->rowCount();

    // 同步更新进行中的销售订单业务员（draft/confirmed 转移，已完结不转）
    $stmtO = $pdo->prepare("UPDATE sales_orders SET employee_id=? WHERE customer_id=? AND status IN ('draft','confirmed')");
    $stmtO->execute([$toUserId, $customerId]);
    $ordersCount = $stmtO->rowCount();

    $extra = '';
    if ($quotesCount > 0 || $ordersCount > 0) {
        $parts = [];
        if ($quotesCount > 0) $parts[] = "{$quotesCount}笔报价单";
        if ($ordersCount > 0) $parts[] = "{$ordersCount}笔订单";
        $extra = '，同步更新' . implode('、', $parts) . '业务员';
    }

    add_log(get_user_id(), 'assign', 'crm', "分配客户: customer_id={$customerId}, to_user={$toUserId}{$extra}");
    json_response(true, '分配成功' . $extra . '（跟进记录为历史数据，保留原跟进人不变）');
}

// ========== 销售经理转移客户给其他经理 ==========
if ($action === 'transfer') {
    csrf_check();
    $customerId = intval($_POST['customer_id'] ?? 0);
    $toUserId = intval($_POST['to_user_id'] ?? 0);
    $userId = get_user_id();
    $isAdmin = (get_user_role() === 'admin');
    if (!$customerId || !$toUserId) json_response(false, '参数错误');
    if ($toUserId === $userId) json_response(false, '不能转移给自己');

    $stmt = $pdo->prepare("SELECT * FROM customers WHERE id=? AND in_pool=0");
    $stmt->execute([$customerId]);
    $cust = $stmt->fetch();
    if (!$cust) json_response(false, '客户不存在或已在公海');

    // 非管理员只能转移自己的客户
    if (!$isAdmin && intval($cust['owner_id']) !== $userId) json_response(false, '无权限，只能转移自己的客户');

    $oldOwner = $cust['owner_id'];
    $pdo->prepare("UPDATE customers SET owner_id=?, in_pool=0, pooled_at=NULL WHERE id=?")->execute([$toUserId, $customerId]);
    $pdo->prepare("INSERT INTO customer_transfer_logs (customer_id,from_user_id,to_user_id,action,operator_id,created_at) VALUES (?,?,?,?,?,NOW())")
        ->execute([$customerId, $oldOwner, $toUserId, 'transfer', $userId]);

    // 同步更新进行中的报价单业务员（draft/quotated 转移，withdrawn 不转）
    $stmtQ = $pdo->prepare("UPDATE sales_quotes SET employee_id=? WHERE customer_id=? AND status IN ('draft','quoted','contracted')");
    $stmtQ->execute([$toUserId, $customerId]);
    $quotesCount = $stmtQ->rowCount();

    // 同步更新该客户未终结的销售合同业务员（已完成/已终止的合同不参与转移）
    $stmtC = $pdo->prepare("UPDATE sales_contracts SET employee_id=? WHERE customer_id=? AND status IN ('draft','confirmed','executing')");
    $stmtC->execute([$toUserId, $customerId]);
    $contractsCount = $stmtC->rowCount();

    // 同步更新进行中的销售订单业务员（draft/confirmed 转移，已完结不转）
    $stmtO = $pdo->prepare("UPDATE sales_orders SET employee_id=? WHERE customer_id=? AND status IN ('draft','confirmed')");
    $stmtO->execute([$toUserId, $customerId]);
    $ordersCount = $stmtO->rowCount();

    $extra = '';
    if ($quotesCount > 0 || $ordersCount > 0) {
        $parts = [];
        if ($quotesCount > 0) $parts[] = "{$quotesCount}笔报价单";
        if ($ordersCount > 0) $parts[] = "{$ordersCount}笔订单";
        $extra = '，同步更新' . implode('、', $parts) . '业务员';
    }

    add_log($userId, 'transfer', 'crm', "转移客户: customer_id={$customerId}, to_user={$toUserId}{$extra}");
    json_response(true, '转移成功' . $extra . '（跟进记录为历史数据，保留原跟进人不变）');
}

// ========== 关联已有销售订单 ==========
if ($action === 'link_order') {
    csrf_check();
    if (get_user_role() !== 'admin') json_response(false, '无权限，仅管理员可关联订单');
    $customerId = intval($_POST['customer_id'] ?? 0);
    $orderId = intval($_POST['order_id'] ?? 0);
    if (!$customerId || !$orderId) json_response(false, '参数错误');
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT customer_id FROM sales_orders WHERE id=? FOR UPDATE");
        $st->execute([$orderId]);
        $oldCustomerId = $st->fetchColumn();
        if ($oldCustomerId === false) throw new Exception('订单不存在');
        $oldCustomerId = intval($oldCustomerId);

        $pdo->prepare("UPDATE sales_orders SET customer_id=? WHERE id=?")->execute([$customerId, $orderId]);
        // 只迁移「挂在该订单上」的收款核销行；不动 order_id=0 的预收款池，也不改收款单主表历史。
        $pdo->prepare("UPDATE receipt_allocations SET customer_id=? WHERE order_id=? AND customer_id<>?")
            ->execute([$customerId, $orderId, $oldCustomerId]);

        add_log(get_user_id(), 'link_order', 'crm',
            "关联订单: order_id={$orderId}, customer_id={$oldCustomerId} → {$customerId}（收款核销归属已同步）");
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_response(false, '关联失败：' . $e->getMessage());
    }
    json_response(true, '订单已关联，收款核销归属已同步');
}

// ========== 搜索待关联订单 ==========
if ($action === 'search_orders') {
    // 只服务管理员的「关联订单」弹窗（link_order 也是 admin only），不能给普通用户拖全量订单
    if (get_user_role() !== 'admin') json_response(false, '无权限，仅管理员可搜索待关联订单');
    $search = trim($_GET['search'] ?? '');
    $sql = "SELECT id,bill_no,order_date,total_amount,status FROM sales_orders WHERE 1=1";
    $params = [];
    if ($search) { $sql .= " AND (bill_no LIKE ? OR id=?)"; $params[] = "%$search%"; $params[] = is_numeric($search)?intval($search):0; }
    $sql .= " ORDER BY id DESC LIMIT 50";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    json_response(true, '', $stmt->fetchAll());
}

// ========== 获取客户详情 ==========
if ($action === 'get_customer') {
    $customerId = intval($_GET['customer_id'] ?? 0);
    if (!$customerId) json_response(false, '无效客户');

    $stmt = $pdo->prepare("SELECT c.*, s.name as source_name, u.real_name as owner_name,
        (SELECT SUM(total_amount) FROM sales_orders WHERE customer_id=c.id AND status NOT IN('draft','cancelled')) as total_sales,
        (SELECT COUNT(*) FROM sales_orders WHERE customer_id=c.id) as order_count,
        (SELECT COUNT(*) FROM customer_followups WHERE customer_id=c.id) as followup_count
        FROM customers c
        LEFT JOIN customer_sources s ON c.source_id=s.id
        LEFT JOIN users u ON c.owner_id=u.id
        WHERE c.id=?");
    $stmt->execute([$customerId]);
    $cust = $stmt->fetch();
    if (!$cust) json_response(false, '客户不存在');
    if (!check_permission('crm_customer_view')) json_response(false, '无权限查看客户');
    // 公海客户（owner_id=0）按详情页既有口径放开；其它客户必须本人归属或有 crm_view_all
    if (intval($cust['owner_id'] ?? 0) !== 0 && !crm_customer_owner_ok($cust['owner_id'])) {
        json_response(false, '无权限：只能查看自己归属的客户');
    }

    // 跟进记录
    $followups = $pdo->prepare("SELECT f.*, u.real_name as user_name FROM customer_followups f LEFT JOIN users u ON f.user_id=u.id WHERE f.customer_id=? ORDER BY f.created_at DESC LIMIT 50");
    $followups->execute([$customerId]);

    // 销售订单
    $orders = $pdo->prepare("SELECT id,bill_no,order_date,total_amount,status FROM sales_orders WHERE customer_id=? ORDER BY id DESC LIMIT 20");
    $orders->execute([$customerId]);

    // 转移记录
    $transfers = $pdo->prepare("SELECT t.*, fu.real_name as from_name, tu.real_name as to_name, o.real_name as operator_name FROM customer_transfer_logs t LEFT JOIN users fu ON t.from_user_id=fu.id LEFT JOIN users tu ON t.to_user_id=tu.id LEFT JOIN users o ON t.operator_id=o.id WHERE t.customer_id=? ORDER BY t.created_at DESC");
    $transfers->execute([$customerId]);

    json_response(true, '', [
        'customer' => $cust,
        'followups' => $followups->fetchAll(),
        'orders' => $orders->fetchAll(),
        'transfers' => $transfers->fetchAll(),
    ]);
}

// ========== 删除跟进记录（入回收站）==========
if ($action === 'delete_followup') {
    csrf_check();
    $id = intval($_POST['id'] ?? 0);
    $userId = get_user_id();
    $isAdmin = (get_user_role() === 'admin');
    $f = $pdo->prepare("SELECT * FROM customer_followups WHERE id=?");
    $f->execute([$id]);
    $fw = $f->fetch();
    if (!$fw) json_response(false, '记录不存在');
    if (!$isAdmin && intval($fw['user_id']) !== $userId) json_response(false, '无权限');

    $entryId = 0;
    $pdo->beginTransaction();
    try {
        $entryId = recycle_bin_capture_followup($pdo, $id, 'crm/ajax.php delete_followup');
        $pdo->prepare("DELETE FROM customer_followups WHERE id=?")->execute([$id]);
        add_log($userId, 'delete_to_recycle', 'customer_followup', "删除跟进到回收站: ID=$id, customer_id={$fw['customer_id']}");
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        recycle_bin_rollback_capture($entryId);
        json_response(false, '删除失败：' . $e->getMessage());
    }
    json_response(true, '已删除（可在回收站恢复）');
}

// ========== 批量删除客户（入回收站）==========
// 删除的是客户主数据。原先只认主数据的 customer_edit，与同页新增/编辑用的 crm_customer_edit
// 不是一套，统一为「两者有其一即可」——既对齐语义，也不会让原本有权限的人突然删不动
if ($action === 'batch_delete') {
    csrf_check();
    if (!check_permission('crm_customer_edit') && !check_permission('customer_edit')) json_response(false, '无权限：仅管理员或被授权角色可删除客户');
    $ids = $_POST['ids'] ?? '';
    if (!$ids) json_response(false, '请选择客户');
    $idArr = array_values(array_unique(array_filter(array_map('intval', explode(',', $ids)))));
    if (!$idArr) json_response(false, '请选择客户');

    $entryIds = [];
    $pdo->beginTransaction();
    try {
        foreach ($idArr as $cid) {
            $entryIds[] = recycle_bin_capture_customer($pdo, $cid, 'crm/ajax.php batch_delete');
            add_log(get_user_id(), 'delete_to_recycle', 'customer', "批量删除客户到回收站: ID=$cid");
        }
        $placeholders = implode(',', array_fill(0, count($idArr), '?'));
        $pdo->prepare("DELETE FROM customers WHERE id IN ($placeholders)")->execute($idArr);
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        foreach ($entryIds as $eid) recycle_bin_rollback_capture($eid);
        json_response(false, '删除失败：' . $e->getMessage());
    }
    json_response(true, '已删除（可在回收站恢复）');
}

// ========== 某客户的全部跟进记录（客户列表里点击展开时才加载）==========
// 列表页本来不需要这些数据，按需取避免把整张跟进表拉到前端；
// 权限与跟进记录页保持一致：需要 crm_followup_view，且非管理员只能看自己客户的
if ($action === 'get_customer_followups') {
    if (!check_permission('crm_followup_view')) json_response(false, '无权限：没有「CRM跟进查看」权限');
    $customerId = intval($_GET['customer_id'] ?? 0);
    if (!$customerId) json_response(false, '缺少客户ID');

    if (get_user_role() !== 'admin') {
        $st = $pdo->prepare("SELECT owner_id FROM customers WHERE id=?");
        $st->execute([$customerId]);
        $owner = $st->fetchColumn();
        if ($owner === false) json_response(false, '客户不存在');
        if (intval($owner) !== intval(get_user_id())) json_response(false, '无权限：只能查看自己客户的跟进记录');
    }

    $st = $pdo->prepare("SELECT f.*, u.real_name as user_name
        FROM customer_followups f
        LEFT JOIN users u ON f.user_id=u.id
        WHERE f.customer_id=?
        ORDER BY f.created_at DESC, f.id DESC");
    $st->execute([$customerId]);
    json_response(true, '', $st->fetchAll());
}

// ========== 客户置顶 / 标红（每人各自一套）==========
// field: pin=置顶 / mark=标红；value: 1=设置 / 0=取消
// 权限：管理员 或 该客户归属本人（与「编辑客户」同一口径），所以业务员挪不动别人的客户顺序
// ========== 客户列表「加载更多」：返回渲染好的 <tr>，前端直接追加进 tbody ==========
// 取数和行渲染都复用 customer_list_partial.php（与列表页首屏同一份），
// 所以列宽、按钮、跟进内容的显示逻辑不会两边对不上
if ($action === 'customer_rows') {
    if (!check_permission('crm_customer_view')) json_response(false, '无权限查看客户');
    run_migrations();   // 确保 user_customer_flags（置顶/标红）已建

    require_once __DIR__ . '/customer_list_partial.php';
    $page    = max(1, intval($_GET['page'] ?? 1));
    $perPage = intval($_GET['per_page'] ?? 0);
    if ($perPage <= 0) { $perPage = intval($_COOKIE['crm_cust_per_page'] ?? 0); }
    $perPage = max(CRM_CUSTOMER_PAGE_MIN, min(CRM_CUSTOMER_PAGE_MAX, $perPage ?: CRM_CUSTOMER_PAGE_DEFAULT));

    $userId  = get_user_id();
    $isAdmin = (get_user_role() === 'admin');
    $q = crm_customer_query($pdo, $userId, check_crm_all(), $_GET, $page, $perPage);

    ob_start();
    // 第 5 个参数传搜索词：加载出来的第 2、3…页也要和首屏一样命中高亮、补显示命中字段
    crm_render_customer_rows($q['list'], $userId, $isAdmin, null, $q['filters']['search']);
    $html = ob_get_clean();   // 必须先取出来：json_response 会清掉所有输出缓冲

    json_response(true, 'ok', [
        'html'  => $html,
        'total' => $q['total'],
        'page'  => $page,
        'count' => count($q['list']),
    ]);
}

if ($action === 'set_flag') {
    csrf_check();
    if (!check_permission('crm_customer_view')) json_response(false, '无权限查看客户');

    $ids = trim((string)($_POST['ids'] ?? ''));
    if ($ids === '') json_response(false, '请先选择客户');
    $field = $_POST['field'] ?? '';
    if (!in_array($field, ['pin', 'mark'], true)) json_response(false, '参数错误');
    $value = intval($_POST['value'] ?? 0) ? 1 : 0;

    run_migrations(); // 确保 user_customer_flags 已建
    $userId = get_user_id();
    $colPin  = $field === 'pin';
    $allowed = 0;
    $denied  = 0;

    foreach (array_map('intval', explode(',', $ids)) as $cid) {
        if ($cid <= 0) continue;
        if (!can_flag_customer($cid, $userId)) { $denied++; continue; }

        // 一个人对一个客户只保留一行，重复操作是 UPDATE 而不是 INSERT_ON_DUPLICATE 堆积
        $pdo->prepare("INSERT IGNORE INTO user_customer_flags (user_id, customer_id, is_pinned, is_marked)
                VALUES (?,?,0,0)")->execute([$userId, $cid]);

        if ($colPin) {
            $pdo->prepare("UPDATE user_customer_flags SET is_pinned=?, pinned_at=? WHERE user_id=? AND customer_id=?")
                ->execute([$value, $value ? date('Y-m-d H:i:s') : null, $userId, $cid]);
        } else {
            $pdo->prepare("UPDATE user_customer_flags SET is_marked=?, marked_at=? WHERE user_id=? AND customer_id=?")
                ->execute([$value, $value ? date('Y-m-d H:i:s') : null, $userId, $cid]);
        }
        $allowed++;
    }

    if (!$allowed) json_response(false, '没有可操作的客户（只能操作自己归属的客户）');
    $label = ($colPin ? '置顶' : '标红') . ($value ? '' : '取消');
    $tail = $denied ? "，{$denied} 个因不属于你被跳过" : '';
    json_response(true, "已{$label} {$allowed} 个客户{$tail}");
}

// ========== 批量删除跟进（入回收站 + 归属校验 + 日志）==========
// 与单条 delete_followup 同口径：管理员直通；非管理员只能删自己写的跟进。
// 不按客户归属过滤——客户转走后原作者仍应能处理自己的历史跟进。
if ($action === 'batch_delete_followup') {
    csrf_check();
    $ids = $_POST['ids'] ?? '';
    if (!$ids) json_response(false, '请选择记录');
    $idArr = array_values(array_unique(array_filter(array_map('intval', explode(',', $ids)))));
    if (!$idArr) json_response(false, '请选择记录');

    $isAdmin = (get_user_role() === 'admin');
    $userId = get_user_id();
    $allowed = [];
    $denied = 0;
    $ph = implode(',', array_fill(0, count($idArr), '?'));
    $q = $pdo->prepare("SELECT id, user_id, customer_id FROM customer_followups WHERE id IN ($ph)");
    $q->execute($idArr);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($isAdmin || intval($row['user_id']) === $userId) {
            $allowed[] = intval($row['id']);
        } else {
            $denied++;
        }
    }
    if (!$allowed) json_response(false, '没有可删除的跟进记录（只能删除自己写的跟进）');

    $entryIds = [];
    $pdo->beginTransaction();
    try {
        foreach ($allowed as $fid) {
            $entryIds[] = recycle_bin_capture_followup($pdo, $fid, 'crm/ajax.php batch_delete_followup');
            add_log($userId, 'delete_to_recycle', 'customer_followup', "批量删除跟进到回收站: ID=$fid");
        }
        $ph2 = implode(',', array_fill(0, count($allowed), '?'));
        $pdo->prepare("DELETE FROM customer_followups WHERE id IN ($ph2)")->execute($allowed);
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        foreach ($entryIds as $eid) recycle_bin_rollback_capture($eid);
        json_response(false, '删除失败：' . $e->getMessage());
    }
    $tail = $denied > 0 ? "，{$denied} 条因不属于你被跳过" : '';
    json_response(true, '已删除 ' . count($allowed) . ' 条' . $tail . '（可在回收站恢复）');
}

// ========== 附件上传 ==========
if ($action === 'upload_attachment') {
    csrf_check();
    $res = upload_file('file', CRM_ATTACHMENT_EXT, CRM_ATTACHMENT_MAX_SIZE);
    if ($res['success']) {
        json_response(true, '', [
            'path' => $res['path'],
            'filename' => $res['filename'],
            'original_name' => $res['original_name'] ?? ''
        ]);
    }
    json_response(false, $res['message']);
}

// ========== 获取单条跟进记录详情 ==========
if ($action === 'get_followup_detail') {
    if (!check_permission('crm_followup_view')) json_response(false, '无权限：没有「CRM跟进查看」权限');
    $id = intval($_GET['id'] ?? 0);
    if (!$id) json_response(false, '缺少ID');
    if (get_user_role() !== 'admin') {
        $st = $pdo->prepare("SELECT c.owner_id FROM customer_followups f LEFT JOIN customers c ON f.customer_id=c.id WHERE f.id=?");
        $st->execute([$id]);
        $owner = $st->fetchColumn();
        if ($owner === false) json_response(false, '记录不存在');
        if (intval($owner) !== intval(get_user_id())) json_response(false, '无权限：只能查看自己客户的跟进记录');
    }
    $stmt = $pdo->prepare("SELECT f.*, c.name as customer_name, u.real_name as user_name, ue.real_name as updated_by_name
        FROM customer_followups f 
        LEFT JOIN customers c ON f.customer_id=c.id 
        LEFT JOIN users u ON f.user_id=u.id 
        LEFT JOIN users ue ON f.updated_by=ue.id 
        WHERE f.id=?");
    $stmt->execute([$id]);
    $f = $stmt->fetch();
    if (!$f) json_response(false, '记录不存在');
    json_response(true, '', $f);
}

// ========== 获取业务经理列表 ==========
if ($action === 'get_users') {
    // 通讯录含手机号且当前无页面调用，收窄为管理员，避免任意登录用户拖取全量通讯录
    if (get_user_role() !== 'admin') json_response(false, '无权限，仅管理员可获取业务经理列表');
    $users = $pdo->query("SELECT id, real_name as name, phone FROM users WHERE status=1 ORDER BY real_name")->fetchAll();
    json_response(true, '', $users);
}

// ========== 跟进提醒（检查当前用户今日需跟进的客户）==========
if ($action === 'check_reminders') {
    $userId = get_user_id();
    // 提醒范围：最新一条跟进的「计划下次跟进」在今天之内或已逾期（到明天 0 点之前）
    // 已成交的不再提醒。到点的（due=1）排在前面，弹窗据此变红。
    $stmt = $pdo->prepare("
        SELECT c.id, c.name, nf.next_follow_at
        FROM customers c
        JOIN customer_followups nf ON nf.id = (
            SELECT id FROM customer_followups WHERE customer_id = c.id ORDER BY created_at DESC LIMIT 1
        )
        WHERE c.owner_id = ? AND c.in_pool = 0 AND c.status = 1
          AND nf.next_follow_at IS NOT NULL
          AND nf.next_follow_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
          AND nf.result != '已成交'
        ORDER BY nf.next_follow_at ASC
    ");
    $stmt->execute([$userId]);
    $data = $stmt->fetchAll();
    foreach ($data as &$row) {
        $row['due'] = is_follow_due($row['next_follow_at']) ? 1 : 0;
    }
    unset($row);
    json_response(true, '', $data);
}

json_response(false, '未知操作');
