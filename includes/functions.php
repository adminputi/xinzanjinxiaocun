<?php
/**
 * 公共函数库
 */

/**
 * 系统版本号 —— 页面显示的「系统版本 / 系统名称」都从这里取，升级时只改这一处
 * 注意：README.md、CHANGELOG.md 里的版本号属于文档正文，仍需手动同步
 */
if (!defined('APP_VERSION')) {
    define('APP_VERSION', 'V1.4.3');
}

// 单次导出行数上限：超过就要求缩小筛选条件，避免 fetchAll 撑爆内存/拖死数据库
if (!defined('EXPORT_MAX_ROWS')) {
    define('EXPORT_MAX_ROWS', 10000);
}

require_once __DIR__ . '/../config/database.php';
session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
]);

// 根输出缓冲：header.php 会先输出 HTML，若没有缓冲，任何后续的 header()/redirect()
// 都会变成 "headers already sent"，只能退化成 JS 跳转，页面会闪一下（甚至露出警告原文）。
//
// 注意：这里的判断不能写成 if (!ob_get_level())。
// php.ini 的 output_buffering 默认 4096（生产环境常见值）时，PHP 启动时已存在 1 层缓冲，
// 上面那种写法就不会再开新层，于是页面 HTML 直接进那层 4096 字节的缓冲，
// 写满即自动 flush 到客户端 —— 响应头一旦发出，redirect() 的 Location 就彻底失效，
// 表现为「保存/编辑后一片空白，什么也点不了」。
// 因此必须在最内层无条件再开一个「无大小限制」的缓冲层，
// 保证整页渲染完成前不会真正发出任何一个字节，header() 随时可用。
ob_start();

/**
 * JavaScript 字符串安全转义（PHP 值嵌入到 <script> 标签内 JS 单引号字符串时使用）
 * 在 addslashes 基础上额外将 </ 替换为 <\/，防止 </script> 标签闭合攻击；
 * 并把真实换行转成 \n —— addslashes 不管换行，含换行的文本（如多行总备注）
 * 会让 JS 字符串跨行触发 SyntaxError，整段脚本失效（打印/导出按钮因此「点了没反应」）。
 * 顺序不可颠倒：必须先 addslashes 再转换行，否则新插入的反斜杠会被二次转义成 \\，
 * 得到字面 "\n" 两个字符而不是换行。
 */
function js_escape($str) {
    $s = addslashes((string)$str);
    $s = str_replace(array("\r\n", "\r", "\n"), '\n', $s);
    return str_replace('</', '<\/', $s);
}

/**
 * 输出转义（防止 XSS），支持字符串和数组递归转义
 */
function esc($data) {
    if (is_array($data)) {
        return array_map('esc', $data);
    }
    return htmlspecialchars((string)$data, ENT_QUOTES, 'UTF-8');
}

/**
 * 安全 SQL 标识符（表名/列名白名单校验）
 * 仅允许字母、数字、下划线，防止 SQL 注入
 */
function safe_identifier($name) {
    if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) {
        return "`$name`";
    }
    throw new InvalidArgumentException("Invalid SQL identifier: " . substr($name, 0, 30));
}

/**
 * CSRF Token 初始化（session 启动后自动执行一次）
 */
function csrf_init() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    if (empty($_SESSION['upload_token'])) {
        $_SESSION['upload_token'] = bin2hex(random_bytes(32));
    }
    // 令牌池：保留会话期内最近若干个有效令牌，
    // 避免多标签页 / 浏览器后退 / 旧页面里的令牌一提交就失效
    if (empty($_SESSION['csrf_tokens']) || !is_array($_SESSION['csrf_tokens'])) {
        $_SESSION['csrf_tokens'] = [$_SESSION['csrf_token']];
    }
}
csrf_init();

/**
 * 兜底：前端若漏发 Content-Type（body 传字符串时浏览器不会自动补），
 * PHP 按 text/plain 处理不会填充 $_POST，所有字段（含 CSRF 令牌）都会“丢失”。
 * 这里在 $_POST 为空时按 urlencoded 手动解析一次请求体。
 */
function ensure_post_body_parsed() {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
    if (!empty($_POST)) return;
    $ct = strtolower($_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
    if (strpos($ct, 'application/json') !== false) return;     // JSON 接口自行处理
    if (strpos($ct, 'multipart/form-data') !== false) return;  // 文件上传由 PHP 解析
    $raw = @file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') return;
    $firstChar = substr(ltrim($raw), 0, 1);
    if ($firstChar === '{' || $firstChar === '[') return;      // 疑似 JSON，不动
    if (strpos($raw, '=') === false) return;
    $parsed = [];
    parse_str($raw, $parsed);
    if (is_array($parsed)) {
        foreach ($parsed as $k => $v) {
            if (!array_key_exists($k, $_POST)) $_POST[$k] = $v;
        }
    }
}
ensure_post_body_parsed();

/**
 * 获取 CSRF Token 值
 */
function csrf_token() {
    $cur = $_SESSION['csrf_token'] ?? '';
    if ($cur !== '' && isset($_SESSION['csrf_tokens']) && is_array($_SESSION['csrf_tokens'])
        && !in_array($cur, $_SESSION['csrf_tokens'], true)) {
        $_SESSION['csrf_tokens'][] = $cur;
        // 与 csrf_regenerate() 保持一致（20）：这里若只留 5 个，
        // 多开几个标签页就会把旧页面的令牌挤出池子，旧页面提交直接报“安全验证失败”
        if (count($_SESSION['csrf_tokens']) > 20) {
            $_SESSION['csrf_tokens'] = array_slice($_SESSION['csrf_tokens'], -20);
        }
    }
    return $cur;
}

/**
 * 判断令牌是否有效：命中当前令牌或会话内最近的历史令牌均可
 */
function csrf_is_valid($token) {
    if (!is_string($token) || $token === '') return false;
    $cur = $_SESSION['csrf_token'] ?? '';
    if ($cur !== '' && hash_equals($cur, $token)) return true;
    $pool = $_SESSION['csrf_tokens'] ?? [];
    if (!is_array($pool)) return false;
    foreach ($pool as $t) {
        if (is_string($t) && $t !== '' && hash_equals($t, $token)) return true;
    }
    return false;
}

/**
 * 生成新令牌（令牌失效时使用），新令牌同时进入令牌池
 */
function csrf_regenerate() {
    $t = bin2hex(random_bytes(32));
    $_SESSION['csrf_token'] = $t;
    $pool = (isset($_SESSION['csrf_tokens']) && is_array($_SESSION['csrf_tokens'])) ? $_SESSION['csrf_tokens'] : [];
    $pool[] = $t;
    // 保留最近 20 个令牌：只留 5 个时，多开几个标签页就会把旧页面的令牌挤出池子，
    // 导致用户在旧页面提交时直接报“安全验证失败”
    $_SESSION['csrf_tokens'] = array_slice($pool, -20);
    return $t;
}

/**
 * 输出 CSRF 隐藏域 HTML，用于表单中
 */
function csrf_field() {
    return '<input type="hidden" name="_csrf_token" value="' . csrf_token() . '">';
}

/**
 * 只读账号统一写守卫：所有自建 CSRF/上传校验入口都必须先调用它。
 * 从 csrf_verify() 提取而来，避免“只有走 csrf_verify 的页面才拦只读”的漏洞。
 */
function require_write_access() {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return true;
    if (($_SESSION['user_role'] ?? '') === 'admin') return true;
    if (!check_permission('readonly')) return true;

    $roMsg = '只读账号禁止修改操作，如需修改请联系管理员调整角色权限';
    $isAjaxRo = (($_POST['_ajax'] ?? '') === '1')
        || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
        || stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;
    if ($isAjaxRo) {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'success' => false, 'msg' => $roMsg, 'message' => $roMsg], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash_set($roMsg, 'warning');
    $roBack = (string)($_SERVER['REQUEST_URI'] ?? '');
    if ($roBack === '') { $roBack = (string)($_SERVER['HTTP_REFERER'] ?? ''); }
    $roBack = str_replace(["\r", "\n", "\0"], '', $roBack);
    redirect($roBack !== '' ? $roBack : 'index.php');
}

/**
 * 验证 CSRF Token（POST 请求使用）
 */
function csrf_verify() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return true;

    require_write_access();

    $token = $_POST['_csrf_token'] ?? '';
    if (!csrf_is_valid($token)) {
        // 重新生成 token 防止重放
        csrf_regenerate();
        $isAjaxCsrf = (($_POST['_ajax'] ?? '') === '1')
            || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
            || stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;
        $csrfMsg = '页面已过期（安全验证失败），请刷新页面后重试';
        if ($isAjaxCsrf) {
            // AJAX 请求必须返回 JSON，否则前端 r.json() 会抛出 "Unexpected token '<'"，
            // 用户只看到莫名报错，无法得知真实原因
            while (ob_get_level() > 0) { @ob_end_clean(); }
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok' => false,
                'success' => false,
                'msg' => $csrfMsg,
                'message' => $csrfMsg,
                'csrf_expired' => true,
                'csrf_token' => $_SESSION['csrf_token'],
                // 诊断信息：仅在排查令牌失效时使用（前端会展示在提示里）
                'csrf_debug' => 'URI=' . ($_SERVER['REQUEST_URI'] ?? '')
                    . ' | SID=' . substr(session_id(), 0, 6)
                    . ' | 提交令牌长度=' . strlen($token)
                    . ' 前缀=' . substr($token, 0, 6)
                    . ' | 会话令牌长度=' . strlen($_SESSION['csrf_token'])
                    . ' 前缀=' . substr($_SESSION['csrf_token'], 0, 6),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        // 不能再 die 出一张提示页：那是一个没有菜单、没有任何业务入口的页面，
        // 用户的感受就是“保存后一片空白，什么也点不了，只能点首页”。
        // 改为：回到刚才的页面 + 顶部提示「数据未被修改」，用户可立刻重做。
        // 有了根输出缓冲，此处 redirect() 的 Location 必定生效（不会退化成 JS 兜底）。
        flash_set('页面已过期（安全验证失败），数据未被修改，请刷新页面后重新操作', 'warning');
        $csrfBack = (string)($_SERVER['REQUEST_URI'] ?? '');
        if ($csrfBack === '') { $csrfBack = (string)($_SERVER['HTTP_REFERER'] ?? ''); }
        // 防 CRLF 注入（header() 不接受含换行的值）
        $csrfBack = str_replace(["\r", "\n", "\0"], '', $csrfBack);
        redirect($csrfBack !== '' ? $csrfBack : 'index.php');
    }
    // 验证通过后不再重新生成 token：
    // 每次成功后轮换会导致多标签页、浏览器后退、以及同一页面连续 AJAX 提交时
    // 页面上的隐藏域立即失效，后续提交全部报"安全验证失败"
    return true;
}

/**
 * 获取上传专用 Token 值（用于图片上传等不刷新页面的AJAX操作）
 */
function upload_token() {
    return $_SESSION['upload_token'] ?? '';
}

/**
 * 验证上传专用 Token（不影响主表单的 csrf_token）
 */
function upload_verify() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return true;
    require_write_access();
    $token = $_POST['_upload_token'] ?? '';
    if (empty($_SESSION['upload_token']) || !hash_equals($_SESSION['upload_token'], $token)) {
        $_SESSION['upload_token'] = bin2hex(random_bytes(32));
        die(json_encode(['success' => false, 'message' => '上传安全验证失败，请刷新页面重试'], JSON_UNESCAPED_UNICODE));
    }
    // 验证通过后重新生成 upload_token
    $_SESSION['upload_token'] = bin2hex(random_bytes(32));
    return true;
}

/**
 * 安全过滤输入（仅去除首尾空白，不做HTML转义 - 输出时再转义）
 */
function safe_input($data) {
    if (is_array($data)) {
        return array_map('safe_input', $data);
    }
    return trim((string)$data);
}

/**
 * 输出安全响应头
 */
