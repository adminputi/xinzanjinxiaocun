<?php
require_once __DIR__ . '/auth.php';
set_security_headers();
// 时区必须在任何 date() / time() 之前生效，所以放在最前面（含 MySQL 会话时区，见函数注释）
apply_system_timezone();
$currentPage = basename($_SERVER['SCRIPT_NAME']);
$requestDir = dirname($_SERVER['SCRIPT_NAME']);
$requestDir = str_replace('\\', '/', $requestDir);
$depth = $requestDir === '/' ? 0 : substr_count(ltrim($requestDir, '/'), '/') + 1;
// 根路径：用于CSS/JS引用，使用相对路径确保在任何部署环境可用
$basePath = $depth > 0 ? str_repeat('../', $depth) : '';
// 站点根目录路径（用于侧边栏链接，使用根相对路径防止AJAX导航404）
// 侧边栏URL均以 modules/ 开头，找到 SCRIPT_NAME 中 /modules/ 出现的位置，前缀即为站点根目录
$scriptNameNormalized = str_replace('\\', '/', $_SERVER['SCRIPT_NAME']);
$modulesPos = strpos($scriptNameNormalized, '/modules/');
$siteRoot = ($modulesPos !== false && $modulesPos > 0) ? substr($scriptNameNormalized, 0, $modulesPos) : '';
// AJAX 导航检测
$isAjaxNav = ($_SERVER['HTTP_X_NAV'] ?? '') === '1';

// 系统显示名称：授权客户使用系统设置中的名称，未授权显示默认 SITE_NAME
$siteDisplayName = SITE_NAME;
if (file_exists(__DIR__ . '/license.php')) {
    require_once __DIR__ . '/license.php';
    $licenseStatus = license_get_status();
    if ($licenseStatus['status'] === 'active') {
        try {
            $row = getDB()->query("SELECT setting_value FROM system_settings WHERE setting_key='site_name'")->fetch();
            if ($row && !empty(trim($row['setting_value']))) {
                $siteDisplayName = $row['setting_value'];
            }
        } catch (Exception $e) {}
    }
}

$pageTitle = get_page_name($_SERVER['SCRIPT_NAME']);
?>
<?php if (!$isAjaxNav): ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $siteDisplayName ?></title>
    <link rel="stylesheet" href="<?= $basePath ?>assets/css/style.css">
    <link rel="stylesheet" href="<?= $basePath ?>assets/fontawesome/css/all.min.css">
    <?php // 金额转中文大写：全站唯一实现。必须在页面内联脚本之前加载 —— 单据页面有顶层直接调用（如 printData.total_amount_cn = numToCny(...)），放 footer 会报函数未定义 ?>
    <script src="<?= $basePath ?>assets/js/num-cny.js"></script>
