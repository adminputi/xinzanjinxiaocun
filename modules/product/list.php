<?php
// 导出请求在输出HTML之前处理
if (isset($_GET['export']) && $_GET['export'] === 'xlsx') {
    @ob_start(); // 在最开始就开启缓冲，防止一切意外输出
    require_once __DIR__ . '/../../includes/auth.php';
    // 导出归入「查看」范畴：能看商品就能导出，未登录/无查看权限的会被拦截
    require_permission('product_view');
    require_once __DIR__ . '/../../includes/xlsx_helper.php';
    require_once __DIR__ . '/../../includes/migration.php';
    $pdo = getDB();
    run_migrations(); // 导出 SQL 里用到 sort_order，必须先确保字段存在
    // 跟随列表页当前的查询条件导出（与页面列表看到的一致，仍只导出启用商品）
    // 价格列按权限剔除（2026-11-25）：页面看不到的，导出表格里也不能出现
    $filter = build_product_filter();
    $canPP = can_view_purchase_price();
    $canSP = can_view_sale_price();
    $selPrice = ($canPP ? ',p.purchase_price' : '') . ($canSP ? ',p.sale_price' : '');
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM products p WHERE p.status=1" . $filter['cond']);
    $countStmt->execute($filter['params']);
    assert_export_limit($countStmt->fetchColumn(), '商品');

    $sql = "SELECT p.sku, p.name, c.name as category, p.spec, u.name as unit" . $selPrice . ", COALESCE(inv.qty,0) as stock
        FROM products p LEFT JOIN product_categories c ON p.category_id=c.id LEFT JOIN units u ON p.unit_id=u.id
        LEFT JOIN (SELECT product_id, SUM(quantity) as qty FROM inventory GROUP BY product_id) inv ON p.id=inv.product_id
        WHERE p.status=1" . $filter['cond'] . " ORDER BY p.sort_order, p.id";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($filter['params']);
    $allProducts = $stmt->fetchAll();
    $headers = ['SKU编码','商品名称','分类','规格','单位'];
    if ($canPP) { $headers[] = '采购价'; }
    if ($canSP) { $headers[] = '销售价'; }
    $headers[] = '库存';
    $rows = array_map(function($r) use ($canPP, $canSP){
        $row = [$r['sku'],$r['name'],$r['category']?:'',$r['spec'],$r['unit']?:''];
        if ($canPP) { $row[] = $r['purchase_price']; }
        if ($canSP) { $row[] = $r['sale_price']; }
        $row[] = $r['stock'];
        return $row;
    }, $allProducts);
    xlsx_export($headers, $rows, 'products_' . date('Ymd') . '.xlsx');
}

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/migration.php';
require_permission('product_view');

$pdo = getDB();
// 确保 products.sort_order 已存在，否则列表/导出会直接报 Unknown column
run_migrations();
$page = max(1, intval($_GET['page'] ?? 1));
// 查询条件（与 xlsx 导出、产品目录 PDF 共用，保证导出范围 = 当前筛选结果）
$filter = build_product_filter();
$search = $filter['search'];
$categoryId = $filter['category_id'];
$where = "WHERE 1=1" . $filter['cond'];
$params = $filter['params'];

$perPage = ITEMS_PER_PAGE;
$offset = ($page - 1) * $perPage;

// 总数
$countSql = "SELECT COUNT(*) FROM products p $where";
$stmt = $pdo->prepare($countSql);
$stmt->execute($params);
$total = $stmt->fetchColumn();
$pages = ceil($total / $perPage);

// 列表数据 - 带库存信息
$sql = "SELECT p.*, c.name as category_name, u.name as unit_name,
    COALESCE((SELECT SUM(quantity) FROM inventory WHERE product_id=p.id),0) as stock_qty
    FROM products p
    LEFT JOIN product_categories c ON p.category_id=c.id
    LEFT JOIN units u ON p.unit_id=u.id
    $where ORDER BY p.sort_order, p.id LIMIT $offset, $perPage";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$list = $stmt->fetchAll();

$categories = get_options('product_categories', 'id', 'name', 'status=1');
$units = get_options('units', 'id', 'name', 'status=1');

// 获取最新SKU用于自动递增
$lastSku = $pdo->query("SELECT sku FROM products ORDER BY id DESC LIMIT 1")->fetchColumn();
$nextSku = '';
if ($lastSku) {
    if (preg_match('/^(.+?)(\d+)$/', $lastSku, $m)) {
        $nextSku = $m[1] . str_pad(intval($m[2]) + 1, strlen($m[2]), '0', STR_PAD_LEFT);
    } else {
        $nextSku = $lastSku . '-1';
    }
} else {
    $nextSku = 'SP0001';
}