function set_security_headers() {
    // 禁止缓存含 CSRF 令牌的页面：否则浏览器后退/缓存恢复时页面里的令牌是旧的
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    // 如果使用HTTPS，取消注释下面这行
    // header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

/**
 * JSON响应
 */
function json_response($success, $message, $data = null) {
    // 清除之前的所有输出（Notice/Warning/已渲染的HTML等），确保返回纯JSON。
    // 必须逐层清干净：只 ob_clean() 一层时，外层的残留内容仍会拼在 JSON 前面，
    // 前端 r.json() 会抛出 "Unexpected token '<'"
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * 重定向
 */
function redirect($url) {
    // 清空所有输出缓冲：即使页面已输出过 HTML，只要还没真正 flush 出去，跳转依然有效
    while (ob_get_level() > 0) { @ob_end_clean(); }
    if (!headers_sent()) {
        header("Location: $url");
        exit;
    }
    // 极端情况（响应已发出）：只能跳出当前页面范围内的内容，避免把旧页面残留在浏览器里
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>跳转中…</title></head><body style="font-family:sans-serif;text-align:center;padding:40px;">'
        . '<p>正在跳转…</p>'
        . '<script>location.replace(' . json_encode($url, JSON_UNESCAPED_SLASHES) . ');</script>'
        . '<noscript><meta http-equiv="refresh" content="0;url=' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"></noscript>'
        . '</body></html>';
    exit;
}

/**
 * 生成单据编号（含微秒防碰撞）
 */
function generate_bill_no($prefix) {
    $date = date('Ymd');
    $micro = substr((string)intval(microtime(true) * 1000), -4);
    $rand = str_pad(mt_rand(1, 99), 2, '0', STR_PAD_LEFT);
    return $prefix . $date . $micro . $rand;
}

/**
 * 获取分页数据（参数化查询，防止 SQL 注入）
 * 
 * @param string $table      表名（仅允许字母数字下划线）
 * @param int    $page       当前页码
 * @param array  $conditions 条件数组，格式: [['field', 'op', value], ...] 或保持 '' 为空
 *                            支持的 op: =, !=, >, <, >=, <=, LIKE, IN
 * @param string $orderBy    排序字段（白名单校验）
 * @param string $orderDir   排序方向 ASC/DESC（白名单校验）
 * @param int    $perPage    每页条数
 * @return array
 */
function get_paginated_data($table, $page = 1, $conditions = [], $orderBy = 'id', $orderDir = 'DESC', $perPage = null) {
    $pdo = getDB();
    $perPage = $perPage ?: ITEMS_PER_PAGE;
    $offset = max(0, ($page - 1) * $perPage);
    
    // 白名单校验排序字段
    $allowedDirs = ['ASC', 'DESC'];
    $orderDir = strtoupper($orderDir);
    if (!in_array($orderDir, $allowedDirs)) {
        $orderDir = 'DESC';
    }
    
    // 安全引用表名
    $tableSafe = safe_identifier($table);
    
    // 构建 WHERE 子句
    $whereClauses = [];
    $params = [];
    
    if (!empty($conditions) && is_array($conditions)) {
        foreach ($conditions as $cond) {
            if (count($cond) < 3) continue;
            $field = $cond[0];
            $op = strtoupper(trim($cond[1]));
            $value = $cond[2];
            
            // 白名单校验操作符
            $allowedOps = ['=', '!=', '>', '<', '>=', '<=', 'LIKE', 'IN', 'NOT IN'];
            if (!in_array($op, $allowedOps)) continue;
            
            // 安全引用字段名
            $fieldSafe = safe_identifier($field);
            
            if ($op === 'IN' || $op === 'NOT IN') {
                if (!is_array($value) || empty($value)) continue;
                $placeholders = implode(',', array_fill(0, count($value), '?'));
                $whereClauses[] = "$fieldSafe $op ($placeholders)";
                $params = array_merge($params, array_values($value));
            } else {
                $whereClauses[] = "$fieldSafe $op ?";
                $params[] = $value;
            }
        }
    }
    
    $whereStr = !empty($whereClauses) ? ' WHERE ' . implode(' AND ', $whereClauses) : '';
    
    // 安全引用排序列（支持 table.field 格式）
    $orderParts = explode('.', $orderBy);
    $orderSafe = implode('.', array_map(function($p) {
        return safe_identifier(trim($p));
    }, $orderParts));
    $orderDirSafe = $orderDir;
    
    // 查询数据
    $sql = "SELECT * FROM $tableSafe$whereStr ORDER BY $orderSafe $orderDirSafe LIMIT ?, ?";
    $queryParams = array_merge($params, [$offset, $perPage]);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($queryParams);
    $data = $stmt->fetchAll();
    
    // 查询总数
    $countSql = "SELECT COUNT(*) FROM $tableSafe$whereStr";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $total = $countStmt->fetchColumn();
    
    return [
        'data' => $data,
        'total' => $total,
        'pages' => max(1, ceil($total / $perPage)),
        'page' => $page
    ];
}

/**
 * 获取客户端真实IP（支持反向代理）
 */
function get_client_ip() {
    // 优先从可信代理头获取
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $ip = trim($ips[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }
    if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
        $ip = trim($_SERVER['HTTP_X_REAL_IP']);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/**
 * 记录操作日志（非关键操作，失败不中断业务）
 */
function add_log($userId, $action, $module, $content = '') {
    try {
        $pdo = getDB();
        $stmt = $pdo->prepare("INSERT INTO operation_logs (user_id, action, module, content, ip_address, created_at) VALUES (?,?,?,?,?,?)");
        $stmt->execute([$userId, $action, $module, $content, get_client_ip(), date('Y-m-d H:i:s')]);
    } catch (Exception $e) {
        // 日志写入失败应记录到错误日志，但不影响业务流程
        error_log("add_log failed [module=$module, action=$action]: " . $e->getMessage());
    }
}

/**
 * 获取当前用户ID
 */
function get_user_id() {
    return $_SESSION['user_id'] ?? 0;
}

/**
 * 获取当前用户名
 */
function get_user_name() {
    return $_SESSION['user_name'] ?? '未知';
}

/**
 * 获取当前用户角色
 */
function get_user_role() {
    return $_SESSION['user_role'] ?? '';
}

/**
 * 检查权限
 * 每次请求首次调用时直接从数据库加载权限（静态缓存），
 * 确保角色权限修改后实时生效，不依赖 $_SESSION['permissions'] 的时效性
 */
function check_permission($permission) {
    if (!isset($_SESSION['user_id'])) return false;
    if (($_SESSION['user_role'] ?? '') === 'admin') return true;

    static $permissions = null;

    // 首次调用时从数据库加载权限（仅一次查询，后续调用复用缓存）
    if ($permissions === null) {
        try {
            $pdo = getDB();
            $stmt = $pdo->prepare("SELECT permissions FROM roles WHERE id = ?");
            $stmt->execute([$_SESSION['role_id'] ?? 0]);
            $role = $stmt->fetch();
            $permissions = $role ? json_decode($role['permissions'] ?: '[]', true) : [];
            // 同步更新 session 中的权限，供其他代码读取
            $_SESSION['permissions'] = $permissions;
            // error_log("[check_permission] DB加载权限: user_id={$_SESSION['user_id']} role={$_SESSION['user_role']} role_id={$_SESSION['role_id']} perms=" . json_encode($permissions));
        } catch (Exception $e) {
            // 数据库查询失败时，回退到 session 中的权限
            $permissions = $_SESSION['permissions'] ?? [];
            // error_log("[check_permission] DB查询失败回退session: " . $e->getMessage() . " session_perms=" . json_encode($permissions));
        }
    }

    $result = in_array($permission, $permissions);
    // 权限拒绝日志（生产环境可注释）
    // if (!$result) {
    //     error_log("[check_permission] 拒绝: perm={$permission} user={$_SESSION['user_name']} role={$_SESSION['user_role']} available=" . json_encode($permissions));
    // }
    return $result;
}

/**
 * 客户名统一渲染（2026-11-06 口径）：
 * 有 crm_customer_view 权限 → 输出链接跳客户详情（site_base_url 兼容子目录部署）；
 * 无权限 / 无客户 → 降级纯文本（列表照常显示名字，详情页自己会拦归属）。
 * 全站 15 处列表/详情客户名列共用，改口径只改这一处。
 *
 * @param int    $id   customers.id（<=0 视为无客户）
 * @param string $name 客户名快照（列表里显示的值）
 * @return string HTML
 */
function customer_link($id, $name) {
    $name = trim((string)$name);
    if ($name === '') $name = '-';
    $id = intval($id);
    if ($id <= 0 || !check_permission('crm_customer_view')) {
        return htmlspecialchars($name);
    }
    return '<a href="' . site_base_url() . '/modules/crm/customer_detail.php?id=' . $id . '" style="color:var(--primary);">' . htmlspecialchars($name) . '</a>';
}

/**
 * 站点根的 web 路径（兼容部署在子目录的情况）
 *
 * 思路：SCRIPT_FILENAME 是脚本的物理路径，SCRIPT_NAME 是它的 web 路径，
 * 两者去掉「站点根物理路径」这一段后剩下的相对部分是同一个值，
 * 用它的长度反过来从 SCRIPT_NAME 上截掉，就得到站点根的 web 前缀。
 * 取不到时退回按当前脚本目录层级拼相对路径（../）。
 *
 * @return string 站点根，如 ''（域名根部署）或 '/jinxiaocun'；无前导斜杠的情况是 '../..'
 */
function site_base_url() {
    static $base = null;
    if ($base !== null) return $base;

    $rootReal   = str_replace('\\', '/', dirname(__DIR__));            // 站点根物理路径（includes 的上级）
    $scriptReal = str_replace('\\', '/', $_SERVER['SCRIPT_FILENAME'] ?? '');
    $scriptWeb  = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');

    if ($scriptReal !== '' && $scriptWeb !== '' && strpos($scriptReal, $rootReal) === 0) {
        $rel = substr($scriptReal, strlen($rootReal));                 // 如 /modules/after_sales/list.php
        if ($rel !== '' && substr($scriptWeb, -strlen($rel)) === $rel) {
            $base = rtrim(substr($scriptWeb, 0, strlen($scriptWeb) - strlen($rel)), '/');
            return $base;
        }
    }

    // 退化方案：按当前脚本所在目录深度拼相对路径
    $dir = trim(str_replace('\\', '/', dirname($scriptWeb)), '/');
    $depth = ($dir === '' || $dir === '.') ? 0 : substr_count($dir, '/') + 1;
    $base = $depth > 0 ? rtrim(str_repeat('../', $depth), '/') : '.';
    return $base;
}

/**
 * 生成站内绝对（根相对）URL
 *
 * @param string $path 相对站点根的路径，如 'index.php'、'modules/sales/outstock_view.php'
 */
function site_url($path = '') {
    return site_base_url() . '/' . ltrim($path, '/');
}

/**
 * 附件是否为可在浏览器直接预览的图片（2026-11-25）
 * 与 header.php 里 JS 侧 isImagePath() 的扩展名清单保持一致
 */
function attachment_is_image($path) {
    $ext = strtolower(pathinfo((string)$path, PATHINFO_EXTENSION));
    return in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
}

/**
 * 附件渲染统一入口（2026-11-25）：
 *   图片 → 缩略图，点击页内灯箱放大查看（不再强制下载）；
 *   其他文件 → 📎 下载链接（原行为）。
 * $path 为站点根相对路径（如 uploads/xxx.jpg），用 site_url() 生成链接，任何页面层级通用。
 * 缩略图直接用原图 + CSS 限高 + 懒加载，跟进附件量小不值得建缩略图体系。
 * 配套：灯箱与 JS 版渲染函数 attachmentHtml() 在 header.php（动态拼接处用）。
 */
function attachment_html($path, $name = '') {
    $path = trim((string)$path);
    if ($path === '') { return ''; }
    $name = trim((string)$name);
    if ($name === '') { $name = basename($path); }
    $url = htmlspecialchars(site_url($path), ENT_QUOTES, 'UTF-8');
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    if (attachment_is_image($path)) {
        // 名字经 alt 传给灯箱（浏览器解码 HTML 实体后 this.alt 即原文），避免内联事件里的引号转义问题
        return '<img src="' . $url . '" alt="' . $safeName . '" loading="lazy" class="attach-thumb"'
             . ' title="点击查看大图" style="cursor:zoom-in" onclick="openLightbox(this.src, this.alt)">';
    }
    return '<a href="' . $url . '" target="_blank" download="' . $safeName . '">📎 ' . $safeName . '</a>';
}

/**
 * 权限检查中间件
 */
function require_permission($permission) {
    if (!isset($_SESSION['user_id'])) {
        redirect(site_url('index.php'));
    }
    if (!check_permission($permission)) {
        $home = htmlspecialchars(site_url('index.php'));
        die('<div style="text-align:center;margin-top:100px;"><h3>无权限访问</h3><p>您没有访问此页面的权限，请联系管理员。</p><a href="' . $home . '">返回首页</a></div>');
    }
}

/**
 * 权限码是否依赖商业授权（用于角色权限页把未授权的赋权项置灰）
 *
 * @param string $permission 权限码
 * @return string|null 需要的授权功能标识（如 tracking / crm）；null 表示不受授权限制
 */
function perm_requires_feature($permission) {
    if (strpos($permission, 'tracking_') === 0) return 'tracking';
    if (strpos($permission, 'crm_') === 0) return 'crm';
    return null;
}

/**
 * 该权限码对应的功能当前是否已获得授权
 * 未安装授权模块时视为已授权（开源/自部署场景不受影响）
 */
function perm_is_licensed($permission) {
    $feature = perm_requires_feature($permission);
    if ($feature === null) return true;
    if (!function_exists('license_has_feature')) return true;
    return license_has_feature($feature);
}

/**
 * 全部权限码定义（唯一来源）
 * 角色权限页、权限白名单校验都从这里取，避免多处各写一份导致不一致。
 */
function perm_code_list() {
    return [
        'dashboard' => '首页看板',
        'master_data' => '主数据模块',
        'product_view' => '商品查看', 'product_edit' => '商品编辑（新增/修改/删除/改图）', 'product_category' => '商品分类管理', 'warehouse_view' => '仓库查看',
        'customer_view' => '客户查看', 'customer_edit' => '客户编辑（新增/修改/删除）', 'supplier_view' => '供应商查看', 'supplier_edit' => '供应商编辑（新增/修改/删除）', 'warehouse_edit' => '仓库编辑（新增/修改/删除）',
        'purchase_order' => '采购订单', 'purchase_instock' => '采购入库', 'purchase_return' => '采购退货', 'purchase_reconcile' => '采购对账',
        'sales_quote' => '销售报价', 'sales_contract' => '销售合同', 'sales_order' => '销售订单', 'sales_outstock' => '销售出库', 'sales_return' => '销售退货', 'sales_reconcile' => '客户对账', 'print_template' => '打印模板',
        // 销售出库：查看 / 执行出库 / 撤销 三件事拆开授权，可分别赋给不同角色。
        // 典型用法：库管勾 sales_outstock + create + undo + all（能出库、能撤销、能看全部）；
        // 销售只勾 sales_outstock（只能查看和打印属于自己的出库单，看不到出库与撤销按钮）。
        'sales_outstock_create' => '销售出库：执行出库（订单页「出库」按钮、出库页「新增出库单」）',
        'sales_outstock_undo' => '销售出库：撤销出库（恢复库存、出库单置已撤销留痕，默认仅管理员）',
        'sales_outstock_all' => '销售出库：查看全部出库单（不受客户归属限制，默认仅管理员；只管出库单，不牵连看板/订单/报表）',
        // 销售收款：只覆盖「出库单/订单详情里的登记收款、修改收款状态」，不含收款记录列表与作废
        'sales_receive' => '销售收款登记（登记收款/修改收款状态）',
        'inventory_view' => '库存查看', 'inventory_log' => '库存变动', 'transfer_manage' => '调拨管理', 'check_manage' => '盘点管理', 'loss_manage' => '库存调整',
        'finance_arpay' => '应收应付', 'finance_receive' => '收款记录', 'finance_payment' => '付款记录', 'finance_aging' => '账龄分析',
        'report_sales' => '销售报表', 'report_purchase' => '采购报表', 'report_inventory' => '库存报表', 'report_performance' => '业绩报表', 'report_io' => '出入库汇总',
        'system_users' => '用户管理', 'system_roles' => '角色管理', 'system_logs' => '操作日志', 'system_settings' => '系统设置',
        // 系统初始化会 TRUNCATE 业务表、不可回滚，默认仅管理员（与 tracking_status 同款）。
        // 做成权限项而不是硬编码 admin：将来确需授权给别人时，在角色权限里勾一下即可，不用改代码
        'system_init' => '系统初始化（清空业务数据，默认仅管理员）',

        // 只读开关（2026-11-13）：不是某个页面的权限，而是角色级行为开关——
        // 勾上后该角色所有查看类权限照常生效，但全站写操作（POST）被 csrf_verify() 统一拦截。
        // 想做"只看不能改"的角色：勾齐各 *_view 查看码 + 本项即可
        'readonly' => '只读账号（该角色禁止一切修改操作，仅保留查看）',
        'crm_customer_view' => 'CRM客户查看', 'crm_customer_edit' => 'CRM客户编辑', 'crm_pool_claim' => 'CRM公海认领',
        'crm_pool_manage' => 'CRM公海管理', 'crm_followup_view' => 'CRM跟进查看', 'crm_followup_add' => 'CRM跟进添加',
        'crm_followup_edit' => 'CRM跟进编辑',
        'crm_source_manage' => 'CRM来源管理', 'crm_report' => 'CRM报表', 'crm_setting' => 'CRM公海设置',
        // 售后追踪：查看与编辑分开，可单独赋权给某个角色；删除一律仅管理员
        'tracking_view' => '追踪码查看（列表/查询/二维码）', 'tracking_edit' => '追踪码编辑（生成/编辑/加流程/加售后）',
        'tracking_status' => '追踪状态管理（默认仅管理员）',
        'tracking_all' => '追踪码查看全部（不受客户归属限制，默认仅管理员）',
        // 数据范围类权限：与 tracking_all 同一套路，只是分成 CRM / 销售两条线，方便分开授权。
        // 不勾的人默认只能看「归属自己的客户」的数据，勾了才是全公司 —— 主要影响首页看板
        'crm_view_all' => 'CRM数据查看全部（不受客户归属限制，默认仅管理员）',
        'sales_view_all' => '销售数据查看全部（不受客户归属限制，默认仅管理员）',
        // 商品价格可见性（2026-11-25）：两个价格独立授权，管的是「商品管理」里的展示与导出。
        // 不勾的角色进商品目录只看到分类/库存数量，价格列显示 —；导出表格同样不含该列。
        // 单据（销售/采购/出库）上的价格不在本权限管辖内——开单需要价格是业务必需
        'product_view_purchase_price' => '商品查看：采购价（商品列表/详情/导出，默认仅管理员）',
        'product_view_sale_price' => '商品查看：销售价（商品列表/详情/导出，默认仅管理员）',
    ];
}

/**
 * 商品价格可见性（2026-11-25）：admin 恒可见，其他角色按权限码勾选
 */
function can_view_purchase_price() {
    if (!isset($_SESSION['user_id'])) { return false; }
    if (($_SESSION['user_role'] ?? '') === 'admin') { return true; }
    return check_permission('product_view_purchase_price');
}
function can_view_sale_price() {
    if (!isset($_SESSION['user_id'])) { return false; }
    if (($_SESSION['user_role'] ?? '') === 'admin') { return true; }
    return check_permission('product_view_sale_price');
}

/**
 * 菜单项是否对当前用户可见
 * 1) 未获得商业授权的功能直接隐藏（与访问时 403 保持一致，避免点了才报错）
 * 2) 售后追踪按「查看/编辑」两级判定，编辑权限隐含查看
 */
function menu_perm_ok($perm) {
    if ($perm === '' || $perm === null) return true;
    // 菜单级哨兵：不注册为权限码，只用于「仅管理员可见」的入口（如回收站）
    if ($perm === 'admin') return get_user_role() === 'admin';
    if (!perm_is_licensed($perm)) return false;
    if ($perm === 'tracking_view') return check_tracking_perm(false);
    if ($perm === 'tracking_edit') return check_tracking_perm(true);
    return check_permission($perm);
}

/**
 * 售后追踪（追踪码）权限判定
 * 分两级：查看（tracking_view）与编辑（tracking_edit），编辑权限隐含查看权限。
 * 管理员直通；删除操作不在本函数内，调用处单独判断「仅管理员」。
 *
 * @param bool $needEdit 是否要求编辑级权限
 */
function check_tracking_perm($needEdit = false) {
    if (!isset($_SESSION['user_id'])) return false;
    if (($_SESSION['user_role'] ?? '') === 'admin') return true;
    if (check_permission('tracking_edit')) return true;
    return !$needEdit && check_permission('tracking_view');
}

/**
 * 售后追踪：当前用户是否可查看全部追踪码（不受客户归属限制）
 * 管理员直通；其余角色默认只能看「归属自己的客户」的追踪码，
 * 如需放开（如售后主管、客服），可在角色权限中勾选 tracking_all。
 */
function check_tracking_all() {
    if (!isset($_SESSION['user_id'])) return false;
    if (($_SESSION['user_role'] ?? '') === 'admin') return true;
    return check_permission('tracking_all');
}

/**
 * CRM 数据是否可看全公司（不受客户归属限制）
 * 管理员直通；其余角色默认只看「归属自己的客户」，如需放开（如销售主管）
 * 可在角色权限中勾选 crm_view_all。
 */
function check_crm_all() {
    if (!isset($_SESSION['user_id'])) return false;
    if (($_SESSION['user_role'] ?? '') === 'admin') return true;
    return check_permission('crm_view_all');
}

/**
 * 销售数据（业绩、应收、销售趋势等）是否可看全公司
 * 与 check_crm_all() 同一套路，用 sales_view_all 单独控制，
 * 方便做到「财务能看全部应收，但看不到 CRM 客户资料」这种组合。
 */
function check_sales_all() {
    if (!isset($_SESSION['user_id'])) return false;
    if (($_SESSION['user_role'] ?? '') === 'admin') return true;
    return check_permission('sales_view_all');
}

/**
 * 销售出库的三个动作：执行出库 / 撤销 / 查看全部。
 *
 * 与 crm_view_all、sales_view_all 同一套路（admin 直通 + 权限码），
 * 目的是让「看单据」和「动单据」能分开赋权：
 *   库管  = sales_outstock + create + undo + all
 *   销售  = 只勾 sales_outstock（能看能打印，看不到出库与撤销按钮）
 *
 * @return bool
 */
function check_sales_outstock_create() {
    if (!isset($_SESSION['user_id'])) return false;
    if (($_SESSION['user_role'] ?? '') === 'admin') return true;
    return check_permission('sales_outstock_create');
}

function check_sales_outstock_undo() {
    if (!isset($_SESSION['user_id'])) return false;
    if (($_SESSION['user_role'] ?? '') === 'admin') return true;
    return check_permission('sales_outstock_undo');
}

/**
 * 能否查看「全部」出库单（不受客户归属限制）。
 *
 * 只管出库单，不像 sales_view_all 那样牵连看板/订单/报表 ——
 * 库管只需要勾这一个就能看到所有人出的库，不必顺带拿到全公司销售数据。
 * 已勾了 sales_view_all（销售数据全看）的，出库单自然也在其中，一并放行。
 */
function check_sales_outstock_all() {
    if (!isset($_SESSION['user_id'])) return false;
    if (($_SESSION['user_role'] ?? '') === 'admin') return true;
    return check_permission('sales_outstock_all') || check_permission('sales_view_all');
}

/**
 * 客户数据的数据范围条件（按客户归属隔离）—— CRM / 销售 / 追踪三条线共用
 *
 * 口径：一律按 customers.owner_id（客户归属经理）判断，与 CRM 各页面保持一致。
 * 销售单据本身没有归属字段，调用方需自己 JOIN 到 customers 再套用本条件：
 *   LEFT JOIN customers c ON c.id = o.customer_id
 *
 * @param bool   $seeAll 是否能看全部（check_crm_all() / check_sales_all() 的结果）
 * @param string $alias  customers 表的别名，按调用方 SQL 里的实际别名传
 * @return array ['where' => ' AND ...', 'params' => array] 直接拼在 WHERE 1=1 之后
 */
function owner_scope_where($seeAll, $alias = 'c') {
    if (!isset($_SESSION['user_id'])) return ['where' => ' AND 1=0', 'params' => []];
    if ($seeAll) return ['where' => '', 'params' => []];
    // 未分配归属的客户（owner_id 为 NULL）仅管理员可见，与 CRM/销售/追踪模块保持一致
    return ['where' => " AND $alias.owner_id = ?", 'params' => [get_user_id()]];
}

/**
 * ===== 统一数据范围（2026-11-25）=====
 * 此前各业务页的数据过滤各自为政：CRM/销售单据列表硬编码「非 admin 只看自己」，
 * 「看全部」权限码（crm_view_all/sales_view_all）只接入了首页看板和追踪模块，
 * 导致销售经理这类角色勾了权限码也无法在业务列表生效。
 * 现在统一为：范围条件一律由 helper 生成，权限码成为唯一逃生门，杜绝 isAdmin 硬编码。
 */

/**
 * CRM 数据范围条件：勾了 crm_view_all（或 admin）→ 不过滤；否则按客户归属
 * （未分配归属的客户 owner_id=NULL 仅管理员可见）
 */
function crm_scope_where($seeAll = null, $alias = 'c') {
    return owner_scope_where($seeAll === null ? check_crm_all() : $seeAll, $alias);
}

/**
 * 销售单据数据范围条件：勾了 sales_view_all（或 admin）→ 不过滤；
 * 否则「客户归属本人 OR 单据创建人本人」二选一。
 * 口径与出库页一致——解决"管理员/库管代建的单，业务员看不到"的老问题
 * （单据的 user_id 记代建人，客户归属才是业务员的）。
 * 调用方需 JOIN 客户表：LEFT JOIN customers c ON c.id = {docAlias}.customer_id
 */
function sales_scope_where($seeAll = null, $docAlias = 'o', $custAlias = 'c') {
    if ($seeAll === null) { $seeAll = check_sales_all(); }
    if (!isset($_SESSION['user_id'])) return ['where' => ' AND 1=0', 'params' => []];
    if ($seeAll) return ['where' => '', 'params' => []];
    return ['where' => " AND ($custAlias.owner_id = ? OR $docAlias.user_id = ?)",
            'params' => [get_user_id(), get_user_id()]];
}

/**
 * 单条 CRM 客户归属校验（详情页/操作接口用，防绕过列表直接访问）
 */
function crm_customer_owner_ok($ownerId) {
    if (check_crm_all()) return true;
    return intval($ownerId) === intval(get_user_id());
}

/**
 * 单条销售单据归属校验：客户归属本人 OR 单据创建人本人（与 sales_scope_where 同口径）
 */
function sales_doc_owner_ok($docUserId, $custOwnerId) {
    if (check_sales_all()) return true;
    $uid = intval(get_user_id());
    return intval($docUserId) === $uid || intval($custOwnerId) === $uid;
}

/**
 * 追踪码的数据范围条件（按客户归属隔离）
 *
 * 追踪链路：tracking_codes.outstock_id → sales_outstocks.customer_id → customers.owner_id
 * 调用方需自行 JOIN（别名固定）：
 *   LEFT JOIN sales_outstocks o ON o.id=tc.outstock_id
 *   LEFT JOIN customers c ON c.id=o.customer_id
 *
 * @return array ['where' => ' AND ...', 'params' => array] 直接拼在 WHERE 1=1 之后
 */
function tracking_scope_where() {
    if (check_tracking_all()) return ['where' => '', 'params' => []];
    // 未分配归属的客户（owner_id 为 NULL）仅管理员可见，与 CRM/销售模块保持一致
    return ['where' => ' AND c.owner_id = ?', 'params' => [get_user_id()]];
}

/**
 * 判断当前用户是否有权访问某条追踪码（按客户归属）
 *
 * @param PDO $pdo
 * @param int $trackingId tracking_codes.id
 * @return bool 追踪码不存在时返回 false
 */
function tracking_owner_ok($pdo, $trackingId) {
    if (check_tracking_all()) return true;
    $stmt = $pdo->prepare("SELECT c.owner_id FROM tracking_codes tc
        LEFT JOIN sales_outstocks o ON o.id = tc.outstock_id
        LEFT JOIN customers c ON c.id = o.customer_id
        WHERE tc.id = ?");
    $stmt->execute([intval($trackingId)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return false;
    return intval($row['owner_id']) === intval(get_user_id());
}

/**
 * 判断当前用户是否有权访问某张出库单（按客户归属）
 *
 * @param PDO $pdo
 * @param int $outstockId sales_outstocks.id
 */
function outstock_owner_ok($pdo, $outstockId) {
    if (check_tracking_all()) return true;
    $stmt = $pdo->prepare("SELECT c.owner_id FROM sales_outstocks o
        LEFT JOIN customers c ON c.id = o.customer_id
        WHERE o.id = ?");
    $stmt->execute([intval($outstockId)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return false;
    return intval($row['owner_id']) === intval(get_user_id());
}

/**
 * 判断当前用户是否有权访问某条流程/售后记录（先反查所属追踪码，再按客户归属判断）
 *
 * @param PDO   $pdo
 * @param string $table 仅允许 tracking_processes / tracking_after_sales
 * @param int   $recordId
 */
function tracking_child_owner_ok($pdo, $table, $recordId) {
    $allowed = ['tracking_processes', 'tracking_after_sales'];
    if (!in_array($table, $allowed, true)) return false;
    $stmt = $pdo->prepare("SELECT tracking_id FROM `$table` WHERE id = ?");
    $stmt->execute([intval($recordId)]);
    $trackingId = $stmt->fetchColumn();
    if (!$trackingId) return false;
    return tracking_owner_ok($pdo, $trackingId);
}

/**
 * 售后追踪权限校验中间件：无权限直接终止页面
 *
 * @param bool $needEdit 是否要求编辑级权限
 */
function require_tracking_perm($needEdit = false) {
    if (!isset($_SESSION['user_id'])) {
        redirect(site_url('index.php'));
    }
    if (!check_tracking_perm($needEdit)) {
        $home = htmlspecialchars(site_url('index.php'));
        die('<div style="text-align:center;margin-top:100px;"><h3>无权限访问</h3><p>您没有访问售后追踪功能的权限，请联系管理员在「角色权限」中勾选「追踪码查看」或「追踪码编辑」。</p><a href="' . $home . '">返回首页</a></div>');
    }
}

/**
 * 获取下拉选项（参数化查询，兼容旧版字符串 $where）
 * 
 * @param string       $table     表名
 * @param string       $keyField  键字段
 * @param string       $valueField 值字段
 * @param array|string $conditions 条件数组 [['field','op',value], ...] 或旧版字符串 'field=val'
 * @return array
 */
function get_options($table, $keyField = 'id', $valueField = 'name', $conditions = []) {
    $pdo = getDB();
    
    $tableSafe = safe_identifier($table);
    $keySafe = safe_identifier($keyField);
    $valueSafe = safe_identifier($valueField);
    
    // 向后兼容：旧版字符串格式 'status=1' 转换为新版数组格式
    if (is_string($conditions) && !empty($conditions)) {
        $conditions = parse_simple_where($conditions);
    }
    
    $whereClauses = [];
    $params = [];
    
    if (!empty($conditions) && is_array($conditions)) {
        foreach ($conditions as $cond) {
            if (count($cond) < 3) continue;
            try {
                $fieldSafe = safe_identifier($cond[0]);
                $op = strtoupper(trim($cond[1]));
                // 白名单校验操作符
                $allowedOps = ['=', '!=', '>', '<', '>=', '<=', 'LIKE', 'IN', 'NOT IN'];
                if (!in_array($op, $allowedOps)) continue;
                $whereClauses[] = "$fieldSafe $op ?";
                $params[] = $cond[2];
            } catch (InvalidArgumentException $e) {
                error_log("get_options invalid field: " . $e->getMessage());
            }
        }
    }
    
    $whereStr = !empty($whereClauses) ? ' WHERE ' . implode(' AND ', $whereClauses) : '';
    $sql = "SELECT $keySafe, $valueSafe FROM $tableSafe$whereStr ORDER BY $valueSafe";
    
    if (!empty($params)) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    } else {
        $stmt = $pdo->query($sql);
    }
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

/**
 * 将简单的 WHERE 字符串解析为参数化条件数组
 * 仅支持 field=value 和 field1=val1 AND field2=val2 格式
 */
function parse_simple_where($whereStr) {
    $conditions = [];
    $parts = preg_split('/\s+AND\s+/i', trim($whereStr));
    foreach ($parts as $part) {
        $part = trim($part);
        // 匹配 field=value 或 field='value' 格式
        if (preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)\s*=\s*(.+)$/', $part, $m)) {
            $value = trim($m[2], "'\"");
            // 尝试转为数字
            if (is_numeric($value)) {
                $value = strpos($value, '.') !== false ? floatval($value) : intval($value);
            }
            $conditions[] = [$m[1], '=', $value];
        }
    }
    return $conditions;
}

/**
 * 格式化金额
 */
function format_money($amount) {
    return number_format($amount, 2, '.', ',');
}

/**
 * 格式化日期
 */
function format_date($date, $format = 'Y-m-d H:i:s') {
    if (!$date) return '';
    return date($format, strtotime($date));
}

/**
 * 日期时间显示：时间部分为 00:00 时只显示日期
 *
 * 用于「计划下次跟进」「最后跟进」这类字段——历史上只能选到日，库里存的是 Y-m-d 00:00:00，
 * 精确到分之后若直接显示会变成「10-15 00:00」，看着像凌晨跟进。这里做特判，不动历史数据。
 */
function format_datetime_short($date) {
    if (!$date || $date === '0000-00-00 00:00:00') return '';
    $ts = strtotime($date);
    if (!$ts) return '';
    return date('H:i', $ts) === '00:00' ? date('Y-m-d', $ts) : date('Y-m-d H:i', $ts);
}

/**
 * 规范化前端提交的时间字符串
 *
 * <input type="datetime-local"> 提交的是 Y-m-dTH:i（T 分隔、不带秒）；
 * 不支持该类型的浏览器会退化成文本框，用户手填的可能是 Y-m-d H:i 或带秒。
 * 统一转成 Y-m-d H:i:s 再入库。
 *
 * @return string|null|false 正常返回 Y-m-d H:i:s；空字符串返回 null（表示不计划）；格式非法返回 false
 */
function normalize_datetime_input($value) {
    $v = trim((string)$value);
    if ($v === '') return null;
    $v = str_replace('T', ' ', $v);
    if (preg_match('/^(\d{4}-\d{2}-\d{2})\s+(\d{2}):(\d{2})(?::(\d{2}))?$/', $v, $m)) {
        return sprintf('%s %s:%s:%s', $m[1], $m[2], $m[3], isset($m[4]) && $m[4] !== '' ? $m[4] : '00');
    }
    return false;
}

/**
 * 判断计划跟进时间是否已到点（含逾期）
 */
function is_follow_due($nextFollowAt) {
    if (!$nextFollowAt) return false;
    $ts = strtotime($nextFollowAt);
    return $ts ? $ts <= time() : false;
}

/**
 * 计划跟进的状态判定（跟进记录列表 / 客户详情时间线 / 首页待跟进 共用）
 *
 * 规则：
 * - 计划时间未到              → pending  未到期，正常显示
 * - 计划已过 + 之后没再跟进过  → overdue  红色「已逾期X天」
 * - 计划已过 + 之后跟进过      → done     不标红，标注「提前X天跟进 / 当天已跟进 / 逾期X天后跟进」
 * - 无计划时间、或已成交       → none     不显示任何标记
 *
 * ⚠️ 2026-10-21 修正「补了跟进还一直标红」：
 * 旧版由调用方各自写子查询 `f2.created_at > f.next_follow_at`（**严格晚于计划时间点**），
 * 于是「计划今天 09:00、业务员 08:30 就跟进过了」这种**提前跟进**被判成没跟进，一直标红逾期；
 * 而同期 sql_follow_pending() 早已放宽成「之后有**任何**新跟进记录」，两套口径不一致 ——
 * 表现为：待跟进列表里看不到这条（已排除），客户详情页却还红着。
 * 现在统一：本条之后只要该客户还有新跟进记录就算已跟进，具体是提前/当天/逾期由 days 表达。
 *
 * @param string|null $nextFollowAt 计划下次跟进时间
 * @param string|null $result       跟进结果
 * @param string|null $doneAfterAt  本条之后该客户最早的跟进时间（由 sql_follow_done_after() 给出；null = 之后再没跟进过）
 * @return array{state:string,done_at:?string,days:int} state: none|pending|overdue|done
 *              days 为自然日差：overdue=逾期天数（>=0）；done 下 负=提前几天、0=当天、正=逾期几天后才跟进
 */
function follow_plan_status($nextFollowAt, $result = null, $doneAfterAt = null) {
    $none = ['state' => 'none', 'done_at' => null, 'days' => 0];
    if (empty($nextFollowAt)) return $none;
    if ($result === '已成交') return $none;
    $ts = strtotime($nextFollowAt);
    if (!$ts) return $none;

    // 自然日差（只比日期，不受具体时分影响）
    $daysBetween = function ($fromTs, $toTs) {
        return (int)floor((strtotime(date('Y-m-d', $toTs)) - strtotime(date('Y-m-d', $fromTs))) / 86400);
    };

    if ($ts > time()) {
        return ['state' => 'pending', 'done_at' => null, 'days' => 0];
    }
    if (!empty($doneAfterAt)) {
        return [
            'state'   => 'done',
            'done_at' => $doneAfterAt,
            'days'    => $daysBetween($ts, strtotime($doneAfterAt)), // 负=提前、0=当天、正=逾期
        ];
    }
    return ['state' => 'overdue', 'done_at' => null, 'days' => max(0, $daysBetween($ts, time()))];
}

/**
 * 「已完成」的人类可读文案（配合 follow_plan_status() 的 state=done 使用）
 * 三处调用（跟进记录列表 / 客户详情时间线 / 首页）统一走这里，避免各自翻译漂移
 *
 * @param int $days follow_plan_status() 返回的 days（负=提前、0=当天、正=逾期）
 */
function follow_done_label($days) {
    if ($days < 0) return '提前' . abs($days) . '天跟进';
    if ($days > 0) return '逾期' . $days . '天后跟进';
    return '当天已跟进';
}

/** 提前跟进是正面信号，用蓝色；当天 / 逾期后跟进保持中性灰 */
function follow_done_color($days) {
    return $days < 0 ? 'var(--primary)' : 'var(--gray-500)';
}

/**
 * SQL 片段：待跟进（今日计划 + 逾期未跟进）的筛选条件
 * followups.php 列表/计数 与 dashboard.php 看板共用同一口径，避免两处漂移
 *
 * 紧跟 **1 个**绑定参数：明天 0 点，用 follow_tomorrow_start() 取
 *
 * 「跟进过了不再算待跟进」的判定（2026-10-12 修正）：
 * 旧逻辑比较「新跟进时间 > 本条的计划时间」，漏了一种情况 —— 计划是今天 15:00、
 * 业务员上午 10:00 就跟进过了，10:00 不大于 15:00，旧计划整天挂在待跟进里还标红。
 * 改成：只要该客户之后还有**任何**更新的跟进记录（按 created_at+id 比较），
 * 本条计划就视为已被取代，不再计入。即「待跟进」只会挂在客户**最后一条**跟进记录上。
 *
 * @param string $alias customer_followups 的别名
 */
function sql_follow_pending($alias = 'f') {
    return " AND {$alias}.next_follow_at IS NOT NULL"
        . " AND {$alias}.next_follow_at < ?"
        . " AND {$alias}.result != '已成交'"
        . " AND NOT EXISTS (SELECT 1 FROM customer_followups f2"
        .                  " WHERE f2.customer_id = {$alias}.customer_id"
        .                  " AND (f2.created_at > {$alias}.created_at"
        .                  "   OR (f2.created_at = {$alias}.created_at AND f2.id > {$alias}.id)))";
}

/** sql_follow_pending() 要绑定的时间：明天 0 点（今天全天 + 已逾期都 < 它） */
function follow_tomorrow_start() {
    return date('Y-m-d', strtotime('+1 day')) . ' 00:00:00';
}

/**
 * SQL 片段：本条计划「之后实际跟进的时间」（配合 follow_plan_status() 的 $doneAfterAt 使用）
 * 无绑定参数。返回 SELECT 表达式，调用处自行 AS done_after_at
 *
 * ⚠️ 口径**必须**与 sql_follow_pending() 的 NOT EXISTS 完全一致（2026-10-21 统一）：
 * 「本条之后该客户还有任何更新的跟进记录」——按 created_at + id 定序，同秒插入的按 id 兜底。
 * 旧写法是 `f2.created_at > f.next_follow_at`（严格晚于计划时间点），会把**提前跟进**
 * （计划 09:00、实际 08:30）判成没跟进 → 详情页一直标红，却又不出现在待跟进列表里，自相矛盾。
 * 现在一处定义、三处共用（dashboard / customer_detail / followups），不会再漂移。
 *
 * @param string $alias customer_followups 的别名
 */
function sql_follow_done_after($alias = 'f') {
    return "(SELECT MIN(f2.created_at) FROM customer_followups f2"
        . " WHERE f2.customer_id = {$alias}.customer_id"
        . " AND (f2.created_at > {$alias}.created_at"
        . "   OR (f2.created_at = {$alias}.created_at AND f2.id > {$alias}.id)))";
}

/**
 * SQL 片段：只取该客户「最后一条」跟进记录（跟进记录列表按客户去重）
 * 无绑定参数。同客户同时间插入的多条按 id 取最大那条
 *
 * @param string $alias customer_followups 的别名
 */
function sql_follow_latest($alias = 'f') {
    return " AND {$alias}.id = (SELECT f3.id FROM customer_followups f3"
        .                     " WHERE f3.customer_id = {$alias}.customer_id"
        .                     " ORDER BY f3.created_at DESC, f3.id DESC LIMIT 1)";
}

/**
 * 获取库存数量
 */
function get_stock($productId, $warehouseId = 0) {
    $pdo = getDB();
    $sql = "SELECT SUM(quantity) as total FROM inventory WHERE product_id = ?";
    $params = [$productId];
    if ($warehouseId > 0) {
        $sql .= " AND warehouse_id = ?";
        $params[] = $warehouseId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return floatval($stmt->fetchColumn() ?: 0);
}

/**
 * 更新库存
 */
/**
 * 读取系统设置（带缓存；表不存在或键缺失时返回默认值）
 */
function get_setting($key, $default = '') {
    static $cache = [];
    if (array_key_exists($key, $cache)) { return $cache[$key]; }
    try {
        $pdo = getDB();
        $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key=? LIMIT 1");
        $st->execute([$key]);
        $v = $st->fetchColumn();
        $cache[$key] = ($v === false) ? $default : $v;
    } catch (Exception $e) {
        $cache[$key] = $default;
    }
    return $cache[$key];
}

/**
 * 移动加权平均成本：采购入库时重算库存单价
 * 新成本 = (入库前库存 × 原成本 + 本次入库量 × 本次单价) / (入库前库存 + 本次入库量)
 * 入库前库存 <= 0 或原成本为 0 时，直接取本次单价
 *
 * @return float
 * @throws Exception 参数非法或数据库更新失败时抛出，由调用方在事务内回滚
 */
function update_avg_cost($productId, $warehouseId, $quantity, $price) {
    $pdo = getDB();
    $productId = intval($productId);
    $warehouseId = intval($warehouseId);
    $quantity = floatval($quantity);
    $price = floatval($price);
    if ($productId <= 0 || $warehouseId <= 0 || $quantity <= 0 || $price < 0) {
        throw new Exception("成本计算参数非法: product=$productId warehouse=$warehouseId qty=$quantity price=$price");
    }
    try {
        $st = $pdo->prepare("SELECT quantity, COALESCE(avg_cost,0) as avg_cost FROM inventory WHERE product_id=? AND warehouse_id=?");
        $st->execute([$productId, $warehouseId]);
        $row = $st->fetch();
        $curQty = floatval($row['quantity'] ?? 0);
        $curCost = floatval($row['avg_cost'] ?? 0);
        $oldQty = max(0, $curQty - $quantity); // 本次入库前的库存
        if ($oldQty > 0.000001 && $curCost > 0) {
            $newCost = ($oldQty * $curCost + $quantity * $price) / ($oldQty + $quantity);
        } else {
            $newCost = $price;
        }
        $pdo->prepare("UPDATE inventory SET avg_cost=? WHERE product_id=? AND warehouse_id=?")
            ->execute([$newCost, $productId, $warehouseId]);
        return $newCost;
    } catch (Exception $e) {
        error_log('update_avg_cost error: ' . $e->getMessage());
        throw $e; // 单据已确认但成本没落库会造成库存金额错账，必须让事务回滚
    }
}

/**
 * 确认库存调整单（原「报损报溢」）——loss.php 与 loss_view.php 共用，避免两处逻辑漂移
 *
 * 明细行的两种填法：
 *   1) 增减量：quantity 存有符号增减值（正=加、负=减），target_qty 为 NULL
 *   2) 调整为：target_qty 存目标数量，差值在**确认这一刻**才按当时库存计算
 *      （保存时就算好的话，建单到确认之间若发生出入库，差值就是错的）
 *
 * 盘盈（加库存）必须按填写的单价重算移动加权成本，否则库存数量多了、
 * 成本还是旧的，库存价值就凭空多出来一块。
 *
 * @return array ['ok'=>bool, 'msg'=>string, 'added'=>int, 'reduced'=>int, 'changed'=>int]
 */
function confirm_loss_order($pdo, $id) {
    $id = intval($id);
    $st = $pdo->prepare("SELECT * FROM loss_orders WHERE id=?");
    $st->execute([$id]);
    $order = $st->fetch();
    if (!$order) return ['ok' => false, 'msg' => '单据不存在'];
    if ($order['status'] !== 'draft') return ['ok' => false, 'msg' => '只有草稿状态的单据可确认'];

    $st = $pdo->prepare("SELECT * FROM loss_items WHERE loss_id=?");
    $st->execute([$id]);
    $items = $st->fetchAll();
    if (!$items) return ['ok' => false, 'msg' => '没有明细，无法确认'];

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE loss_orders SET status='confirmed', created_at=? WHERE id=?")
            ->execute([date('Y-m-d H:i:s'), $id]);

        $stockStmt = $pdo->prepare("SELECT COALESCE(quantity,0) FROM inventory WHERE product_id=? AND warehouse_id=?");
        $updItem   = $pdo->prepare("UPDATE loss_items SET quantity=?, price=?, amount=?, actual_diff=? WHERE id=?");
        $changed = 0; $added = 0; $reduced = 0;
        foreach ($items as $it) {
            $stockStmt->execute([$it['product_id'], $order['warehouse_id']]);
            $curQty = floatval($stockStmt->fetchColumn());
            $diff = ($it['target_qty'] !== null)
                ? floatval($it['target_qty']) - $curQty
                : floatval($it['quantity']);
            $price = floatval($it['price']);
            if (abs($diff) < 0.000001) {
                $updItem->execute([0, $price, 0, 0, $it['id']]);
                continue;
            }
            update_inventory($it['product_id'], $order['warehouse_id'], $diff, 'loss', $order['bill_no'], 'loss', get_user_id(), $it['reason'] ?? '');
            if ($diff > 0) {
                // 加库存：按填写单价重算加权成本（顺序同采购入库：先改数量再改成本）
                if ($price > 0) update_avg_cost($it['product_id'], $order['warehouse_id'], $diff, $price);
                $added++;
            } else {
                // 减库存：移动加权成本不变，金额按填写单价记损失
                $reduced++;
            }
            $updItem->execute([$diff, $price, abs($diff) * $price, $diff, $it['id']]);
            $changed++;
        }
        add_log(get_user_id(), 'confirm', 'loss_order',
            "确认库存调整: {$order['bill_no']}（加 {$added} 行 / 减 {$reduced} 行）");
        $pdo->commit();
        return [
            'ok' => true,
            'msg' => "已确认，{$changed} 个商品库存已调整",
            'added' => $added, 'reduced' => $reduced, 'changed' => $changed,
        ];
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log('confirm_loss_order error: ' . $e->getMessage());
        return ['ok' => false, 'msg' => '确认失败：' . $e->getMessage()];
    }
}

/**
 * 撤回库存调整单（确认 → 草稿，库存与成本一并还原）
 *
 * 盘盈行（加库存）的处理：确认时成本是按 diff@price 加权进去的，
 * 撤回时按公式反推摘出来：old_cost = (现库存×现成本 − 盘盈量×盘盈单价) ÷ (现库存 − 盘盈量)。
 * 若盘盈加的库存后来已出完（现库存 − 盘盈量 <= 0），成本保持不动，交给下次入库重新确定。
 * 注意反推必须在减库存之前做，否则现库存里已经不含盘盈量，公式就错了。
 *
 * @return array ['ok'=>bool, 'msg'=>string]
 */
function withdraw_loss_order($pdo, $id) {
    $id = intval($id);
    $st = $pdo->prepare("SELECT * FROM loss_orders WHERE id=?");
    $st->execute([$id]);
    $order = $st->fetch();
    if (!$order) return ['ok' => false, 'msg' => '单据不存在'];
    if ($order['status'] !== 'confirmed') return ['ok' => false, 'msg' => '只有已确认的单据可撤回'];

    $st = $pdo->prepare("SELECT * FROM loss_items WHERE loss_id=?");
    $st->execute([$id]);
    $items = $st->fetchAll();

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE loss_orders SET status='draft' WHERE id=?")->execute([$id]);
        $costStmt = $pdo->prepare("SELECT quantity, COALESCE(avg_cost,0) as avg_cost FROM inventory WHERE product_id=? AND warehouse_id=?");
        $costUpd  = $pdo->prepare("UPDATE inventory SET avg_cost=? WHERE product_id=? AND warehouse_id=?");
        foreach ($items as $it) {
            $actual = $it['actual_diff'] !== null ? floatval($it['actual_diff']) : floatval($it['quantity']);
            if (abs($actual) < 0.000001) continue;

            // 盘盈行撤回：反推还原加权成本（确认时是按 diff@price 加权进去的，现在把它摘出来）
            // 公式：old_cost = (现库存×现成本 − 盘盈量×盘盈单价) ÷ (现库存 − 盘盈量)
            // 必须在减库存之前算，因为要用的就是含盘盈的现库存
            if ($actual > 0.000001) {
                $price = floatval($it['price']);
                $costStmt->execute([$it['product_id'], $order['warehouse_id']]);
                $inv = $costStmt->fetch();
                $curQty  = floatval($inv['quantity'] ?? 0);
                $curCost = floatval($inv['avg_cost'] ?? 0);
                $baseQty = $curQty - $actual; // 本次盘盈之前的库存
                if ($baseQty > 0.000001 && $curCost > 0 && $price >= 0) {
                    $oldCost = ($curQty * $curCost - $actual * $price) / $baseQty;
                    $costUpd->execute([max(0, $oldCost), $it['product_id'], $order['warehouse_id']]);
                }
                // baseQty<=0 说明盘盈加的库存后来已出完，成本交给下次入库重新确定，不动它
            }

            update_inventory($it['product_id'], $order['warehouse_id'], -$actual, 'loss', $order['bill_no'], 'loss', get_user_id(), '撤回库存调整');
        }
        add_log(get_user_id(), 'withdraw', 'loss_order', "撤回库存调整: {$order['bill_no']}");
        $pdo->commit();
        return ['ok' => true, 'msg' => '已撤回，库存与成本已恢复'];
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log('withdraw_loss_order error: ' . $e->getMessage());
        return ['ok' => false, 'msg' => '撤回失败：' . $e->getMessage()];
    }
}

/**
 * 确认盘点单——check.php 与 check_edit.php 共用（原来两处各写一份，改一处漏一处）
 *
 * 核心规则：**实盘数留空 = 未盘点，不参与差异计算**。
 * 以前建单就把所有商品的行生成好、实盘数默认 0，只盘几个商品时其余行会被当成
 * 「实盘 0」把库存清零。现在没盘的行直接跳过，从根子上杜绝误清。
 *
 * @return array ['ok'=>bool, 'msg'=>string, 'counted'=>int, 'skipped'=>int, 'changed'=>int]
 */
function confirm_check_order($pdo, $checkId) {
    $checkId = intval($checkId);
    $st = $pdo->prepare("SELECT * FROM check_orders WHERE id=?");
    $st->execute([$checkId]);
    $order = $st->fetch();
    if (!$order) return ['ok' => false, 'msg' => '盘点单不存在'];
    if ($order['status'] === 'confirmed') return ['ok' => false, 'msg' => '盘点单已确认，不能重复确认（差异会被重复叠加）'];
    if ($order['status'] === 'cancelled') return ['ok' => false, 'msg' => '盘点单已作废，不能确认'];

    $st = $pdo->prepare("SELECT * FROM check_items WHERE check_id=?");
    $st->execute([$checkId]);
    $items = $st->fetchAll();
    if (!$items) return ['ok' => false, 'msg' => '盘点单没有明细'];

    foreach ($items as $item) {
        if ($item['actual_qty'] !== null && floatval($item['actual_qty']) < 0) {
            return ['ok' => false, 'msg' => '实盘数量不能为负数，请检查后再确认'];
        }
    }

    $pdo->beginTransaction();
    try {
        $bookStmt = $pdo->prepare("SELECT COALESCE(quantity,0) FROM inventory WHERE product_id=? AND warehouse_id=?");
        $updItem  = $pdo->prepare("UPDATE check_items SET book_qty=?, diff_qty=? WHERE id=?");
        $counted = 0; $skipped = 0; $changed = 0;
        foreach ($items as $item) {
            // 确认时按当前实际库存重算账面数，避免建单到确认之间的出入库被旧差异覆盖
            $bookStmt->execute([$item['product_id'], $order['warehouse_id']]);
            $bookQty = floatval($bookStmt->fetchColumn());

            if ($item['actual_qty'] === null) {
                // 未盘：只把账面数刷新成最新，差异记 0，绝不动库存
                $updItem->execute([$bookQty, 0, $item['id']]);
                $skipped++;
                continue;
            }

            $actualQty = floatval($item['actual_qty']);
            $diffQty = $actualQty - $bookQty;
            $updItem->execute([$bookQty, $diffQty, $item['id']]);
            if (abs($diffQty) > 0.000001) {
                update_inventory($item['product_id'], $order['warehouse_id'], $diffQty, 'check', $order['bill_no'], 'check', get_user_id(), '盘点调整');
                $changed++;
            }
            $counted++;
        }
        $pdo->prepare("UPDATE check_orders SET status='confirmed' WHERE id=?")->execute([$checkId]);
        add_log(get_user_id(), 'confirm', 'check_order',
            "确认盘点: {$order['bill_no']}（已盘 {$counted} 项，未盘跳过 {$skipped} 项）");
        $pdo->commit();
        return [
            'ok' => true,
            'msg' => "已确认：{$counted} 项已盘点（{$changed} 项有差异已调整库存）"
                   . ($skipped ? "，{$skipped} 项未盘点已跳过" : ''),
            'counted' => $counted, 'skipped' => $skipped, 'changed' => $changed,
        ];
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log('confirm_check_order error: ' . $e->getMessage());
        return ['ok' => false, 'msg' => '确认失败：' . $e->getMessage()];
    }
}

/**
 * 库存变动唯一入口：所有单据都必须通过本函数加减库存
 * - 参数校验：商品/仓库/数量非法时记录日志并返回 false（不静默写入脏数据）
 * - 负库存校验：系统开关 allow_negative_stock 关闭时，扣减后库存为负直接抛异常（调用方在事务中会回滚）
 *
 * @return bool
 * @throws Exception 库存不足或库存记录缺失
 */
function update_inventory($productId, $warehouseId, $quantity, $type, $billNo, $billType, $userId, $remark = '') {
    $pdo = getDB();
    $productId = intval($productId);
    $warehouseId = intval($warehouseId);
    $quantity = floatval($quantity);

    if ($productId <= 0 || $warehouseId <= 0 || abs($quantity) < 0.000001) {
        $msg = "update_inventory 参数非法: product=$productId warehouse=$warehouseId qty=$quantity type=$type bill=$billNo";
        error_log($msg);
        throw new Exception($msg); // 静默返回 false 会让单据确认成功但库存没动
    }

    // 扣减前先锁定当前库存并校验，避免并发下扣成负数
    $st = $pdo->prepare("SELECT COALESCE(quantity,0) FROM inventory WHERE product_id=? AND warehouse_id=? FOR UPDATE");
    $st->execute([$productId, $warehouseId]);
    $current = floatval($st->fetchColumn());

    if ($quantity < 0 && $current + $quantity < -0.000001 && get_setting('allow_negative_stock', '0') !== '1') {
        $pname = $pdo->prepare("SELECT name FROM products WHERE id=?");
        $pname->execute([$productId]);
        $pname = $pname->fetchColumn() ?: ('#' . $productId);
        $wname = $pdo->prepare("SELECT name FROM warehouses WHERE id=?");
        $wname->execute([$warehouseId]);
        $wname = $wname->fetchColumn() ?: ('#' . $warehouseId);
        throw new Exception("库存不足：{$pname}（{$wname}）当前库存 {$current}，本次需扣减 " . abs($quantity) . "。如业务允许负库存，请到系统设置开启。");
    }

    // 更新库存表
    $now = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare("INSERT INTO inventory (product_id, warehouse_id, quantity, created_at) 
        VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE quantity = quantity + ?, updated_at = ?");
    $stmt->execute([$productId, $warehouseId, $quantity, $now, $quantity, $now]);

    // 记录变动
    $stmt = $pdo->prepare("INSERT INTO inventory_logs (product_id, warehouse_id, change_quantity, current_quantity, type, bill_no, bill_type, user_id, remark, created_at) 
        SELECT ?, ?, ?, quantity, ?, ?, ?, ?, ?, ? FROM inventory WHERE product_id = ? AND warehouse_id = ?");
    $stmt->execute([$productId, $warehouseId, $quantity, $type, $billNo, $billType, $userId, $remark, $now, $productId, $warehouseId]);

    return true;
}

/**
 * 导出行数保护：超过上限直接拒绝，避免静默截断让用户以为导出完整。
 */
function assert_export_limit($count, $label = '数据') {
    $count = intval($count);
    if ($count <= EXPORT_MAX_ROWS) return;
    http_response_code(413);
    die($label . '共 ' . $count . ' 条，超过单次导出上限 ' . EXPORT_MAX_ROWS
        . ' 条。请缩小筛选条件后分批导出，避免拖慢系统。');
}

/**
 * 导出CSV
 */
function export_csv($headers, $data, $filename = 'export.csv') {
    // 丢弃页面已渲染的 HTML，保证下载的是纯 CSV
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
    header('Pragma: no-cache');

    // BOM for Excel UTF-8
    echo "\xEF\xBB\xBF";

    $output = fopen('php://output', 'w');
    fputcsv($output, $headers);
    foreach ($data as $row) {
        fputcsv($output, $row);
    }
    fclose($output);
    exit;
}

/**
 * 获取文件 MIME 类型（兼容未安装 fileinfo 扩展的环境）
 * 优先级：mime_content_type() → finfo_open() → 扩展名/文件头兜底
 * 无法判定统一返回 application/octet-stream，调用方按此值放宽校验即可
 */
function detect_mime_type($path) {
    if (!is_file($path)) { return 'application/octet-stream'; }

    if (function_exists('mime_content_type')) {
        $mime = @mime_content_type($path);
        if ($mime) { return $mime; }
    }
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = @finfo_file($finfo, $path);
            @finfo_close($finfo);
            if ($mime) { return $mime; }
        }
    }

    // 兜底1：按扩展名
    $extMap = [
        'sql' => 'text/plain', 'txt' => 'text/plain', 'csv' => 'text/plain',
        'json' => 'application/json', 'xml' => 'text/xml',
        'xlsx' => 'application/zip', 'docx' => 'application/zip', 'pptx' => 'application/zip',
        'zip' => 'application/zip',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp',
        'pdf' => 'application/pdf',
    ];
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (isset($extMap[$ext])) { return $extMap[$ext]; }

    // 兜底2：按文件头
    $head = @file_get_contents($path, false, null, 0, 8);
    if ($head !== false && substr($head, 0, 2) === 'PK') { return 'application/zip'; }

    return 'application/octet-stream';
}

/**
 * 判断 SQL 恢复时可忽略的错误（表/字段已存在、主键/唯一键冲突、字段不匹配等）
 * 老库恢复到新版结构上时这类错误属正常，跳过即可，不应中断整个恢复
 */
function is_ignorable_sql_error($e) {
    $msg = strtolower($e->getMessage());
    $needles = [
        'already exists',      // 表/索引已存在 1050/1061
        'duplicate entry',     // 主键/唯一键冲突 1062
        'duplicate key',
        'unknown column',      // 老库字段在新结构中不存在
        'unknown table',
        'check that column',
        'data truncated',      // 1265：老库值超出新结构 ENUM/长度，非严格模式下只是警告
    ];
    foreach ($needles as $n) {
        if (strpos($msg, $n) !== false) return true;
    }
    // PDOException::getCode() 返回 SQLSTATE，完整性约束类冲突一律按可跳过处理
    $sqlState = (string)($e instanceof PDOException ? $e->getCode() : '');
    if (in_array($sqlState, ['23000', '42000', '42S01', '42S21'], true)) return true;
    // errorInfo[1] 为 MySQL 错误码
    $errno = 0;
    if ($e instanceof PDOException && isset($e->errorInfo[1])) {
        $errno = intval($e->errorInfo[1]);
    }
    return in_array($errno, [1050, 1060, 1061, 1062, 1054, 1146], true);
}

/**
 * 清空当前数据库所有数据表（恢复前"先清库"选项使用）
 * @return int 删除的表数量
 */
function drop_all_tables($pdo) {
    $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
    $st = $pdo->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE='BASE TABLE'");
    $st->execute([$db]);
    $tables = $st->fetchAll(PDO::FETCH_COLUMN);
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $count = 0;
    foreach ($tables as $t) {
        try {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $t) . '`');
            $count++;
        } catch (Exception $e) {}
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    return $count;
}

/**
 * 执行 SQL 转储文件内容（备份恢复用）
 * @param PDO    $pdo
 * @param string $sql      整个 .sql 内容
 * @param string $conflict skip=已存在则跳过(INSERT IGNORE) / overwrite=覆盖(REPLACE INTO) / strict=原样执行
 * @return array ['executed'=>执行成功条数, 'skipped'=>跳过条数]
 */
function apply_sql_dump($pdo, $sql, $conflict = 'skip') {
    // 导入期间临时关闭严格模式：老库里超出 ENUM/长度的数据只会产生警告(1265)并被截断，
    // 严格模式下会直接抛 PDOException 中断整个恢复（如 print_templates.type、operation_logs.action）
    $oldSqlMode = null;
    try {
        $oldSqlMode = $pdo->query("SELECT @@SESSION.sql_mode")->fetchColumn();
        $pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
    } catch (Exception $e) {}

    $result = apply_sql_dump_inner($pdo, $sql, $conflict);

    if ($oldSqlMode !== null) {
        try { $pdo->exec("SET SESSION sql_mode = " . $pdo->quote($oldSqlMode)); } catch (Exception $e) {}
    }
    return $result;
}

/**
 * apply_sql_dump 的实际执行体，见 apply_sql_dump()
 */
function apply_sql_dump_inner($pdo, $sql, $conflict = 'skip') {
    $sql = str_replace(["\r\n", "\r"], "\n", $sql);
    // 行尾分号后可能带空格/制表符，统一规整，保证能正确切分
    $sql = preg_replace('/;[ \t]*\n/', ";\n", $sql);
    $queries = explode(";\n", $sql);
    $executed = 0;
    $skipped  = 0;

    foreach ($queries as $q) {
        $q = trim($q);
        if ($q === '') continue;

        // 去掉开头/内部的注释行，避免把整段注释当成语句执行
        if (preg_match('/^(--|#|\/\*)/', $q)) {
            $lines = array_filter(array_map('trim', explode("\n", $q)), function ($l) {
                return $l !== '' && !preg_match('/^(--|#|\/\*)/', $l);
            });
            if (empty($lines)) continue;
            $q = implode("\n", $lines);
        }

        // INSERT [LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE] INTO 统一改写
        if ($conflict === 'skip') {
            $q = preg_replace('/^INSERT\s+(LOW_PRIORITY\s+|DELAYED\s+|HIGH_PRIORITY\s+|IGNORE\s+)?INTO\s/i',
                              'INSERT IGNORE INTO ', $q);
        } elseif ($conflict === 'overwrite') {
            $q = preg_replace('/^INSERT\s+(LOW_PRIORITY\s+|DELAYED\s+|HIGH_PRIORITY\s+|IGNORE\s+)?INTO\s/i',
                              'REPLACE INTO ', $q);
        }

        try {
            $pdo->exec($q);
            $executed++;
        } catch (Exception $e) {
            if (is_ignorable_sql_error($e)) { $skipped++; continue; }
            throw $e;
        }
    }

    return ['executed' => $executed, 'skipped' => $skipped];
}

/**
 * 上传文件
 * $index：multiple 多文件上传时取 $_FILES[$fieldName] 数组的第几个（2026-11-14）。
 * 单文件 input（无 multiple）时 $_FILES[...] 各键是标量，$index 被忽略，行为与旧版完全一致
 */
function upload_file($fieldName, $allowedTypes = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx'], $maxSize = null, $index = 0) {
    if (!isset($_FILES[$fieldName])) {
        return ['success' => false, 'message' => '文件上传失败'];
    }

    // multiple 上传时 name/error/tmp_name/size 各键都是数组；单文件时是标量
    $isMulti = is_array($_FILES[$fieldName]['name']);
    $i = $isMulti ? intval($index) : 0;
    // 超全局 $_FILES 在闭包内自动可见，无需 use（PHP 禁止 use auto-global）
    $get = function ($key) use ($fieldName, $isMulti, $i) {
        return $isMulti ? ($_FILES[$fieldName][$key][$i] ?? null) : ($_FILES[$fieldName][$key] ?? null);
    };

    if ($get('error') !== UPLOAD_ERR_OK) {
        return ['success' => false, 'message' => '文件上传失败'];
    }

    $file = [
        'name'     => (string)$get('name'),
        'tmp_name' => (string)$get('tmp_name'),
        'size'     => intval($get('size')),
    ];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    if (!in_array($ext, $allowedTypes)) {
        return ['success' => false, 'message' => '不支持的文件类型'];
    }

    // 验证文件 MIME 类型（兼容无 fileinfo 扩展的服务器）
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        // Office 老格式（doc/xls/ppt）是 OLE 复合文档，finfo 常返回
        // application/x-ole-storage 或 application/CDFV2；
        // Office 新格式（docx/xlsx/pptx）本质是 zip 包，常返回 application/zip。
        // 这些变体必须一并允许，否则会误杀正常文件。
        $oleMimes = ['application/x-ole-storage', 'application/CDFV2', 'application/cdfv2', 'application/octet-stream'];
        $zipMimes = ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'];

        $mimeMap = [
            'jpg'  => ['image/jpeg', 'image/pjpeg'],
            'jpeg' => ['image/jpeg', 'image/pjpeg'],
            'png'  => ['image/png', 'image/x-png'],
            'gif'  => ['image/gif'],
            'webp' => ['image/webp'],
            'bmp'  => ['image/bmp', 'image/x-ms-bmp', 'image/x-bmp'],
            'pdf'  => ['application/pdf', 'application/x-pdf'],
            'doc'  => array_merge(['application/msword'], $oleMimes),
            'docx' => array_merge(['application/vnd.openxmlformats-officedocument.wordprocessingml.document'], $zipMimes),
            'xls'  => array_merge(['application/vnd.ms-excel'], $oleMimes),
            'xlsx' => array_merge(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], $zipMimes),
            'ppt'  => array_merge(['application/vnd.ms-powerpoint'], $oleMimes),
            'pptx' => array_merge(['application/vnd.openxmlformats-officedocument.presentationml.presentation'], $zipMimes),
            'zip'  => ['application/zip', 'application/x-zip-compressed', 'application/x-compressed', 'application/octet-stream'],
            'rar'  => ['application/x-rar-compressed', 'application/vnd.rar', 'application/x-rar', 'application/octet-stream'],
        ];

        $allowedMimes = $mimeMap[$ext] ?? [];
        if (!empty($allowedMimes) && !in_array($mimeType, $allowedMimes)) {
            return ['success' => false, 'message' => '文件类型与扩展名不匹配（检测到：' . $mimeType . '）'];
        }
    }

    $maxSize = ($maxSize === null) ? 10 * 1024 * 1024 : intval($maxSize); // 默认 10MB
    if ($file['size'] > $maxSize) {
        return ['success' => false, 'message' => '文件大小超过限制（最大 ' . round($maxSize / 1024 / 1024) . 'MB）'];
    }

    // 使用纯随机文件名，不暴露时间信息
    $newName = bin2hex(random_bytes(16)) . '.' . $ext;
    $dest = UPLOAD_DIR . $newName;

    if (move_uploaded_file($file['tmp_name'], $dest)) {
        return [
            'success' => true,
            'filename' => $newName,
            'original_name' => $file['name'],
            'path' => 'uploads/' . $newName
        ];
    }
    return ['success' => false, 'message' => '文件保存失败（上传目录不可写？）'];
}

/**
 * 合同附件列表读取（2026-11-14）：attachment 列存 JSON 数组 [{path,name,time},...]，
 * 兼容老格式（单个路径字符串）——老合同读取时自动包装成单项数组，历史附件照常显示
 */
function contract_attachments($raw) {
    $raw = trim((string)$raw);
    if ($raw === '') return [];
    if ($raw[0] === '[') {
        $arr = json_decode($raw, true);
        return is_array($arr) ? $arr : [];
    }
    return [['path' => $raw, 'name' => '', 'time' => '']];
}

/**
 * 单据导出 PDF 的默认文件名（2026-11-14）：浏览器「另存 PDF」的文件名 = 新窗口 document.title。
 * 合同、报价单共用同一套规则（docType 传「合同」/「报价」区分文档类型词）：
 *   个人客户：{客户名称}{客户名称首字}总，如 丁毅 → 丁毅丁总合同-编号
 *   企业客户：{公司全名}{客户名称}，如 哈尔滨XX科技有限公司+丁毅 → 哈尔滨XX科技有限公司丁毅合同-编号
 *     （company 与 name 相同/互含时只取一次；企业客户没填公司名时退回个人格式——
 *      customers.type 默认值是 company，很多个人客户被默认标成企业，直接按企业取 company 会得到空）
 *   全空回落「{docType} - {billNo}」
 *
 * @param string $docType         文档类型词（合同/报价）
 * @param string $customerName    客户名称（customers.name）
 * @param string $customerType    客户类型（customers.type，'company'/'individual'）
 * @param string $customerCompany 公司全名（customers.company）
 * @param string $billNo          单据编号
 * @return string
 */
function doc_pdf_filename($docType, $customerName, $customerType, $customerCompany, $billNo) {
    $custName = trim((string)$customerName);
    $custCo   = trim((string)$customerCompany);
    $nameBase = '';
    if ($custName === '' && $custCo === '') {
        return "{$docType} - " . $billNo;   // 客户资料全空：回落旧命名
    }
    if (($customerType ?? '') === 'company' && $custCo !== '') {
        if ($custName === '' || $custCo === $custName || mb_strpos($custCo, $custName) !== false || mb_strpos($custName, $custCo) !== false) {
            $nameBase = $custCo;            // 名字重叠：公司全名出现一次就够
        } else {
            $nameBase = $custCo . $custName; // 公司全名 + 客户名称
        }
    } else {
        $nameBase = $custName . mb_substr($custName, 0, 1) . '总';  // 个人格式（含企业但没填公司名的兜底）
    }
    return $nameBase . $docType . '-' . $billNo;
}

/**
 * 智能生成打印模板的商品明细行HTML
 * 根据模板<thead>中的列名自动匹配item数据字段，生成对应的<tr>行
 * 支持的列名：序号, SKU, 商品名称, 规格, 单位, 数量, 单价, 金额, 备注
 */
function build_items_html($items, $templateHtml = null) {
    if (empty($items)) return '<tr><td colspan="10">暂无明细数据</td></tr>';

    // 列名 → item数组字段 映射
    $fieldMap = [
        '序号'   => '__index__',
        'SKU'    => 'sku',
        '商品名称' => 'product_name',
        '规格'   => 'spec',
        '单位'   => 'unit_name',
        '数量'   => 'quantity',
        '单价'   => 'price',
        '金额'   => 'amount',
        '备注'   => '__remark__',
    ];

    // 如果提供了模板HTML，从中提取<thead>列名
    $columnNames = null;
    if ($templateHtml && preg_match('/<thead>(.*?)<\/thead>/s', $templateHtml, $m)) {
        preg_match_all('/<th>(.*?)<\/th>/', $m[1], $thMatches);
        $columnNames = array_map('trim', $thMatches[1]);
    }

    // 如果无法从模板提取列名，使用默认7列（序号,商品名称,规格,单位,数量,单价,金额,备注）
    if (empty($columnNames)) {
        $columnNames = ['序号', '商品名称', '规格', '单位', '数量', '单价', '金额', '备注'];
    }

    $rows = '';
    $idx = 1;
    foreach ($items as $item) {
        $row = '<tr>';
        foreach ($columnNames as $colName) {
            $field = $fieldMap[$colName] ?? null;
            if ($field === '__index__') {
                $row .= '<td>' . $idx . '</td>';
            } elseif ($field === '__remark__') {
                $row .= '<td>' . htmlspecialchars($item['remark'] ?? '') . '</td>';
            } elseif ($field && isset($item[$field])) {
                $val = $item[$field];
                if (in_array($field, ['price', 'amount'])) {
                    $val = '¥' . format_money($val);
                }
                $row .= '<td>' . htmlspecialchars((string)($val ?: '')) . '</td>';
            } else {
                $row .= '<td></td>';
            }
        }
        $row .= '</tr>';
        $rows .= $row;
        $idx++;
    }
    return $rows;
}

/**
 * 生成售后追踪二维码
 * 使用 Google Chart API 生成并缓存到本地
 */
function generate_tracking_qrcode($trackingNo) {
    $url = (SITE_URL ?: '') . '/track.php?code=' . urlencode($trackingNo);
    $filename = 'qrcode_' . $trackingNo . '.png';
    $savePath = __DIR__ . '/../uploads/qrcodes/' . $filename;

    // 如果已存在则直接返回
    if (file_exists($savePath)) {
        return 'uploads/qrcodes/' . $filename;
    }

    // 确保目录存在
    $dir = dirname($savePath);
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    $context = stream_context_create([
        'http' => [
            'timeout' => 15,
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
        ],
    ]);

    // 优先使用 api.qrserver.com（更稳定）
    $apis = [
        'https://api.qrserver.com/v1/create-qr-code/?size=300x300&data=' . urlencode($url),
        'https://quickchart.io/qr?text=' . urlencode($url) . '&size=300',
    ];

    foreach ($apis as $apiUrl) {
        $imageData = @file_get_contents($apiUrl, false, $context);
        if ($imageData && strlen($imageData) > 100 && file_put_contents($savePath, $imageData)) {
            return 'uploads/qrcodes/' . $filename;
        }
    }

    return false;
}

/**
 * 获取菜单
 */
function get_menu() {
    $menus = [
        // 1. 首页看板
        ['name' => '首页看板', 'url' => 'dashboard.php', 'icon' => 'gauge', 'perm' => 'dashboard'],
        // 2. 主数据（含数据导入）
        ['name' => '主数据', 'icon' => 'database', 'perm' => 'master_data', 'children' => [
            ['name' => '商品管理', 'url' => 'modules/product/list.php', 'icon' => 'box', 'perm' => 'product_view'],
            ['name' => '商品分类', 'url' => 'modules/product/category.php', 'icon' => 'tags', 'perm' => 'product_category'],
            ['name' => '商品单位', 'url' => 'modules/product/unit.php', 'icon' => 'weight-scale', 'perm' => 'product_category'],
            ['name' => '仓库管理', 'url' => 'modules/product/warehouse.php', 'icon' => 'warehouse', 'perm' => 'warehouse_view'],
            ['name' => '客户管理', 'url' => 'modules/product/customer.php', 'icon' => 'users', 'perm' => 'customer_view'],
            ['name' => '供应商管理', 'url' => 'modules/product/supplier.php', 'icon' => 'truck', 'perm' => 'supplier_view'],
            ['name' => '数据导入', 'url' => 'modules/product/import.php', 'icon' => 'file-import', 'perm' => 'master_data'],
        ]],
        // 3. 采购管理
        ['name' => '采购管理', 'icon' => 'cart-shopping', 'perm' => 'purchase', 'children' => [
            ['name' => '采购订单', 'url' => 'modules/purchase/order.php', 'icon' => 'file-lines', 'perm' => 'purchase_order'],
            ['name' => '采购入库', 'url' => 'modules/purchase/instock.php', 'icon' => 'right-to-bracket', 'perm' => 'purchase_instock'],
            ['name' => '采购退货', 'url' => 'modules/purchase/return.php', 'icon' => 'right-from-bracket', 'perm' => 'purchase_return'],
            ['name' => '采购对账', 'url' => 'modules/purchase/reconciliation.php', 'icon' => 'square-check', 'perm' => 'purchase_reconcile'],
        ]],
        // 4. 销售管理
        ['name' => '销售管理', 'icon' => 'bag-shopping', 'perm' => 'sales', 'children' => [
            ['name' => '销售报价', 'url' => 'modules/sales/quote.php', 'icon' => 'file-invoice-dollar', 'perm' => 'sales_quote'],
            ['name' => '销售合同', 'url' => 'modules/sales/contract.php', 'icon' => 'file-signature', 'perm' => 'sales_contract'],
            ['name' => '销售订单', 'url' => 'modules/sales/order.php', 'icon' => 'file-lines', 'perm' => 'sales_order'],
            ['name' => '销售出库', 'url' => 'modules/sales/outstock.php', 'icon' => 'right-from-bracket', 'perm' => 'sales_outstock'],
            ['name' => '销售退货', 'url' => 'modules/sales/return.php', 'icon' => 'right-to-bracket', 'perm' => 'sales_return'],
            ['name' => '客户对账', 'url' => 'modules/sales/reconciliation.php', 'icon' => 'square-check', 'perm' => 'sales_reconcile'],
            ['name' => '打印模板', 'url' => 'modules/sales/print_tpl.php', 'icon' => 'print', 'perm' => 'print_template'],
        ]],
        // 5. 客户管理CRM（紧接销售管理之后）
        ['name' => '客户管理CRM', 'icon' => 'id-card', 'perm' => 'crm_customer_view', 'children' => [
            ['name' => '客户资料', 'url' => 'modules/crm/customers.php', 'icon' => 'users', 'perm' => 'crm_customer_view'],
            ['name' => '客户公海', 'url' => 'modules/crm/pool.php', 'icon' => 'water', 'perm' => 'crm_pool_claim'],
            ['name' => '跟进记录', 'url' => 'modules/crm/followups.php', 'icon' => 'comments', 'perm' => 'crm_followup_view'],
            ['name' => '客户报表', 'url' => 'modules/crm/report.php', 'icon' => 'chart-simple', 'perm' => 'crm_report'],
            ['name' => '客户来源', 'url' => 'modules/crm/sources.php', 'icon' => 'filter', 'perm' => 'crm_source_manage'],
            ['name' => '公海设置', 'url' => 'modules/crm/settings.php', 'icon' => 'gear', 'perm' => 'crm_setting'],
        ]],
        // 6. 库存管理
        ['name' => '库存管理', 'icon' => 'boxes-stacked', 'perm' => 'inventory', 'children' => [
            ['name' => '实时库存', 'url' => 'modules/inventory/stock.php', 'icon' => 'eye', 'perm' => 'inventory_view'],
            ['name' => '库存变动', 'url' => 'modules/inventory/logs.php', 'icon' => 'clock-rotate-left', 'perm' => 'inventory_log'],
            ['name' => '调拨管理', 'url' => 'modules/inventory/transfer.php', 'icon' => 'arrows-rotate', 'perm' => 'transfer_manage'],
            ['name' => '盘点管理', 'url' => 'modules/inventory/check.php', 'icon' => 'clipboard-list', 'perm' => 'check_manage'],
            ['name' => '库存调整', 'url' => 'modules/inventory/loss.php', 'icon' => 'triangle-exclamation', 'perm' => 'loss_manage'],
            ['name' => '库存校验', 'url' => 'modules/inventory/repair.php', 'icon' => 'stethoscope', 'perm' => 'check_manage'],
        ]],
        // 7. 售后追踪（紧接库存管理之后）
        ['name' => '售后追踪', 'icon' => 'qrcode', 'perm' => 'tracking_view', 'children' => [
            ['name' => '生成追踪码', 'url' => 'modules/after_sales/create.php', 'icon' => 'plus-circle', 'perm' => 'tracking_edit'],
            ['name' => '追踪码管理', 'url' => 'modules/after_sales/list.php', 'icon' => 'list', 'perm' => 'tracking_view'],
            ['name' => '追踪码查询', 'url' => 'modules/after_sales/query.php', 'icon' => 'search', 'perm' => 'tracking_view'],
            ['name' => '状态管理', 'url' => 'modules/after_sales/statuses.php', 'icon' => 'list-check', 'perm' => 'tracking_status'],
        ]],
        // 8. 财务管理
        ['name' => '财务管理', 'icon' => 'dollar-sign', 'perm' => 'finance', 'children' => [
            ['name' => '应收应付', 'url' => 'modules/finance/arpay.php', 'icon' => 'book-open', 'perm' => 'finance_arpay'],
            ['name' => '收款记录', 'url' => 'modules/finance/receive.php', 'icon' => 'arrow-trend-up', 'perm' => 'finance_receive'],
            ['name' => '预收款流水', 'url' => 'modules/finance/prepay.php', 'icon' => 'piggy-bank', 'perm' => 'finance_receive'],
            ['name' => '付款记录', 'url' => 'modules/finance/payment.php', 'icon' => 'arrow-trend-down', 'perm' => 'finance_payment'],
            ['name' => '账龄分析', 'url' => 'modules/finance/aging.php', 'icon' => 'clock', 'perm' => 'finance_aging'],
        ]],
        // 9. 报表分析
        ['name' => '报表分析', 'icon' => 'chart-simple', 'perm' => 'report', 'children' => [
            ['name' => '销售排行', 'url' => 'modules/report/sales_rank.php', 'icon' => 'arrow-trend-up', 'perm' => 'report_sales'],
            ['name' => '采购统计', 'url' => 'modules/report/purchase_stats.php', 'icon' => 'chart-bar', 'perm' => 'report_purchase'],
            ['name' => '库存报表', 'url' => 'modules/report/inventory_report.php', 'icon' => 'chart-pie', 'perm' => 'report_inventory'],
            ['name' => '业绩报表', 'url' => 'modules/report/performance.php', 'icon' => 'user-check', 'perm' => 'report_performance'],
            ['name' => '出入库汇总', 'url' => 'modules/report/io_summary.php', 'icon' => 'chart-line', 'perm' => 'report_io'],
        ]],
        // 10. 系统管理
        ['name' => '系统管理', 'icon' => 'gear', 'perm' => 'system', 'children' => [
            ['name' => '用户管理', 'url' => 'modules/system/users.php', 'icon' => 'users', 'perm' => 'system_users'],
            ['name' => '角色权限', 'url' => 'modules/system/roles.php', 'icon' => 'shield-halved', 'perm' => 'system_roles'],
            ['name' => '操作日志', 'url' => 'modules/system/logs.php', 'icon' => 'file-lines', 'perm' => 'system_logs'],
            ['name' => '系统设置', 'url' => 'modules/system/settings.php', 'icon' => 'sliders', 'perm' => 'system_settings'],
            // 费用项目（运费/安装费/调试费…）：单据费用明细下拉的来源，仅管理员可维护
            ['name' => '费用项目', 'url' => 'modules/system/fee_item.php', 'icon' => 'receipt', 'perm' => 'system_settings'],
            ['name' => '授权管理', 'url' => 'modules/system/license.php', 'icon' => 'key', 'perm' => 'system_settings'],
            // 独立用 system_init：否则有 system 权限但非管理员的人看得到入口、点进去才报无权限
            ['name' => '系统初始化', 'url' => 'modules/system/init.php', 'icon' => 'rotate-left', 'perm' => 'system_init'],
            // 回收站仅管理员可见/可操作，perm='admin' 是菜单哨兵，不新增权限码
            ['name' => '回收站', 'url' => 'modules/system/recycle_bin.php', 'icon' => 'trash', 'perm' => 'admin'],
            ['name' => '数据库备份', 'url' => 'modules/system/backup.php', 'icon' => 'database', 'perm' => 'system'],
        ]],
    ];
    return $menus;
}

/**
 * 从菜单数据构建页面路径→名称映射表（带缓存）
 * 自动覆盖 get_menu() 中的所有页面，无需手动维护
 */
function get_page_name_map() {
    static $cache = null;
    if ($cache !== null) return $cache;

    $map = [];
    $menus = get_menu();
    foreach ($menus as $menu) {
        if (isset($menu['children'])) {
            foreach ($menu['children'] as $child) {
                if (!empty($child['url'])) {
                    $map[$child['url']] = $child['name'];
                }
            }
        } elseif (!empty($menu['url'])) {
            $map[$menu['url']] = $menu['name'];
        }
    }

    // 补充：不在菜单中的附属页面（详情、编辑等）。
    // 名称取自各页面自身的 <h1 class="page-title">，保持一致。
    // 注：原 'modules/product/form.php' 映射已移除 —— 该文件并不存在，
    //     商品编辑走 AJAX 弹窗 product/detail.php（返回 JSON，不渲染面包屑）。
    $secondary = [
        'modules/purchase/instock_view.php'  => '采购入库详情',
        'modules/purchase/order_form.php'    => '采购订单编辑',
        'modules/purchase/order_view.php'    => '采购订单详情',
        'modules/purchase/return_view.php'   => '采购退货单详情',
        'modules/sales/outstock_view.php'    => '销售出库详情',
        'modules/sales/order_form.php'       => '销售订单编辑',
        'modules/sales/order_view.php'       => '销售订单详情',
        'modules/sales/quote_form.php'       => '销售报价编辑',
        'modules/sales/quote_view.php'       => '销售报价详情',
        // 销售合同：列表页在菜单中（会被菜单映射覆盖，值一致），
        // 表单/详情/付款方式不在菜单里，必须在此补，否则面包屑会退回显示文件名
        'modules/sales/contract.php'         => '销售合同',
        'modules/sales/contract_form.php'    => '销售合同编辑',
        'modules/sales/contract_view.php'    => '销售合同详情',
        'modules/sales/payment_type.php'     => '合同付款方式',
        'modules/sales/return_view.php'      => '销售退货单详情',
        'modules/inventory/check_edit.php'   => '盘点编辑',
        'modules/inventory/check_view.php'   => '盘点详情',
        'modules/inventory/loss_view.php'    => '库存调整详情',
        'modules/inventory/transfer_view.php' => '调拨单详情',
        'modules/product/customer_detail.php' => '客户详情',
        'modules/crm/customer_detail.php'    => 'CRM客户详情',
        'modules/crm/duplicates.php'        => '客户查重', // 一键查重（附属页，不在菜单里，不注册会显示文件名）
        'modules/product/supplier_detail.php' => '供应商详情',
        'modules/product/catalog_print.php'  => '产品目录打印',
        'modules/product/employee.php'       => '员工管理', // 已弃用，进入后立即跳转用户管理
    ];

    // 必须把合并结果写回 $cache：只 return 不回写的话，第二次调用起会直接命中
    // 仅含菜单项的 $cache，整个 $secondary 丢失，面包屑又会退回显示文件名
    return $cache = array_merge($secondary, $map); // $map 优先级更高
}

/**
 * 根据脚本路径获取页面名称（用于面包屑和标题）
 */
function get_page_name($scriptName) {
    $path = ltrim(str_replace('\\', '/', $scriptName), '/');
    $map  = get_page_name_map();
    return $map[$path] ?? basename($path);
}

// ============================================
// 授权许可自动加载 & 受保护功能路由检查
// 此检查在 functions.php 中执行，functions.php 被所有页面入口加载，
// 因此即使模块文件被替换/更新，授权检查依然生效。
//
// 安全设计：
// - 检查逻辑内联在本文件中，删除 license.php 不会绕过检查
// - license.php 只提供验证函数，不存在 = 视为无授权 → 拒绝访问
// - 开发时需将 src/includes/license.php（开发版）复制到 includes/ 目录
// ============================================

// 判断当前请求是否为受保护路径
$scriptPath = $_SERVER['SCRIPT_NAME'] ?? '';
$isTrackingPath = (
    strpos($scriptPath, '/after_sales/') !== false &&
    strpos($scriptPath, '/track.php') === false
);
$isCrmPath = (strpos($scriptPath, '/crm/') !== false);

if ($isTrackingPath || $isCrmPath) {
    $_license_feature_ok = false;

    $licenseFile = __DIR__ . '/license.php';
    if (file_exists($licenseFile)) {
        require_once $licenseFile;
    }

    if (function_exists('license_has_feature')) {
        if ($isTrackingPath) {
            $_license_feature_ok = license_has_feature('tracking');
        } elseif ($isCrmPath) {
            $_license_feature_ok = license_has_feature('crm');
        }
    }

    if (!$_license_feature_ok) {
        $modName = $isCrmPath ? '客户管理CRM' : '售后溯源追踪';
        $isAjax = (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest');
        http_response_code(403);
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            die(json_encode(['success'=>false,'message'=>'该功能需要购买正式授权，请在系统设置中激活'], JSON_UNESCAPED_UNICODE));
        }
        die('<div style="text-align:center;margin-top:80px;font-family:sans-serif;"><h2 style="color:#e74c3c;">⚠ 功能未授权</h2><p>'.$modName.'需要购买正式授权，请在系统设置中激活。</p><p style="margin-top:20px;color:#888;">联系客服获取注册码</p></div>');
    }
}

/**
 * 脱敏：姓名（保留首字，其余补星）
 */
function mask_name($str) {
    $str = trim((string)$str);
    if ($str === '') return '';
    $len = mb_strlen($str, 'UTF-8');
    if ($len <= 1) return $str . '*';
    return mb_substr($str, 0, 1, 'UTF-8') . str_repeat('*', $len - 1);
}

/**
 * 脱敏：电话（保留前3后4，中间补4个星）
 */
function mask_phone($str) {
    $str = trim((string)$str);
    if ($str === '') return '';
    $digits = preg_replace('/\D/', '', $str);
    if (strlen($digits) >= 7) {
        return substr($digits, 0, 3) . '****' . substr($digits, -4);
    }
    return str_repeat('*', strlen($str));
}

/**
 * 脱敏：地址（保留前6字 + ****）
 */
function mask_address($str) {
    $str = trim((string)$str);
    if ($str === '') return '';
    if (mb_strlen($str, 'UTF-8') <= 6) return '****';
    return mb_substr($str, 0, 6, 'UTF-8') . '****';
}

/**
 * 追踪码展示数据脱敏（扫码页专用）
 * 白名单精确匹配，仅脱敏客户/接货人的姓名、电话、地址；
 * 业务经理、售后人员及自定义字段不在白名单内，保持明码。
 */
function mask_tracking_public_data($row) {
    $rules = [
        'customer_name'    => 'name',
        'customer_phone'   => 'phone',
        'receiver_name'    => 'name',
        'receiver_phone'   => 'phone',
        'customer_address' => 'address',
    ];
    if (!empty($row['tracking_data']) && is_array($row['tracking_data'])) {
        foreach ($row['tracking_data'] as $k => $v) {
            if (!isset($rules[$k])) continue;
            $type = $rules[$k];
            // 结构一：create.php 保存的 {label:..., value:...} 对象
            if (is_array($v) && array_key_exists('value', $v)) {
                if (!is_string($v['value']) || $v['value'] === '') continue;
                $val = $v['value'];
                $row['tracking_data'][$k]['value'] = $type === 'name' ? mask_name($val)
                    : ($type === 'phone' ? mask_phone($val) : mask_address($val));
            }
            // 结构二：纯字符串（兼容）
            elseif (is_string($v) && $v !== '') {
                $row['tracking_data'][$k] = $type === 'name' ? mask_name($v)
                    : ($type === 'phone' ? mask_phone($v) : mask_address($v));
            }
        }
    }
    return $row;
}

/**
 * 客户成交判定 SQL 片段
 * 成交定义（满足其一即算已成交）：
 *   1) 存在非草稿、未取消的销售订单
 *   2) 存在 result='已成交' 的跟进记录
 * 注意：片段内部含 OR，用于 WHERE 时调用方需自行加括号包裹
 */
function sql_customer_is_deal($alias = 'c') {
    $oc = "status NOT IN('draft','cancelled')";
    return "EXISTS(SELECT 1 FROM sales_orders WHERE customer_id={$alias}.id AND $oc) "
         . "OR EXISTS(SELECT 1 FROM customer_followups WHERE customer_id={$alias}.id AND result='已成交')";
}

/**
 * 客户成交统计列（供列表/详情/导出复用）
 * 返回4列：成交单数、成交总额、跟进成交次数、最近成交日期
 * 最近成交日期取「订单日期」与「跟进成交日期」的较大者，无成交时为 '0000-00-00'
 */
function sql_customer_deal_stats($alias = 'c') {
    $oc = "FROM sales_orders WHERE customer_id={$alias}.id AND status NOT IN('draft','cancelled')";
    $fc = "FROM customer_followups WHERE customer_id={$alias}.id AND result='已成交'";
    return "(SELECT COUNT(*) $oc) AS deal_order_count, "
         . "(SELECT COALESCE(SUM(total_amount),0) $oc) AS deal_amount, "
         . "(SELECT COUNT(*) $fc) AS deal_follow_count, "
         . "GREATEST("
         . "IFNULL((SELECT MAX(DATE(order_date)) $oc),'0000-00-00'),"
         . "IFNULL((SELECT MAX(DATE(created_at)) $fc),'0000-00-00')"
         . ") AS last_deal_date";
}

/**
 * 判断一行客户数据是否成交（需含 deal_order_count / deal_follow_count 字段）
 */
function customer_is_deal($row) {
    return (intval($row['deal_order_count'] ?? 0) > 0 || intval($row['deal_follow_count'] ?? 0) > 0);
}

/**
 * 成交来源明细文案（徽章 hover 提示）
 * 例：销售订单 2 单 / ¥8,800.00 · 跟进已成交
 */
function customer_deal_tip($row) {
    $tips = [];
    if (intval($row['deal_order_count'] ?? 0) > 0) {
        $tips[] = '销售订单 ' . intval($row['deal_order_count']) . ' 单 / ¥' . format_money($row['deal_amount'] ?? 0);
    }
    if (intval($row['deal_follow_count'] ?? 0) > 0) {
        $tips[] = '跟进已成交';
    }
    return implode(' · ', $tips);
}

/* =====================================================================
 * CRM 客户列表：置顶 / 标红（每人各自一套，互不影响）
 * ---------------------------------------------------------------------
 * 标记存在 user_customer_flags(user_id, customer_id) 里，而不是 customers 表上：
 * 置顶属于「我个人想先看谁」，写进 customers 会让全公司共用一套顺序，
 * 业务员之间互相挤位置。这里统一提供 JOIN 片段与排序片段，列表页和导出共用一套口径。
 *
 * 排序优先级：置顶 → 标红（未置顶的）→ 原有排序（id desc / 成交额 / 最近成交）
 * 因为排序在 SQL 里完成（不是在 PHP 里排好再分页），置顶客户会稳定出现在第一页，
 * 不会因为翻页跑到第 2、3 页去。
 * ===================================================================== */

/**
 * 标记表的 JOIN 片段（按当前用户）
 * @param int $userId 已 intval，可直接拼进 SQL
 * @return string "LEFT JOIN user_customer_flags f ON ..."
 */
function customer_flag_join($userId) {
    $userId = intval($userId);
    return " LEFT JOIN user_customer_flags f ON f.customer_id = c.id AND f.user_id = {$userId}";
}

/**
 * 排序片段：置顶优先、其次标红、最后按既有的 ORDER BY 字段
 * @param string $tail 不含 ORDER BY 关键字的排序字段串，如 "c.id DESC"
 */
function customer_flag_order($tail = 'c.id DESC') {
    return 'ORDER BY IFNULL(f.is_pinned,0) DESC, f.pinned_at DESC, '
         . 'IFNULL(f.is_marked,0) DESC, ' . $tail;
}

/**
 * 某人能否标记某个客户：管理员 或 该客户归属本人（与编辑权限同一口径）
 */
function can_flag_customer($customerId, $userId = null) {
    if ($userId === null) { $userId = get_user_id(); }
    if (get_user_role() === 'admin') return true;
    $pdo = getDB();
    $st = $pdo->prepare("SELECT owner_id FROM customers WHERE id=?");
    $st->execute([intval($customerId)]);
    $owner = $st->fetchColumn();
    return $owner !== false && intval($owner) === intval($userId);
}

/**
 * 当前用户的置顶/标红数量（列表页顶部提示用）
 * @return array ['pinned'=>int, 'marked'=>int]
 */
function customer_flag_counts($userId = null) {
    if ($userId === null) { $userId = get_user_id(); }
    $pdo = getDB();
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM user_customer_flags WHERE user_id=? AND is_pinned=1");
        $st->execute([intval($userId)]);
        $pinned = intval($st->fetchColumn());
        $st = $pdo->prepare("SELECT COUNT(*) FROM user_customer_flags WHERE user_id=? AND is_marked=1");
        $st->execute([intval($userId)]);
        $marked = intval($st->fetchColumn());
    } catch (Exception $e) {
        return ['pinned' => 0, 'marked' => 0]; // 迁移未跑到（表还没建）时不要报错
    }
    return ['pinned' => $pinned, 'marked' => $marked];
}

/**
 * 同步采购订单状态（依据已确认入库数量自动流转）
 * 判定口径（按商品行数量比较）：
 *   全部行 累计入库 >= 订单量  -> received（已入库；超交同样视为已入库）
 *   任一行 0 < 累计入库 < 订单量 -> partial（部分入库）
 *   全部行 累计入库 = 0        -> confirmed（回退为已确认）
 * 只统计 status='confirmed' 的入库单（草稿/已撤销的不计数）
 * 订单为 completed/cancelled 时跳过，不覆盖人工操作
 * @return string|false 返回同步后的状态，跳过或订单不存在时返回 false
 */
function sync_purchase_order_status($orderId) {
    $pdo = getDB();
    $orderId = intval($orderId);
    if ($orderId <= 0) return false;

    $st = $pdo->prepare("SELECT status FROM purchase_orders WHERE id=?");
    $st->execute([$orderId]);
    $order = $st->fetch();
    if (!$order) return false;
    if (in_array($order['status'], ['completed', 'cancelled'], true)) return false;

    $st = $pdo->prepare("SELECT id, product_id, quantity, received_qty FROM purchase_order_items WHERE order_id=?");
    $st->execute([$orderId]);
    $orderItems = $st->fetchAll();
    if (empty($orderItems)) return false;

    $received = [];
    $st = $pdo->prepare("SELECT ii.product_id, SUM(ii.quantity) as qty
        FROM purchase_instock_items ii
        JOIN purchase_instocks i ON i.id = ii.instock_id
        WHERE i.order_id = ? AND i.status = 'confirmed'
        GROUP BY ii.product_id");
    $st->execute([$orderId]);
    foreach ($st->fetchAll() as $r) {
        $received[intval($r['product_id'])] = floatval($r['qty']);
    }

    $allFull = true;
    $anyReceived = false;
    $updItem = $pdo->prepare("UPDATE purchase_order_items SET received_qty=? WHERE id=?");
    foreach ($orderItems as $it) {
        $need = floatval($it['quantity']);
        $got  = floatval($received[intval($it['product_id'])] ?? 0);
        if ($got > 0) $anyReceived = true;
        if ($got < $need) $allFull = false;
        // 回写明细已入库数量（详情页「已入库」列依赖此字段，此前从未被维护）
        if (abs(floatval($it['received_qty']) - $got) > 0.000001) {
            $updItem->execute([$got, $it['id']]);
        }
    }

    $newStatus = !$anyReceived ? 'confirmed' : ($allFull ? 'received' : 'partial');
    if ($newStatus !== $order['status']) {
        $pdo->prepare("UPDATE purchase_orders SET status=? WHERE id=?")->execute([$newStatus, $orderId]);
    }
    return $newStatus;
}

/**
 * ============ 统一提示消息（flash）============
 * 删除/校验失败时跨重定向保留提示，避免各页面各自造一套 $error
 */
function flash_set($message, $type = 'danger') {
    if (session_status() === PHP_SESSION_NONE) { @session_start(); }
    $_SESSION['_flash'] = ['message' => $message, 'type' => $type];
}

function flash_show() {
    if (session_status() === PHP_SESSION_NONE) { @session_start(); }
    if (empty($_SESSION['_flash'])) return;
    $f = $_SESSION['_flash'];
    unset($_SESSION['_flash']);
    $type = in_array($f['type'], ['danger', 'success', 'warning', 'info'], true) ? $f['type'] : 'danger';
    echo '<div class="alert alert-' . $type . '">' . htmlspecialchars($f['message']) . '</div>';
}

/**
 * 主档（商品/客户/供应商/仓库/单位/分类）删除前的引用检查
 * 主档一律不物理删除：被任何单据引用即拒绝，引导改为「停用」
 *
 * @param int   $id     主档ID
 * @param array $checks ['显示名' => 'SELECT COUNT(*) FROM 表 WHERE 字段=?']
 * @return array ['ok'=>bool, 'msg'=>string]
 */
function check_refs($id, array $checks) {
    $pdo = getDB();
    $hits = [];
    foreach ($checks as $label => $sql) {
        try {
            $st = $pdo->prepare($sql);
            $st->execute([$id]);
            $cnt = intval($st->fetchColumn());
        } catch (Exception $e) {
            continue; // 表/字段不存在时跳过该项检查，不阻断其它检查
        }
        if ($cnt > 0) { $hits[] = $label . '(' . $cnt . ')'; }
    }
    if ($hits) {
        return ['ok' => false, 'msg' => '已被引用，不能删除：' . implode('、', $hits) . '。如不再使用，请改为「停用」。'];
    }
    return ['ok' => true, 'msg' => ''];
}

/**
 * ============ 应收账款统一口径（全系统唯一计算入口）============
 * 页面禁止另写应收 SQL，避免四处算出四个数。
 *
 *   应收余额 = 有效销售订单总额 - 已收金额 + 客户期初应收 - 已确认销售退货
 *   有效订单 = status NOT IN ('draft','cancelled')
 *   账龄按订单日期分桶；客户期初应收归入 90 天以上（最老一档）
 *
 * @param int   $customerId 0=全部客户
 * @param array $options    date_from / date_to（按订单日期区间对账）、user_id（仅统计指定业务员的单据）
 * @return array 每行：id,name,code,phone,order_total,received,initial,returns,balance,within30/60/90/over90,order_count
 */
function get_ar_by_customer($customerId = 0, $options = []) {
    $pdo = getDB();
    $customerId = intval($customerId);
    $dateFrom = trim($options['date_from'] ?? '');
    $dateTo   = trim($options['date_to'] ?? '');
    $userId   = intval($options['user_id'] ?? 0);
    // 按「客户归属经理」过滤（首页看板数据隔离用，0=不过滤）。
    // 注意与 user_id 区分：user_id 是单据创建人，owner_user_id 是客户的归属业务员
    $ownerUserId = intval($options['owner_user_id'] ?? 0);

    // 1) 订单维度聚合（不含退货、期初）
    $w = "status NOT IN ('draft','cancelled')";
    $params = [];
    if ($customerId > 0) { $w .= " AND customer_id=?"; $params[] = $customerId; }
    if ($dateFrom !== '' && $dateTo !== '') { $w .= " AND order_date BETWEEN ? AND ?"; $params[] = $dateFrom; $params[] = $dateTo; }
    if ($userId > 0) { $w .= " AND user_id=?"; $params[] = $userId; }
    if ($ownerUserId > 0) { $w .= " AND customer_id IN (SELECT id FROM customers WHERE owner_id=?)"; $params[] = $ownerUserId; }
    $st = $pdo->prepare("SELECT customer_id,
            COUNT(*) as order_count,
            COALESCE(SUM(total_amount), 0) as order_total,
            COALESCE(SUM(COALESCE(received_amount,0)), 0) as received,
            COALESCE(SUM(CASE WHEN order_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) THEN total_amount - COALESCE(received_amount,0) ELSE 0 END), 0) as within30,
            COALESCE(SUM(CASE WHEN order_date >= DATE_SUB(CURDATE(), INTERVAL 60 DAY) AND order_date < DATE_SUB(CURDATE(), INTERVAL 30 DAY) THEN total_amount - COALESCE(received_amount,0) ELSE 0 END), 0) as within60,
            COALESCE(SUM(CASE WHEN order_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY) AND order_date < DATE_SUB(CURDATE(), INTERVAL 60 DAY) THEN total_amount - COALESCE(received_amount,0) ELSE 0 END), 0) as within90,
            COALESCE(SUM(CASE WHEN order_date < DATE_SUB(CURDATE(), INTERVAL 90 DAY) OR order_date IS NULL THEN total_amount - COALESCE(received_amount,0) ELSE 0 END), 0) as over90
        FROM sales_orders WHERE $w GROUP BY customer_id");
    $st->execute($params);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cid = intval($r['customer_id']);
        $map[$cid] = [
            'id' => $cid, 'name' => '', 'code' => '', 'phone' => '',
            'order_count' => intval($r['order_count']),
            'order_total' => floatval($r['order_total']),
            'received'    => floatval($r['received']),
            'initial'     => 0,
            'returns'     => 0,
            'within30'    => floatval($r['within30']),
            'within60'    => floatval($r['within60']),
            'within90'    => floatval($r['within90']),
            'over90'      => floatval($r['over90']),
        ];
    }

    // 2) 客户主档（名称 + 期初应收）
    $cw = "WHERE 1=1";
    $cp = [];
    if ($customerId > 0) { $cw .= " AND id=?"; $cp[] = $customerId; }
    if ($ownerUserId > 0) { $cw .= " AND owner_id=?"; $cp[] = $ownerUserId; }
    $st = $pdo->prepare("SELECT id, name, code, phone, COALESCE(initial_balance,0) as initial_balance FROM customers $cw");
    $st->execute($cp);
    $cust = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) { $cust[intval($c['id'])] = $c; }
    foreach ($cust as $cid => $c) {
        if (!isset($map[$cid])) {
            // 无订单但有期初应收的客户也要出现在账上
            if (floatval($c['initial_balance']) == 0 && $customerId <= 0) continue;
            $map[$cid] = ['id'=>$cid,'name'=>'','code'=>'','phone'=>'','order_count'=>0,'order_total'=>0,'received'=>0,
                'initial'=>0,'returns'=>0,'within30'=>0,'within60'=>0,'within90'=>0,'over90'=>0];
        }
        $map[$cid]['name']   = $c['name'];
        $map[$cid]['code']   = $c['code'];
        $map[$cid]['phone']  = $c['phone'];
        $map[$cid]['initial'] = floatval($c['initial_balance']);
    }

    // 3) 已确认销售退货（冲减应收）
    $rw = "status='confirmed'";
    $rp = [];
    if ($customerId > 0) { $rw .= " AND customer_id=?"; $rp[] = $customerId; }
    if ($dateFrom !== '' && $dateTo !== '') { $rw .= " AND return_date BETWEEN ? AND ?"; $rp[] = $dateFrom; $rp[] = $dateTo; }
    if ($userId > 0) { $rw .= " AND user_id=?"; $rp[] = $userId; }
    if ($ownerUserId > 0) { $rw .= " AND customer_id IN (SELECT id FROM customers WHERE owner_id=?)"; $rp[] = $ownerUserId; }
    $st = $pdo->prepare("SELECT customer_id, COALESCE(SUM(total_amount),0) as amt FROM sales_returns WHERE $rw GROUP BY customer_id");
    $st->execute($rp);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cid = intval($r['customer_id']);
        if (!isset($map[$cid])) {
            $map[$cid] = ['id'=>$cid,'name'=>'','code'=>'','phone'=>'','order_count'=>0,'order_total'=>0,'received'=>0,
                'initial'=>0,'returns'=>0,'within30'=>0,'within60'=>0,'within90'=>0,'over90'=>0];
        }
        $map[$cid]['returns'] = floatval($r['amt']);
    }

    // 4) 补齐名称 + 计算余额（期初归入最老账龄档）
    $rows = [];
    foreach ($map as $cid => $r) {
        if ($r['name'] === '' && isset($cust[$cid])) { $r['name'] = $cust[$cid]['name']; $r['code'] = $cust[$cid]['code']; $r['phone'] = $cust[$cid]['phone']; }
        if ($r['name'] === '') { $r['name'] = $cid > 0 ? '未知客户(#' . $cid . ')' : '未指定客户'; }
        $r['over90'] += $r['initial'];
        $r['balance'] = $r['order_total'] - $r['received'] + $r['initial'] - $r['returns'];
        $rows[] = $r;
    }
    usort($rows, function ($a, $b) { return $b['balance'] <=> $a['balance']; });
    return $rows;
}

/**
 * 应收全局汇总（首页看板用），由 get_ar_by_customer 求和，保证与应收应付/账龄完全一致
 */
function get_ar_totals($options = []) {
    $t = ['order_total'=>0,'received'=>0,'initial'=>0,'returns'=>0,'balance'=>0,
          'within30'=>0,'within60'=>0,'within90'=>0,'over90'=>0,'order_count'=>0,'customer_count'=>0];
    // $options 透传给 get_ar_by_customer；不传参时与原来完全一致（全公司口径）
    foreach (get_ar_by_customer(0, $options) as $r) {
        foreach (['order_total','received','initial','returns','balance','within30','within60','within90','over90'] as $k) {
            $t[$k] += $r[$k];
        }
        $t['order_count'] += $r['order_count'];
        $t['customer_count']++;
    }
    return $t;
}

/**
 * ============ 应付账款统一口径（与应收对称）============
 *   应付余额 = 有效采购订单总额 - 已付金额 - 已确认采购退货
 */
function get_ap_by_supplier($supplierId = 0) {
    $pdo = getDB();
    $supplierId = intval($supplierId);

    $w = "status NOT IN ('draft','cancelled')";
    $params = [];
    if ($supplierId > 0) { $w .= " AND supplier_id=?"; $params[] = $supplierId; }
    $st = $pdo->prepare("SELECT supplier_id,
            COUNT(*) as order_count,
            COALESCE(SUM(total_amount), 0) as order_total,
            COALESCE(SUM(COALESCE(paid_amount,0)), 0) as paid
        FROM purchase_orders WHERE $w GROUP BY supplier_id");
    $st->execute($params);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sid = intval($r['supplier_id']);
        $map[$sid] = ['id'=>$sid,'name'=>'','code'=>'','phone'=>'','order_count'=>intval($r['order_count']),
            'order_total'=>floatval($r['order_total']),'paid'=>floatval($r['paid']),'returns'=>0];
    }

    $sw = $supplierId > 0 ? "WHERE id=?" : "";
    // 用 SELECT * 兼容不同版本表结构（老库可能缺 phone 等列）
    $st = $pdo->prepare("SELECT * FROM suppliers $sw");
    $st->execute($supplierId > 0 ? [$supplierId] : []);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $sid = intval($s['id']);
        if (isset($map[$sid])) {
            $map[$sid]['name']  = $s['name'] ?? '';
            $map[$sid]['code']  = $s['code'] ?? '';
            $map[$sid]['phone'] = $s['phone'] ?? ($s['contact_phone'] ?? '');
        }
    }

    $rw = "status='confirmed'";
    $rp = [];
    if ($supplierId > 0) { $rw .= " AND supplier_id=?"; $rp[] = $supplierId; }
    $st = $pdo->prepare("SELECT supplier_id, COALESCE(SUM(total_amount),0) as amt FROM purchase_returns WHERE $rw GROUP BY supplier_id");
    $st->execute($rp);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sid = intval($r['supplier_id']);
        if (!isset($map[$sid])) { $map[$sid] = ['id'=>$sid,'name'=>'','code'=>'','phone'=>'','order_count'=>0,'order_total'=>0,'paid'=>0,'returns'=>0]; }
        $map[$sid]['returns'] = floatval($r['amt']);
    }

    $rows = [];
    foreach ($map as $r) {
        if ($r['name'] === '') { $r['name'] = $r['id'] > 0 ? '未知供应商(#' . $r['id'] . ')' : '未指定供应商'; }
        $r['balance'] = $r['order_total'] - $r['paid'] - $r['returns'];
        $rows[] = $r;
    }
    usort($rows, function ($a, $b) { return $b['balance'] <=> $a['balance']; });
    return $rows;
}