</head>
<body>
<div class="app-container">
    <!-- 侧边栏 -->
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-header">
            <h2><i class="fa-solid fa-boxes-stacked"></i> <?= $siteDisplayName ?></h2>
            <button class="sidebar-toggle" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
        </div>
        <nav class="sidebar-nav">
            <?php
            $menus = get_menu();
            foreach ($menus as $menu):
                // 带子菜单的菜单组：只要有任意子菜单有权限，就显示该组（不再依赖主菜单自身的权限）
                if (isset($menu['children'])) {
                    $visibleChildren = [];
                    foreach ($menu['children'] as $child) {
                        if (empty($child['perm']) || menu_perm_ok($child['perm'])) {
                            $visibleChildren[] = $child;
                        }
                    }
                    if (empty($visibleChildren)) continue;
                } else {
                    // 没有子菜单的菜单项：直接检查自身权限
                    if (!empty($menu['perm']) && !menu_perm_ok($menu['perm'])) continue;
                    $visibleChildren = [];
                }
            ?>
            <div class="nav-group">
                <?php if (isset($menu['children'])): ?>
                <div class="nav-group-title" onclick="toggleNavGroup(this)">
                    <i class="fa-solid fa-<?= $menu['icon'] ?>"></i>
                    <span><?= $menu['name'] ?></span>
                    <i class="fa-solid fa-chevron-down nav-arrow"></i>
                </div>
                <div class="nav-group-items">
                    <?php foreach ($visibleChildren as $child):
                        $isActive = strpos($_SERVER['PHP_SELF'], $child['url']) !== false;
                    ?>
                    <a href="<?= $siteRoot ?>/<?= $child['url'] ?>" class="nav-item <?= $isActive ? 'active' : '' ?>">
                        <i class="fa-solid fa-<?= $child['icon'] ?>"></i>
                        <span><?= $child['name'] ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                <a href="<?= $siteRoot ?>/<?= $menu['url'] ?>" class="nav-item single <?= strpos($_SERVER['PHP_SELF'], $menu['url']) !== false ? 'active' : '' ?>">
                    <i class="fa-solid fa-<?= $menu['icon'] ?>"></i>
                    <span><?= $menu['name'] ?></span>
                </a>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>

        </nav>
    </aside>

    <!-- 遮罩层（移动端） -->
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <!-- 主内容区 -->
    <main class="main-content">
        <header class="top-header">
            <div class="top-header-left">
                <button class="menu-trigger" onclick="toggleSidebar()"><i class="fa-solid fa-bars"></i></button>
                <div class="breadcrumb">
                    <a href="<?= $siteRoot ?>/dashboard.php">首页</a>
                    <?php if (!empty($currentPage) && $currentPage !== 'dashboard.php'): ?>
                    <span>/</span> <span><?= $pageTitle ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="top-header-right">
                <div class="header-actions">
                    <div class="header-user-dropdown">
                        <button class="header-user-btn" onclick="toggleUserMenu()">
                            <span class="header-user-avatar"><?= mb_substr(get_user_name(), 0, 1) ?></span>
                            <div class="header-user-text">
                                <span class="header-user-name"><?= get_user_name() ?></span>
                                <span class="header-user-role-tag"><?= get_user_role() ?></span>
                            </div>
                            <i class="fa-solid fa-chevron-down header-user-arrow"></i>
                        </button>
                        <div class="header-user-menu" id="userMenu">
                            <div class="user-menu-header">
                                <span class="user-menu-avatar"><?= mb_substr(get_user_name(), 0, 1) ?></span>
                                <div class="user-menu-header-info">
                                    <span class="user-menu-name"><?= get_user_name() ?></span>
                                    <span class="user-menu-role"><?= get_user_role() ?></span>
                                </div>
                            </div>
                            <div class="user-menu-divider"></div>
                            <div class="user-menu-item" onclick="openModal('profileModal')"><i class="fa-solid fa-user-pen"></i> 编辑资料</div>
                            <div class="user-menu-divider"></div>
                            <a href="<?= $siteRoot ?>/logout.php" class="user-menu-item user-menu-item-danger"><i class="fa-solid fa-right-from-bracket"></i> 退出登录</a>
                        </div>
                    </div>
                    <a href="<?= $siteRoot ?>/modules/system/settings.php" class="btn-icon" title="设置"><i class="fa-solid fa-gear"></i></a>
                </div>
            </div>
        </header>
        <!-- 编辑资料弹窗（2026-11-14 移出 content-wrapper）：
             AJAX 导航会整体替换 .content-wrapper 的 innerHTML，弹窗放在里面会被从 DOM 删掉，
             之后点「编辑资料」就没了反应。放在内容区外则导航后依然存在。 -->
        <div class="modal-overlay" id="profileModal">
            <div class="modal modal-md">
                <div class="modal-header"><h3 class="modal-title">编辑资料</h3><button class="modal-close" onclick="closeModal('profileModal')">&times;</button></div>
                <div class="modal-body">
                    <div id="profileMsg" style="display:none;margin-bottom:12px;"></div>
                    <h4 class="profile-section-title">基本信息</h4>
                    <form id="profileForm">
                    <?= csrf_field() ?>
                    <div class="form-group"><label class="form-label">用户名</label><input type="text" class="form-control" value="<?= get_user_name() ?>" disabled></div>
                    <div class="form-group"><label class="form-label">真实姓名</label><input type="text" name="real_name" class="form-control" id="profRealName"></div>
                    <div class="form-group"><label class="form-label">邮箱</label><input type="email" name="email" class="form-control" id="profEmail"></div>
                    <div class="form-group"><label class="form-label">手机号</label><input type="text" name="phone" class="form-control" id="profPhone"></div>
                    <div class="form-group" style="text-align:right;margin-bottom:0;">
                        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> 保存基本信息</button>
                    </div>
                    </form>
                    <hr class="profile-divider">
                    <h4 class="profile-section-title">修改密码</h4>
                    <div id="pwdMsg" style="display:none;margin-bottom:12px;"></div>
                    <form id="passwordForm">
                    <?= csrf_field() ?>
                    <div class="form-row">
                        <div class="form-group"><label class="form-label">原密码 <span class="required">*</span></label><input type="password" name="old_password" class="form-control" required></div>
                        <div class="form-group"><label class="form-label">新密码 <span class="required">*</span></label><input type="password" name="new_password" class="form-control" required minlength="8" placeholder="至少8位，含大小写+数字"></div>
                        <div class="form-group"><label class="form-label">确认新密码 <span class="required">*</span></label><input type="password" name="confirm_password" class="form-control" required minlength="8"></div>
                    </div>
                    <div class="form-group" style="text-align:right;margin-bottom:0;">
                        <button type="submit" class="btn btn-outline"><i class="fa-solid fa-key"></i> 修改密码</button>
                    </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline" onclick="closeModal('profileModal')">关闭</button>
                </div>
            </div>
        </div>
        <div class="content-wrapper">