// 处理操作
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    // 新增/修改/删除/调序都需要 product_edit 权限（默认只有管理员拥有），后端必须校验，防止绕过按钮直接提交
    if (in_array($action, ['save', 'delete', 'sort']) && !check_permission('product_edit')) {
        $error = '无权限：只有管理员或被授权的角色才能新增/修改/删除/调整商品排序';
        $action = '';
    }
    if ($action === 'save') {
        $id = intval($_POST['id'] ?? 0);
        $data = [
            'sku' => $_POST['sku'] ?? '',
            'name' => $_POST['name'] ?? '',
            'category_id' => intval($_POST['category_id'] ?? 0),
            'unit_id' => intval($_POST['unit_id'] ?? 0),
            'spec' => $_POST['spec'] ?? '',
            'barcode' => $_POST['barcode'] ?? '',
            'purchase_price' => floatval($_POST['purchase_price'] ?? 0),
            'sale_price' => floatval($_POST['sale_price'] ?? 0),
            'min_stock' => floatval($_POST['min_stock'] ?? 0),
            'max_stock' => floatval($_POST['max_stock'] ?? 0),
            'remark' => $_POST['remark'] ?? '',
            'description' => $_POST['description'] ?? '',
        ];

        if (empty($data['name']) || empty($data['sku'])) {
            $error = '商品名称和SKU编码不能为空';
        } else {
            if ($id > 0) {
                // 启用/停用与其它编辑权限一致：有 product_edit 才能改状态
                if (check_permission('product_edit')) {
                    $status = intval($_POST['status'] ?? 1);
                    $stmt = $pdo->prepare("UPDATE products SET sku=?,name=?,category_id=?,unit_id=?,spec=?,barcode=?,purchase_price=?,sale_price=?,min_stock=?,max_stock=?,remark=?,description=?,status=? WHERE id=?");
                    $stmt->execute([$data['sku'],$data['name'],$data['category_id'],$data['unit_id'],$data['spec'],$data['barcode'],$data['purchase_price'],$data['sale_price'],$data['min_stock'],$data['max_stock'],$data['remark'],$data['description'],$status,$id]);
                } else {
                    $stmt = $pdo->prepare("UPDATE products SET sku=?,name=?,category_id=?,unit_id=?,spec=?,barcode=?,purchase_price=?,sale_price=?,min_stock=?,max_stock=?,remark=?,description=? WHERE id=?");
                    $stmt->execute([$data['sku'],$data['name'],$data['category_id'],$data['unit_id'],$data['spec'],$data['barcode'],$data['purchase_price'],$data['sale_price'],$data['min_stock'],$data['max_stock'],$data['remark'],$data['description'],$id]);
                }
                add_log(get_user_id(), 'update', 'product', "修改商品: {$data['name']}");
            } else {
                $status = intval($_POST['status'] ?? 1);
                // 新商品排到最后：排序号取当前最大值 +1，符合「后续添加的默认放最后」
                $nextSort = intval($pdo->query("SELECT COALESCE(MAX(sort_order),0) FROM products")->fetchColumn()) + 1;
                $stmt = $pdo->prepare("INSERT INTO products (sku,name,category_id,unit_id,spec,barcode,purchase_price,sale_price,min_stock,max_stock,remark,description,status,sort_order,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $stmt->execute([$data['sku'],$data['name'],$data['category_id'],$data['unit_id'],$data['spec'],$data['barcode'],$data['purchase_price'],$data['sale_price'],$data['min_stock'],$data['max_stock'],$data['remark'],$data['description'],$status,$nextSort,date('Y-m-d H:i:s')]);
                add_log(get_user_id(), 'create', 'product', "新增商品: {$data['name']}");
            }
            redirect("list.php?page=$page&search=$search&category_id=$categoryId");
        }
    } elseif ($action === 'sort') {
        // 调整排序号：把商品插到全表第 N 位，原第 N 位及之后全部顺移
        $id = intval($_POST['id'] ?? 0);
        $toPos = intval($_POST['sort_order'] ?? 0);
        $backUrl = "list.php?page=$page&search=" . urlencode($search) . "&category_id=$categoryId";
        if ($id <= 0) {
            flash_set('商品不存在');
            redirect($backUrl);
        }
        if ($toPos <= 0) {
            flash_set('排序号必须是大于 0 的整数');
            redirect($backUrl);
        }
        $pdo->beginTransaction();
        try {
            $oldStmt = $pdo->prepare("SELECT name, sort_order FROM products WHERE id=?");
            $oldStmt->execute([$id]);
            $oldRow = $oldStmt->fetch();
            if (!$oldRow) throw new Exception('商品不存在或已被删除');
            $allTotal = intval($pdo->query("SELECT COUNT(*) FROM products")->fetchColumn());
            // 超出总数就排到最后，不用报错——用户输入 999 通常就是想挪到末尾
            $toPos = max(1, min($allTotal, $toPos));
            product_sort_reseat($pdo, $id, $toPos);
            add_log(get_user_id(), 'sort', 'product', "调整商品排序: {$oldRow['name']} 从第 {$oldRow['sort_order']} 位改为第 {$toPos} 位");
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash_set('调整排序失败：' . $e->getMessage());
            redirect($backUrl);
        }
        // 回到该商品新位置所在的页（保留当前筛选），用锚点定位并高亮
        $rankStmt = $pdo->prepare("SELECT COUNT(*) FROM products p $where AND p.sort_order < ?");
        $rankStmt->execute(array_merge($params, [$toPos]));
        $rank = intval($rankStmt->fetchColumn()) + 1;
        $targetPage = max(1, intval(ceil($rank / $perPage)));
        redirect("list.php?page=$targetPage&search=" . urlencode($search) . "&category_id=$categoryId#p_$id");
    } elseif ($action === 'delete') {
        $id = intval($_POST['id'] ?? 0);
        if ($id > 0 && check_permission('product_edit')) {
            // 只有采购/销售/调拨/盘点等业务单据引用才拦截（历史单据会悬空、报表会失真），改为停用。
            // 库存调整单与库存流水是内部修正记录，不拦：删商品时随商品一并清理。
            $chk = check_refs($id, [
                '采购订单'   => "SELECT COUNT(*) FROM purchase_order_items WHERE product_id=?",
                '采购入库单' => "SELECT COUNT(*) FROM purchase_instock_items WHERE product_id=?",
                '采购退货单' => "SELECT COUNT(*) FROM purchase_return_items WHERE product_id=?",
                '销售订单'   => "SELECT COUNT(*) FROM sales_order_items WHERE product_id=?",
                '销售报价'   => "SELECT COUNT(*) FROM sales_quote_items WHERE product_id=?",
                '销售出库单' => "SELECT COUNT(*) FROM sales_outstock_items WHERE product_id=?",
                '销售退货单' => "SELECT COUNT(*) FROM sales_return_items WHERE product_id=?",
                '调拨单'     => "SELECT COUNT(*) FROM transfer_items WHERE product_id=?",
                '盘点单'     => "SELECT COUNT(*) FROM check_items WHERE product_id=?",
            ]);
            if (!$chk['ok']) {
                flash_set($chk['msg']);
            } else {
                $name = $pdo->prepare("SELECT name FROM products WHERE id=?");
                $name->execute([$id]);
                $pname = $name->fetchColumn();
                $pdo->beginTransaction();
                try {
                    $pdo->prepare("DELETE FROM product_images WHERE product_id=?")->execute([$id]);
                    // 库存流水、库存、调整单明细随商品清理（内部修正数据，商品没了就没意义）
                    $pdo->prepare("DELETE FROM inventory_logs WHERE product_id=?")->execute([$id]);
                    $pdo->prepare("DELETE FROM inventory WHERE product_id=?")->execute([$id]);
                    $pdo->prepare("DELETE FROM loss_items WHERE product_id=?")->execute([$id]);
                    // 明细被清空的调整单没有保留价值，一并删掉（正常单据不允许空明细，不会误伤）
                    $pdo->prepare("DELETE FROM loss_orders WHERE id NOT IN (SELECT DISTINCT loss_id FROM loss_items)")->execute([$id]);
                    $pdo->prepare("DELETE FROM products WHERE id=?")->execute([$id]);
                    // 删掉后序号会留空洞，顺手压实成 1..N，保证列表/导出的序号连续
                    product_sort_reseat($pdo);
                    add_log(get_user_id(), 'delete', 'product', "删除商品: {$pname}(ID:$id)");
                    $pdo->commit();
                    flash_set('商品已删除：' . $pname, 'success');
                } catch (Exception $e) {
                    $pdo->rollBack();
                    flash_set('删除失败：' . $e->getMessage());
                }
            }
        }
        redirect("list.php?page=$page");
    }
}
?>