function get_ap_totals() {
    $t = ['order_total'=>0,'paid'=>0,'returns'=>0,'balance'=>0,'order_count'=>0,'supplier_count'=>0];
    foreach (get_ap_by_supplier(0) as $r) {
        foreach (['order_total','paid','returns','balance'] as $k) { $t[$k] += $r[$k]; }
        $t['order_count'] += $r['order_count'];
        $t['supplier_count']++;
    }
    return $t;
}

/**
 * ============ 收款核销 ============
 * 订单「已收金额」以核销明细为准重算，不再靠各页面手写的增量累加，
 * 这样收款流水（receipts）与订单余额（sales_orders）不可能各说各话。
 * 已作废的收款单因其 status='cancelled' 会被自动排除，作废即自动回冲。
 *
 * @return float|false 重算后的已收金额；订单不存在返回 false
 */
function sync_order_received($orderId) {
    $pdo = getDB();
    $orderId = intval($orderId);
    if ($orderId <= 0) return false;

    $st = $pdo->prepare("SELECT * FROM sales_orders WHERE id=?");
    $st->execute([$orderId]);
    $order = $st->fetch();
    if (!$order) return false;

    $st = $pdo->prepare("SELECT COALESCE(SUM(a.amount),0) FROM receipt_allocations a
        JOIN receipts r ON r.id = a.receipt_id
        WHERE a.order_id=? AND r.status='confirmed'");
    $st->execute([$orderId]);
    $received = floatval($st->fetchColumn());
    if ($received < 0) { $received = 0; } // 红冲不允许把已收冲成负数

    $total = floatval($order['total_amount']);
    $oldStatus = $order['pay_status'] ?? 'unpaid';
    if ($total > 0 && $received >= $total - 0.01) {
        $newStatus = 'paid_full';
    } elseif ($received > 0) {
        // 部分退款/红冲后按实际已收降级：原「粘性 paid_full」会让 received 已减少但状态仍显示全款。
        // 与 outstock_view.php 的状态推断口径一致；折让/预收款/作废仍走同一 SUM 口径。
        $newStatus = 'paid_deposit';
    } else {
        $newStatus = 'unpaid';
    }

    $pdo->prepare("UPDATE sales_orders SET received_amount=?, pay_status=? WHERE id=?")
        ->execute([$received, $newStatus, $orderId]);

    // 付款状态变化时同步已确认出库单，并写入变更日志
    if ($newStatus !== $oldStatus) {
        $now = date('Y-m-d H:i:s');
        $userName = get_user_name();
        $os = $pdo->prepare("SELECT id, pay_status FROM sales_outstocks WHERE order_id=? AND status='confirmed'");
        $os->execute([$orderId]);
        foreach ($os->fetchAll() as $o) {
            $from = $o['pay_status'] ?? 'unpaid';
            $pdo->prepare("UPDATE sales_outstocks SET pay_status=?, pay_remark=?, pay_updated_at=? WHERE id=?")
                ->execute([$newStatus, "收款核销自动同步（{$oldStatus} → {$newStatus}）", $now, $o['id']]);
            $pdo->prepare("INSERT INTO sales_outstock_paylogs (outstock_id, from_status, to_status, remark, user_name, created_at) VALUES (?,?,?,?,?,?)")
                ->execute([$o['id'], $from, $newStatus, "收款核销自动同步", $userName, $now]);
        }
    }
    return $received;
}

/**
 * 「现金口径已收金额」SQL 片段（2026-11-16）
 *
 * 背景：订单 received_amount 按核销明细汇总，其中包含 source='rebate' 的返款折让行
 * （客户没实际打钱的回扣/返点，见收款折让方案）。这个口径对「应收余额」「收款状态」
 * 是**正确**的（折让就是为了把订单收清），但对「客户回款」「业绩提成」这类
 * **现金口径**是虚增的——客户实际只打了 9.5 万，不能报 10 万。
 *
 * 用法：报表现金口径聚合时用 SUM(本函数) 代替 SUM(received_amount)
 *   COALESCE(SUM({sql_cash_received('so')}),0)
 *
 * 折让净额子查询按 confirmed 过滤——已作废的收款单其折让核销行不会虚减本口径。
 *
 * @param string $alias 订单表别名（默认 o）
 * @return string SQL 表达式（别名必须是 sales_orders 表的引用）
 */
function sql_cash_received($alias = 'o') {
    $a = preg_replace('/[^A-Za-z0-9_]/', '', (string)$alias);
    if ($a === '') { $a = 'o'; }
    return "({$a}.received_amount - " . sql_rebate_total($a) . ")";
}

/**
 * 「已核销的返款折让」SQL 片段（2026-11-16）
 *
 * 返款折让让订单「收清」但没有对应的现金流入。做回款率时不能只拿现金比全额
 * （10 万订单收 9.5 万现金 + 5 千折让，现金比全额 = 95%，看着像没收清），
 * 正确口径是：(现金 + 折让) / 全额 = 100%。所以报表要把折让单独列出来，
 * 用户能当场验算，也便于管理层看「这单让了多少」。
 *
 * @param string $alias 订单表别名（默认 o）
 * @return string SQL 表达式
 */
function sql_rebate_total($alias = 'o') {
    $a = preg_replace('/[^A-Za-z0-9_]/', '', (string)$alias);
    if ($a === '') { $a = 'o'; }
    return "(COALESCE((SELECT SUM(ra.amount) FROM receipt_allocations ra"
         . " INNER JOIN receipts rr ON rr.id=ra.receipt_id"
         . " WHERE ra.order_id={$a}.id AND ra.source='rebate' AND rr.status='confirmed'),0))";
}

/**
 * 回款率（2026-11-16）
 * 口径：(现金已收 + 返款折让) / 订单总额 —— 折让是为了让订单收清，不能拉低回款率。
 * @param float $cash   现金已收
 * @param float $rebate 折让
 * @param float $total  订单总额
 * @return float 0~100 的百分数，total<=0 时返回 0
 */
function pay_ratio($cash, $rebate, $total) {
    $total = floatval($total);
    if ($total <= 0.005) return 0.0;
    return round((floatval($cash) + floatval($rebate)) / $total * 100, 1);
}

/**
 * 客户的「可用预收款」余额
 * 口径：该客户所有未核销（order_id=0）的收款核销明细之和；已作废的收款单自动排除。
 * 这是全站唯一的预收款余额口径，任何地方要显示/校验预收款都调它。
 *
 * @param int $customerId
 * @return float
 */
function get_customer_prepay($customerId) {
    $pdo = getDB();
    $customerId = intval($customerId);
    if ($customerId <= 0) return 0.0;
    $st = $pdo->prepare("SELECT COALESCE(SUM(a.amount),0) FROM receipt_allocations a
        JOIN receipts r ON r.id = a.receipt_id
        WHERE a.customer_id=? AND a.order_id=0 AND r.status='confirmed'");
    $st->execute([$customerId]);
    return max(0.0, floatval($st->fetchColumn()));
}

/**
 * 用客户的预收款核销指定销售订单（收款弹窗里「资金来源=预收款抵扣」走这里）
 *
 * 设计要点：
 * 1. **不新增收款流水** —— 钱早就收了，只是把它的归属从「客户预收池」改挂到某张订单上，
 *    所以 receipts 主表不动，只改 receipt_allocations 的 order_id；
 * 2. 按 id 顺序（先收款的先用掉）从预收池里取额度，最后一条若金额大于所需则**拆行**：
 *    本行留下的仍是预收款，超出部分（即本次所需）另建一条挂到订单上，拆分前后总额不变；
 * 3. 金额不足直接抛异常，由调用方回滚事务；成功后重算订单已收金额。
 *
 * 调用方需自行开启/提交事务。
 *
 * @param int   $customerId
 * @param int   $orderId   目标销售订单
 * @param float $amount    本次要用预收款抵扣的金额
 * @return float 实际转移金额（正常等于 $amount）
 */
function transfer_prepay_to_order($customerId, $orderId, $amount) {
    $pdo = getDB();
    $customerId = intval($customerId);
    $orderId    = intval($orderId);
    $amount     = round(floatval($amount), 2);
    if ($orderId <= 0)   { throw new Exception('预收款抵扣必须指定具体订单'); }
    if ($amount <= 0.01) { throw new Exception('预收款抵扣金额必须大于0'); }
    $available = get_customer_prepay($customerId);
    if ($amount - $available > 0.01) {
        throw new Exception('该客户可用预收款 ¥' . format_money($available) . '，不足本次抵扣 ¥' . format_money($amount));
    }

    $st = $pdo->prepare("SELECT a.id, a.amount, a.receipt_id FROM receipt_allocations a
        JOIN receipts r ON r.id = a.receipt_id
        WHERE a.customer_id=? AND a.order_id=0 AND a.amount>0 AND r.status='confirmed'
        ORDER BY a.id ASC");
    $st->execute([$customerId]);

    $remaining = $amount;
    foreach ($st->fetchAll() as $row) {
        if ($remaining <= 0.005) break;
        $rowAmt = floatval($row['amount']);
        if ($rowAmt <= $remaining + 0.005) {
            // 整行转移
            $pdo->prepare("UPDATE receipt_allocations SET order_id=? WHERE id=?")
                ->execute([$orderId, $row['id']]);
            $remaining = round($remaining - $rowAmt, 2);
        } else {
            // 拆行：本行只保留剩余预收款，挪走的部分另开一条挂到订单上
            $pdo->prepare("UPDATE receipt_allocations SET amount=? WHERE id=?")
                ->execute([round($rowAmt - $remaining, 2), $row['id']]);
            $pdo->prepare("INSERT INTO receipt_allocations (receipt_id,customer_id,order_id,amount,remark,user_id,created_at) VALUES (?,?,?,?,?,?,NOW())")
                ->execute([$row['receipt_id'], $customerId, $orderId, $remaining, '预收款核销订单', get_user_id()]);
            $remaining = 0;
        }
    }
    if ($amount - $remaining <= 0.01 && $remaining > 0.005) {
        throw new Exception('预收款抵扣失败：资金余额不足，请重试');
    }
    sync_order_received($orderId);
    return round($amount - $remaining, 2);
}

/**
 * 采购订单「已付金额」重算（与 sync_order_received 对称）
 */
function sync_purchase_order_paid($orderId) {
    $pdo = getDB();
    $orderId = intval($orderId);
    if ($orderId <= 0) return false;

    $st = $pdo->prepare("SELECT * FROM purchase_orders WHERE id=?");
    $st->execute([$orderId]);
    $order = $st->fetch();
    if (!$order) return false;

    $st = $pdo->prepare("SELECT COALESCE(SUM(a.amount),0) FROM payment_allocations a
        JOIN payments p ON p.id = a.payment_id
        WHERE a.order_id=? AND p.status='confirmed'");
    $st->execute([$orderId]);
    $paid = floatval($st->fetchColumn());
    if ($paid < 0) { $paid = 0; }

    $total = floatval($order['total_amount']);
    $oldStatus = $order['pay_status'] ?? 'unpaid';
    if ($total > 0 && $paid >= $total - 0.01) {
        $newStatus = 'paid_full';
    } elseif ($paid > 0) {
        $newStatus = ($oldStatus === 'paid_full') ? 'paid_full' : 'paid_deposit';
    } else {
        $newStatus = 'unpaid';
    }

    $pdo->prepare("UPDATE purchase_orders SET paid_amount=?, pay_status=? WHERE id=?")
        ->execute([$paid, $newStatus, $orderId]);
    return $paid;
}

/**
 * 取某收款单的核销明细（列表/详情展示用）
 */
function get_receipt_allocations($receiptId) {
    $pdo = getDB();
    $st = $pdo->prepare("SELECT a.*, o.bill_no as order_bill_no FROM receipt_allocations a
        LEFT JOIN sales_orders o ON o.id=a.order_id
        WHERE a.receipt_id=? ORDER BY a.id");
    $st->execute([intval($receiptId)]);
    return $st->fetchAll();
}

/**
 * 取某客户未结清（有应收余额）的销售订单，用于收款核销下拉
 */
function get_customer_unpaid_orders($customerId) {
    $pdo = getDB();
    $st = $pdo->prepare("SELECT id, bill_no, total_amount, COALESCE(received_amount,0) as received_amount,
            (total_amount - COALESCE(received_amount,0)) as balance, order_date
        FROM sales_orders
        WHERE customer_id=? AND status NOT IN ('draft','cancelled')
        ORDER BY id DESC");
    $st->execute([intval($customerId)]);
    return $st->fetchAll();
}

/**
 * 取某供应商未结清的采购订单，用于付款核销下拉
 */
function get_supplier_unpaid_orders($supplierId) {
    $pdo = getDB();
    $st = $pdo->prepare("SELECT id, bill_no, total_amount, COALESCE(paid_amount,0) as paid_amount,
            (total_amount - COALESCE(paid_amount,0)) as balance, order_date
        FROM purchase_orders
        WHERE supplier_id=? AND status NOT IN ('draft','cancelled')
        ORDER BY id DESC");
    $st->execute([intval($supplierId)]);
    return $st->fetchAll();
}

/**
 * 打印模板表自愈：确保表存在，且 type 列足够宽
 * 老库 type 为 ENUM('sales_order','sales_outstock','purchase_order','purchase_instock')，
 * 插入 quote / product_catalog 等新类型会触发 1265 Data truncated（严格模式下直接抛 PDOException）
 */
function ensure_print_templates_table($pdo = null) {
    if (!$pdo) $pdo = getDB();
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `print_templates` ("
            . " `id` INT AUTO_INCREMENT PRIMARY KEY,"
            . " `name` VARCHAR(100) NOT NULL,"
            . " `type` VARCHAR(30) NOT NULL DEFAULT 'sales_outstock',"
            . " `content` TEXT,"
            . " `is_default` TINYINT DEFAULT 0,"
            . " `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP"
            . " ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) {}
    try {
        $col = $pdo->query("SHOW COLUMNS FROM print_templates LIKE 'type'")->fetch();
        $colType = $col['Type'] ?? '';
        $needAlter = true;
        if ($colType !== '' && preg_match('/^varchar\((\d+)\)/i', $colType, $m)) {
            $needAlter = (intval($m[1]) < 30); // 已是足够宽的 VARCHAR 则无需变更
        }
        if ($needAlter) {
            $pdo->exec("ALTER TABLE print_templates MODIFY COLUMN `type` VARCHAR(30) NOT NULL DEFAULT 'sales_outstock'");
        }
    } catch (Exception $e) {
        error_log('ensure_print_templates_table alter failed: ' . $e->getMessage());
    }
}

/**
 * 系统内置打印模板的默认内容（唯一来源，2026-11-12 收编）
 *
 * 背景：这三个模板原先是「谁先访问谁建」——产品项目方案单在 print_tpl.php 和 quote_view.php
 * 各存一份内容、产品目录只在 catalog_print.php 建、销售合同只在 print_tpl.php 建。
 * 结果全新安装后打开「打印模板」页看不到产品目录，而且默认样式改一处漏两处。
 * 现在集中到此，三处页面统一调用 ensure_default_print_templates()，打开任一页即自愈。
 *
 * ⚠️ nowdoc 里的 {xxx} 是打印占位符，不会被 PHP 插值；改动内容前后请跑 scripts 校验或肉眼比对
 *    渲染结果（HTML 标签间换行会被浏览器折叠，不影响版式）。
 *
 * @param string $key quote | product_catalog | sales_contract
 * @return string 模板 HTML（占位符原样保留）
 */
function default_print_template_html($key) {
    if ($key === 'quote') {
        // 产品项目方案单：黑底标题 + TO 客户区 + 致谢语 + 明细表 + 费用/优惠 + 合计 + 备注
        return <<<'HTML'
<div style="font-family:SimSun,Arial;padding:10px;max-width:900px;margin:0 auto;color:#000;">
<div style="background:#000;color:#fff;padding:14px 18px;display:flex;align-items:center;justify-content:space-between;border-radius:4px 4px 0 0;">
<h1 style="margin:0;font-size:28px;font-weight:bold;letter-spacing:4px;">产品项目方案单</h1>
<div style="text-align:right;line-height:1.7;">
<div style="font-size:18px;font-weight:bold;">{company_name}</div>
<div style="font-size:13px;opacity:0.9;">{company_address}</div>
</div></div>
<div style="padding:10px 0 4px 0;font-size:14px;line-height:1.9;">
<div><strong>TO：</strong>{customer_name}</div>
<div style="display:flex;flex-wrap:wrap;gap:20px;">
<span><strong>报价日期：</strong>{bill_date}</span>
<span><strong>电话：</strong>{customer_phone}</span>
<span><strong>联系人：</strong>{customer_contact}</span>
</div></div>
<div style="background:#ffc000;padding:8px 16px;font-weight:bold;margin:8px 0 0 0;font-size:14px;border:1px solid #000;border-bottom:none;">感谢您对本公司的支持与信赖，贵公司所需产品报价如下：</div>
<table border="1" cellspacing="0" cellpadding="5" style="border-collapse:collapse;width:100%;font-size:12px;border:1px solid #000;table-layout:fixed;">
<thead><tr style="background:#1e6bb8;color:#fff;font-size:14px;font-weight:bold;">
<th style="width:55px;">编码</th>
<th style="width:100px;">产品图片</th>
<th style="width:75px;">产品名称</th>
<th>描述</th>
<th style="width:75px;">价格</th>
<th style="width:50px;">数量</th>
<th style="width:80px;">金额</th>
</tr></thead>
<tbody>{items}</tbody>
</table>{fee_rows}{discount_row}<div style="background:#ffc000;padding:10px 16px;display:flex;justify-content:space-between;font-weight:bold;font-size:14px;border:1px solid #000;border-top:none;">
<span>小写合计（人民币）：{total_amount}</span>
<span>大写合计（人民币）：{total_amount_cn}</span>
</div>
<div style="background:#ffc000;padding:10px 16px;font-size:13px;line-height:1.9;border:1px solid #000;border-top:1px dashed #000;">
<strong>备注：</strong><br>{remark}</div>
</div>
HTML;
    }

    if ($key === 'product_catalog') {
        // 产品目录：深蓝标题 + 日期/电话 + 编码/图片/名称/描述四列表格
        return <<<'HTML'
<div style="font-family:SimSun,Arial;padding:10px;max-width:900px;margin:0 auto;color:#000;">
<div style="background:#2c3e50;color:#fff;padding:14px 18px;display:flex;align-items:center;justify-content:space-between;border-radius:4px 4px 0 0;">
<h1 style="margin:0;font-size:28px;font-weight:bold;letter-spacing:4px;">产品目录</h1>
<div style="text-align:right;line-height:1.7;">
<div style="font-size:18px;font-weight:bold;">{company_name}</div>
<div style="font-size:13px;opacity:0.9;">{company_address}</div>
</div></div>
<div style="padding:10px 0 4px 0;font-size:14px;line-height:1.9;">
<div style="display:flex;flex-wrap:wrap;gap:20px;">
<span><strong>日期：</strong>{print_date}</span>
<span><strong>电话：</strong>{company_phone}</span>
</div></div>
<table border="1" cellspacing="0" cellpadding="6" style="border-collapse:collapse;width:100%;font-size:12px;border:1px solid #2c3e50;table-layout:fixed;">
<thead><tr style="background:#2c3e50;color:#fff;font-size:13px;font-weight:bold;">
<th style="width:55px;">编码</th>
<th style="width:180px;">产品图片</th>
<th style="width:75px;">产品名称</th>
<th style="width:50%;">描述</th>
</tr></thead>
<tbody>{items}</tbody>
</table>
<div style="padding:14px 16px;font-size:13px;line-height:1.9;background:#f8f9fa;border:1px solid #2c3e50;border-top:1px dashed #2c3e50;margin-top:0;">
<strong>备注：</strong><br>{remark}</div>
</div>
HTML;
    }

    if ($key === 'sales_contract') {
        // 销售合同：六条式条款，附件（整份报价单）由 {attachment} 另起一页
        return <<<'HTML'
<div style="font-family:SimSun,Arial;padding:10px;max-width:900px;margin:0 auto;color:#000;">
<div style="text-align:center;font-size:22px;font-weight:bold;letter-spacing:6px;margin-bottom:6px;">供 货 合 同</div>
<div style="text-align:right;font-size:12px;color:#555;margin-bottom:8px;">合同编号：{contract_no}</div>
<div style="font-size:12px;line-height:1.9;text-align:left;margin-bottom:10px;">
<div style="font-weight:bold;">甲方（需方）</div>
<div style="margin-bottom:8px;">{party_a_info}</div>
<div style="font-weight:bold;">乙方（供方）</div>
<div>{party_b_info}</div>
</div>
<div style="font-size:12px;line-height:1.9;margin:10px 0;">根据《中华人民共和国民法典》及相关法律的规定，就甲方向乙方购买商品事宜，双方经友好协商签订如下合同：</div>
<div style="font-size:13px;font-weight:bold;margin:10px 0 4px;">第一条 设备采购清单</div>
<div style="font-size:12px;line-height:1.9;">{purchase_desc}，{tax_note}；本合同设备备货周期为 {prep_days} 个工作日。</div>
<div style="font-size:13px;font-weight:bold;margin:10px 0 4px;">第二条 付款方式、步骤</div>
<div style="font-size:12px;line-height:1.9;">{payment_terms}</div>
<div style="font-size:13px;font-weight:bold;margin:10px 0 4px;">第三条 收货时间、地点和验收</div>
<div style="font-size:12px;line-height:1.9;">收货地点：{delivery_place}　甲方授权接货经办人：{receiver_name}　电话：{receiver_phone}<br>收到货后甲方验货，对产品质量有异议的，应当在收到货物之日以书面方式向乙方提出异议。逾期未提出的，视为验收合格，乙方完成交付义务。</div>
<div style="font-size:13px;font-weight:bold;margin:10px 0 4px;">第四条 产品的保修</div>
<div style="font-size:12px;line-height:1.9;">{warranty}。24小时技术支持热线：{hotline}</div>
<div style="font-size:13px;font-weight:bold;margin:10px 0 4px;">第五条 争议的解决方式</div>
<div style="font-size:12px;line-height:1.9;">履行合同过程中发生争议，双方应本着友好协商的态度解决。如协商无效，可向原告所在地人民法院提起相关诉讼。</div>
<div style="font-size:13px;font-weight:bold;margin:10px 0 4px;">第六条 其他</div>
<div style="font-size:12px;line-height:1.9;">{terms}<br>本合同自双方授权代表签字之日起生效；本合同一式两份，双方各执一份。</div>
<div style="text-align:right;font-size:13px;font-weight:bold;padding:6px 0;">合同总金额：￥{total_amount}（大写：{total_amount_cn}）</div>
<table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:14px;"><tr>
<td style="border:1px solid #000;padding:10px;vertical-align:top;height:110px;text-align:left;">{party_a_sign}</td>
<td style="border:1px solid #000;padding:10px;vertical-align:top;height:110px;text-align:left;">{party_b_sign}</td>
</tr></table>{attachment}</div>
HTML;
    }

    return '';
}

/**
 * 默认打印模板自愈：确保内置模板都存在（缺哪个补哪个，已有则跳过、不覆盖用户改过的内容）
 *
 * 全新安装后打开「打印模板」管理页即可看到全部内置模板，不必先去其它页面"踩点"触发。
 * 幂等：按 name 判重（模板名是业务标识，改内容请用编辑功能，不要改名）。
 * type 错位自愈（2026-11-13）：老库升级可能出现「name 相同但 type 是旧值」的模板行——
 * 若只按 name 判重会跳过不建，而各页面按 type 查询又查不到，表现为模板明明"存在"、
 * 下拉却是空的。所以 name+type 双查：type 不符就 UPDATE 修正（内置三套的 type 是确定的）。
 *
 * @param PDO|null $pdo
 * @return void
 */
function ensure_default_print_templates($pdo = null) {
    if (!$pdo) $pdo = getDB();
    ensure_print_templates_table($pdo);

    // name => [type, is_default]
    $defaults = [
        '产品项目方案单（含图片+描述）' => ['quote', 0],
        '产品目录（含图片+描述）'       => ['product_catalog', 1],   // 目录默认模板 ★
        '产品销售合同（标准版）'         => ['sales_contract', 1],    // 合同默认模板 ★
    ];

    try {
        $names = array_keys($defaults);
        $in = implode(',', array_fill(0, count($names), '?'));
        // name => type（库里现有行）；判重 + type 校正都基于它
        $st = $pdo->prepare("SELECT name, type FROM print_templates WHERE name IN ($in)");
        $st->execute($names);
        $exist = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $exist[$row['name']] = $row['type'];
        }

        $ins = $pdo->prepare("INSERT INTO print_templates (name,type,content,is_default) VALUES (?,?,?,?)");
        $fix = $pdo->prepare("UPDATE print_templates SET type=? WHERE name=?");
        foreach ($defaults as $name => $meta) {
            if (isset($exist[$name])) {
                // 同名但 type 是旧值（老库升级残留）→ 修正归类，否则各页面按 type 查不到它
                if ($exist[$name] !== $meta[0]) {
                    $fix->execute([$meta[0], $name]);
                }
                continue;
            }
            $ins->execute([$name, $meta[0], default_print_template_html($meta[0]), $meta[1]]);
        }
    } catch (Exception $e) {
        error_log('ensure_default_print_templates failed: ' . $e->getMessage());
    }
}

/**
 * 商品列表的查询条件（唯一来源）
 * 列表页、xlsx 导出、产品目录 PDF 打印共用同一份条件，保证「查什么就导出什么」。
 *
 * @return array ['search'=>string, 'category_id'=>int, 'cond'=>string, 'params'=>array]
 *               cond 是不含 WHERE 关键字的条件片段（形如 " AND ..."），
 *               调用方自行决定基础条件：列表用 WHERE 1=1，导出用 WHERE p.status=1
 */
function build_product_filter() {
    $search = trim($_GET['search'] ?? '');
    $categoryId = intval($_GET['category_id'] ?? 0);
    $cond = '';
    $params = [];
    if ($search !== '') {
        $cond .= " AND (p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)";
        $params = array_fill(0, 3, '%' . $search . '%');
    }
    if ($categoryId > 0) {
        $cond .= " AND p.category_id = ?";
        $params[] = $categoryId;
    }
    return ['search' => $search, 'category_id' => $categoryId, 'cond' => $cond, 'params' => $params];
}

/**
 * 商品排序重排（全表连续 1..N，插入式）
 * ---------------------------------------------------------------
 * $moveId > 0 时：把该商品摘出来，插到第 $toPos 位，原第 $toPos 位及之后全部顺移；
 * $moveId = 0 时：只把现有顺序压实成 1..N（删除商品后填洞用）。
 *
 * ⚠️ 调用方必须自己开事务：内部用的是 SELECT ... FOR UPDATE，
 *    在 autocommit 下锁会立刻释放，两个人同时调序就会互相覆盖。
 * ⚠️ 只写 sort_order，不碰 sku / id —— SKU 的唯一性和生成规则完全不受影响。
 * ⚠️ updated_at=updated_at：否则重排一次，全表商品的「修改时间」都被刷成现在。
 */
function product_sort_reseat($pdo, $moveId = 0, $toPos = 0) {
    $ids = $pdo->query("SELECT id FROM products ORDER BY sort_order, id FOR UPDATE")
        ->fetchAll(PDO::FETCH_COLUMN);
    $ids = array_map('intval', $ids);
    $total = count($ids);
    if ($total === 0) return;

    if ($moveId > 0) {
        $idx = array_search(intval($moveId), $ids, true);
        if ($idx === false) return;
        array_splice($ids, $idx, 1);
        // 越界夹到首/尾，保证不会插到数组外面
        $pos = max(1, min($total, intval($toPos)));
        array_splice($ids, $pos - 1, 0, [intval($moveId)]);
    }

    $upd = $pdo->prepare("UPDATE products SET sort_order=?, updated_at=updated_at WHERE id=?");
    $i = 0;
    foreach ($ids as $pid) {
        $upd->execute([++$i, $pid]);
    }
}

/**
 * 销售单据归属人（user_id 字段）
 * ---------------------------------------------------------------
 * 2026-11-04 约定：管理员代建/移交单据时，归属 = 指定的业务员，
 * 不再是"谁登录就归谁"；业务员自己建单 = 自己（非管理员的业务员
 * 下拉是锁死的，选出来还是自己，两种情况合起来就用这一个函数）。
 * 后续报价→订单/合同、合同→订单、订单→出库一律继承父单归属，
 * 不要再写 get_user_id()。
 *
 * $employeeId：表单里选的业务员 id，0 = 没选（归管理员自己）
 */
function doc_owner_id($employeeId = 0) {
    $eid = intval($employeeId);
    if ($eid > 0 && get_user_role() === 'admin') return $eid;
    return get_user_id();
}

/**
 * 单据归属人与客户归属不一致的提醒（Q5 口径：只提示、不拦截）
 * ---------------------------------------------------------------
 * 客户张三归业务员 A（customers.owner_id=A），管理员代建时指定了
 * 业务员 B —— 允许保存，返回一条提示文字（无不一致时返回空串），
 * 由调用方决定怎么展示：普通提交用 flash_set()，AJAX 保存就把文字
 * 拼进返回 msg。放在 commit 之前调用（事务内查库）。
 */
function doc_owner_mismatch_notice($pdo, $docOwner, $customerId) {
    $docOwner = intval($docOwner);
    $customerId = intval($customerId);
    if ($docOwner <= 0 || $customerId <= 0) return '';
    $st = $pdo->prepare("SELECT owner_id FROM customers WHERE id=?");
    $st->execute([$customerId]);
    $ownerId = intval($st->fetchColumn());
    if ($ownerId > 0 && $ownerId !== $docOwner) {
        $st2 = $pdo->prepare("SELECT real_name FROM users WHERE id=?");
        $st2->execute([$ownerId]);
        $ownerName = trim((string)$st2->fetchColumn());
        return "该客户的归属业务经理是 {$ownerName}，与本单归属的业务员不一致，请留意跟进口径";
    }
    return '';
}

/* =====================================================================
 * 统一的「业务是否已发生」判定 与 收退款账目动作
 * ---------------------------------------------------------------------
 * 全系统只有一条锁定口径：存在 status='confirmed' 的销售出库单才算「已出库」。
 * 已撤销的出库单（status='cancelled'）不算，所以撤销出库后合同自动解锁。
 *
 * 所有金额变动都必须走这里的函数，禁止在页面里直接 UPDATE received_amount、
 * 直接改 allocation 的 order_id —— 那正是过去「收款记录有了、订单已收还是 0」
 * 这类对不上账的根源。函数内部依赖 sync_order_received() 作为唯一重算入口。
 * ===================================================================== */

/**
 * 订单是否已出库发货（已撤销的不算）
 */
function order_has_delivery($orderId) {
    $pdo = getDB();
    $orderId = intval($orderId);
    if ($orderId <= 0) return false;
    $st = $pdo->prepare("SELECT COUNT(*) FROM sales_outstocks WHERE order_id=? AND status='confirmed'");
    $st->execute([$orderId]);
    return intval($st->fetchColumn()) > 0;
}

/**
 * 订单名下第一张有效出库单
 */
function get_order_active_outstock($orderId) {
    $pdo = getDB();
    $st = $pdo->prepare("SELECT * FROM sales_outstocks WHERE order_id=? AND status='confirmed' ORDER BY id ASC LIMIT 1");
    $st->execute([intval($orderId)]);
    $row = $st->fetch();
    return $row ?: null;
}

/**
 * 订单名下的出库单（含已撤销），用于详情页展示历史
 */
function get_order_outstocks($orderId) {
    $pdo = getDB();
    $st = $pdo->prepare("SELECT * FROM sales_outstocks WHERE order_id=? ORDER BY id ASC");
    $st->execute([intval($orderId)]);
    return $st->fetchAll();
}

/**
 * 合同是否已发生出库：名下任一「未取消订单」存在有效出库单
 */
function contract_has_delivery($contractId) {
    $pdo = getDB();
    $contractId = intval($contractId);
    if ($contractId <= 0) return false;
    $st = $pdo->prepare("SELECT COUNT(*) FROM sales_outstocks o
        JOIN sales_orders so ON so.id = o.order_id
        WHERE so.contract_id=? AND so.status<>'cancelled' AND o.status='confirmed'");
    $st->execute([$contractId]);
    return intval($st->fetchColumn()) > 0;
}

/**
 * 导致合同锁定的出库单列表，用于给用户的提示文案（要写清楚是哪张单）
 */
function contract_delivery_bills($contractId) {
    $pdo = getDB();
    $st = $pdo->prepare("SELECT o.id, o.bill_no, so.bill_no AS order_no
        FROM sales_outstocks o
        JOIN sales_orders so ON so.id = o.order_id
        WHERE so.contract_id=? AND so.status<>'cancelled' AND o.status='confirmed'
        ORDER BY o.id ASC");
    $st->execute([intval($contractId)]);
    return $st->fetchAll();
}

/**
 * 某条收款核销行的「剩余可退金额」
 * 口径：原始核销金额 − 已针对它红冲的退款合计
 */
function get_allocation_refundable($allocId) {
    $pdo = getDB();
    $allocId = intval($allocId);
    $st = $pdo->prepare("SELECT a.*, r.status AS receipt_status
        FROM receipt_allocations a JOIN receipts r ON r.id = a.receipt_id WHERE a.id=?");
    $st->execute([$allocId]);
    $alloc = $st->fetch();
    if (!$alloc) return 0.0;
    if (($alloc['receipt_status'] ?? '') !== 'confirmed') return 0.0;
    if (floatval($alloc['amount']) <= 0) return 0.0; // 退款行自身不能再被退

    $st = $pdo->prepare("SELECT COALESCE(SUM(a.amount),0) FROM receipt_allocations a
        JOIN receipts r ON r.id = a.receipt_id
        WHERE a.refund_of=? AND r.status='confirmed'");
    $st->execute([$allocId]);
    $refunded = abs(floatval($st->fetchColumn()));
    return max(0.0, round(floatval($alloc['amount']) - $refunded, 2));
}

/**
 * 订单名下尚未处理的收款明细（取消订单/退款界面据此逐笔让用户选去处）
 * 每行附带 refundable（剩余可退金额）
 */
function get_order_receipt_allocations($orderId) {
    $pdo = getDB();
    $st = $pdo->prepare("SELECT a.id, a.amount, a.remark AS alloc_remark,
            r.id AS receipt_id, r.bill_no, r.receipt_date, r.pay_method, r.purpose, r.remark
        FROM receipt_allocations a
        JOIN receipts r ON r.id = a.receipt_id
        WHERE a.order_id=? AND r.status='confirmed' AND a.amount>0 AND a.refund_of=0
        ORDER BY r.receipt_date ASC, a.id ASC");
    $st->execute([intval($orderId)]);
    $rows = $st->fetchAll();
    foreach ($rows as $k => $row) {
        $rows[$k]['refundable'] = get_allocation_refundable($row['id']);
    }
    return $rows;
}

/**
 * 退款红冲：钱真的退回客户时走这里（区别于「作废」用于录错）
 *
 * 做法：在原收款单下新增一条负数核销行，refund_of 指向被退的那一行。
 *       不新增 receipts 主表记录，避免影响既有「收款总额」统计口径；
 *       因为 SUM(amount) 天然包含负数，订单已收与客户预收款会自动减少。
 *
 * 校验：Q11-b=A —— 超可退余额直接抛异常由调用方回滚，不允许退成负数。
 * 调用方需自行开启/提交事务。
 *
 * @param int    $allocId  被退的原始核销行
 * @param float  $amount   退款金额
 * @param string $reason   退款原因
 * @return string 退款单号
 */
function refund_receipt_allocation($allocId, $amount, $reason, $refundDate = null) {
    $pdo = getDB();
    $allocId = intval($allocId);
    $amount  = round(floatval($amount), 2);
    $reason  = trim((string)$reason);
    if ($amount <= 0.01) { throw new Exception('退款金额必须大于0'); }
    if ($reason === '')  { throw new Exception('退款必须填写原因'); }

    $st = $pdo->prepare("SELECT a.*, r.bill_no AS receipt_no, r.status AS receipt_status
        FROM receipt_allocations a JOIN receipts r ON r.id = a.receipt_id WHERE a.id=?");
    $st->execute([$allocId]);
    $alloc = $st->fetch();
    if (!$alloc) { throw new Exception('要退款的收款明细不存在'); }
    if (($alloc['receipt_status'] ?? '') !== 'confirmed') { throw new Exception('该收款单已作废，无法退款'); }

    $refundable = get_allocation_refundable($allocId);
    if ($amount - $refundable > 0.01) {
        throw new Exception('该笔收款剩余可退 ¥' . format_money($refundable) . '，不能退 ¥' . format_money($amount));
    }

    // 整体余额也不能被退成负数（双重保护：单笔可退 + 订单/预收池余额）
    $orderId    = intval($alloc['order_id']);
    $customerId = intval($alloc['customer_id']);
    if ($orderId > 0) {
        $st = $pdo->prepare("SELECT COALESCE(received_amount,0) FROM sales_orders WHERE id=?");
        $st->execute([$orderId]);
        $received = floatval($st->fetchColumn());
        if ($amount - $received > 0.01) {
            throw new Exception('该订单已收仅 ¥' . format_money($received) . '，不能退 ¥' . format_money($amount));
        }
    } elseif ($customerId > 0) {
        $available = get_customer_prepay($customerId);
        if ($amount - $available > 0.01) {
            throw new Exception('该客户可用预收款 ¥' . format_money($available) . '，不能退 ¥' . format_money($amount));
        }
    }

    $billNo = generate_bill_no('TK');
    $pdo->prepare("INSERT INTO receipt_allocations
            (receipt_id, customer_id, order_id, amount, refund_of, remark, user_id, created_at)
            VALUES (?,?,?,?,?,?,?,?)")
        ->execute([
            intval($alloc['receipt_id']), $customerId, $orderId, -$amount, $allocId,
            "退款单 {$billNo}｜原收款单 {$alloc['receipt_no']}｜原因：{$reason}",
            get_user_id(), $refundDate ?: date('Y-m-d H:i:s')
        ]);

    if ($orderId > 0) { sync_order_received($orderId); }
    add_log(get_user_id(), 'refund', 'receipt',
        "退款 {$billNo}：原收款单 {$alloc['receipt_no']} 退 ¥" . format_money($amount) . "，原因：{$reason}");
    return $billNo;
}

/**
 * 取消销售订单：留痕（status='cancelled'），不物理删除
 *
 * 前置：
 *  1. 必须已撤销出库 —— 出库单据还在就不允许取消（先撤出库，再取消）
 *  2. 名下每笔有效收款必须逐笔指定去处（Q2=C）：
 *     refund = 退款红冲（钱已退给客户）；prepay = 转客户预收款（钱不退）
 *
 * 调用方负责 admin 权限与原因必填的界面校验，并开启/提交事务。
 *
 * @param int    $orderId
 * @param string $reason
 * @param array  $receiptActions [allocId => 'refund'|'prepay', ...]
 */
function cancel_sales_order($orderId, $reason, $receiptActions = []) {
    $pdo = getDB();
    $orderId = intval($orderId);
    $reason  = trim((string)$reason);
    if ($reason === '') { throw new Exception('取消订单必须填写原因'); }

    $st = $pdo->prepare("SELECT * FROM sales_orders WHERE id=?");
    $st->execute([$orderId]);
    $order = $st->fetch();
    if (!$order) { throw new Exception('销售订单不存在'); }
    if ($order['status'] === 'cancelled') { throw new Exception('该订单已取消，无需重复操作'); }

    if (order_has_delivery($orderId)) {
        throw new Exception('订单已出库，请先在订单列表撤销出库后再取消订单');
    }

    // 逐笔处理名下收款，漏一笔就报错，杜绝「钱留在已取消订单上」的悬空账
    foreach (get_order_receipt_allocations($orderId) as $a) {
        $act = $receiptActions[$a['id']] ?? '';
        if (!in_array($act, ['refund', 'prepay'], true)) {
            throw new Exception('请先指定收款单 ' . $a['bill_no']
                . '（¥' . format_money($a['amount']) . '）的处理方式：退款 或 转预收款');
        }
        if ($act === 'refund') {
            refund_receipt_allocation($a['id'], $a['refundable'], $reason);
        } else {
            $pdo->prepare("UPDATE receipt_allocations SET order_id=0,
                    remark = CONCAT(IFNULL(remark,''), ' | 取消订单转预收款')
                    WHERE id=?")
                ->execute([$a['id']]);
        }
    }

    sync_order_received($orderId);
    $pdo->prepare("UPDATE sales_orders SET status='cancelled', cancel_reason=? WHERE id=?")
        ->execute([$reason, $orderId]);

    rollback_upstream_on_order_cancel($pdo, $order);
    add_log(get_user_id(), 'cancel', 'sales_order', "取消订单: {$order['bill_no']} 原因: $reason");
    return true;
}

/**
 * 订单作废/取消后，把上游逐级回退，否则整条链会卡死：
 * 合同停在执行中/已完成 → 编辑不了；报价单停在「已转合同」→ 也编辑不了。
 * 只在「该合同已无任何有效订单」时才回退，所以一份合同分多次下单、只取消其中一单不会误退。
 * 必须在调用方的事务内执行。
 */
function rollback_upstream_on_order_cancel($pdo, $order) {
    $cid = intval($order['contract_id'] ?? 0);
    $orderId = intval($order['id'] ?? 0);
    if (!$cid) {
        // 报价直转订单不产生合同，订单表也没有 quote_id，只能从报价的 order_id 反向找回来源。
        // 不补这一支的话，取消订单后报价会永远停在 quoted，既不能编辑也不能重新转单。
        if ($orderId > 0) {
            $stq = $pdo->prepare("SELECT id, bill_no, status FROM sales_quotes WHERE order_id=?");
            $stq->execute([$orderId]);
            foreach ($stq->fetchAll(PDO::FETCH_ASSOC) as $q) {
                if (($q['status'] ?? '') !== 'quoted') continue;
                $pdo->prepare("UPDATE sales_quotes SET status='draft', order_id=NULL WHERE id=? AND status='quoted' AND order_id=?")
                    ->execute([$q['id'], $orderId]);
                add_log(get_user_id(), 'update', 'sales_quote',
                    "订单取消后回退上游: 报价 {$q['bill_no']} → 可编辑（直转订单链路）");
            }
        }
        return;
    }

    $st = $pdo->prepare("SELECT * FROM sales_contracts WHERE id=?");
    $st->execute([$cid]);
    $contract = $st->fetch();
    if (!$contract) return;
    // 已终止的合同不复活：终止是明确的业务动作，不该被删订单悄悄撤销
    if (!in_array($contract['status'], ['executing', 'completed'], true)) return;

    // 本单已取消，这里数的是剩下的有效订单
    $stc = $pdo->prepare("SELECT COUNT(*) FROM sales_orders WHERE contract_id=? AND status<>'cancelled'");
    $stc->execute([$cid]);
    if (intval($stc->fetchColumn()) > 0) {
        $pdo->prepare("UPDATE sales_contracts SET status='executing' WHERE id=?")->execute([$cid]);
        return;
    }

    // 回退一级：回到「转销售订单的上一步」——已生效，可再次编辑、可再次转单
    $pdo->prepare("UPDATE sales_contracts SET status='confirmed' WHERE id=?")->execute([$cid]);

    // 再向上回退一级：报价单恢复可编辑（合同明细取自报价单，改明细要能从这里改）。
    // 保留 contract_id 不清空——关联合同还在，且「转合同」靠它避免重复生成第二份合同
    if (!empty($contract['quote_id'])) {
        $pdo->prepare("UPDATE sales_quotes SET status='draft' WHERE id=? AND contract_id=? AND status='contracted'")
            ->execute([$contract['quote_id'], $cid]);
    }

    add_log(get_user_id(), 'update', 'sales_contract',
        "订单取消后回退上游: 合同 {$contract['contract_no']} → 已生效（可再次编辑/转单），来源报价单恢复可编辑");
}

/**
 * 撤销出库（Q1=B 软删除：置 cancelled + 回滚库存，单据与明细保留留痕）
 * 撤销后不再算「已出库」，合同因此自动解锁（Q4）。
 *
 * 调用方负责 admin 权限与原因必填校验，并开启/提交事务。
 *
 * @param int    $outstockId
 * @param string $reason
 */
function undo_sales_outstock($outstockId, $reason) {
    $pdo = getDB();
    $outstockId = intval($outstockId);
    $reason     = trim((string)$reason);
    if ($reason === '') { throw new Exception('撤销出库必须填写原因'); }

    $st = $pdo->prepare("SELECT * FROM sales_outstocks WHERE id=?");
    $st->execute([$outstockId]);
    $outstock = $st->fetch();
    if (!$outstock) { throw new Exception('出库单不存在'); }
    if ($outstock['status'] === 'cancelled') { throw new Exception('该出库单已撤销，无需重复操作'); }

    // 回滚库存
    $st = $pdo->prepare("SELECT * FROM sales_outstock_items WHERE outstock_id=?");
    $st->execute([$outstockId]);
    foreach ($st->fetchAll() as $item) {
        update_inventory($item['product_id'], $outstock['warehouse_id'], $item['quantity'], 'in',
            $outstock['bill_no'], 'sales_outstock_undo', get_user_id(), "撤销出库恢复库存：{$reason}");
    }

    $pdo->prepare("UPDATE sales_outstocks SET status='cancelled', cancel_reason=? WHERE id=?")
        ->execute([$reason, $outstockId]);

    // 订单状态重算（2026-11-14 分批发货）：撤销后按剩余有效出库量流转
    // （还有别的有效出库单 → partial；全撤光 → confirmed），已取消/completed 等终态不动
    recalc_order_ship_status(intval($outstock['order_id']));

    add_log(get_user_id(), 'undo', 'sales_outstock', "撤销出库: {$outstock['bill_no']} 原因: $reason");
    return true;
}

/**
 * 按累计已出数量重算订单出库状态（2026-11-14 分批发货）：
 *   累计已出 = 0        → confirmed（可出库）
 *   0 < 累计 < 订购总量 → partial（部分出库，可继续出剩余）
 *   累计 ≥ 订购总量     → shipped（已出库）
 * 终态（completed/cancelled）订单不动；order_id=0（手工出库）直接返回。
 * 保存出库单、撤销出库后都必须调用。
 */
function recalc_order_ship_status($orderId) {
    $pdo = getDB();
    $orderId = intval($orderId);
    if ($orderId <= 0) return;
    $st = $pdo->prepare("SELECT status FROM sales_orders WHERE id=?");
    $st->execute([$orderId]);
    $order = $st->fetch();
    if (!$order || !in_array($order['status'], ['confirmed', 'shipped', 'partial'], true)) return;

    $st = $pdo->prepare("SELECT COALESCE(SUM(oi.quantity),0) FROM sales_outstock_items oi
        JOIN sales_outstocks o ON o.id=oi.outstock_id WHERE o.order_id=? AND o.status='confirmed'");
    $st->execute([$orderId]);
    $outed = floatval($st->fetchColumn());

    $st = $pdo->prepare("SELECT COALESCE(SUM(quantity),0) FROM sales_order_items WHERE order_id=?");
    $st->execute([$orderId]);
    $ordered = floatval($st->fetchColumn());

    if ($outed <= 0.001) $new = 'confirmed';
    elseif ($outed + 0.001 >= $ordered) $new = 'shipped';
    else $new = 'partial';

    if ($new !== $order['status']) {
        $pdo->prepare("UPDATE sales_orders SET status=? WHERE id=?")->execute([$new, $orderId]);
    }
}

/**
 * 应用「系统设置 → 时区」（PHP 侧 + MySQL 会话侧都要设）
 *
 * 背景：date_default_timezone_set('Asia/Shanghai') 只写在 install 生成的 config/database.php 里，
 * 早于安装向导手工部署的服务器没有这一行，PHP 会退回 UTC —— date('Y-m-d H:i') 比北京时间慢 8 小时，
 * 而 created_at 走的是 MySQL 的 NOW()，于是「表单里的当前时间」和「实际入库时间」对不上。
 * 现在时区由系统设置控制，运行时在这里统一生效。
 *
 * 两侧都要设：只设 PHP 的话，SQL 里的 NOW() / CURDATE() 仍按 MySQL 自己的时区算，照样对不上。
 * 调用点：includes/header.php（每个页面都会经过）。全程 try/catch —— 未安装或设置表还没建时
 * 静默退回 Asia/Shanghai，绝不能因为设时区把整站搞挂。
 */
function apply_system_timezone() {
    static $applied = false;
    if ($applied) return;
    $applied = true;

    $tz = 'Asia/Shanghai';
    if (function_exists('getDB')) {
        try {
            $v = getDB()->query("SELECT setting_value FROM system_settings WHERE setting_key='timezone'")->fetchColumn();
            if ($v && in_array($v, timezone_identifiers_list(), true)) {
                $tz = $v;
            }
        } catch (Exception $e) {}
    }
    date_default_timezone_set($tz);

    if (function_exists('getDB')) {
        try {
            // MySQL 只认 ±HH:MM 偏移，借 PHP 的 DateTime 把时区名换算出来
            $offset = (new DateTime('now', new DateTimeZone($tz)))->format('P');
            getDB()->exec("SET time_zone = '" . $offset . "'");
        } catch (Exception $e) {}
    }
}

/**
 * 收款用途（管理员在 receive_purpose.php 维护）
 *
 * 以前是写在 receive.php 和 order_view.php 里的两份硬编码数组，改一次要动两处、迟早漂移，
 * 现在统一从 receipt_purposes 表读（建表与预置数据见 includes/migration.php）。
 *
 * @param bool $includeDisabled true=含停用项（历史记录显示用），false=只要启用项（下拉用）
 * @return array code => name，按 sort 排序
 */
function get_receipt_purposes($includeDisabled = false) {
    static $cache = [];
    $key = $includeDisabled ? 'all' : 'active';
    if (isset($cache[$key])) return $cache[$key];

    $list = [];
    try {
        $sql = "SELECT code, name FROM receipt_purposes";
        if (!$includeDisabled) $sql .= " WHERE status=1";
        $sql .= " ORDER BY sort, id";
        foreach (getDB()->query($sql)->fetchAll() as $r) {
            $list[$r['code']] = $r['name'];
        }
    } catch (Exception $e) {
        // 表还没建（迁移未跑到）时退回内置默认值，保证收款功能不受影响
        $list = ['deposit'=>'定金','balance'=>'尾款','progress'=>'进度款','full'=>'全款','other'=>'其他'];
    }
    return $cache[$key] = $list;
}

/**
 * 收款用途的显示文字
 *
 * 找不到映射时**直接返回原值**（而不是空字符串）：管理员删除某个用途时，
 * 历史收款记录的 purpose 会被固化成当时的中文名（见 receive_purpose.php 的删除逻辑），
 * 此后映射表里没有这个 key，但原值本身就是「定金」这类可直接显示的中文 ——
 * 显示原值正是「删除后历史记录仍显示原用途文字」的实现方式。
 */
function receipt_purpose_label($purpose, $purposes = null) {
    if ($purpose === '' || $purpose === null) return '';
    if ($purposes === null) $purposes = get_receipt_purposes(true);
    return $purposes[$purpose] ?? $purpose;
}

/**
 * 单据（报价单 / 销售订单）金额汇总 —— 含税 + 押金
 *
 * ⚠️ 口径（2026-10-26 用户拍板，改之前先读完这段）：
 *   行金额   = 数量 × 单价 × (1 + 税率)      ← 押金【不】参与
 *   总金额   = Σ 行金额（即价税合计），写入单据 total_amount
 *   押金合计 = Σ (数量 × 单位押金)           ← 单独列示，【不计入】总金额
 *   本单合计 = 总金额 + 押金合计              ← 对客户的应收总数（grand）
 *
 * ⚠️ 两套口径并存，用错地方财务就对不上（2026-10-26 用户拍板）：
 *     total（价税合计）= 财务口径 → 写入 total_amount、收款核销、应收余额、业绩统计、报表
 *     grand（本单合计）= 对客口径 → 表单/详情展示、打印的小写大写、合同金额、合同转订单额度
 *
 * 押金刻意不计入 total：押金要退还（负债不是收入）。计进 total_amount 会让订单应收虚高——
 * 客户交 10 万货款 + 2 万押金，若 total_amount=12 万，收款 12 万显示「已收满」，
 * 退 2 万押金时退款冲减订单已收 → 订单退回「未收满」，可货款早就收清了，这是假状态。
 * 正确走法：total=10 万，收款录两笔（10 万全款 + 2 万押金），
 * 收款模块会自动把超出的部分（或手工那笔）放进**客户预收池**，退押金从预收池出、不影响订单。
 * （依赖 receive.php 的「收超自动进预收池」与 refund_receipt_allocation() 退款）
 *
 * ⚠️ 后端是权威计算：前端 assets/js/doc-amount.js 只作预览，保存时一律用本函数重算，
 *    否则浮点误差会让「明细金额之和」与「主表 total_amount」对不上（详情页会做一致性展示）。
 *
 * @param array $items   明细行，每行 ['qty'=>, 'price'=>, 'deposit'=>]
 * @param float $taxRate 税率百分数（13 表示 13%），0 或负数表示不含税
 * @param int   $taxMode 税额算法：1=价外税 ×(1+税率)（默认，兼容所有现有调用）2=价内税 ÷(1−税率)
 * @param int   $feeTax  费用明细是否计税（2026-11-10）：0=费用是含税原值直加（现行/老单据）
 *                       1=费用行是不含税价，按税率+算法算成含税、费用税额并入税额行
 * @param float $feesCost 费用实际成本合计（2026-12-01 口径B升级，doc_fees_cost_total() 的结果）：
 *                       仅用于毛利核算的「费用差价」，不影响 total/grand 等任何金额
 * @return array{goods:float,tax:float,total:float,deposit:float,grand:float,fees:float,fees_raw:float}
 *         goods=货款小计 tax=税额(含费用税) total=价税合计 deposit=押金合计 grand=本单合计总金额
 *         fees=费用合计（计税时为含税值，用于显示/合计） fees_raw=费用原值（不含税输入）
 *         fees_net=费用差价（不含税收入−实际成本；毛利 = goods − discount − purchase + fees_net）
 */
function calc_doc_amounts($items, $taxRate = 0, $fees = 0, $discount = 0, $taxMode = 1, $feeTax = 0, $feesCost = 0) {
    $rate = floatval($taxRate) / 100;
    if ($rate < 0) $rate = 0;

    $goods = 0.0; $subtotal = 0.0; $deposit = 0.0; $purchase = 0.0;
    foreach ($items as $it) {
        $qty   = floatval($it['qty'] ?? 0);
        $price = floatval($it['price'] ?? 0);
        $dep   = floatval($it['deposit'] ?? 0);
        $goods += $qty * $price;
        // 逐行四舍五入再累加，与前端逐行 toFixed(2) 累加的顺序一致，保证两端结果相同。
        // 行金额换算走 calc_tax_row_amount()：价外 ×(1+r) / 价内 ÷(1−r)，全系统同一套公式
        $subtotal += calc_tax_row_amount($qty, $price, $taxRate, $taxMode);
        $deposit += $qty * $dep;
        // 采购合计（报价单「带采购」用，其他单据 items 无 purchase 键恒为 0，不影响）
        $purchase += $qty * floatval($it['purchase'] ?? 0);
    }
    $goods    = round($goods, 2);
    $subtotal = round($subtotal, 2);   // 商品价税合计（改造前这里叫 total，口径不变）
    $deposit  = round($deposit, 2);
    $purchase = round($purchase, 2);

    // 费用与整单优惠（只减商品部分）
    // 费用默认口径（2026-11-10 前）：含税原值，填多少算多少，不再乘税率；
    // feeTax=1 时费用行是【不含税价】：按本单税率+算法算成含税，费用税额并入税额行（Q4 合并显示）。
    // 优惠仍只减商品部分、不碰费用（规则不变）
    $feesRaw = round(floatval($fees), 2);
    if ($feesRaw < 0) $feesRaw = 0;
    $fees = $feesRaw;
    if ($feeTax && $feesRaw > 0) {
        $fees = calc_tax_row_amount($feesRaw, 1, $taxRate, $taxMode);
    }
    $discount = round(floatval($discount), 2);
    if ($discount < 0) $discount = 0;
    if ($discount > $subtotal) $discount = $subtotal;   // 优惠最多把货款含税额减到 0

    // 应收总计：商品价税合计 + 费用(计税时为含税) − 优惠。fees/discount 都为 0 时与改造前完全一致
    $total = round($subtotal + $fees - $discount, 2);

    return [
        'goods'    => $goods,
        // 税额 = 商品税 + 费用税（费用计税时）。倒挤保证「货款小计 + 商品税」= 价税合计、
        // 「价税合计 + 费用含税」= 应收总计，两个恒等式都成立
        'tax'      => round($subtotal - $goods + ($fees - $feesRaw), 2),
        'subtotal' => $subtotal,                    // 商品价税合计（不含费用、不扣优惠）
        'fees'     => $fees,                        // 费用合计（计税时=含税值）
        'fees_raw' => $feesRaw,                     // 费用原值（不含税输入，打印逐行换算用）
        // 费用差价（2026-12-01 口径B升级）= 不含税收入 − 实际成本。费用计税时收入按不含税 raw 计
        // （销项税不是收入），不计税时 raw 即收入。只进毛利，不进任何应收/合计
        'fees_net' => round($feesRaw - max(0.0, floatval($feesCost)), 2),
        'discount' => $discount,
        'total'    => $total,                       // 应收总计（财务口径，写 *_amount）
        'deposit'  => $deposit,
        // 采购合计（内部参考，不进 total/grand）
        'purchase' => $purchase,
        // 本单合计总金额 = 应收总计 + 押金。这是**对客户的应收总数**（对客口径），
        // 与 total（财务口径）是两套，别混用：财务/收款核销/报表用 total，
        // 展示/打印小写大写/合同金额/合同转订单额度用 grand
        'grand'    => round($total + $deposit, 2),
    ];
}

/**
 * 行含税金额（2026-11-10：支持价外/价内两种税额算法）
 *   taxMode 1 = 价外税（现行，法定发票口径）：含税 = 不含税 × (1 + 税率)
 *   taxMode 2 = 价内税（"含 X 个点"的商业口径）：含税 = 不含税 ÷ (1 − 税率)，税额 = 含税 × 税率
 * ⚠️ 全系统唯一的不含税→含税换算入口：calc_doc_amounts()、calc_doc_row_amount()、
 *    前端 doc-amount.js 都必须走同一套公式，出现第三种算法就是对不上的开始。
 * 价内税税率 ≥ 100% 时按 99.99% 兜底（分母不能为 0），前端表单同时限制 max=99.99
 */
function calc_tax_row_amount($qty, $price, $taxRate = 0, $taxMode = 1) {
    $rate = floatval($taxRate) / 100;
    if ($rate < 0) $rate = 0;
    if (intval($taxMode) === 2) {
        if ($rate >= 1) $rate = 0.9999;
        return round(floatval($qty) * floatval($price) / (1 - $rate), 2);
    }
    return round(floatval($qty) * floatval($price) * (1 + $rate), 2);
}

/**
 * 单行金额（含税，不含押金）
 * 与 calc_doc_amounts() 同源，供「行金额」单独展示/回填时使用，别另写一遍公式
 */
function calc_doc_row_amount($qty, $price, $taxRate = 0, $taxMode = 1) {
    return calc_tax_row_amount($qty, $price, $taxRate, $taxMode);
}

/**
 * 常用税率预设（%），报价单/销售订单的税率下拉用；允许手输其它值，这里只是快捷选项
 * 两个表单共用，避免一处加了 6% 另一处没有
 */
function get_tax_rate_options() {
    return [1, 3, 6, 9, 13, 15];
}