<?php // 全局 CSRF 令牌：AJAX 操作（列表页删除/转订单等）从这里取，避免依赖某个表单 ?>
<input type="hidden" name="_csrf_token" id="globalCsrfToken" value="<?= csrf_token() ?>">
<?php
// 全局 flash 消息（2026-11-14）：渲染点从"各页面自己调 flash_show()"上收到这里——
// 以前 sales 模块页面都没有渲染点，flash_set('合同已保存') 后 redirect 过来的页面不显示，
// 消息躺在 session 里，直到点到某个带渲染点的老页面（商品/库存等）才冒出来，像"攒着一起还"。
// flash_show() 读即清 + 空安全：这里先消费后，各页面自己的 flash_show() 自动变空操作，不会重复显示
flash_show();
// 授权状态提醒横幅
$_licenseAlert = null;
if (file_exists(__DIR__ . '/license.php') && function_exists('license_get_alert')) {
    $_licenseAlert = license_get_alert();
}
if ($_licenseAlert):
    $alertIcons = ['danger'=>'circle-xmark', 'warning'=>'triangle-exclamation', 'info'=>'circle-info'];
    $alertIcon = $alertIcons[$_licenseAlert['type']] ?? 'circle-info';
    $bgColors = ['danger'=>'#fef2f2', 'warning'=>'#fffbeb', 'info'=>'#eff6ff'];
    $borderColors = ['danger'=>'#fecaca', 'warning'=>'#fde68a', 'info'=>'#bfdbfe'];
    $textColors = ['danger'=>'#991b1b', 'warning'=>'#92400e', 'info'=>'#1e40af'];
?>
<div style="margin-bottom:16px;padding:10px 16px;background:<?=$bgColors[$_licenseAlert['type']]?>;border:1px solid <?=$borderColors[$_licenseAlert['type']]?>;border-radius:var(--radius);font-size:13px;color:<?=$textColors[$_licenseAlert['type']]?>;display:flex;align-items:center;gap:8px;">
    <i class="fa-solid fa-<?=$alertIcon?>" style="font-size:16px;"></i>
    <span style="flex:1;"><?=$_licenseAlert['message']?></span>
    <a href="<?=$siteRoot?>/modules/system/license.php" style="color:inherit;font-weight:600;white-space:nowrap;">查看详情 →</a>