<?php flash_show(); ?>
<div class="page-header">
    <h1 class="page-title"><i class="fa-solid fa-box"></i> 商品管理</h1>
    <div class="page-actions">
        <?php if (check_permission('product_edit')): ?>
        <a href="import.php?type=product" class="btn btn-outline"><i class="fa-solid fa-upload"></i> 导入</a>
        <button class="btn btn-primary" onclick="openNewProduct()"><i class="fa-solid fa-plus"></i> 新增商品</button>
        <?php endif; ?>
        <button class="btn btn-outline" onclick="exportProducts()"><i class="fa-solid fa-download"></i> 导出</button>
        <button class="btn btn-outline" onclick="exportCatalogPDF()"><i class="fa-solid fa-file-pdf"></i> 导出PDF</button>
    </div>
</div>

<?php if (isset($error)): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>

<!-- 搜索筛选 -->
<form class="filter-bar" method="get">
    <div class="search-box">
        <i class="fa-solid fa-search"></i>
        <input type="text" name="search" class="form-control" placeholder="搜索商品名称/SKU/条码..." value="<?= htmlspecialchars($search) ?>">
    </div>
    <select name="category_id" class="form-control" style="min-width:150px;">
        <option value="0">全部分类</option>
        <?php foreach ($categories as $cid => $cname): ?>
        <option value="<?= $cid ?>" <?= $categoryId==$cid?'selected':'' ?>><?= $cname ?></option>
        <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-search"></i> 查询</button>
    <?php if ($search || $categoryId): ?>
    <a href="list.php" class="btn btn-outline btn-sm">清除</a>
    <?php endif; ?>
