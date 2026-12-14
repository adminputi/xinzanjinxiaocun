<?php
/**
 * 数据库迁移系统 - 集中管理所有表结构变更
 * 
 * 用法：在模块文件中 require_once 此文件，
 * 调用 run_migrations() 自动执行待处理的迁移。
 * 
 * 每次新增迁移只需在 $migrations 数组中添加新记录即可。
 * 已执行的迁移记录在 operation_logs 的 migration 模块中缓存。
 */

function run_migrations() {
    // 同一请求内去重：很多页面在 header/业务代码/公共函数里重复调用，原来每次都全量检查。
    static $done = false;
    if ($done) return;

    // 跨请求轻量标记放在系统临时目录，不放项目目录：
    // 项目靠整目录拷贝到不同电脑，若标记随目录拷贝，会让另一台机器的库误以为迁移已完成。
    $sig    = 'mig_' . md5_file(__FILE__) . '|' . (defined('DB_NAME') ? DB_NAME : '');
    $marker = sys_get_temp_dir() . '/jinxiaocun_migrations_ok_' . md5(__DIR__ . '|' . $sig);
    if (is_file($marker) && @file_get_contents($marker) === $sig) {
        $done = true;
        return;
    }

    $pdo = getDB();

    // 先试着读迁移记录表；只有表不存在时才建表。
    // 稳定运行的库不再每次请求都发 CREATE TABLE IF NOT EXISTS（DDL 会取 MDL 锁并隐式提交）。
    try {
        $executed = $pdo->query("SELECT migration_key FROM _migrations")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `_migrations` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `migration_key` VARCHAR(100) NOT NULL UNIQUE,
                `executed_at` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $executed = $pdo->query("SELECT migration_key FROM _migrations")->fetchAll(PDO::FETCH_COLUMN);
        } catch (Exception $e2) {
            error_log('Migration table creation failed: ' . $e2->getMessage());
            return;
        }
    }
    $executed = array_flip($executed);
    
    // 定义所有迁移（按顺序执行）
    $migrations = [
        // ========== 销售出库单扩展字段 ==========
        'sales_outstocks_pay_status' => 
            "ALTER TABLE sales_outstocks 
             ADD COLUMN IF NOT EXISTS pay_status ENUM('paid_full','paid_deposit','unpaid') NOT NULL DEFAULT 'unpaid' COMMENT '收款状态'",
        'sales_outstocks_receiver_name' =>
            "ALTER TABLE sales_outstocks 
             ADD COLUMN IF NOT EXISTS receiver_name VARCHAR(50) DEFAULT '' COMMENT '接货人员'",
        'sales_outstocks_receiver_phone' =>
            "ALTER TABLE sales_outstocks 
             ADD COLUMN IF NOT EXISTS receiver_phone VARCHAR(30) DEFAULT '' COMMENT '接货人电话'",
        'sales_outstocks_salesperson_name' =>
            "ALTER TABLE sales_outstocks 
             ADD COLUMN IF NOT EXISTS salesperson_name VARCHAR(50) DEFAULT '' COMMENT '业务员名称'",
        'sales_outstocks_salesperson_phone' =>
            "ALTER TABLE sales_outstocks 
             ADD COLUMN IF NOT EXISTS salesperson_phone VARCHAR(30) DEFAULT '' COMMENT '业务员电话'",
        'sales_outstocks_pay_remark' =>
            "ALTER TABLE sales_outstocks 
             ADD COLUMN IF NOT EXISTS pay_remark TEXT COMMENT '收款备注'",
        'sales_outstocks_pay_updated_at' =>
            "ALTER TABLE sales_outstocks 
             ADD COLUMN IF NOT EXISTS pay_updated_at DATETIME DEFAULT NULL COMMENT '收款状态变更时间'",
        'sales_outstocks_cancel_reason' =>
            "ALTER TABLE sales_outstocks 
             ADD COLUMN IF NOT EXISTS cancel_reason VARCHAR(500) DEFAULT NULL COMMENT '撤销原因'",
             
        // ========== 销售出库收款日志表 ==========
        'sales_outstock_paylogs_table' =>
            "CREATE TABLE IF NOT EXISTS `sales_outstock_paylogs` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `outstock_id` INT NOT NULL,
                `from_status` VARCHAR(20) DEFAULT '',
                `to_status` VARCHAR(20) DEFAULT '',
                `remark` TEXT,
                `user_name` VARCHAR(50) DEFAULT '',
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_outstock` (`outstock_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            
        // ========== 退货单撤销原因 ==========
        'sales_returns_cancel_reason' =>
            "ALTER TABLE sales_returns 
             ADD COLUMN IF NOT EXISTS cancel_reason VARCHAR(255) DEFAULT '' COMMENT '撤销原因'",
        'purchase_returns_cancel_reason' =>
            "ALTER TABLE purchase_returns 
             ADD COLUMN IF NOT EXISTS cancel_reason VARCHAR(255) DEFAULT '' COMMENT '撤销原因'",
             
        // ========== 销售订单收款字段 ==========
        'sales_orders_received_amount' =>
            "ALTER TABLE sales_orders 
             ADD COLUMN IF NOT EXISTS received_amount DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '已收金额'",
        'sales_orders_pay_status' =>
            "ALTER TABLE sales_orders 
             ADD COLUMN IF NOT EXISTS pay_status VARCHAR(20) NOT NULL DEFAULT 'unpaid' COMMENT '收款状态'",
        'sales_orders_cancel_reason' =>
            "ALTER TABLE sales_orders 
             ADD COLUMN IF NOT EXISTS cancel_reason VARCHAR(500) DEFAULT NULL COMMENT '取消原因'",
             
        // ========== 采购订单付款字段 ==========
        'purchase_orders_paid_amount' =>
            "ALTER TABLE purchase_orders 
             ADD COLUMN IF NOT EXISTS paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '已付金额'",
        'purchase_orders_pay_status' =>
            "ALTER TABLE purchase_orders 
             ADD COLUMN IF NOT EXISTS pay_status VARCHAR(20) NOT NULL DEFAULT 'unpaid' COMMENT '付款状态'",
             
        // ========== 收付款关联订单 ==========
        'receipts_order_id' =>
            "ALTER TABLE receipts 
             ADD COLUMN IF NOT EXISTS order_id INT DEFAULT 0 COMMENT '关联订单ID'",
        'payments_order_id' =>
            "ALTER TABLE payments 
             ADD COLUMN IF NOT EXISTS order_id INT DEFAULT 0 COMMENT '关联订单ID'",
             
        // ========== 订单明细行备注 ==========
        'purchase_order_items_remark' =>
            "ALTER TABLE purchase_order_items
             ADD COLUMN IF NOT EXISTS remark VARCHAR(500) DEFAULT NULL COMMENT '行备注'",
        'sales_order_items_remark' =>
            "ALTER TABLE sales_order_items
             ADD COLUMN IF NOT EXISTS remark VARCHAR(500) DEFAULT NULL COMMENT '行备注'",
        'sales_outstock_items_remark' =>
            "ALTER TABLE sales_outstock_items
             ADD COLUMN IF NOT EXISTS remark VARCHAR(500) DEFAULT NULL COMMENT '行备注'",

        // ========== 商品描述（用于产品项目方案单/报价单打印） ==========
        'products_description' =>
            "ALTER TABLE products
             ADD COLUMN IF NOT EXISTS description TEXT COMMENT '商品描述（用于产品项目方案单打印）'",

        // ========== 客户开发日期 ==========
        'customers_developed_at_v2' =>
            "ALTER TABLE customers
             ADD COLUMN developed_at DATE DEFAULT NULL COMMENT '开发日期'",

        // ========== 销售报价单 ==========
        'sales_quotes_table' =>
            "CREATE TABLE IF NOT EXISTS `sales_quotes` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `bill_no` VARCHAR(100) NOT NULL UNIQUE,
                `customer_id` INT DEFAULT 0,
                `total_amount` DECIMAL(12,2) DEFAULT 0,
                `status` ENUM('draft','quoted','withdrawn') DEFAULT 'draft',
                `order_id` INT DEFAULT NULL COMMENT '关联的销售订单ID',
                `quote_date` DATE DEFAULT NULL,
                `employee_id` INT DEFAULT 0 COMMENT '业务员',
                `remark` TEXT,
                `user_id` INT DEFAULT 0,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX `idx_customer` (`customer_id`),
                INDEX `idx_status` (`status`),
                INDEX `idx_user` (`user_id`),
                INDEX `idx_order` (`order_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'sales_quote_items_table' =>
            "CREATE TABLE IF NOT EXISTS `sales_quote_items` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `quote_id` INT NOT NULL,
                `product_id` INT NOT NULL,
                `quantity` DECIMAL(12,2) DEFAULT 0,
                `price` DECIMAL(12,2) DEFAULT 0,
                `amount` DECIMAL(12,2) DEFAULT 0,
                `remark` VARCHAR(500) DEFAULT NULL COMMENT '行备注',
                INDEX `idx_quote` (`quote_id`),
                INDEX `idx_product` (`product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        // ========== CRM 跟进附件原始文件名 ==========
        // 上传文件会被重命名为随机串，需额外保存原始文件名用于展示和下载
        'customer_followups_attachment_name' =>
            "ALTER TABLE customer_followups
             ADD COLUMN attachment_name VARCHAR(255) DEFAULT '' COMMENT '附件原始文件名'",

        // ========== 收款单状态（支持作废，不作物理删除）==========
        'receipts_status' =>
            "ALTER TABLE receipts
             ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'confirmed' COMMENT 'confirmed=有效 cancelled=已作废'",
        'receipts_cancel_reason' =>
            "ALTER TABLE receipts
             ADD COLUMN cancel_reason VARCHAR(500) DEFAULT NULL COMMENT '作废原因'",
        'payments_status' =>
            "ALTER TABLE payments
             ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'confirmed' COMMENT 'confirmed=有效 cancelled=已作废'",
        'payments_cancel_reason' =>
            "ALTER TABLE payments
             ADD COLUMN cancel_reason VARCHAR(500) DEFAULT NULL COMMENT '作废原因'",

        // ========== 收款核销明细（一笔收款可核销多个订单，支持预收款与退款红冲）==========
        'receipt_allocations_table' =>
            "CREATE TABLE IF NOT EXISTS `receipt_allocations` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `receipt_id` INT NOT NULL COMMENT '收款单ID',
                `customer_id` INT NOT NULL DEFAULT 0 COMMENT '客户ID',
                `order_id` INT NOT NULL DEFAULT 0 COMMENT '销售订单ID，0=未核销预收款',
                `amount` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '核销金额，负数表示退款红冲',
                `remark` VARCHAR(500) DEFAULT '' COMMENT '备注',
                `user_id` INT DEFAULT 0,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_receipt` (`receipt_id`),
                INDEX `idx_order` (`order_id`),
                INDEX `idx_customer` (`customer_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'payment_allocations_table' =>
            "CREATE TABLE IF NOT EXISTS `payment_allocations` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `payment_id` INT NOT NULL COMMENT '付款单ID',
                `supplier_id` INT NOT NULL DEFAULT 0 COMMENT '供应商ID',
                `order_id` INT NOT NULL DEFAULT 0 COMMENT '采购订单ID，0=未核销预付款',
                `amount` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '核销金额，负数表示退款红冲',
                `remark` VARCHAR(500) DEFAULT '' COMMENT '备注',
                `user_id` INT DEFAULT 0,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_payment` (`payment_id`),
                INDEX `idx_order` (`order_id`),
                INDEX `idx_supplier` (`supplier_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        // ========== 历史收付款数据的核销迁移（执行一次即记录）==========
        // 历史收款单按其 order_id 生成等额核销记录；无关联订单的生成「未核销预收款」
        'receipt_allocations_backfill' =>
            "INSERT INTO receipt_allocations (receipt_id, customer_id, order_id, amount, remark, user_id, created_at)
             SELECT r.id, r.customer_id, COALESCE(r.order_id,0), r.amount, '历史数据迁移', r.user_id, r.created_at
             FROM receipts r
             WHERE NOT EXISTS (SELECT 1 FROM receipt_allocations a WHERE a.receipt_id = r.id)",
        'payment_allocations_backfill' =>
            "INSERT INTO payment_allocations (payment_id, supplier_id, order_id, amount, remark, user_id, created_at)
             SELECT p.id, p.supplier_id, COALESCE(p.order_id,0), p.amount, '历史数据迁移', p.user_id, p.created_at
             FROM payments p
             WHERE NOT EXISTS (SELECT 1 FROM payment_allocations a WHERE a.payment_id = p.id)",

        // ========== 库存金额层：移动加权平均成本 ==========
        'inventory_avg_cost' =>
            "ALTER TABLE inventory
             ADD COLUMN avg_cost DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '移动加权平均成本'",

        // ========== 打印模板类型放宽（老库为 ENUM，写入 quote/product_catalog 会 1265 截断）==========
        'print_templates_type_varchar' =>
            "ALTER TABLE print_templates MODIFY COLUMN `type` VARCHAR(30) NOT NULL DEFAULT 'sales_outstock'",

        // ========== 日志类字段放宽（老库为 ENUM，恢复旧数据时新值会 1265 截断）==========
        'operation_logs_action_varchar' =>
            "ALTER TABLE operation_logs MODIFY COLUMN `action` VARCHAR(50) NOT NULL DEFAULT ''",
        'customer_transfer_logs_action_varchar' =>
            "ALTER TABLE customer_transfer_logs MODIFY COLUMN `action` VARCHAR(50) NOT NULL DEFAULT ''",
        'inventory_logs_type_varchar' =>
            "ALTER TABLE inventory_logs MODIFY COLUMN `type` VARCHAR(30) NOT NULL DEFAULT 'in'",

        // ========== 跟进记录支持修改：记录最后修改人/修改时间 ==========
        'customer_followups_updated_at' =>
            "ALTER TABLE customer_followups
             ADD COLUMN IF NOT EXISTS updated_at DATETIME DEFAULT NULL COMMENT '最后修改时间'",
        'customer_followups_updated_by' =>
            "ALTER TABLE customer_followups
             ADD COLUMN IF NOT EXISTS updated_by INT DEFAULT NULL COMMENT '最后修改人ID'",

        // ========== 销售合同模块 ==========
        // 合同不自建明细：商品明细即所关联报价单的明细，打印时作为「附件」渲染
        'sales_contracts_table' =>
            "CREATE TABLE IF NOT EXISTS `sales_contracts` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `contract_no` VARCHAR(100) NOT NULL UNIQUE COMMENT '合同编号 HT+日期+序号',
                `customer_id` INT NOT NULL DEFAULT 0 COMMENT '甲方（客户）',
                `quote_id` INT NOT NULL COMMENT '来源报价单，明细即附件',
                `template_id` INT DEFAULT NULL COMMENT '使用的合同模板 print_templates.id',
                `total_amount` DECIMAL(12,2) DEFAULT 0 COMMENT '合同总金额',
                `payment_type` VARCHAR(30) NOT NULL DEFAULT 'full' COMMENT 'full=全款发货 deposit=定金+余款',
                `deposit_amount` DECIMAL(12,2) DEFAULT 0 COMMENT '定金金额',
                `balance_amount` DECIMAL(12,2) DEFAULT 0 COMMENT '尾款金额（总额-定金）',
                `prep_days` INT NOT NULL DEFAULT 7 COMMENT '备货周期（工作日）',
                `payment_terms` TEXT COMMENT '付款条款（按付款方式生成，可手工改）',
                `purchase_desc` VARCHAR(500) DEFAULT '' COMMENT '采购描述（金额自动带出，可改）',
                `delivery_place` VARCHAR(300) DEFAULT '' COMMENT '收货地点',
                `receiver_name` VARCHAR(50) DEFAULT '' COMMENT '甲方授权接货经办人',
                `receiver_phone` VARCHAR(30) DEFAULT '' COMMENT '接货人电话',
                `warranty` VARCHAR(200) DEFAULT '' COMMENT '质保条款',
                `tax_note` VARCHAR(200) DEFAULT '' COMMENT '价格说明，如不含税不含运费',
                `bank_name` VARCHAR(200) DEFAULT '' COMMENT '乙方开户行',
                `bank_account` VARCHAR(100) DEFAULT '' COMMENT '乙方账号号码',
                `hotline` VARCHAR(50) DEFAULT '' COMMENT '技术支持热线',
                `terms` TEXT COMMENT '其他约定',
                `status` ENUM('draft','confirmed','executing','completed','terminated') NOT NULL DEFAULT 'draft',
                `sign_date` DATE DEFAULT NULL COMMENT '签约日期',
                `effective_date` DATE DEFAULT NULL COMMENT '生效日期',
                `expiry_date` DATE DEFAULT NULL COMMENT '到期日期',
                `attachment` VARCHAR(500) DEFAULT NULL COMMENT '盖章扫描件',
                `employee_id` INT DEFAULT 0 COMMENT '业务员',
                `remark` TEXT,
                `user_id` INT DEFAULT 0,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX `idx_customer` (`customer_id`),
                INDEX `idx_status` (`status`),
                INDEX `idx_quote` (`quote_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='销售合同'",
        'contract_payment_types_table' =>
            "CREATE TABLE IF NOT EXISTS `contract_payment_types` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `name` VARCHAR(100) NOT NULL COMMENT '付款方式名称',
                `code` VARCHAR(30) NOT NULL UNIQUE COMMENT '方式代码 full/deposit',
                `template` TEXT COMMENT '条款模板，支持 {total_amount} {deposit_amount} 等变量',
                `need_deposit` TINYINT NOT NULL DEFAULT 0 COMMENT '是否需填定金金额',
                `need_days` TINYINT NOT NULL DEFAULT 0 COMMENT '是否需填备货周期',
                `sort` INT NOT NULL DEFAULT 0,
                `status` TINYINT NOT NULL DEFAULT 1,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='合同付款方式'",
        // 用 INSERT IGNORE：新装库时 schema.sql 已预置，此处靠 code 唯一键自动跳过，不会重复
        'contract_payment_types_seed' =>
            "INSERT IGNORE INTO contract_payment_types (name, code, template, need_deposit, need_days, sort, status) VALUES
             ('全款发货', 'full', '甲方应支付合同全款 ¥{total_amount}（大写：{total_amount_cn}）。全款到达乙方指定账户后 {prep_days} 个工作日内备货完毕并安排发货。', 0, 1, 1, 1),
             ('定金+余款', 'deposit', '合同签订后甲方支付定金 ¥{deposit_amount}（大写：{deposit_amount_cn}），乙方收款后合同生效并安排备货；发货前甲方支付合同余款 ¥{balance_amount}（大写：{balance_amount_cn}），乙方收到后安排发货。', 1, 0, 2, 1)",
        'sales_quotes_contract_id' =>
            "ALTER TABLE sales_quotes
             ADD COLUMN IF NOT EXISTS contract_id INT DEFAULT NULL COMMENT '转出的合同ID'",
        // 报价转合同后需独立状态，否则只能复用 quoted（其标签为「已转订单」，含义不符）
        'sales_quotes_status_contracted' =>
            "ALTER TABLE sales_quotes MODIFY COLUMN `status` ENUM('draft','quoted','contracted','withdrawn') DEFAULT 'draft'",
        'sales_orders_contract_id' =>
            "ALTER TABLE sales_orders
             ADD COLUMN IF NOT EXISTS contract_id INT DEFAULT NULL COMMENT '来源合同ID'",
        // 合同双方信息：顶部甲乙信息 + 尾部签章区文本。
        // 四个块都是「默认自动联动生成、允许在合同编辑页改写」的自由文本，支持换行
        'sales_contracts_party_blocks' =>
            "ALTER TABLE sales_contracts
             ADD COLUMN IF NOT EXISTS party_a_info TEXT COMMENT '顶部甲方信息（默认联动客户，可改）',
             ADD COLUMN IF NOT EXISTS party_b_info TEXT COMMENT '顶部乙方信息（默认联动公司，可改）',
             ADD COLUMN IF NOT EXISTS party_a_sign TEXT COMMENT '甲方签章区文本（地址/联系人等合并，可换行）',
             ADD COLUMN IF NOT EXISTS party_b_sign TEXT COMMENT '乙方签章区文本（账号/开户行等合并，可换行）'",
        // 模板升级：签章区由「多个独立字段」改为「两个可自定义文本块」。
        // 用 REPLACE 精确替换旧片段——模板被手工改过、片段匹配不上时不会误伤，
        // 且 REPLACE 幂等（已含新占位符的模板再跑也不会变）
        'sales_contract_tpl_sign_a' =>
            "UPDATE print_templates SET content = REPLACE(content,
                '地址：{customer_address}<br>联系人：{customer_contact}<br>联系电话：{customer_phone}<br>签约日期：{sign_date}',
                '{party_a_sign}')
             WHERE type='sales_contract'",
        'sales_contract_tpl_sign_b' =>
            "UPDATE print_templates SET content = REPLACE(content,
                '账号号码：{bank_account}<br>开户行：{bank_name}<br>联系电话：{company_phone}<br>签约日期：{sign_date}',
                '{party_b_sign}')
             WHERE type='sales_contract'",
        // 签章标题已移进文本块的默认值里，模板里那句前缀要去掉，否则打印出来是两行标题。
        // 必须排在上面两条之后——先有了 {party_a_sign} 才匹配得上；幂等，重复执行无副作用
        'sales_contract_tpl_sign_title_a' =>
            "UPDATE print_templates SET content = REPLACE(content,
                '甲方（签章）：<br><br>{party_a_sign}', '{party_a_sign}')
             WHERE type='sales_contract'",
        'sales_contract_tpl_sign_title_b' =>
            "UPDATE print_templates SET content = REPLACE(content,
                '乙方（签章）：<br><br>{party_b_sign}', '{party_b_sign}')
             WHERE type='sales_contract'",
        // 存量合同数据升级：这四个块的默认值格式变了——顶部标签「单位名称：」改成
        // 「甲方：/乙方：」，签章块首行补上「甲方（签章）：」。
        // 只按开头特征命中明显是自动生成的内容，手工改过的不动（不匹配即跳过）；
        // 用 SUBSTRING 而非 REPLACE，避免正文里恰好也含「单位名称：」时被连带替换
        'sales_contracts_party_label_a' =>
            "UPDATE sales_contracts
             SET party_a_info = CONCAT('甲方：', SUBSTRING(party_a_info, CHAR_LENGTH('单位名称：') + 1))
             WHERE party_a_info LIKE '单位名称：%'",
        'sales_contracts_party_label_b' =>
            "UPDATE sales_contracts
             SET party_b_info = CONCAT('乙方：', SUBSTRING(party_b_info, CHAR_LENGTH('单位名称：') + 1))
             WHERE party_b_info LIKE '单位名称：%'",
        'sales_contracts_party_sign_title_a' =>
            "UPDATE sales_contracts SET party_a_sign = CONCAT('甲方（签章）：\n', party_a_sign)
             WHERE party_a_sign LIKE '地址：%'",
        'sales_contracts_party_sign_title_b' =>
            "UPDATE sales_contracts SET party_b_sign = CONCAT('乙方（签章）：\n', party_b_sign)
             WHERE party_b_sign LIKE '账号号码：%'",
        // 存量修复：早期「删了销售订单但合同没跟着回退」的合同会一直卡在执行中/已完成，
        // 既改不了也转不了单。这里按「已无任何有效订单」把它们退回已生效，并同步把
        // 来源报价单恢复成可编辑。
        // 必须用闭包而不是一条 UPDATE：报价单回退只在合同原本是 executing/completed 时
        // 才该做，一条 SQL 把合同状态改掉之后就区分不出它原来是什么状态了，会把
        // 「本来就只是已生效、从未转过订单」的合同对应的报价单也误改成 draft
        'sales_contracts_rollback_orphan' => function ($pdo) {
            $st = $pdo->query(
                "SELECT c.id, c.contract_no, c.quote_id
                 FROM sales_contracts c
                 WHERE c.status IN ('executing','completed')
                   AND NOT EXISTS (SELECT 1 FROM sales_orders o
                                   WHERE o.contract_id = c.id AND o.status <> 'cancelled')"
            );
            $updCt = $pdo->prepare("UPDATE sales_contracts SET status='confirmed' WHERE id=?");
            $updQt = $pdo->prepare("UPDATE sales_quotes SET status='draft' WHERE id=? AND status='contracted'");
            // 迁移也可能在无人登录的场合跑，取不到用户就不写业务日志，避免外键报错
            $uid = function_exists('get_user_id') ? intval(get_user_id()) : 0;
            foreach ($st->fetchAll() as $r) {
                $updCt->execute([$r['id']]);
                if (!empty($r['quote_id'])) $updQt->execute([$r['quote_id']]);
                if ($uid > 0) {
                    add_log($uid, 'update', 'sales_contract',
                        "存量修复：合同 {$r['contract_no']} 已无有效订单，状态回退为已生效（可再次编辑/转单），来源报价单恢复可编辑");
                }
            }
        },

        // ========== 库存调整（原「报损报溢」）升级 ==========
        // 目标：一行商品可以单独加、也可以单独减（不再整单统一方向）；支持「调整为 N 个」；
        // 盘盈要能填成本单价，否则库存价值会凭空多出来。
        // 明细 quantity 语义改为**有符号**：正数=加库存，负数=减库存。
        'loss_orders_type_mixed' =>
            "ALTER TABLE loss_orders MODIFY COLUMN `type` VARCHAR(20) NOT NULL DEFAULT 'loss' COMMENT 'loss=减 overflow=加 mixed=有加有减'",
        'loss_items_price' =>
            "ALTER TABLE loss_items ADD COLUMN price DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '调整成本单价'",
        'loss_items_target_qty' =>
            "ALTER TABLE loss_items ADD COLUMN target_qty DECIMAL(12,2) DEFAULT NULL COMMENT '调整为该数量（NULL=按增减量处理）'",
        'loss_items_actual_diff' =>
            "ALTER TABLE loss_items ADD COLUMN actual_diff DECIMAL(12,2) DEFAULT NULL COMMENT '确认时实际增减（正=加）'",
        // 老数据：报损单原本就是减库存 → 数量转负。报溢单保持正数。
        // 只跑一次（迁移按 key 记账），不会二次取负。
        'loss_items_signed_qty' =>
            "UPDATE loss_items SET quantity = -quantity
             WHERE loss_id IN (SELECT id FROM loss_orders WHERE type='loss')",
        // 老数据只存了 amount，把单价反算回来（数量已转符号，取绝对值）
        'loss_items_price_backfill' =>
            "UPDATE loss_items SET price = ROUND(ABS(amount) / NULLIF(ABS(quantity),0), 2)
             WHERE price = 0 AND ABS(quantity) > 0",
        // 老数据：已确认的单没有 actual_diff，用它自己的 quantity 补上（target_qty 老库必为 NULL）
        'loss_items_actual_diff_backfill' =>
            "UPDATE loss_items SET actual_diff = quantity WHERE actual_diff IS NULL",

        // ========== 盘点：实盘数允许留空 ==========
        // 隐患：建单时把所有商品的行都生成好、实盘数默认 0，只盘几个商品时
        // 其余行会被当成「实盘 0」把库存清零。改成「留空=未盘，不参与差异计算」。
        'check_items_actual_nullable' =>
            "ALTER TABLE check_items MODIFY COLUMN `actual_qty` DECIMAL(12,2) DEFAULT NULL COMMENT '实盘数量（NULL=未盘点，不参与差异）'",
        // 存量：未确认单里 actual_qty=0 且 diff_qty=0 的行是建单自动填的初始值，
        // 不代表「实盘为 0」→ 统一改回未盘。已确认的单不动。
        'check_items_uncounted_backfill' => function ($pdo) {
            $pdo->exec("UPDATE check_items ci
                        JOIN check_orders c ON c.id = ci.check_id
                        SET ci.actual_qty = NULL
                        WHERE c.status = 'draft' AND ci.actual_qty = 0 AND ci.diff_qty = 0");
        },

        // ========== 首页看板数据隔离：新增两个「数据范围」权限码 ==========
        // 新权限码默认谁都没有，而老角色原本是能看到全部数据的，直接收紧等于「功能消失」。
        // 所以按岗位一次性回填：admin 全给；finance 要核全公司应收/账龄，给 sales_view_all；
        // viewer（只读账号，一般是老板）两个都给；sales/warehouse/purchase 不给 —— 只看归属自己的客户。
        // 只执行一次（记录在 _migrations），之后管理员在「系统管理-角色权限」手工改动不会被覆盖回来。
        'roles_perm_dashboard_scope' => function ($pdo) {
            $grant = [
                'admin'   => ['crm_view_all', 'sales_view_all'],
                'finance' => ['sales_view_all'],
                'viewer'  => ['crm_view_all', 'sales_view_all'],
            ];
            $st = $pdo->query("SELECT id, name, permissions FROM roles");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $add = $grant[$r['name'] ?? ''] ?? null;
                if (!$add) continue;
                $perms = json_decode($r['permissions'] ?: '[]', true);
                if (!is_array($perms)) $perms = [];
                $changed = false;
                foreach ($add as $code) {
                    if (!in_array($code, $perms, true)) { $perms[] = $code; $changed = true; }
                }
                if ($changed) {
                    $pdo->prepare("UPDATE roles SET permissions=? WHERE id=?")
                        ->execute([json_encode($perms, JSON_UNESCAPED_UNICODE), $r['id']]);
                }
            }
        },

        // ========== 销售合同：乙方签章预设 ==========
        // 合同的「签章 · 乙方」是一整块自由文本（开户行/账号/户名怎么排都行），
        // 所以预设只存一个文本框，不拆字段；管理员维护，合同编辑页下拉一键填入。
        // is_default=1 的那条在新建合同时自动带出（各业务员第一次建合同不用手动选）。
        'contract_sign_presets_table' =>
            "CREATE TABLE IF NOT EXISTS `contract_sign_presets` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `name` VARCHAR(100) NOT NULL COMMENT '预设名称（下拉显示用）',
                `content` TEXT COMMENT '乙方签章文本（整块，支持换行）',
                `is_default` TINYINT NOT NULL DEFAULT 0 COMMENT '是否默认预设（新建合同时自动带出）',
                `sort` INT NOT NULL DEFAULT 0,
                `status` TINYINT NOT NULL DEFAULT 1,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='销售合同乙方签章预设'",

        // ========== 销售合同：去掉乙方开户行 / 账号号码 ==========
        // 账号信息改由「签章预设」整体带进 party_b_sign，不再单独录入，避免两处打架。
        // 用闭包：DROP COLUMN 在列已不存在时会报 1091，错误文案不含「already exists」，
        // 走字符串迁移的兜底会被当成失败、每次请求都重试一遍；先查 information_schema 才稳。
        'sales_contracts_drop_bank_cols' => function ($pdo) {
            $st = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_contracts'
                                   AND COLUMN_NAME IN ('bank_name','bank_account')");
            $st->execute();
            $exists = $st->fetchAll(PDO::FETCH_COLUMN);
            if (!$exists) return;
            // 逐列 DROP：不同 MySQL 版本对一次 DROP 多列里「其中一列不存在」的处理不一致
            foreach ($exists as $col) {
                $pdo->exec("ALTER TABLE sales_contracts DROP COLUMN `$col`");
            }
        },
        // 配套清理：合同打印模板里如果还留着这两个变量，前端替换表已没有对应键，
        // 打印出来会原样显示「{bank_name}」。用 REPLACE 抹掉（幂等，模板里没有则不变更）。
        'sales_contract_tpl_drop_bank_vars' =>
            "UPDATE print_templates
             SET content = REPLACE(REPLACE(content, '{bank_name}', ''), '{bank_account}', '')
             WHERE content LIKE '%{bank_name}%' OR content LIKE '%{bank_account}%'",

        // ========== 收款用途（定金/尾款/进度款/其他）==========
        // 收款备注是可自由填写的文本，拿它做「这笔钱是定金还是尾款」的统计不可靠，
        // 所以单独加一个受控字段；老数据为空，列表里按「—」显示，不影响既有流水。
        'receipts_purpose' =>
            "ALTER TABLE receipts
             ADD COLUMN IF NOT EXISTS purpose VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'deposit=定金 balance=尾款 progress=进度款 other=其他'",

        // ========== 退款红冲指向的原核销行 ==========
        // 退款不新增 receipts 主表记录（避免影响既有收款汇总口径），而是在同一张收款单下
        // 新增一条负数核销行，用 refund_of 指回被退的那一行，这样：
        //   1) 「这笔钱还剩多少没退」能精确算出来，支持同一笔多次部分退款；
        //   2) 退款的来龙去脉可查（预付池流水页、订单收款明细都按它串起来）。
        // 老数据 refund_of=0，表示原始核销行，不受影响。
        'receipt_allocations_refund_of' =>
            "ALTER TABLE receipt_allocations
             ADD COLUMN IF NOT EXISTS refund_of INT NOT NULL DEFAULT 0 COMMENT '退款红冲指向的原核销行ID，0=原始核销行'",

        // ========== 返款折让（2026-11-15）==========
        // 合同/报价对外必须显示全额，但实收 = 全额 − 回扣/返点。折让不进单据（单据零改动），
        // 而是在收款环节落一条 source='rebate' 的核销行：订单已收金额按「实收+折让」计 → 能到
        // 「已付全款」；现金统计按 receipts.amount（实收）不受虚增。折让行 remark 带理由留痕。
        'receipt_allocations_source' =>
            "ALTER TABLE receipt_allocations
             ADD COLUMN IF NOT EXISTS source VARCHAR(20) NOT NULL DEFAULT 'cash' COMMENT 'cash=实收核销 rebate=返款折让'",
        'receipts_rebate' =>
            "ALTER TABLE receipts
             ADD COLUMN IF NOT EXISTS rebate_amount DECIMAL(12,2) DEFAULT 0 COMMENT '返款折让合计（实收之外的核销部分，如客户回扣/返点）',
             ADD COLUMN IF NOT EXISTS rebate_reason VARCHAR(200) DEFAULT '' COMMENT '返款折让理由'",

        // ========== 返款折让申请（2026-11-15 方案三：填写权与生效权分离）==========
        // 销售经理（sales_receive 受限角色）登记收款时可以「申请」折让，但申请不落账——
        // 管理员在收款记录页审批（可改金额/理由），批准时生成一张 amount=0 的折让收款单
        // （bill_no 前缀 ZK）承载 source='rebate' 核销行，订单已收金额这时才加上折让。
        // 驳回则只留记录，订单维持差额。真金白银的收款部分（receipts.amount）全程不受审批影响。
        'receipt_rebate_applies_table' =>
            "CREATE TABLE IF NOT EXISTS `receipt_rebate_applies` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `receipt_id` INT NOT NULL DEFAULT 0 COMMENT '来源收款单ID（销售登记收款时一并提交），0=独立申请',
                `customer_id` INT NOT NULL DEFAULT 0 COMMENT '客户ID',
                `order_id` INT NOT NULL DEFAULT 0 COMMENT '核销的订单ID（折让必须挂订单）',
                `amount` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '申请折让金额',
                `reason` VARCHAR(200) DEFAULT '' COMMENT '申请理由',
                `status` VARCHAR(20) NOT NULL DEFAULT 'pending' COMMENT 'pending=待审 approved=已批准 rejected=已驳回',
                `approve_amount` DECIMAL(12,2) DEFAULT 0 COMMENT '批准时的最终金额（管理员可改）',
                `approve_reason` VARCHAR(200) DEFAULT '' COMMENT '批准时的最终理由（管理员可改）',
                `approve_remark` VARCHAR(500) DEFAULT '' COMMENT '审批备注/驳回原因',
                `rebate_receipt_id` INT NOT NULL DEFAULT 0 COMMENT '批准后生成的折让收款单ID',
                `apply_user_id` INT DEFAULT 0 COMMENT '申请人',
                `approve_user_id` INT DEFAULT 0 COMMENT '审批人',
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `approved_at` DATETIME DEFAULT NULL,
                INDEX `idx_status` (`status`),
                INDEX `idx_order` (`order_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        // ========== CRM 客户列表：置顶 / 标红（每人各自一套）==========
        // 标记存在中间表里而不是 customers 上：置顶是「我想先看谁」，属于个人视图，
        // 若写在 customers 上会变成全公司统一顺序，业务员之间互相挤位置。
        // 一个人对一个客户只有一行（uk_user_customer），重复置顶只是 UPDATE，不会堆积。
        'user_customer_flags_table' =>
            "CREATE TABLE IF NOT EXISTS `user_customer_flags` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NOT NULL COMMENT '操作人(users.id)，标记只对本人生效',
                `customer_id` INT NOT NULL COMMENT '客户ID',
                `is_pinned` TINYINT NOT NULL DEFAULT 0 COMMENT '是否置顶',
                `pinned_at` DATETIME DEFAULT NULL COMMENT '置顶时间，多个置顶之间按它排先后',
                `is_marked` TINYINT NOT NULL DEFAULT 0 COMMENT '是否标红',
                `marked_at` DATETIME DEFAULT NULL COMMENT '标红时间',
                `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uk_user_customer` (`user_id`, `customer_id`),
                KEY `idx_customer` (`customer_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='客户列表个人标记（置顶/标红）'",

        // ========== 收款用途：从硬编码数组改为管理员可维护 ==========
        // 原用途是写在 receive.php / order_view.php 里的两份硬编码数组（定金/尾款/进度款/其他），
        // 一次性交全款没有对应选项，而且改一次要同时改两处代码，迟早漂移。现在提到表里由管理员维护。
        // 预置的 code 沿用历史数据里已经在用的 deposit/balance/progress/other，老收款记录不会变成空值；
        // full（全款）是本次新增的，解决「一次性交全款没得选」。
        // 用闭包迁移是因为要「建表 + 灌预置数据」两步，单条 SQL 做不到幂等。
        'receipt_purposes_table' => function ($pdo) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `receipt_purposes` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `code` VARCHAR(20) NOT NULL COMMENT '用途代码，写入 receipts.purpose',
                `name` VARCHAR(50) NOT NULL COMMENT '显示名称',
                `sort` INT NOT NULL DEFAULT 0 COMMENT '排序，小的在前',
                `status` TINYINT NOT NULL DEFAULT 1 COMMENT '1=启用 0=停用（停用不下拉，但历史记录仍能显示名称）',
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uk_code` (`code`),
                KEY `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='收款用途（管理员可维护）'");
            // INSERT IGNORE + uk_code：重复执行不报错，也不会把管理员改过的名称覆盖回默认值
            // 押金（2026-10-26 新增）：设备出租业务会收押金。收款时必须和货款分开记两笔——
            // 客户一次性交 10 万货款 + 2 万押金，录成一笔 12 万就看不出哪部分是押金。
            // ⚠️ code 用 pledge 而【不是】deposit：deposit 已经被「定金」占用了
            //    （历史 receipts.purpose 里存的就是 deposit，撞了会让老定金记录显示成「押金」）。
            //    sort=50 排在「全款(40)」和「其他(90)」之间
            // INSERT IGNORE + uk_code：重复执行不报错，也不会把管理员改过的名称覆盖回默认值
            $pdo->exec("INSERT IGNORE INTO receipt_purposes (code, name, sort, status) VALUES
                ('deposit','定金',10,1),
                ('balance','尾款',20,1),
                ('progress','进度款',30,1),
                ('full','全款',40,1),
                ('pledge','押金',50,1),
                ('other','其他',90,1)");
        },

        // ========== 收款日期精确到分 ==========
        // receipts.receipt_date 原本是 DATE，只到天：同一天收多笔看不出先后，对账时也没法确认
        // 「这笔是上午还是下午到的」。改成 DATETIME 后老数据自动补 00:00:00。
        // 显示统一走 format_datetime_short()：00:00 的仍只显示日期（老数据观感不变），新的显示日期+时分。
        // ⚠️ 连带要求：按日期区间筛选必须改成「< 次日 0 点」（见 receive.php），
        //    否则 to=2026-10-23 会被当成 2026-10-23 00:00:00，当天所有带时分的收款全部筛不到。
        'receipts_receipt_date_datetime' =>
            "ALTER TABLE receipts MODIFY `receipt_date` DATETIME DEFAULT NULL COMMENT '收款日期时间（精确到分）'",

        // ========== 报价单 / 销售订单：带出租（押金）+ 含税税率 ==========
        // 背景：设备出租业务会有「押金」，客户有的要含税有的不要。以前单价×数量算完就完，
        // 含税得靠业务员自己按计算器改单价，改完单价又和价目表对不上。现在把税率和押金提成字段。
        //
        // 口径（2026-10-26 用户拍板，改动前先读这条注释）：
        //   行金额   = 数量 × 单价 × (1 + 税率)     ← 押金【不】参与
        //   总金额   = Σ 行金额（即价税合计）
        //   押金合计 = Σ (数量 × 单位押金)          ← 单独列示，【不计入】总金额
        // 押金不计入总额是刻意的：押金是要退还的（负债不是收入），计进 total_amount 会让
        // 订单应收虚高——客户交 10 万货款 + 2 万押金，系统显示「已收满」，退押金时订单又
        // 退回「未收满」，报表凭空多出 2 万应收缺口。所以押金只在界面上单列，不进财务口径。
        //
        // 每列单独一条迁移：一条 ALTER 加两列时，只要其中一列已存在整句就会失败，
        // 连带另一列也加不上；拆开后各自幂等，互不影响。
        'sales_quotes_has_rental' =>
            "ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS `has_rental` TINYINT NOT NULL DEFAULT 0 COMMENT '是否带出租：1=明细显示押金列'",
        'sales_quotes_tax_rate' =>
            "ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS `tax_rate` DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT '税率%，0=不含税'",
        'sales_quote_items_deposit_price' =>
            "ALTER TABLE sales_quote_items ADD COLUMN IF NOT EXISTS `deposit_price` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '单位押金，不计入 amount 与总金额'",
        // 销售订单同样加：报价单转订单时押金与税率要能一起带过去（用户 2026-10-26 选「要」），
        // 否则转出来的订单看不到押金构成，只能看到一个对不上的总额
        'sales_orders_has_rental' =>
            "ALTER TABLE sales_orders ADD COLUMN IF NOT EXISTS `has_rental` TINYINT NOT NULL DEFAULT 0 COMMENT '是否带出租：1=明细显示押金列'",
        'sales_orders_tax_rate' =>
            "ALTER TABLE sales_orders ADD COLUMN IF NOT EXISTS `tax_rate` DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT '税率%，0=不含税'",
        'sales_order_items_deposit_price' =>
            "ALTER TABLE sales_order_items ADD COLUMN IF NOT EXISTS `deposit_price` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '单位押金，不计入 amount 与总金额'",

        // ========== 销售出库单的税率（2026-10-27 补）==========
        // 加「含税」功能（2026-10-26）时只动了报价单与销售订单，**出库单没跟上**：
        // 出库单金额一直是数量×单价（不含税），而订单存的是价税合计（含税）。
        // 后果：100 万含税订单出的货，出库单只有 97 万。而出库单金额既进客户对账、
        // 又是首页销售统计与销售排行的数据源，长期比订单少一个税额
        // 存量出库单税率取默认 0，金额不需要回填（0 税时含税金额 == 原不含税金额）
        'sales_outstocks_tax_rate' =>
            "ALTER TABLE sales_outstocks ADD COLUMN IF NOT EXISTS `tax_rate` DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT '税率%，0=不含税。出库金额为含税金额，与来源销售订单同口径'",

        // ⚠️ 销售退货单**必须一起改**，否则会把对账算得更错：客户对账是「Σ出库 − Σ退货」，
        //    只把出库改成含税（100 万）、退货还是不含税（97 万），净额凭空多出一个税额。
        //    退税本来就该按含税金额退 —— 客户当初付的就是含税价
        'sales_returns_tax_rate' =>
            "ALTER TABLE sales_returns ADD COLUMN IF NOT EXISTS `tax_rate` DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT '税率%，0=不含税。退货金额为含税金额，与销售出库单同口径'",

        // ========== 打印模板：给已存在的模板补「押金」列与税率/押金摘要占位符 ==========
        // 模板 HTML 存在数据库里，只改 print_tpl.php 的初始化代码对**已入库**的模板无效
        // （那边是「按 name 查到就跳过」）。而用户服务器上模板早已存在，所以必须靠迁移升级。
        // 用闭包是因为要读-改-写，还要按模板内容做判断，一条 SQL 表达不了。
        'print_tpl_deposit_tax' => function ($pdo) {
            // 表还没建（首次访问详情页时才 ensure）就跳过：闭包迁移失败会记日志并下次重试，
            // 但这里不是真失败，直接返回更干净
            if (!$pdo->query("SHOW TABLES LIKE 'print_templates'")->fetchColumn()) return;

            // 三类都要升级：quote（报价单）、sales_contract（合同正文与其附件页）、sales_order（销售订单）
            $rows = $pdo->query("SELECT id, content FROM print_templates WHERE type IN ('quote','sales_contract','sales_order')")->fetchAll();
            $upd = $pdo->prepare("UPDATE print_templates SET content=? WHERE id=?");
            foreach ($rows as $t) {
                $c = (string)$t['content'];
                // 已经升级过（含「押金」字样）就不再动，避免重复插入、也保护用户自己改好的模板
                if (mb_strpos($c, '押金') !== false) continue;
                $orig = $c;

                // ① 在「金额」列前面插入「押金」列。只在找得到「金额」列时插——
                //    送货单类模板（不含单价金额）本来就不显示金额，不需要押金列
                $c2 = preg_replace('/(<th[^>]*>\s*金额\s*<\/th>)/u', '<th style="width:70px;">押金</th>$1', $c, 1);
                if ($c2 !== null && $c2 !== $c) {
                    // ② 表头多一列，tfoot 的 colspan 要跟着 +1，否则合计行会整体左移一格
                    $c2 = preg_replace_callback(
                        '/(<tfoot>[\s\S]*?colspan=")(\d+)(")/u',
                        function ($m) { return $m[1] . (intval($m[2]) + 1) . $m[3]; },
                        $c2, 1
                    );
                    $c = $c2;
                }

                // ③ 合计区下面加一行 {tax_summary}（货款/税额/价税合计/押金合计的摘要）。
                //    它是一个占位符而不是写死的表格：不含税、不带出租时前端会把它整个置空，
                //    老报价单打印出来不会多出一行「税额 0.00」
                if (mb_strpos($c, '{tax_summary}') === false) {
                    $c = preg_replace(
                        '/(\{total_amount_cn\}[\s\S]{0,120}?<\/div>)/u',
                        '$1<div style="padding:6px 16px;font-size:13px;border:1px solid #000;border-top:none;">{tax_summary}</div>',
                        $c, 1
                    ) ?: $c;
                }

                if ($c !== $orig) $upd->execute([$c, $t['id']]);
            }
        },

        // ========== 老合同的总金额补齐为「本单合计」（价税合计 + 押金）==========
        // 2026-10-26 用户拍板：合同上写的总金额要包含押金（客户实付 12 万）。
        // 新合同在创建时就按新口径写入（见 contract_form.php 的三处取数），
        // 但**已经存在的老合同**是当初按「价税合计」存的 10 万，不补就会出现这种矛盾：
        //   合同正文写着 10 万，而里面夹的附件报价单打印出来是 12 万
        //
        // ⚠️ 只更新「金额仍等于来源报价单的价税合计」的合同：那说明它是系统自动带出的、
        //    没被手工改过。手工改过金额的是用户有意为之，绝不能覆盖
        // 幂等：更新后金额 = 价税合计 + 押金；押金为 0 时前后相等，再跑一次也不变
        //
        // ⚠️ 定金/尾款**刻意不动**：定金是实际收到的钱，改它有财务风险；
        //    尾款 = 总额 - 定金 是在合同保存时算的，这里只补总额，
        //    「定金 + 尾款 ≠ 总额」的不一致由用户决定怎么处理（见回复里的说明）
        'contract_total_include_deposit' => function ($pdo) {
            // 字段可能还没加上（前面的迁移失败过时），直接 SQL 会整个迁移报错
            if (!$pdo->query("SHOW COLUMNS FROM sales_quote_items LIKE 'deposit_price'")->fetchColumn()) return;
            $rows = $pdo->query("SELECT c.id, q.total_amount + COALESCE((
                    SELECT SUM(i.quantity * i.deposit_price) FROM sales_quote_items i WHERE i.quote_id = q.id
                ), 0) AS grand
                FROM sales_contracts c INNER JOIN sales_quotes q ON q.id = c.quote_id
                WHERE c.quote_id > 0 AND ABS(c.total_amount - q.total_amount) < 0.01")->fetchAll();
            $upd = $pdo->prepare("UPDATE sales_contracts SET total_amount=? WHERE id=?");
            foreach ($rows as $r) {
                $upd->execute([round(floatval($r['grand']), 2), intval($r['id'])]);
            }
        },

        // ========== 商品自定义排序号 ==========
        // 2026-11-03 需求：商品管理里可以按自己的顺序展示/导出（部分分类的商品要排在一起），
        // 全系统共用同一套顺序；SKU 编码和主键 id 一律不动，只加一个独立的排序字段。
        //
        // 口径：**全表一条连续序号 1..N**，插入式重排（把商品插到第 k 位，原第 k 位及之后全部顺移）。
        // 之所以要连续而不是留间隔：留间隔迟早填满，填满后就没法再插了。
        //
        // ⚠️ 千万不要给 sort_order 加 UNIQUE 索引：重排是逐条 UPDATE 成 1..N，
        //    中间状态必然出现重复值，加了唯一键整个重排会直接报错。
        // ⚠️ 重排时写 updated_at=updated_at，避免把**所有商品**的「修改时间」刷成现在。
        'products_sort_order' => function ($pdo) {
            // 加字段（MySQL 5.7 不支持 ADD COLUMN IF NOT EXISTS，这里自己兜底）
            if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'sort_order'")->fetchColumn()) {
                try {
                    $pdo->exec("ALTER TABLE products ADD COLUMN sort_order INT NOT NULL DEFAULT 0 COMMENT '排序号（全表连续，越小越靠前）'");
                } catch (Exception $e) {
                    if (stripos($e->getMessage(), 'Duplicate') === false
                        && stripos($e->getMessage(), 'already exists') === false) {
                        throw $e;
                    }
                }
            }
            // 加索引（失败不影响功能，只是排序时多扫一点）
            try {
                $hasIdx = false;
                foreach ($pdo->query("SHOW INDEX FROM products")->fetchAll() as $ix) {
                    if (($ix['Key_name'] ?? '') === 'idx_sort_order') { $hasIdx = true; break; }
                }
                if (!$hasIdx) $pdo->exec("ALTER TABLE products ADD INDEX idx_sort_order (sort_order)");
            } catch (Exception $e) {
                error_log('products_sort_order index failed: ' . $e->getMessage());
            }
            // 只给还没排过序的商品赋值，接在现有最大值之后（按 id 升序，保持原有先后观感）
            // 幂等：中途失败重跑时，已赋值的商品不会被打乱
            $max = intval($pdo->query("SELECT COALESCE(MAX(sort_order),0) FROM products")->fetchColumn());
            $pend = $pdo->query("SELECT id FROM products WHERE sort_order=0 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
            if ($pend) {
                $upd = $pdo->prepare("UPDATE products SET sort_order=?, updated_at=updated_at WHERE id=?");
                foreach ($pend as $pid) { $upd->execute([++$max, intval($pid)]); }
            }
            // 全表压实成 1..N：兼容历史上删除过商品留下的空洞，
            // 也保证上线后第一次导出/列表的顺序与现在（按 id）完全一致
            $all = $pdo->query("SELECT id FROM products ORDER BY sort_order, id")->fetchAll(PDO::FETCH_COLUMN);
            $upd2 = $pdo->prepare("UPDATE products SET sort_order=?, updated_at=updated_at WHERE id=?");
            $i = 0;
            foreach ($all as $pid) { $upd2->execute([++$i, intval($pid)]); }
        },

        // ========== 销售单据归属移交（2026-11-04）==========
        // 新约定：管理员代建/移交单据时归属 = 指定的业务员（user_id = employee_id），
        // 不再是"谁登录归谁"。这里把存量里"管理员名下但指定了业务员"的历史单据
        // 一次性移交给业务员，否则业务员看不到自己名下的老单。
        // 三个 UPDATE 都是"条件修正"，重复执行不会造成二次改写（幂等）。
        // 出库单 employee_id 的口径也一并修正：以前存的是"操作人（登录人）"，
        // 现在统一改存业务员——销售排行（report/sales_rank.php）按它统计，
        // 不修的话管理员代建的出库业绩永远算在管理员头上。
        'fix_doc_owner_transfer' => function ($pdo) {
            // ⚠️ 角色判断走 users.role_id JOIN roles.name，不能写 users.role——
            //    users 表没有 role 字段，写错会导致本迁移每次请求都报 1054 重试、永不记账
            // 1) 报价：user_id 是管理员角色 且 指定了其他业务员 → 归属移交
            $pdo->exec("UPDATE sales_quotes q JOIN users u ON q.user_id=u.id
                JOIN roles r ON u.role_id=r.id
                SET q.user_id=q.employee_id
                WHERE r.name='admin' AND q.employee_id>0 AND q.employee_id<>q.user_id");
            // 2) 订单：同上
            $pdo->exec("UPDATE sales_orders o JOIN users u ON o.user_id=u.id
                JOIN roles r ON u.role_id=r.id
                SET o.user_id=o.employee_id
                WHERE r.name='admin' AND o.employee_id>0 AND o.employee_id<>o.user_id");
            // 3) 合同：同上
            $pdo->exec("UPDATE sales_contracts ct JOIN users u ON ct.user_id=u.id
                JOIN roles r ON u.role_id=r.id
                SET ct.user_id=ct.employee_id
                WHERE r.name='admin' AND ct.employee_id>0 AND ct.employee_id<>ct.user_id");
            // 4) 从订单出的出库单：employee_id / user_id 直接对齐订单
            //    （老数据 employee_id=操作人，业绩算错；user_id=操作人，业务员看不到）
            $pdo->exec("UPDATE sales_outstocks so JOIN sales_orders o ON so.order_id=o.id
                SET so.employee_id=o.employee_id, so.user_id=o.user_id
                WHERE so.order_id>0 AND o.employee_id>0
                  AND (so.employee_id<>o.employee_id OR so.user_id<>o.user_id)");
            // 5) 手工出库单（没关联订单）：管理员代建且指定了业务员的，归属移交
            $pdo->exec("UPDATE sales_outstocks so JOIN users u ON so.user_id=u.id
                JOIN roles r ON u.role_id=r.id
                SET so.user_id=so.employee_id
                WHERE so.order_id=0 AND r.name='admin'
                  AND so.employee_id>0 AND so.employee_id<>so.user_id");
        },

        // ========== 单据费用明细 + 整单优惠（2026-11-04）==========
        // 背景：以前想加运费/安装费只能建一个假商品挂进明细，结果出库时按明细逐行验库存
        // （outstock.php 的库存校验），假商品没库存直接卡死出库；塞虚拟库存又会每单扣一次假库存，
        // 把库存流水和商品排行全搞脏。所以费用必须走独立表，不进 *_items。
        //
        // 口径（用户 2026-11-04 拍板）：
        //   货款小计 goods   = Σ(数量×单价)                ← 不含费用
        //   商品税额 tax     = Σ round(qty×price×(1+税率)) − goods
        //   商品价税合计     = goods + tax                  ← 原来的 sum['total']
        //   费用合计 fees    = Σ doc_fees.amount            ← 含税，填多少算多少，不再乘税率
        //   整单优惠 disc    = discount_amount              ← 只减商品部分，不超过 goods+tax
        //   应收总计 total   = goods + tax + fees − disc    ← 写进 *_amount，收款核销读它
        //   押金合计 deposit = Σ(数量×单位押金)             ← 不参与费用、不参与优惠
        //   本单合计 grand   = total + deposit
        //
        // 费用项目做成表（管理员维护），仿 receipt_purposes 那套：停用不删，历史单据仍显示原名。
        // 差旅费/食宿费预置但 status=0 —— 单列给客户看容易被砍价，遇到「甲方承担差旅」的项目再启用。
        'fee_items_table' => function ($pdo) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `fee_items` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `code` VARCHAR(20) NOT NULL COMMENT '费用代码',
                `name` VARCHAR(50) NOT NULL COMMENT '显示名称，写入 doc_fees.fee_name 快照',
                `sort` INT NOT NULL DEFAULT 0 COMMENT '排序，小的在前',
                `status` TINYINT NOT NULL DEFAULT 1 COMMENT '1=启用 0=停用（停用不在下拉里，历史单据仍能显示）',
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uk_code` (`code`),
                KEY `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='费用项目（管理员可维护）'");
            // INSERT IGNORE + uk_code：重复执行不报错，也不会把管理员改过的名称覆盖回默认值
            $pdo->exec("INSERT IGNORE INTO fee_items (code, name, sort, status) VALUES
                ('freight','运费',10,1),
                ('install','安装费',20,1),
                ('debug','调试费',30,1),
                ('training','培训费',40,1),
                ('hoist','吊装费',50,1),
                ('spare','备件费',60,1),
                ('travel','差旅费',70,0),
                ('board','食宿费',80,0),
                ('other','其他费用',90,1)");
        },

        // 单据费用明细。doc_type 取值：quote / order / outstock / contract
        // fee_name 存的是**名称快照**而不是外键：管理员以后改项目名，历史单据仍是当时的名字
        'doc_fees_table' => function ($pdo) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `doc_fees` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `doc_type` VARCHAR(20) NOT NULL COMMENT '单据类型 quote/order/outstock/contract',
                `doc_id` INT NOT NULL COMMENT '单据ID',
                `fee_name` VARCHAR(50) NOT NULL COMMENT '费用名称快照',
                `amount` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '金额（向客户收取，含税口径）',
                `cost` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '实际成本（内部毛利核算用，选填）',
                `remark` VARCHAR(200) DEFAULT '' COMMENT '备注',
                `sort` INT NOT NULL DEFAULT 0 COMMENT '排序',
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_doc` (`doc_type`, `doc_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='单据费用明细（运费/安装费/调试费…）'");
        },

        // 费用实际成本（2026-12-01 口径B升级）：毛利 = 不含税货款 − 优惠 − 采购 + Σ(费用收入−费用成本)。
        // 存量表单独 ALTER（CREATE TABLE IF NOT EXISTS 对已存在的表不生效）
        'doc_fees_cost' =>
            "ALTER TABLE doc_fees ADD COLUMN IF NOT EXISTS `cost` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '实际成本（内部毛利核算用，选填）'",

        // 整单优惠 + 费用打印方式。每列单独一条迁移：一条 ALTER 加多列时只要一列已存在整句就失败
        'sales_quotes_discount_amount' =>
            "ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '整单优惠（正数=减免额，只减商品部分）'",
        'sales_quotes_discount_reason' =>
            "ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS `discount_reason` VARCHAR(100) DEFAULT '' COMMENT '优惠原因'",
        // 报价单打印：1=费用逐项列 0=只显示费用合计一行（按单存，同客户有的要明细有的不要）
        'sales_quotes_fee_print_mode' =>
            "ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS `fee_print_mode` TINYINT NOT NULL DEFAULT 1 COMMENT '费用打印方式：1=逐项 0=合计一行'",
        'sales_orders_discount_amount' =>
            "ALTER TABLE sales_orders ADD COLUMN IF NOT EXISTS `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '整单优惠（正数=减免额，只减商品部分）'",
        'sales_orders_discount_reason' =>
            "ALTER TABLE sales_orders ADD COLUMN IF NOT EXISTS `discount_reason` VARCHAR(100) DEFAULT '' COMMENT '优惠原因'",
        // 出库单也要带：否则出库金额与订单金额对不上（这条口径之前因为税率差已经吃过一次亏）
        'sales_outstocks_discount_amount' =>
            "ALTER TABLE sales_outstocks ADD COLUMN IF NOT EXISTS `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '整单优惠（正数=减免额，只减商品部分）'",
        'sales_outstocks_discount_reason' =>
            "ALTER TABLE sales_outstocks ADD COLUMN IF NOT EXISTS `discount_reason` VARCHAR(100) DEFAULT '' COMMENT '优惠原因'",
        // 业务类型（2026-11-28 方案C）：抵账/非销售出库不计销售额——
        // 货照出、应收照常核销（收款走返款折让），但看板本月销售/今日经营状况、销售排名等统计排除
        'sales_outstocks_biz_type' =>
            "ALTER TABLE sales_outstocks ADD COLUMN IF NOT EXISTS `biz_type` VARCHAR(20) NOT NULL DEFAULT 'normal' COMMENT '业务类型：normal=正常销售 barter=抵账出库（不计销售额）'",

        // 给「系统默认」打印模板补 {fee_rows} / {discount_row}（只动 is_default=1，用户自建模板不碰）。
        // 做法：在第一个 </table>（即明细表结束）后面插入两个占位符。INSERT() + LOCATE() 只插一次，
        // 且 WHERE 里限定 NOT LIKE '%{fee_rows}%'，重复执行不会叠加。
        'print_tpl_fee_placeholders' => function ($pdo) {
            try {
                $pdo->exec("UPDATE print_templates
                    SET content = INSERT(content, LOCATE('</table>', content) + LENGTH('</table>'), 0, '{fee_rows}{discount_row}')
                    WHERE is_default = 1
                      AND type IN ('sales_quote','sales_order','sales_outstock','sales_contract')
                      AND content LIKE '%{items}%'
                      AND content LIKE '%{total_amount}%'
                      AND content LIKE '%</table>%'
                      AND content NOT LIKE '%{fee_rows}%'");
            } catch (Exception $e) {
                // print_templates 还没建（全新安装第一屏）时忽略，页面自己会 ensure + 种默认模板
            }
        },

        // ========== 报价单/订单「场地情况」（2026-11-06）==========
        // 业务员自由填写的该客户场地基本情况（textarea），仅系统内显示，
        // 不进打印模板、不进 Excel 导出。报价转订单/合同转订单时随单带过去。
        'sales_quotes_site_condition' =>
            "ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS site_condition TEXT COMMENT '场地情况（业务员自由填写，仅系统内显示，不进打印/导出）'",
        'sales_orders_site_condition' =>
            "ALTER TABLE sales_orders ADD COLUMN IF NOT EXISTS site_condition TEXT COMMENT '场地情况（来自报价单，转单时带入）'",

        // ========== 报价单「带采购」（2026-11-09）==========
        // 勾选后明细显示采购价/采购金额列（内部参考，不打印不进 PDF，Excel 导出可见）。
        // 采购价是商品档案定价的快照（只读），毛利 = 价税合计 − 优惠 − 采购合计。
        'sales_quotes_has_purchase' =>
            "ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS has_purchase TINYINT NOT NULL DEFAULT 0 COMMENT '是否带采购：1=明细显示采购价/采购金额列（内部参考，不打印）'",
        'sales_quote_items_purchase_price' =>
            "ALTER TABLE sales_quote_items ADD COLUMN IF NOT EXISTS purchase_price DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '单位采购价快照（带出商品档案，只读，仅内部参考不打印）'",

        // 「带采购」上线前的历史明细没有采购价快照（全是 0），导致老报价单的采购合计 /
        // 预计毛利都算成 0。上线时商品档案采购价从未调整过，这里一次性用当前档案价回填；
        // 回填后该列就是快照，之后商品再调价不会影响老单据（编辑老单时保留 POST 里的快照）
        //
        // ⚠️ v2（2026-11-09 当天）：第一轮回填（sales_quote_items_purchase_backfill）跑完
        // 之后，旧版保存逻辑在「取消勾选带采购再保存」时会把行采购价清零，导致一部分单据
        // 又变回 0。改成 v2 强制再执行一次（幂等：只补 purchase_price 为 0 的行）
        'sales_quote_items_purchase_backfill_v2' => function ($pdo) {
            // 字段还没加上就跳过，等上面那条迁移重试成功后再跑
            $hasCol = $pdo->query("SHOW COLUMNS FROM sales_quote_items LIKE 'purchase_price'")->fetchColumn();
            if (!$hasCol) return;
            $pdo->exec(
                "UPDATE sales_quote_items i
                   INNER JOIN products p ON p.id = i.product_id
                    SET i.purchase_price = p.purchase_price
                  WHERE (i.purchase_price IS NULL OR i.purchase_price = 0)
                    AND p.purchase_price > 0"
            );
        },

        // ========== 税额算法「价外/价内」按单据可选（2026-11-10）==========
        // 1=价外税（现行）：含税 = 不含税 × (1+税率)；2=价内税（"含 X 个点"）：含税 = 不含税 ÷ (1−税率)。
        // 报价→合同→订单→出库→退货 全链一致：合同金额照抄报价（无独立算法），
        // 合同转订单时经 quote_id 继承报价的 tax_mode；出库/退货跟随订单（对账 Σ出库−Σ退货）。
        // 老单据默认 1（价外），金额永不变化。合同表不加字段——它没有独立金额口径。
        'sales_quotes_tax_mode' =>
            "ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS tax_mode TINYINT NOT NULL DEFAULT 1 COMMENT '税额算法：1=价外税 ×(1+税率) 2=价内税 ÷(1−税率)'",
        'sales_orders_tax_mode' =>
            "ALTER TABLE sales_orders ADD COLUMN IF NOT EXISTS tax_mode TINYINT NOT NULL DEFAULT 1 COMMENT '税额算法：1=价外税 ×(1+税率) 2=价内税 ÷(1−税率)，转单时继承来源报价单'",
        'sales_outstocks_tax_mode' =>
            "ALTER TABLE sales_outstocks ADD COLUMN IF NOT EXISTS tax_mode TINYINT NOT NULL DEFAULT 1 COMMENT '税额算法：1=价外税 2=价内税，从订单出库时跟随订单'",
        'sales_returns_tax_mode' =>
            "ALTER TABLE sales_returns ADD COLUMN IF NOT EXISTS tax_mode TINYINT NOT NULL DEFAULT 1 COMMENT '税额算法：1=价外税 2=价内税，需与原出库单同口径（对账 Σ出库−Σ退货）'",

        // ========== 费用明细是否计税（2026-11-10，方案 A：单据级开关，默认不计）==========
        // 0=现行口径：费用是"含税填多少算多少"，直接进合计、不拆税额；
        // 1=费用行填的是不含税价：按本单税率+税额算法（tax_mode）算成含税，费用税额并入税额行。
        // 默认 0 —— 老单据金额永不变化（费用行没有"当时是否计税"标记，自动计税会让老单重存时金额自己涨）。
        // 退货单没有费用明细，不加字段
        'sales_quotes_fee_tax' =>
            "ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS fee_tax TINYINT NOT NULL DEFAULT 0 COMMENT '费用明细是否计税：1=费用按单据税率/算法算含税并入税额，0=含税原值直加（老单据默认）'",
        'sales_orders_fee_tax' =>
            "ALTER TABLE sales_orders ADD COLUMN IF NOT EXISTS fee_tax TINYINT NOT NULL DEFAULT 0 COMMENT '费用明细是否计税：1=费用按单据税率/算法算含税并入税额，0=含税原值直加，转单时继承来源报价单'",
        'sales_outstocks_fee_tax' =>
            "ALTER TABLE sales_outstocks ADD COLUMN IF NOT EXISTS fee_tax TINYINT NOT NULL DEFAULT 0 COMMENT '费用明细是否计税：1=费用按单据税率/算法算含税并入税额，0=含税原值直加，从订单出库时跟随订单'",

        // ========== 乙方主体预设：报价单抬头（2026-11-13）==========
        // 「乙方签章预设」升级为「乙方主体预设」：同一套预设两种取法——
        // 报价单右上角只取公司名+地址（报价模板只有 {company_name}/{company_address} 两个占位符），
        // 合同签章仍取 content 整块（户名/账号/开户行原样打印）。
        // 两列为空时（老预设）报价单回落 system_settings，行为与改造前一致。
        'contract_sign_presets_company_name' =>
            "ALTER TABLE contract_sign_presets ADD COLUMN IF NOT EXISTS company_name VARCHAR(200) NOT NULL DEFAULT '' COMMENT '报价单抬头：公司名称'",
        'contract_sign_presets_company_address' =>
            "ALTER TABLE contract_sign_presets ADD COLUMN IF NOT EXISTS company_address VARCHAR(500) NOT NULL DEFAULT '' COMMENT '报价单抬头：公司地址'",

        // ========== 报价单：自选打印模板 / 乙方主体预设（2026-11-13）==========
        // 存在单据上而不是只在前端临时选，是为了「转合同后附件版式与抬头一致」。
        // NULL = 走原有规则（模板按名称取、抬头取系统设置），老单据零变化。
        'sales_quotes_print_tpl_id' =>
            "ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS print_tpl_id INT DEFAULT NULL COMMENT '打印/导出PDF使用的模板ID（NULL=按默认规则取）'",
        'sales_quotes_sign_preset_id' =>
            "ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS sign_preset_id INT DEFAULT NULL COMMENT '乙方主体预设ID（NULL=默认预设，再回落系统设置）'",

        // ========== 订单出库主体（2026-11-17）==========
        // 背景：报价单选了乙方主体预设（A 公司），报价不转合同、直接转订单后，
        // 出库单打印抬头仍取系统设置的 B 公司 —— 主体在「报价→订单」这一环断了。
        // 合同链路是拷贝定格的（转合同时预设已写进 party_b_*），订单链路补同款做法：
        // 转单时把预设 id 拷到订单上，出库单打印按订单的预设覆盖公司名/地址。
        // NULL = 不指定（手工订单/没选预设），打印回落系统设置，老单据零变化。
        'sales_orders_sign_preset_id' =>
            "ALTER TABLE sales_orders ADD COLUMN IF NOT EXISTS sign_preset_id INT DEFAULT NULL COMMENT '出库主体预设ID（NULL=回落系统设置公司）'",
        // 一次性回填：历史订单按「报价单.order_id」反查来源报价的预设补写。
        // 已转合同的报价同样有 sign_preset_id（合同转单用的同一份），两条业务路径一起覆盖。
        // 只补 NULL 的行，重复执行无害；作为独立迁移 key 记账，只跑一次
        'sales_orders_sign_preset_backfill' =>
            "UPDATE sales_orders o
             JOIN sales_quotes q ON q.order_id = o.id AND q.sign_preset_id IS NOT NULL
             SET o.sign_preset_id = q.sign_preset_id
             WHERE o.sign_preset_id IS NULL",

        // ========== 合同甲方签约主体（2026-11-13）==========
        // 客户资料有 type（individual/company）和 company（公司名称）两个字段：
        // 企业客户转合同时默认用「公司名称」签约、个人客户用「客户名称」，表单里可下拉切换。
        // 存的是文本快照；空 = 老合同，显示回落客户名称，行为不变。
        'sales_contracts_party_a_name' =>
            "ALTER TABLE sales_contracts ADD COLUMN IF NOT EXISTS party_a_name VARCHAR(200) DEFAULT '' COMMENT '甲方签约主体名称（企业客户默认公司名称，空=回落客户名称）'",

        // ========== 合同盖章扫描件多文件（2026-11-14）==========
        // attachment 从单路径 VARCHAR(500) 改为 TEXT 存 JSON 数组 [{path,name,time},...]：
        // 支持多个附件、保留上传原始文件名；读取侧 contract_attachments() 兼容老的单路径字符串。
        // MODIFY 本身幂等（已是 TEXT 再执行一次无害），不依赖 ADD COLUMN 兜底
        'sales_contracts_attachment_json' =>
            "ALTER TABLE sales_contracts MODIFY attachment TEXT DEFAULT NULL COMMENT '盖章扫描件（JSON数组：path/name/time）'",

        // ========== 角色权限点补齐（2026-11-13）==========
        // 背景：schema 预置的角色 JSON 是老版本快照，后来新增的权限码（报价/合同/出库细分/收款登记/查看码等）
        // 老库角色都没有——库管点不了「出库」按钮、销售看不到报价/合同菜单。JSON 数组没法用纯 SQL 追加（兼容 5.6），
        // 用闭包在 PHP 里补。只增不删：用户手动勾过的权限一律原样保留。
        'role_permission_sets_2026_11_13' => function ($pdo) {
            $adds = [
                // 超级管理员：刷成全集（admin 在 check_permission 里短路放行，JSON 平时不生效，
                // 但防止把 admin 用户改绑其它角色/将来短路逻辑调整时出现权限真空）
                1 => null,
                // 库管：出库执行（订单页「出库」按钮、出库页新增）+ 查看全部出库单——库管本职
                2 => ['sales_outstock_create', 'sales_outstock_all'],
                // 销售：报价/合同（新功能）+ 收款登记
                4 => ['sales_quote', 'sales_contract', 'sales_receive'],
                // 只读用户：补齐全部查看类权限码 + readonly 开关本身
                // （没有 readonly 码拦截不生效；勾上它=能看一切、改不了任何东西）
                6 => ['dashboard', 'product_view', 'warehouse_view', 'customer_view', 'supplier_view',
                      'sales_quote', 'sales_contract', 'sales_order', 'sales_outstock', 'sales_return', 'sales_reconcile',
                      'purchase_order', 'purchase_instock', 'purchase_return', 'purchase_reconcile',
                      'inventory_view', 'inventory_log',
                      'finance_arpay', 'finance_receive', 'finance_payment', 'finance_aging',
                      'report_sales', 'report_purchase', 'report_inventory', 'report_performance', 'report_io',
                      'system_logs', 'readonly'],
            ];
            $allPerms = array_keys(perm_code_list());
            $st = $pdo->query("SELECT id, permissions FROM roles");
            $upd = $pdo->prepare("UPDATE roles SET permissions=? WHERE id=?");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rid = intval($row['id']);
                if (!array_key_exists($rid, $adds)) continue;
                if ($adds[$rid] === null) {
                    // admin：直接重写为全集（不是追加）——老 JSON 里残留的废弃模块码
                    // （purchase/sales/inventory/finance/report/system）一并清掉
                    $upd->execute([json_encode($allPerms, JSON_UNESCAPED_UNICODE), $rid]);
                    continue;
                }
                $perms = json_decode($row['permissions'] ?: '[]', true);
                if (!is_array($perms)) $perms = [];
                foreach ($adds[$rid] as $p) {
                    if (!in_array($p, $perms, true)) $perms[] = $p;   // 只增不删
                }
                $upd->execute([json_encode($perms, JSON_UNESCAPED_UNICODE), $rid]);
            }
        },

        // ========== 业务回收站（2026-12-12，一期：CRM 客户 + 跟进）==========
        // 与 install/schema.sql 同步；active 用 NULL 让同一对象可多轮删除/恢复，同时阻止重复 pending。
        'recycle_bin_table' =>
            "CREATE TABLE IF NOT EXISTS `recycle_bin` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `object_type` VARCHAR(40) NOT NULL COMMENT 'customer/followup（二期扩展销售单据）',
                `object_id` INT NOT NULL COMMENT '原记录ID',
                `object_title` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '列表显示标题',
                `original_no` VARCHAR(100) NOT NULL DEFAULT '' COMMENT '原客户编码/原单号，降级恢复时记录',
                `snapshot_json` MEDIUMTEXT NOT NULL COMMENT '主表+子表+关联状态快照',
                `file_manifest` TEXT COMMENT '附件隔离清单 JSON',
                `deleted_by` INT NOT NULL DEFAULT 0,
                `deleted_by_name` VARCHAR(50) NOT NULL DEFAULT '',
                `deleted_at` DATETIME NOT NULL,
                `source` VARCHAR(100) NOT NULL DEFAULT '' COMMENT '删除入口',
                `ip_address` VARCHAR(50) NOT NULL DEFAULT '',
                `status` ENUM('pending','restored','purged') NOT NULL DEFAULT 'pending',
                `active` TINYINT NULL DEFAULT 1 COMMENT '1=待恢复；恢复/清空后置 NULL',
                `restored_by` INT DEFAULT NULL,
                `restored_at` DATETIME DEFAULT NULL,
                `restore_report` TEXT,
                `purged_by` INT DEFAULT NULL,
                `purged_at` DATETIME DEFAULT NULL,
                UNIQUE KEY `uk_active` (`object_type`, `object_id`, `active`),
                KEY `idx_status_time` (`status`, `deleted_at`),
                KEY `idx_type` (`object_type`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='业务回收站'",

        // ========== 销售列表业务日期索引（2026-12-12）==========
        // 报价 quote_date / 合同 sign_date 原来没有索引；按区间筛选时数据多了会全表扫。
        // 用闭包先查 SHOW INDEX，避免新库 schema 已有索引时重复 ADD 报错。
        'sales_doc_date_indexes' => function ($pdo) {
            $wanted = [
                'sales_quotes'    => ['idx_quote_date', 'quote_date'],
                'sales_contracts' => ['idx_sign_date', 'sign_date'],
            ];
            foreach ($wanted as $table => $def) {
                try {
                    $has = false;
                    foreach ($pdo->query("SHOW INDEX FROM `{$table}`")->fetchAll() as $ix) {
                        if (($ix['Key_name'] ?? '') === $def[0]) { $has = true; break; }
                    }
                    if (!$has) {
                        $pdo->exec("ALTER TABLE `{$table}` ADD INDEX {$def[0]} ({$def[1]})");
                    }
                } catch (Exception $e) {
                    error_log("sales_doc_date_indexes {$table} failed: " . $e->getMessage());
                }
            }
        },

        // ========== 看板月度区间索引（2026-12-14）==========
        // 看板已把 MONTH()/YEAR()/DATE() 改成 >=/< 半开区间，WHERE 用得上索引。
        // MySQL 5.7 不支持 ADD INDEX IF NOT EXISTS，沿用 SHOW INDEX 先查后加的幂等写法。
        'dashboard_date_range_indexes' => function ($pdo) {
            $wanted = [
                'purchase_instocks'  => [['idx_status_date',      '`status`, `instock_date`']],
                'sales_outstocks'    => [['idx_status_date',      '`status`, `outstock_date`']],
                'customers'          => [['idx_status_created',   '`status`, `created_at`']],
                'customer_followups' => [['idx_created_customer', '`created_at`, `customer_id`']],
            ];
            foreach ($wanted as $table => $defs) {
                try {
                    $exists = [];
                    foreach ($pdo->query("SHOW INDEX FROM `{$table}`")->fetchAll() as $ix) {
                        $exists[$ix['Key_name'] ?? ''] = true;
                    }
                    foreach ($defs as $def) {
                        if (isset($exists[$def[0]])) continue;
                        $pdo->exec("ALTER TABLE `{$table}` ADD INDEX {$def[0]} ({$def[1]})");
                    }
                } catch (Exception $e) {
                    error_log("dashboard_date_range_indexes {$table} failed: " . $e->getMessage());
                }
            }
        },
    ];
    
    // 执行未完成的迁移
    $count = 0;
    $pending = 0;
    foreach ($migrations as $key => $sql) {
        if (isset($executed[$key])) continue;
        $pending++;
        
        try {
            // 迁移值可以是 SQL 字符串，也可以是闭包——有些数据修复一条 SQL 表达不了
            if ($sql instanceof Closure) {
                $sql($pdo);
            } else {
                // MySQL 5.7 不支持 ADD COLUMN IF NOT EXISTS，用 try-catch 兜底
                $pdo->exec($sql);
            }
            $pdo->prepare("INSERT INTO _migrations (migration_key) VALUES (?)")->execute([$key]);
            $count++;
        } catch (Exception $e) {
            // 闭包迁移用不了「去掉 IF NOT EXISTS 重试」那套兜底，失败就记日志、下次再试
            if ($sql instanceof Closure) {
                error_log("Migration [$key] failed: " . $e->getMessage());
                continue;
            }
            // 列/表已存在时忽略错误（兼容不支持 IF NOT EXISTS 的 MySQL 版本）
            $isDuplicate = (stripos($e->getMessage(), 'Duplicate') !== false 
                || stripos($e->getMessage(), 'already exists') !== false);

            // 官方 MySQL 不支持 "ADD COLUMN IF NOT EXISTS"（MariaDB 才支持），
            // 报语法错误时去掉 IF NOT EXISTS 再重试一次，保证字段一定能加上
            if (!$isDuplicate
                && stripos($e->getMessage(), 'syntax') !== false
                && stripos($sql, 'ADD COLUMN') !== false
                && stripos($sql, 'IF NOT EXISTS') !== false) {
                try {
                    $pdo->exec(str_ireplace('IF NOT EXISTS', '', $sql));
                    $isDuplicate = true;
                } catch (Exception $e2) {
                    if (stripos($e2->getMessage(), 'Duplicate') !== false
                        || stripos($e2->getMessage(), 'already exists') !== false) {
                        $isDuplicate = true;
                    } else {
                        error_log("Migration [$key] retry failed: " . $e2->getMessage());
                    }
                }
            }

            if ($isDuplicate) {
                // 表/列已存在视为迁移完成，标记已执行
                try {
                    $pdo->prepare("INSERT IGNORE INTO _migrations (migration_key) VALUES (?)")->execute([$key]);
                } catch (Exception $ignored) {}
            } else {
                // 其他错误：记录日志，不标记已执行（下次会重试）
                error_log("Migration [$key] failed: " . $e->getMessage());
            }
        }
    }
    
    if ($count > 0) {
        error_log("Migrations executed: $count new schema changes applied.");
    }
    // 只有“零待办”才写标记：失败迁移不记账，下次请求必须继续重试。
    if ($pending === 0) @file_put_contents($marker, $sig);
    $done = true;
}