</div>
<?php endif; ?>
<!-- 编辑资料弹窗已移至 header 与 content-wrapper 之间（2026-11-14）：AJAX 导航替换内容区会把里面的弹窗节点删掉 -->
<script>
function toggleUserMenu() {
    var menu = document.getElementById('userMenu');
    menu.classList.toggle('show');
}
document.addEventListener('click', function(e) {
    if (!e.target.closest('.header-user-dropdown')) {
        document.getElementById('userMenu').classList.remove('show');
    }
});
// 加载用户信息到编辑资料弹窗
function loadProfileInfo(){
    fetch('<?= $siteRoot ?>/api/profile.php?action=get', {credentials:'same-origin'})
    .then(function(r){return r.json();})
    .then(function(resp){
        if(!resp.success || !resp.data) return;
        var rn = document.getElementById('profRealName');
        var em = document.getElementById('profEmail');
        var ph = document.getElementById('profPhone');
        if (rn) rn.value = resp.data.real_name || '';
        if (em) em.value = resp.data.email || '';
        if (ph) ph.value = resp.data.phone || '';
    })
    .catch(function(){});
}
window.loadProfileInfo = loadProfileInfo;
loadProfileInfo();
var _profileReBind = false;
function bindProfileForm() {
    var pf = document.getElementById('profileForm');
    var pwf = document.getElementById('passwordForm');
    // 未绑定过才绑定；用 assign 方式避免 AJAX 导航后重复绑定
    if (pf && !pf.__bound) { pf.__bound = true; pf.onsubmit = saveProfile; }
    if (pwf && !pwf.__bound) { pwf.__bound = true; pwf.onsubmit = changePassword; }
}
// AJAX 导航替换内容后，新注入的表单需要重新绑定
window.rebindPageForms = bindProfileForm;
document.addEventListener('DOMContentLoaded', bindProfileForm);
function saveProfile(e) {
    e.preventDefault();
    var msg = document.getElementById('profileMsg');
    var fd = new FormData();
    fd.append('action', 'update_profile');
    fd.append('real_name', document.getElementById('profRealName').value.trim());
    fd.append('email', document.getElementById('profEmail').value.trim());
    fd.append('phone', document.getElementById('profPhone').value.trim());
    fetch('<?= $siteRoot ?>/api/profile.php', {method:'POST',body:fd})
    .then(function(r){return r.json();})
    .then(function(resp){
        msg.style.display='block';
        if(resp.success) {
            msg.innerHTML='<div class=\"alert alert-success\">'+resp.message+'，即将刷新...</div>';
            setTimeout(function(){ location.reload(); }, 1000);
        } else {
            msg.innerHTML='<div class=\"alert alert-danger\">'+resp.message+'</div>';
        }
    });
    return false;
}
function changePassword(e) {
    if (e && e.preventDefault) e.preventDefault();
    var form = document.getElementById('passwordForm');
    var oldPwd = form.old_password.value.trim();
    var newPwd = form.new_password.value.trim();
    var confirmPwd = form.confirm_password.value.trim();
    var msg = document.getElementById('pwdMsg');
    if(!oldPwd || !newPwd || !confirmPwd) { msg.style.display='block'; msg.innerHTML='<div class=\"alert alert-danger\">请填写所有字段</div>'; return false; }
    if(newPwd !== confirmPwd) { msg.style.display='block'; msg.innerHTML='<div class=\"alert alert-danger\">两次输入的新密码不一致</div>'; return false; }
    if(newPwd.length < 8) { msg.style.display='block'; msg.innerHTML='<div class=\"alert alert-danger\">新密码至少8位</div>'; return false; }
    var fd = new FormData();
    fd.append('action', 'change_password');
    fd.append('old_password', oldPwd);
    fd.append('new_password', newPwd);
    fetch('<?= $siteRoot ?>/api/profile.php', {method:'POST',body:fd})
    .then(function(r){return r.json();})
    .then(function(resp){
        msg.style.display='block';
        if(resp.success) {
            msg.innerHTML='<div class=\"alert alert-success\">'+resp.message+'</div>';
            setTimeout(function(){ msg.style.display='none'; form.reset(); }, 1500);
        } else {
            msg.innerHTML='<div class=\"alert alert-danger\">'+resp.message+'</div>';
        }
    })
    .catch(function(){ msg.style.display='block'; msg.innerHTML='<div class=\"alert alert-danger\">请求失败，请重试</div>'; });
    return false;
}
</script>
<?php // ===== 附件图片灯箱（2026-11-25，全站公共）：图片附件页内放大查看，配 functions.php 的 attachment_html() ===== ?>
<style>
.attach-thumb{height:64px;max-width:120px;object-fit:cover;border-radius:6px;border:1px solid var(--gray-200,#e2e8f0);display:block;}
#imgLightbox{position:fixed;inset:0;background:rgba(0,0,0,.85);z-index:99999;display:none;align-items:center;justify-content:center;}
#imgLightbox img{max-width:92vw;max-height:88vh;box-shadow:0 8px 40px rgba(0,0,0,.5);}
#imgLightbox .lb-bar{position:absolute;top:14px;right:20px;display:flex;gap:16px;align-items:center;}
#imgLightbox .lb-bar a,#imgLightbox .lb-bar button{color:#fff;font-size:14px;background:none;border:1px solid rgba(255,255,255,.5);border-radius:6px;padding:5px 14px;cursor:pointer;text-decoration:none;}
#imgLightbox .lb-bar button:hover,#imgLightbox .lb-bar a:hover{background:rgba(255,255,255,.15);}
#imgLightbox .lb-name{position:absolute;top:18px;left:20px;color:rgba(255,255,255,.85);font-size:13px;max-width:60vw;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
</style>
<div id="imgLightbox" title="点击空白处关闭">
    <span class="lb-name"></span>
    <div class="lb-bar"><a id="imgLightboxDl" href="#" download>⬇ 下载</a><button type="button" onclick="closeLightbox()">关闭 (Esc)</button></div>
    <img id="imgLightboxImg" alt="">
</div>
<script>
(function () {
    var IMG_EXTS = ['jpg','jpeg','png','gif','webp','bmp'];
    // JS 版附件渲染（与 PHP 的 attachment_html() 同逻辑）：跟进记录等动态拼接处调用
    window.isImagePath = function (p) {
        var e = String(p || '').split('.').pop().toLowerCase();
        return IMG_EXTS.indexOf(e) >= 0;
    };
    function escHtml(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    window.attachmentHtml = function (path, name) {
        if (!path) return '';
        var url = '<?= $siteRoot ?>/' + encodeURI(String(path).replace(/^\//, ''));
        if (!name) name = path.split('/').pop();
        var safeUrl = escHtml(url);
        var safeName = escHtml(name);
        if (window.isImagePath(path)) {
            return '<img src="' + safeUrl + '" alt="' + safeName + '" loading="lazy" class="attach-thumb"'
                 + ' title="点击查看大图" style="cursor:zoom-in" onclick="openLightbox(this.src, this.alt)">';
        }
        return '<a href="' + safeUrl + '" target="_blank" download="' + safeName + '">📎 ' + safeName + '</a>';
    };
    var box = null;
    function ensure() {
        if (box) return;
        box = document.getElementById('imgLightbox');
        box.addEventListener('click', function (e) { if (e.target === box) closeLightbox(); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeLightbox(); });
    }
    window.openLightbox = function (src, name) {
        ensure();
        document.getElementById('imgLightboxImg').src = src;
        box.querySelector('.lb-name').textContent = name || '';
        var dl = document.getElementById('imgLightboxDl');
        dl.href = src; dl.setAttribute('download', name || '');
        box.style.display = 'flex';
    };
    window.closeLightbox = function () {
        if (!box) return;
        box.style.display = 'none';
        document.getElementById('imgLightboxImg').src = '';
    };
})();
</script>
<?php else: ?>
<!-- AJAX partial content -->
<page-title-text style="display:none"><?= $pageTitle ?> - <?= $siteDisplayName ?></page-title-text>
<div class="breadcrumb">
    <a href="<?= $siteRoot ?>/dashboard.php">首页</a>
    <?php if (!empty($currentPage) && $currentPage !== 'dashboard.php'): ?>
    <span>/</span> <span><?= $pageTitle ?></span>
    <?php endif; ?>
</div>
<div class="content-wrapper">
<?php // AJAX 导航不会渲染顶部资料表单，这里补一个全局令牌，保证列表页 AJAX 操作可用 ?>
<input type="hidden" name="_csrf_token" id="globalCsrfToken" value="<?= csrf_token() ?>">
<?php
// AJAX 分支同样渲染全局 flash（2026-11-14）：AJAX 导航加载的目标页面若带未消费的 flash 也能立即显示，
// 与整页分支共用 flash_show()（读即清，两边只会消费到一次）
flash_show();
// AJAX路径也加载授权提醒
if (file_exists(__DIR__ . '/license.php') && function_exists('license_get_alert')) {
    $_licenseAlertAjax = license_get_alert();
    if ($_licenseAlertAjax):
        $alertIconsAjax = ['danger'=>'circle-xmark', 'warning'=>'triangle-exclamation', 'info'=>'circle-info'];
        $alertIconAjax = $alertIconsAjax[$_licenseAlertAjax['type']] ?? 'circle-info';
        $bgColorsAjax = ['danger'=>'#fef2f2', 'warning'=>'#fffbeb', 'info'=>'#eff6ff'];
        $borderColorsAjax = ['danger'=>'#fecaca', 'warning'=>'#fde68a', 'info'=>'#bfdbfe'];
        $textColorsAjax = ['danger'=>'#991b1b', 'warning'=>'#92400e', 'info'=>'#1e40af'];
?>
<div style="margin-bottom:16px;padding:10px 16px;background:<?=$bgColorsAjax[$_licenseAlertAjax['type']]?>;border:1px solid <?=$borderColorsAjax[$_licenseAlertAjax['type']]?>;border-radius:var(--radius);font-size:13px;color:<?=$textColorsAjax[$_licenseAlertAjax['type']]?>;display:flex;align-items:center;gap:8px;">
    <i class="fa-solid fa-<?=$alertIconAjax?>" style="font-size:16px;"></i>
    <span style="flex:1;"><?=$_licenseAlertAjax['message']?></span>
    <a href="<?=$siteRoot?>/modules/system/license.php" style="color:inherit;font-weight:600;white-space:nowrap;">查看详情 →</a>
</div>
<?php
    endif;
}
?>
<?php endif; ?>