</form>

<?php if ($search || $categoryId): ?>
<div style="margin:0 0 12px;padding:8px 12px;background:#eef6ff;border:1px solid #c8ddf5;border-radius:6px;font-size:13px;color:#33506b;">
    <i class="fa-solid fa-circle-info"></i>
    当前显示的是<b>全局排序号</b>，按分类/关键词筛选后序号可能不连续（例如 1、3、5）。修改某个商品的序号后，其它分类商品的序号会自动顺移。
</div>
<?php endif; ?>

<!-- 数据表格 -->
<div class="card">
    <div class="card-body" style="padding:0;">
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>图片</th><th style="width:90px;">排序</th><th>SKU编码</th><th>商品名称</th><th>分类</th><th>规格</th><th>单位</th>
                        <th>采购价</th><th>销售价</th><th>库存</th><th>状态</th><th>操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($list): foreach ($list as $item): ?>
                    <tr id="p_<?= $item['id'] ?>">
                        <td style="width:48px;">
                            <?php if (!empty($item['image'])): ?>
                            <img src="../../<?= htmlspecialchars($item['image']) ?>" style="width:40px;height:40px;object-fit:cover;border-radius:4px;cursor:pointer;" onclick="previewImage('../../<?= htmlspecialchars($item['image']) ?>')" title="点击放大">
                            <?php else: ?>
                            <span style="display:inline-block;width:40px;height:40px;background:var(--gray-100);border-radius:4px;text-align:center;line-height:40px;color:var(--gray-400);font-size:16px;"><i class="fa-solid fa-box"></i></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (check_permission('product_edit')): ?>
                            <input type="number" class="form-control" min="1" step="1" value="<?= intval($item['sort_order']) ?>"
                                style="width:72px;padding:2px 6px;text-align:center;margin:0 auto;"
                                title="输入要插入的位置（全局排序号），按回车生效"
                                onkeydown="if(event.key==='Enter'){event.preventDefault();this.blur();}"
                                onchange="submitProductSort(<?= $item['id'] ?>, this)">
                            <?php else: ?>
                            <?= intval($item['sort_order']) ?>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($item['sku']) ?></td>
                        <td><strong><a href="javascript:void(0)" onclick="viewProductDetail(<?= $item['id'] ?>)" style="color:var(--primary);text-decoration:none;"><?= htmlspecialchars($item['name']) ?></a></strong></td>
                        <td><?= htmlspecialchars($item['category_name'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($item['spec'] ?: '-') ?></td>
                        <td><?= htmlspecialchars($item['unit_name'] ?? '-') ?></td>
                        <td><?= can_view_purchase_price() ? '¥' . format_money($item['purchase_price']) : '—' ?></td>
                        <td><?= can_view_sale_price() ? '¥' . format_money($item['sale_price']) : '—' ?></td>
                        <td>
                            <?php $stock = floatval($item['stock_qty']); ?>
                            <?php if ($item['min_stock'] > 0 && $stock <= $item['min_stock']): ?>
                            <span class="badge badge-danger"><?= $stock ?></span>
                            <?php elseif ($stock == 0): ?>
                            <span class="badge badge-warning"><?= $stock ?></span>
                            <?php else: ?>
                            <span class="badge badge-success"><?= $stock ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($item['status']): ?>
                            <span class="badge badge-success">启用</span>
                            <?php else: ?>
                            <span class="badge badge-gray">禁用</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="table-actions">
                                <button class="btn btn-sm btn-outline" onclick="viewProductDetail(<?= $item['id'] ?>)" title="查看详情"><i class="fa-solid fa-eye"></i></button>
                                <?php if (check_permission('product_edit')): ?>
                                <button class="btn btn-sm btn-outline btn-edit-product" data-product="<?= htmlspecialchars(json_encode($item, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-pen"></i></button>
                                <button class="btn btn-sm btn-outline" onclick="deleteProduct(<?= $item['id'] ?>)"><i class="fa-solid fa-trash" style="color:var(--danger)"></i></button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; else: ?>
                    <tr><td colspan="12"><div class="empty-state"><i class="fa-solid fa-box-open"></i><p>暂无商品数据</p></div></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- 分页 -->
<?php if ($pages > 1): ?>
<div class="pagination">
    <span class="info">共 <?= $total ?> 条 / <?= $pages ?> 页</span>
    <?php if ($page > 1): ?><a href="?page=<?= $page-1 ?>&search=<?= urlencode($search) ?>&category_id=<?= $categoryId ?>">上一页</a><?php endif; ?>
    <?php for ($i = max(1, $page-2); $i <= min($pages, $page+2); $i++): ?>
    <a href="?page=<?= $i ?>&search=<?= urlencode($search) ?>&category_id=<?= $categoryId ?>" class="<?= $i==$page?'active':'' ?>"><?= $i ?></a>
    <?php endfor; ?>
    <?php if ($page < $pages): ?><a href="?page=<?= $page+1 ?>&search=<?= urlencode($search) ?>&category_id=<?= $categoryId ?>">下一页</a><?php endif; ?>
</div>
<?php endif; ?>

<!-- 新增/编辑弹窗 -->
<div class="modal-overlay" id="productModal">
    <div class="modal">
        <div class="modal-header">
            <h3 class="modal-title" id="modalTitle">新增商品</h3>
            <button class="modal-close" onclick="closeModal('productModal')">&times;</button>
        </div>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" id="pid" value="0">
            <div class="modal-body" style="max-height:70vh;overflow-y:auto;">
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">SKU编码 <span class="required">*</span></label>
                        <input type="text" name="sku" id="psku" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">条码</label>
                        <input type="text" name="barcode" id="pbarcode" class="form-control">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">商品名称 <span class="required">*</span></label>
                    <input type="text" name="name" id="pname" class="form-control" required>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">商品分类</label>
                        <select name="category_id" id="pcategory" class="form-control">
                            <option value="0">未分类</option>
                            <?php foreach ($categories as $cid => $cname): ?>
                            <option value="<?= $cid ?>"><?= $cname ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">单位</label>
                        <select name="unit_id" id="punit" class="form-control">
                            <?php foreach ($units as $uid => $uname): ?>
                            <option value="<?= $uid ?>"><?= $uname ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">规格</label>
                        <input type="text" name="spec" id="pspec" class="form-control" placeholder="如：500ml/瓶">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">采购价(¥)</label>
                        <input type="text" inputmode="decimal" name="purchase_price" id="pprice" class="form-control number-input" placeholder="0.00">
                    </div>
                    <div class="form-group">
                        <label class="form-label">销售价(¥)</label>
                        <input type="text" inputmode="decimal" name="sale_price" id="sprice" class="form-control number-input" placeholder="0.00">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">最低库存预警</label>
                        <input type="text" inputmode="decimal" name="min_stock" id="pmin" class="form-control number-input" placeholder="低于此数量预警">
                    </div>
                    <div class="form-group">
                        <label class="form-label">最高库存</label>
                        <input type="text" inputmode="decimal" name="max_stock" id="pmax" class="form-control number-input">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">商品描述 <span style="color:var(--gray-400);font-weight:normal;font-size:12px;">（用于产品项目方案单/报价单打印，可填写详细规格参数、特性介绍等）</span></label>
                    <textarea name="description" id="pdescription" class="form-control" rows="4" placeholder="例如：&#10;外形尺寸：长2600mm 宽2100mm 高2200mm&#10;造雪机喷嘴数量：216个&#10;出雪量：6.22-64.48m³/h&#10;电压值：7.5 kw/h&#10;喷射半径：65m-60m&#10;保修时间：3年"></textarea>
                </div>
                <div class="form-group">
                    <label class="form-label">备注</label>
                    <textarea name="remark" id="premark" class="form-control" rows="2"></textarea>
                </div>
                <?php if (check_permission('product_edit')): ?>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">状态</label>
                        <select name="status" id="pstatus" class="form-control">
                            <option value="1">启用</option>
                            <option value="0">禁用</option>
                        </select>
                    </div>
                </div>
                <?php endif; ?>
                <div class="form-group">
                    <label class="form-label">商品图片（仅编辑时可上传）</label>
                    <div id="imageUploadArea" style="display:none;">
                        <div id="existingImages" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:8px;"></div>
                        <div style="border:1px dashed var(--gray-300);border-radius:6px;padding:12px;text-align:center;">
                            <input type="file" id="imageFileInput" accept="image/*" multiple style="display:none;" onchange="uploadImages(this)">
                            <button type="button" class="btn btn-sm btn-outline" onclick="document.getElementById('imageFileInput').click()"><i class="fa-solid fa-image"></i> 选择图片</button>
                            <span style="font-size:12px;color:var(--gray-400);margin-left:8px;">支持 jpg/png/gif/webp，可多选</span>
                        </div>
                    </div>
                    <span id="imageUploadHint" style="font-size:12px;color:var(--gray-400);">保存商品后可上传图片</span>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('productModal')">取消</button>
                <button type="submit" class="btn btn-primary">保存</button>
            </div>
        </form>
    </div>
</div>

<!-- 商品详情弹窗 -->
<div class="modal-overlay" id="productDetailModal">
    <div class="modal" style="max-width:700px;">
        <div class="modal-header">
            <h3 class="modal-title"><i class="fa-solid fa-circle-info"></i> 商品详情</h3>
            <button class="modal-close" onclick="closeModal('productDetailModal')">&times;</button>
        </div>
        <div class="modal-body" style="max-height:70vh;overflow-y:auto;" id="productDetailBody">
            <div style="text-align:center;padding:40px;color:var(--gray-400);"><i class="fa-solid fa-spinner fa-spin"></i> 加载中...</div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline" onclick="closeModal('productDetailModal')">关闭</button>
        </div>
    </div>
</div>

<!-- 图片预览弹窗 -->
<div class="modal-overlay" id="imagePreviewModal" onclick="closeModal('imagePreviewModal')">
    <div style="max-width:90vw;max-height:90vh;position:relative;top:50%;left:50%;transform:translate(-50%,-50%);">
        <img id="previewImage" src="" style="max-width:90vw;max-height:85vh;border-radius:8px;object-fit:contain;">
        <button onclick="closeModal('imagePreviewModal')" style="position:absolute;top:-35px;right:0;background:none;border:none;color:#fff;font-size:24px;cursor:pointer;">&times;</button>
    </div>
</div>

<style>
tr.row-focus { background:#fff7cc !important; }
</style>

<script>
// 排序号提交：用动态表单走 POST（和删除一样带 CSRF），成功后整页刷新——
// 重排会改动全表序号，原地改 DOM 必然对不上
function submitProductSort(id, input) {
    var pos = parseInt(input.value, 10);
    if (!pos || pos < 1) {
        alert('排序号必须是大于 0 的整数');
        input.focus();
        return;
    }
    input.disabled = true;
    var f = document.createElement('form');
    f.method = 'post';
    f.style.display = 'none';
    f.innerHTML = '<input type="hidden" name="_csrf_token" value="' + csrfToken + '">' +
        '<input type="hidden" name="action" value="sort">' +
        '<input type="hidden" name="id" value="' + id + '">' +
        '<input type="hidden" name="sort_order" value="' + pos + '">';
    document.body.appendChild(f);
    f.submit();
}

// 调序后跳回该行所在页，用 #p_ID 锚点定位并短暂高亮
(function () {
    if (location.hash.indexOf('#p_') !== 0) return;
    var row = document.querySelector(location.hash);
    if (!row) return;
    row.classList.add('row-focus');
    row.scrollIntoView({ block: 'center' });
    setTimeout(function () { row.classList.remove('row-focus'); }, 3000);
})();

var nextSku = '<?= addslashes($nextSku) ?>';
var currentEditProductId = 0;
var csrfToken = '<?= csrf_token() ?>';
var uploadToken = '<?= upload_token() ?>';

function deleteProduct(id) {
    if (!confirm('确定删除该商品？')) return;
    var f = document.createElement('form');
    f.method = 'post';
    f.innerHTML = '<input type="hidden" name="_csrf_token" value="' + csrfToken + '"><input name="action" value="delete"><input name="id" value="' + id + '">';
    document.body.appendChild(f);
    f.submit();
}

// 使用事件代理处理编辑按钮（替代不安全的 inline JSON onclick）
document.addEventListener('click', function(e) {
    var btn = e.target.closest('.btn-edit-product');
    if (btn) {
        var data = JSON.parse(btn.getAttribute('data-product'));
        editProduct(data);
    }
});

function previewImage(url) {
    document.getElementById('previewImage').src = url;
    openModal('imagePreviewModal');
}
function openNewProduct() {
    document.getElementById('modalTitle').textContent = '新增商品';
    document.getElementById('pid').value = 0;
    document.getElementById('psku').value = nextSku;
    document.getElementById('pbarcode').value = '';
    document.getElementById('pname').value = '';
    document.getElementById('pspec').value = '';
    document.getElementById('pprice').value = '';
    document.getElementById('sprice').value = '';
    document.getElementById('pmin').value = '';
    document.getElementById('pmax').value = '';
    document.getElementById('premark').value = '';
    document.getElementById('pdescription').value = '';
    var statusSelect = document.getElementById('pstatus');
    if (statusSelect) statusSelect.value = 1;
    currentEditProductId = 0;
    document.getElementById('imageUploadArea').style.display = 'none';
    document.getElementById('imageUploadHint').style.display = 'inline';
    document.getElementById('existingImages').innerHTML = '';
    fetchNextSku();
    openModal('productModal');
}
function fetchNextSku() {
    fetch('ajax_sku.php')
    .then(function(r){return r.text();}).then(function(sku){if(sku&&sku!==''){document.getElementById('psku').value=sku;nextSku=sku;}})
    .catch(function(){});
}
function editProduct(data) {
    document.getElementById('modalTitle').textContent = '编辑商品';
    document.getElementById('pid').value = data.id;
    document.getElementById('psku').value = data.sku;
    document.getElementById('pbarcode').value = data.barcode || '';
    document.getElementById('pname').value = data.name;
    document.getElementById('pcategory').value = data.category_id;
    document.getElementById('punit').value = data.unit_id;
    document.getElementById('pspec').value = data.spec || '';
    document.getElementById('pprice').value = parseFloat(data.purchase_price) || '';
    document.getElementById('sprice').value = parseFloat(data.sale_price) || '';
    document.getElementById('pmin').value = parseFloat(data.min_stock) || '';
    document.getElementById('pmax').value = parseFloat(data.max_stock) || '';
    document.getElementById('premark').value = data.remark || '';
    document.getElementById('pdescription').value = data.description || '';
    var statusSelect = document.getElementById('pstatus');
    if (statusSelect) statusSelect.value = data.status !== undefined ? data.status : 1;
    currentEditProductId = data.id;
    loadProductImages(data.id);
    document.getElementById('imageUploadArea').style.display = 'block';
    document.getElementById('imageUploadHint').style.display = 'none';
    openModal('productModal');
}

function loadProductImages(productId) {
    fetch('product_images.php?action=list&product_id=' + productId)
    .then(function(r){return r.json();})
    .then(function(images){
        var container = document.getElementById('existingImages');
        container.innerHTML = '';
        images.forEach(function(img){
            var div = document.createElement('div');
            div.style.cssText = 'position:relative;display:inline-block;';
            div.innerHTML = '<img src="../../' + img.image_url + '" style="width:64px;height:64px;object-fit:cover;border-radius:4px;border:1px solid var(--gray-200);">' +
                '<button type="button" onclick="deleteImage(' + img.id + ',' + productId + ')" style="position:absolute;top:-6px;right:-6px;background:var(--danger);color:#fff;border:none;border-radius:50%;width:18px;height:18px;font-size:10px;cursor:pointer;line-height:18px;">×</button>';
            container.appendChild(div);
        });
    });
}

function uploadImages(input) {
    if (!input.files.length) return;
    var formData = new FormData();
    formData.append('_upload_token', uploadToken);
    formData.append('product_id', currentEditProductId);
    for (var i = 0; i < input.files.length; i++) {
        formData.append('image[]', input.files[i]);
    }
    fetch('product_images.php', {method:'POST',body:formData})
    .then(function(r){return r.json();})
    .then(function(resp){
        if (resp.upload_token) uploadToken = resp.upload_token;
        if (resp.success) { loadProductImages(currentEditProductId); }
        else { alert(resp.message); }
    });
    input.value = '';
}

function deleteImage(imgId, productId) {
    if (!confirm('确定删除此图片？')) return;
    var formData = new FormData();
    formData.append('_upload_token', uploadToken);
    formData.append('action', 'delete_image');
    formData.append('img_id', imgId);
    fetch('product_images.php', {method:'POST',body:formData})
    .then(function(r){return r.json();})
    .then(function(resp){
        if (resp.upload_token) uploadToken = resp.upload_token;
        if (resp.success) loadProductImages(productId);
        else alert(resp.message);
    });
}

function viewProductDetail(productId) {
    openModal('productDetailModal');
    document.getElementById('productDetailBody').innerHTML = '<div style="text-align:center;padding:40px;color:var(--gray-400);"><i class="fa-solid fa-spinner fa-spin"></i> 加载中...</div>';
    fetch('detail.php?id=' + productId)
    .then(function(r){return r.json();})
    .then(function(resp){
        if (!resp.success) {
            document.getElementById('productDetailBody').innerHTML = '<div style="text-align:center;padding:40px;color:var(--danger);">' + (resp.message || '加载失败') + '</div>';
            return;
        }
        var p = resp.product;
        var imgs = resp.images || [];
        var inv = resp.recent_inventory || [];
        // 构建图片轮播
        var imgHtml = '';
        if (imgs.length > 0) {
            imgHtml = '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;">';
            imgs.forEach(function(img){
                imgHtml += '<img src="../../' + img.image_url + '" style="width:80px;height:80px;object-fit:cover;border-radius:6px;border:1px solid var(--gray-200);cursor:pointer;" onclick="previewImage(\'../../' + img.image_url + '\')" title="点击放大">';
            });
            imgHtml += '</div>';
        } else if (p.image) {
            imgHtml = '<div style="margin-bottom:16px;"><img src="../../' + p.image + '" style="max-width:200px;max-height:200px;object-fit:cover;border-radius:6px;border:1px solid var(--gray-200);cursor:pointer;" onclick="previewImage(\'../../' + p.image + '\')" title="点击放大"></div>';
        } else {
            imgHtml = '<div style="margin-bottom:16px;color:var(--gray-400);font-size:13px;">暂无商品图片</div>';
        }

        // 构建基本信息表格
        var html = imgHtml;
        html += '<table style="width:100%;border-collapse:collapse;"><tbody>';
        html += '<tr><td style="padding:6px 12px;color:var(--gray-500);width:100px;font-size:13px;">SKU编码</td><td style="padding:6px 12px;font-weight:500;">' + escHtml(p.sku) + '</td></tr>';
        html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;">商品名称</td><td style="padding:6px 12px;font-weight:500;">' + escHtml(p.name) + '</td></tr>';
        html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;">商品分类</td><td style="padding:6px 12px;">' + escHtml(p.category_name || '-') + '</td></tr>';
        html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;">单位</td><td style="padding:6px 12px;">' + escHtml(p.unit_name || '-') + '</td></tr>';
        html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;">规格</td><td style="padding:6px 12px;">' + escHtml(p.spec || '-') + '</td></tr>';
        html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;">条码</td><td style="padding:6px 12px;">' + escHtml(p.barcode || '-') + '</td></tr>';
        // 价格行按服务端下发与否渲染：无权限时 detail.php 不下发对应字段（undefined 隐藏整行），
        // 前端只负责跟随，不做本地判断——避免权限口径两处维护
        if (p.purchase_price !== undefined) {
            html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;">采购价</td><td style="padding:6px 12px;color:var(--warning);font-weight:500;">&yen;' + Number(p.purchase_price).toFixed(2) + '</td></tr>';
        }
        if (p.sale_price !== undefined) {
            html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;">销售价</td><td style="padding:6px 12px;color:var(--danger);font-weight:500;">&yen;' + Number(p.sale_price).toFixed(2) + '</td></tr>';
        }
        html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;">当前库存</td><td style="padding:6px 12px;font-weight:500;">';
        var stock = Number(p.stock_qty);
        if (p.min_stock > 0 && stock <= Number(p.min_stock)) {
            html += '<span class="badge badge-danger">' + stock + '</span>';
        } else if (stock == 0) {
            html += '<span class="badge badge-warning">' + stock + '</span>';
        } else {
            html += '<span class="badge badge-success">' + stock + '</span>';
        }
        html += '</td></tr>';
        html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;">库存预警</td><td style="padding:6px 12px;">最低 ' + Number(p.min_stock).toFixed(0) + ' / 最高 ' + Number(p.max_stock).toFixed(0) + '</td></tr>';
        if (p.stock_value !== undefined) {
            html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;">库存金额</td><td style="padding:6px 12px;color:var(--primary);font-weight:500;">&yen;' + Number(p.stock_value).toFixed(2) + '</td></tr>';
        }
        html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;">状态</td><td style="padding:6px 12px;">' + (p.status == 1 ? '<span class="badge badge-success">启用</span>' : '<span class="badge badge-gray">禁用</span>') + '</td></tr>';
        if (p.description) {
            html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;vertical-align:top;">商品描述</td><td style="padding:6px 12px;word-break:break-word;overflow-wrap:break-word;white-space:pre-wrap;max-width:400px;">' + escHtml(p.description) + '</td></tr>';
        }
        if (p.remark) {
            html += '<tr><td style="padding:6px 12px;color:var(--gray-500);font-size:13px;vertical-align:top;">备注</td><td style="padding:6px 12px;word-break:break-word;overflow-wrap:break-word;white-space:pre-wrap;max-width:400px;">' + escHtml(p.remark) + '</td></tr>';
        }
        html += '</tbody></table>';

        // 最近出入库记录
        if (inv.length > 0) {
            html += '<hr style="margin:16px 0;border-color:var(--gray-200);">';
            html += '<h4 style="margin-bottom:8px;font-size:14px;"><i class="fa-solid fa-clock-rotate-left"></i> 最近10条出入库记录</h4>';
            html += '<table style="width:100%;border-collapse:collapse;font-size:13px;">';
            html += '<thead><tr style="background:var(--gray-100);"><th style="padding:6px 8px;text-align:left;">时间</th><th style="padding:6px 8px;">类型</th><th style="padding:6px 8px;text-align:right;">数量</th><th style="padding:6px 8px;">备注</th></tr></thead><tbody>';
            inv.forEach(function(row){
                var rowBg = '';
                if (row.type === 'in') rowBg = 'background:rgba(16,185,129,0.05);';
                else if (row.type === 'out') rowBg = 'background:rgba(239,68,68,0.05);';
                html += '<tr style="' + rowBg + '">';
                html += '<td style="padding:4px 8px;">' + (row.created_at || '-') + '</td>';
                html += '<td style="padding:4px 8px;text-align:center;">' + escHtml(row.type_name) + '</td>';
                html += '<td style="padding:4px 8px;text-align:right;font-weight:500;">' + Number(row.change_quantity).toFixed(2) + '</td>';
                html += '<td style="padding:4px 8px;color:var(--gray-500);word-break:break-word;overflow-wrap:break-word;white-space:pre-wrap;max-width:200px;">' + escHtml(row.remark || '-') + '</td>';
                html += '</tr>';
            });
            html += '</tbody></table>';
        }

        document.getElementById('productDetailBody').innerHTML = html;
    }).catch(function(){
        document.getElementById('productDetailBody').innerHTML = '<div style="text-align:center;padding:40px;color:var(--danger);">网络错误，请重试</div>';
    });
}

// HTML 转义（防止XSS）
function escHtml(str) {
    var div = document.createElement('div');
    div.textContent = str || '';
    return div.innerHTML;
}

// 当前页面的筛选条件（关键词/分类），导出时原样带上，做到「查什么就导出什么」
function currentFilterQuery() {
    var qs = new URLSearchParams(window.location.search);
    var p = new URLSearchParams();
    var s = qs.get('search'), c = qs.get('category_id');
    if (s) p.set('search', s);
    if (c && c !== '0') p.set('category_id', c);
    p.set('t', Date.now());
    return p.toString();
}
function exportProducts() {
    window.open('list.php?export=xlsx&' + currentFilterQuery());
}
function exportCatalogPDF() {
    window.open('catalog_print.php?' + currentFilterQuery());
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
