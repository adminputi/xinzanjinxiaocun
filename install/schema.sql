-- ============================================
-- 进销存管理系统 数据库结构
-- ============================================

-- 角色表
CREATE TABLE IF NOT EXISTS `roles` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(50) NOT NULL,
    `description` VARCHAR(255) DEFAULT '',
    `permissions` TEXT COMMENT 'JSON格式权限列表',
    `status` TINYINT DEFAULT 1,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 用户表
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(50) NOT NULL UNIQUE,
    `password` VARCHAR(255) NOT NULL,
    `real_name` VARCHAR(50) DEFAULT '',
    `email` VARCHAR(100) DEFAULT '',
    `phone` VARCHAR(20) DEFAULT '',
    `role_id` INT DEFAULT 0,
    `status` TINYINT DEFAULT 1,
    `last_login` DATETIME DEFAULT NULL,
    `login_ip` VARCHAR(45) DEFAULT '',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 操作日志
CREATE TABLE IF NOT EXISTS `operation_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT DEFAULT 0,
    `action` VARCHAR(50) DEFAULT '',
    `module` VARCHAR(50) DEFAULT '',
    `content` TEXT,
    `ip_address` VARCHAR(45) DEFAULT '',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_user` (`user_id`),
    INDEX `idx_module` (`module`),
    INDEX `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 商品分类
CREATE TABLE IF NOT EXISTS `product_categories` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `parent_id` INT DEFAULT 0,
    `sort_order` INT DEFAULT 0,
    `status` TINYINT DEFAULT 1,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 单位
CREATE TABLE IF NOT EXISTS `units` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(50) NOT NULL,
    `status` TINYINT DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `units` (`name`) VALUES ('个'),('箱'),('件'),('套'),('千克'),('克'),('吨'),('米'),('升'),('包'),('瓶'),('桶');

-- 商品表
CREATE TABLE IF NOT EXISTS `products` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sku` VARCHAR(100) NOT NULL UNIQUE COMMENT 'SKU编码',
    `name` VARCHAR(200) NOT NULL,
    `category_id` INT DEFAULT 0,
    `unit_id` INT DEFAULT 0,
    `spec` VARCHAR(100) DEFAULT '' COMMENT '规格',
    `barcode` VARCHAR(100) DEFAULT '' COMMENT '条码',
    `purchase_price` DECIMAL(12,2) DEFAULT 0 COMMENT '采购价',
    `sale_price` DECIMAL(12,2) DEFAULT 0 COMMENT '销售价',
    `min_stock` DECIMAL(12,2) DEFAULT 0 COMMENT '最低库存预警',
    `max_stock` DECIMAL(12,2) DEFAULT 0 COMMENT '最高库存',
    `image` VARCHAR(255) DEFAULT '',
    `remark` TEXT,
    `description` TEXT COMMENT '商品描述（用于产品项目方案单打印）',
    `sort_order` INT NOT NULL DEFAULT 0 COMMENT '排序号（全表连续，越小越靠前；不打印不导出）',
    `status` TINYINT DEFAULT 1,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_category` (`category_id`),
    INDEX `idx_sku` (`sku`),
    INDEX `idx_name` (`name`),
    INDEX `idx_sort_order` (`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 商品图片表
CREATE TABLE IF NOT EXISTS `product_images` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `product_id` INT NOT NULL,
    `image_url` VARCHAR(500) NOT NULL,
    `sort_order` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 仓库表
CREATE TABLE IF NOT EXISTS `warehouses` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `code` VARCHAR(50) DEFAULT '',
    `address` VARCHAR(255) DEFAULT '',
    `manager` VARCHAR(50) DEFAULT '',
    `phone` VARCHAR(20) DEFAULT '',
    `status` TINYINT DEFAULT 1,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `warehouses` (`name`, `code`) VALUES ('主仓库', 'MAIN');

-- 供应商表
CREATE TABLE IF NOT EXISTS `suppliers` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(50) DEFAULT '' COMMENT '供应商编码',
    `name` VARCHAR(200) NOT NULL,
    `contact` VARCHAR(50) DEFAULT '',
    `phone` VARCHAR(30) DEFAULT '',
    `email` VARCHAR(100) DEFAULT '',
    `address` VARCHAR(255) DEFAULT '',
    `bank_name` VARCHAR(100) DEFAULT '',
    `bank_account` VARCHAR(50) DEFAULT '',
    `tax_no` VARCHAR(50) DEFAULT '',
    `remark` TEXT,
    `status` TINYINT DEFAULT 1,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 客户表
CREATE TABLE IF NOT EXISTS `customers` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(50) DEFAULT '' COMMENT '客户编码',
    `name` VARCHAR(200) NOT NULL,
    `type` ENUM('individual','company') DEFAULT 'company',
    `contact` VARCHAR(50) DEFAULT '',
    `phone` VARCHAR(30) DEFAULT '',
    `email` VARCHAR(100) DEFAULT '',
    `address` VARCHAR(255) DEFAULT '',
    `wechat` VARCHAR(50) DEFAULT '' COMMENT '微信号',
    `company` VARCHAR(200) DEFAULT '' COMMENT '公司名称',
    `level` TINYINT DEFAULT 0 COMMENT '客户等级',
    `source_id` INT DEFAULT NULL COMMENT '客户来源ID',
    `owner_id` INT DEFAULT NULL COMMENT '归属业务经理(users.id)',
    `in_pool` TINYINT DEFAULT 0 COMMENT '是否在公海',
    `pooled_at` DATETIME DEFAULT NULL COMMENT '归入公海时间',
    `last_followed_at` DATETIME DEFAULT NULL COMMENT '最后跟进时间',
    `intention` ENUM('高','中','低') DEFAULT NULL COMMENT '意向程度',
    `intended_product` VARCHAR(200) DEFAULT '' COMMENT '意向产品',
    `developed_at` DATE DEFAULT NULL COMMENT '开发日期',
    `created_by` INT DEFAULT NULL COMMENT '创建人(users.id)',
    `initial_balance` DECIMAL(12,2) DEFAULT 0 COMMENT '期初应收',
    `remark` TEXT,
    `status` TINYINT DEFAULT 1,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_owner` (`owner_id`),
    INDEX `idx_pool` (`in_pool`),
    INDEX `idx_follow` (`last_followed_at`),
    INDEX `idx_phone` (`phone`),
    INDEX `idx_status_created` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 库存表
CREATE TABLE IF NOT EXISTS `inventory` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `product_id` INT NOT NULL,
    `warehouse_id` INT NOT NULL,
    `quantity` DECIMAL(12,2) DEFAULT 0,
    `avg_cost` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '移动加权平均成本',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_product_warehouse` (`product_id`, `warehouse_id`),
    INDEX `idx_warehouse` (`warehouse_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 库存变动记录
CREATE TABLE IF NOT EXISTS `inventory_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `product_id` INT NOT NULL,
    `warehouse_id` INT NOT NULL,
    `change_quantity` DECIMAL(12,2) DEFAULT 0 COMMENT '变动数量(正=入库,负=出库)',
    `current_quantity` DECIMAL(12,2) DEFAULT 0 COMMENT '变动后数量',
    `type` VARCHAR(30) NOT NULL DEFAULT 'in' COMMENT 'in/out/transfer_in/transfer_out/check/loss',
    `bill_no` VARCHAR(100) DEFAULT '' COMMENT '单据编号',
    `bill_type` VARCHAR(50) DEFAULT '' COMMENT '单据类型',
    `user_id` INT DEFAULT 0,
    `remark` TEXT,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_product` (`product_id`),
    INDEX `idx_warehouse` (`warehouse_id`),
    INDEX `idx_bill` (`bill_no`),
    INDEX `idx_type` (`type`),
    INDEX `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 采购订单
CREATE TABLE IF NOT EXISTS `purchase_orders` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_no` VARCHAR(100) NOT NULL UNIQUE COMMENT '单据编号',
    `supplier_id` INT DEFAULT 0,
    `warehouse_id` INT DEFAULT 0,
    `total_amount` DECIMAL(12,2) DEFAULT 0,
    `paid_amount` DECIMAL(12,2) DEFAULT 0 COMMENT '已付金额',
    `pay_status` VARCHAR(20) NOT NULL DEFAULT 'unpaid' COMMENT '付款状态：unpaid/partial/paid',
    `status` ENUM('draft','confirmed','received','partial','completed','cancelled') DEFAULT 'draft',
    `order_date` DATE DEFAULT NULL,
    `expected_date` DATE DEFAULT NULL,
    `employee_id` INT DEFAULT 0 COMMENT '采购员',
    `remark` TEXT,
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_supplier` (`supplier_id`),
    INDEX `idx_status` (`status`),
    INDEX `idx_date` (`order_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 采购订单明细
CREATE TABLE IF NOT EXISTS `purchase_order_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `order_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `quantity` DECIMAL(12,2) DEFAULT 0,
    `price` DECIMAL(12,2) DEFAULT 0,
    `amount` DECIMAL(12,2) DEFAULT 0,
    `received_qty` DECIMAL(12,2) DEFAULT 0 COMMENT '已入库数量',
    `remark` VARCHAR(500) DEFAULT NULL COMMENT '行备注',
    INDEX `idx_order` (`order_id`),
    INDEX `idx_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 采购入库单
CREATE TABLE IF NOT EXISTS `purchase_instocks` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_no` VARCHAR(100) NOT NULL UNIQUE,
    `order_id` INT DEFAULT 0 COMMENT '关联采购订单',
    `supplier_id` INT DEFAULT 0,
    `warehouse_id` INT DEFAULT 0,
    `total_amount` DECIMAL(12,2) DEFAULT 0,
    `status` ENUM('draft','confirmed','cancelled') DEFAULT 'draft',
    `instock_date` DATE DEFAULT NULL,
    `employee_id` INT DEFAULT 0,
    `remark` TEXT,
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_supplier` (`supplier_id`),
    INDEX `idx_order` (`order_id`),
    INDEX `idx_date` (`instock_date`),
    INDEX `idx_status_date` (`status`, `instock_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 采购入库明细
CREATE TABLE IF NOT EXISTS `purchase_instock_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `instock_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `quantity` DECIMAL(12,2) DEFAULT 0,
    `price` DECIMAL(12,2) DEFAULT 0,
    `amount` DECIMAL(12,2) DEFAULT 0,
    INDEX `idx_instock` (`instock_id`),
    INDEX `idx_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 采购退货单
CREATE TABLE IF NOT EXISTS `purchase_returns` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_no` VARCHAR(100) NOT NULL UNIQUE,
    `supplier_id` INT DEFAULT 0,
    `warehouse_id` INT DEFAULT 0,
    `total_amount` DECIMAL(12,2) DEFAULT 0,
    `status` ENUM('draft','confirmed','cancelled') DEFAULT 'draft',
    `return_date` DATE DEFAULT NULL,
    `employee_id` INT DEFAULT 0,
    `remark` TEXT,
    `cancel_reason` VARCHAR(255) DEFAULT '' COMMENT '撤销原因',
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_supplier` (`supplier_id`),
    INDEX `idx_date` (`return_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 采购退货明细
CREATE TABLE IF NOT EXISTS `purchase_return_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `return_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `quantity` DECIMAL(12,2) DEFAULT 0,
    `price` DECIMAL(12,2) DEFAULT 0,
    `amount` DECIMAL(12,2) DEFAULT 0,
    INDEX `idx_return` (`return_id`),
    INDEX `idx_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 销售报价单
CREATE TABLE IF NOT EXISTS `sales_quotes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_no` VARCHAR(100) NOT NULL UNIQUE,
    `customer_id` INT DEFAULT 0,
    `total_amount` DECIMAL(12,2) DEFAULT 0,
    `status` ENUM('draft','quoted','contracted','withdrawn') DEFAULT 'draft',
    `order_id` INT DEFAULT NULL COMMENT '关联的销售订单ID',
    `contract_id` INT DEFAULT NULL COMMENT '转出的销售合同ID',
    `quote_date` DATE DEFAULT NULL,
    `has_rental` TINYINT NOT NULL DEFAULT 0 COMMENT '是否带出租：1=明细显示押金列',
    `has_purchase` TINYINT NOT NULL DEFAULT 0 COMMENT '是否带采购：1=明细显示采购价/采购金额列（内部参考，不打印）',
    `tax_rate` DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT '税率%，0=不含税；行金额按 tax_mode 换算',
    `tax_mode` TINYINT NOT NULL DEFAULT 1 COMMENT '税额算法：1=价外税 ×(1+税率) 2=价内税 ÷(1−税率)',
    `fee_tax` TINYINT NOT NULL DEFAULT 0 COMMENT '费用明细是否计税：1=费用按单据税率/算法算含税并入税额，0=含税原值直加（老单据默认）',
    `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '整单优惠（正数=减免额，只减商品部分）',
    `discount_reason` VARCHAR(100) DEFAULT '' COMMENT '优惠原因',
    `fee_print_mode` TINYINT NOT NULL DEFAULT 1 COMMENT '费用打印方式：1=逐项 0=合计一行',
    `employee_id` INT DEFAULT 0 COMMENT '业务员',
    `site_condition` TEXT COMMENT '场地情况（业务员自由填写，仅系统内显示，不进打印/导出）',
    `print_tpl_id` INT DEFAULT NULL COMMENT '打印/导出PDF使用的模板ID（NULL=按默认规则取）',
    `sign_preset_id` INT DEFAULT NULL COMMENT '乙方主体预设ID（NULL=默认预设，再回落系统设置）',
    `remark` TEXT,
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_customer` (`customer_id`),
    INDEX `idx_status` (`status`),
    INDEX `idx_user` (`user_id`),
    INDEX `idx_quote_date` (`quote_date`),
    INDEX `idx_order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 销售报价明细
CREATE TABLE IF NOT EXISTS `sales_quote_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `quote_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `quantity` DECIMAL(12,2) DEFAULT 0,
    `price` DECIMAL(12,2) DEFAULT 0,
    `amount` DECIMAL(12,2) DEFAULT 0,
    `deposit_price` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '单位押金，单独列示，不计入 amount 与总金额',
    `purchase_price` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '单位采购价快照（带出商品档案，只读，仅内部参考不打印）',
    `remark` VARCHAR(500) DEFAULT NULL COMMENT '行备注',
    INDEX `idx_quote` (`quote_id`),
    INDEX `idx_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 销售订单
CREATE TABLE IF NOT EXISTS `sales_orders` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_no` VARCHAR(100) NOT NULL UNIQUE,
    `customer_id` INT DEFAULT 0,
    `warehouse_id` INT DEFAULT 0,
    `total_amount` DECIMAL(12,2) DEFAULT 0,
    `received_amount` DECIMAL(12,2) DEFAULT 0 COMMENT '已收金额',
    `pay_status` VARCHAR(20) NOT NULL DEFAULT 'unpaid' COMMENT '收款状态：unpaid/partial/paid',
    `status` ENUM('draft','confirmed','shipped','partial','completed','cancelled') DEFAULT 'draft',
    `order_date` DATE DEFAULT NULL,
    `delivery_date` DATE DEFAULT NULL,
    `employee_id` INT DEFAULT 0 COMMENT '业务员',
    `site_condition` TEXT COMMENT '场地情况（来自报价单，转单时带入）',
    `remark` TEXT,
    `cancel_reason` VARCHAR(500) DEFAULT NULL COMMENT '取消原因',
    `has_rental` TINYINT NOT NULL DEFAULT 0 COMMENT '是否带出租：1=明细显示押金列（由来源报价单带入）',
    `tax_rate` DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT '税率%，0=不含税；行金额按 tax_mode 换算',
    `tax_mode` TINYINT NOT NULL DEFAULT 1 COMMENT '税额算法：1=价外税 ×(1+税率) 2=价内税 ÷(1−税率)，转单时继承来源报价单',
    `fee_tax` TINYINT NOT NULL DEFAULT 0 COMMENT '费用明细是否计税：1=费用算含税并入税额，0=含税原值直加，转单时继承来源报价单',
    `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '整单优惠（正数=减免额，只减商品部分）',
    `discount_reason` VARCHAR(100) DEFAULT '' COMMENT '优惠原因',
    `contract_id` INT DEFAULT NULL COMMENT '来源销售合同ID',
    `sign_preset_id` INT DEFAULT NULL COMMENT '出库主体预设ID（NULL=回落系统设置公司，报价转单时带入）',
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_customer` (`customer_id`),
    INDEX `idx_status` (`status`),
    INDEX `idx_date` (`order_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 销售订单明细
CREATE TABLE IF NOT EXISTS `sales_order_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `order_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `quantity` DECIMAL(12,2) DEFAULT 0,
    `price` DECIMAL(12,2) DEFAULT 0,
    `amount` DECIMAL(12,2) DEFAULT 0,
    `shipped_qty` DECIMAL(12,2) DEFAULT 0 COMMENT '已出库数量',
    `deposit_price` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '单位押金，单独列示，不计入 amount 与总金额',
    `remark` VARCHAR(500) DEFAULT NULL COMMENT '行备注',
    INDEX `idx_order` (`order_id`),
    INDEX `idx_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 销售出库单
CREATE TABLE IF NOT EXISTS `sales_outstocks` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_no` VARCHAR(100) NOT NULL UNIQUE,
    `order_id` INT DEFAULT 0 COMMENT '关联销售订单',
    `customer_id` INT DEFAULT 0,
    `warehouse_id` INT DEFAULT 0,
    `total_amount` DECIMAL(12,2) DEFAULT 0,
    `pay_status` ENUM('paid_full','paid_deposit','unpaid') DEFAULT 'unpaid' COMMENT '收款状态',
    `pay_remark` TEXT COMMENT '收款备注',
    `pay_updated_at` DATETIME DEFAULT NULL COMMENT '收款状态变更时间',
    `status` ENUM('draft','confirmed','cancelled') DEFAULT 'draft',
    `outstock_date` DATE DEFAULT NULL,
    `employee_id` INT DEFAULT 0,
    `receiver_name` VARCHAR(50) DEFAULT '' COMMENT '接货人员',
    `receiver_phone` VARCHAR(30) DEFAULT '' COMMENT '接货人电话',
    `salesperson_name` VARCHAR(50) DEFAULT '' COMMENT '业务员名称',
    `salesperson_phone` VARCHAR(30) DEFAULT '' COMMENT '业务员电话',
    `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '整单优惠（正数=减免额，只减商品部分）',
    `discount_reason` VARCHAR(100) DEFAULT '' COMMENT '优惠原因',
    `tax_rate` DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT '税率%，0=不含税。出库金额为含税金额，与来源销售订单同口径',
    `tax_mode` TINYINT NOT NULL DEFAULT 1 COMMENT '税额算法：1=价外税 ×(1+税率) 2=价内税 ÷(1−税率)，从订单出库时跟随订单',
    `fee_tax` TINYINT NOT NULL DEFAULT 0 COMMENT '费用明细是否计税：1=费用算含税并入税额，0=含税原值直加，从订单出库时跟随订单',
    `biz_type` VARCHAR(20) NOT NULL DEFAULT 'normal' COMMENT '业务类型：normal=正常销售 barter=抵账出库（不计销售额）',
    `remark` TEXT,
    `cancel_reason` VARCHAR(500) DEFAULT NULL COMMENT '撤销原因',
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_customer` (`customer_id`),
    INDEX `idx_order` (`order_id`),
    INDEX `idx_date` (`outstock_date`),
    INDEX `idx_status_date` (`status`, `outstock_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 销售出库明细
CREATE TABLE IF NOT EXISTS `sales_outstock_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `outstock_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `quantity` DECIMAL(12,2) DEFAULT 0,
    `price` DECIMAL(12,2) DEFAULT 0,
    `amount` DECIMAL(12,2) DEFAULT 0,
    `remark` VARCHAR(500) DEFAULT NULL COMMENT '行备注',
    INDEX `idx_outstock` (`outstock_id`),
    INDEX `idx_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 费用项目（管理员可维护，仿 receipt_purposes：停用不删，历史单据仍显示原名）
CREATE TABLE IF NOT EXISTS `fee_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(20) NOT NULL COMMENT '费用代码',
    `name` VARCHAR(50) NOT NULL COMMENT '显示名称',
    `sort` INT NOT NULL DEFAULT 0 COMMENT '排序，小的在前',
    `status` TINYINT NOT NULL DEFAULT 1 COMMENT '1=启用 0=停用',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_code` (`code`),
    KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='费用项目（管理员可维护）';

-- 单据费用明细（运费/安装费/调试费…）：不进商品明细，不影响库存
CREATE TABLE IF NOT EXISTS `doc_fees` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='单据费用明细';

-- 销售退货单
CREATE TABLE IF NOT EXISTS `sales_returns` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_no` VARCHAR(100) NOT NULL UNIQUE,
    `customer_id` INT DEFAULT 0,
    `warehouse_id` INT DEFAULT 0,
    `total_amount` DECIMAL(12,2) DEFAULT 0,
    `status` ENUM('draft','confirmed','cancelled') DEFAULT 'draft',
    `return_date` DATE DEFAULT NULL,
    `employee_id` INT DEFAULT 0,
    `tax_rate` DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT '税率%，0=不含税。退货金额为含税金额，与销售出库单同口径',
    `tax_mode` TINYINT NOT NULL DEFAULT 1 COMMENT '税额算法：1=价外税 ×(1+税率) 2=价内税 ÷(1−税率)，需与原出库单同口径',
    `remark` TEXT,
    `cancel_reason` VARCHAR(255) DEFAULT '' COMMENT '撤销原因',
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_customer` (`customer_id`),
    INDEX `idx_date` (`return_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 销售退货明细
CREATE TABLE IF NOT EXISTS `sales_return_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `return_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `quantity` DECIMAL(12,2) DEFAULT 0,
    `price` DECIMAL(12,2) DEFAULT 0,
    `amount` DECIMAL(12,2) DEFAULT 0,
    INDEX `idx_return` (`return_id`),
    INDEX `idx_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 调拨单
CREATE TABLE IF NOT EXISTS `transfers` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_no` VARCHAR(100) NOT NULL UNIQUE,
    `from_warehouse_id` INT DEFAULT 0,
    `to_warehouse_id` INT DEFAULT 0,
    `status` ENUM('draft','confirmed','cancelled') DEFAULT 'draft',
    `transfer_date` DATE DEFAULT NULL,
    `employee_id` INT DEFAULT 0,
    `remark` TEXT,
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_from` (`from_warehouse_id`),
    INDEX `idx_to` (`to_warehouse_id`),
    INDEX `idx_date` (`transfer_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 调拨明细
CREATE TABLE IF NOT EXISTS `transfer_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `transfer_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `quantity` DECIMAL(12,2) DEFAULT 0,
    INDEX `idx_transfer` (`transfer_id`),
    INDEX `idx_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 盘点单
CREATE TABLE IF NOT EXISTS `check_orders` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_no` VARCHAR(100) NOT NULL UNIQUE,
    `warehouse_id` INT DEFAULT 0,
    `status` ENUM('draft','confirmed','cancelled') DEFAULT 'draft',
    `check_date` DATE DEFAULT NULL,
    `employee_id` INT DEFAULT 0,
    `remark` TEXT,
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_warehouse` (`warehouse_id`),
    INDEX `idx_date` (`check_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 盘点明细
CREATE TABLE IF NOT EXISTS `check_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `check_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `book_qty` DECIMAL(12,2) DEFAULT 0 COMMENT '账面数量',
    `actual_qty` DECIMAL(12,2) DEFAULT 0 COMMENT '实盘数量',
    `diff_qty` DECIMAL(12,2) DEFAULT 0 COMMENT '差异',
    `remark` VARCHAR(255) DEFAULT '',
    INDEX `idx_check` (`check_id`),
    INDEX `idx_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 报损报溢单
CREATE TABLE IF NOT EXISTS `loss_orders` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_no` VARCHAR(100) NOT NULL UNIQUE,
    `warehouse_id` INT DEFAULT 0,
    `type` ENUM('loss','overflow') DEFAULT 'loss' COMMENT '报损/报溢',
    `status` ENUM('draft','confirmed','cancelled') DEFAULT 'draft',
    `order_date` DATE DEFAULT NULL,
    `employee_id` INT DEFAULT 0,
    `remark` TEXT,
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_warehouse` (`warehouse_id`),
    INDEX `idx_date` (`order_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 报损报溢明细
CREATE TABLE IF NOT EXISTS `loss_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `loss_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `quantity` DECIMAL(12,2) DEFAULT 0,
    `price` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '调整成本单价',
    `target_qty` DECIMAL(12,2) DEFAULT NULL COMMENT '调整为该数量（NULL=按增减量处理）',
    `actual_diff` DECIMAL(12,2) DEFAULT NULL COMMENT '确认时实际增减（正=加）',
    `amount` DECIMAL(12,2) DEFAULT 0 COMMENT '金额',
    `reason` VARCHAR(255) DEFAULT '',
    INDEX `idx_loss` (`loss_id`),
    INDEX `idx_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 收款记录
CREATE TABLE IF NOT EXISTS `receipts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_no` VARCHAR(100) NOT NULL UNIQUE,
    `customer_id` INT DEFAULT 0,
    `amount` DECIMAL(12,2) DEFAULT 0,
    `pay_method` ENUM('cash','bank','wechat','alipay','other') DEFAULT 'bank',
    `purpose` VARCHAR(20) NOT NULL DEFAULT '' COMMENT '收款用途：deposit=定金 balance=尾款 progress=进度款 other=其他',
    `rebate_amount` DECIMAL(12,2) DEFAULT 0 COMMENT '返款折让合计（实收之外的核销部分，如客户回扣/返点）',
    `rebate_reason` VARCHAR(200) DEFAULT '' COMMENT '返款折让理由',
    `order_id` INT DEFAULT 0 COMMENT '关联订单ID',
    `status` VARCHAR(20) NOT NULL DEFAULT 'confirmed' COMMENT 'confirmed=有效 cancelled=已作废',
    `cancel_reason` VARCHAR(500) DEFAULT NULL COMMENT '作废原因',
    `receipt_date` DATETIME DEFAULT NULL COMMENT '收款日期时间（精确到分），与 migration 的 receipts_receipt_date_datetime 保持一致',
    `related_bill_no` VARCHAR(100) DEFAULT '' COMMENT '关联单据',
    `remark` TEXT,
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_customer` (`customer_id`),
    INDEX `idx_date` (`receipt_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 付款记录
CREATE TABLE IF NOT EXISTS `payments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_no` VARCHAR(100) NOT NULL UNIQUE,
    `supplier_id` INT DEFAULT 0,
    `amount` DECIMAL(12,2) DEFAULT 0,
    `pay_method` ENUM('cash','bank','wechat','alipay','other') DEFAULT 'bank',
    `order_id` INT DEFAULT 0 COMMENT '关联采购订单ID',
    `status` VARCHAR(20) NOT NULL DEFAULT 'confirmed' COMMENT 'confirmed=有效 cancelled=已作废',
    `cancel_reason` VARCHAR(500) DEFAULT NULL COMMENT '作废原因',
    `payment_date` DATE DEFAULT NULL,
    `related_bill_no` VARCHAR(100) DEFAULT '' COMMENT '关联单据',
    `remark` TEXT,
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_supplier` (`supplier_id`),
    INDEX `idx_date` (`payment_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ========== CRM 模块 ==========

-- 客户来源
CREATE TABLE IF NOT EXISTS `customer_sources` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `sort_order` INT DEFAULT 0,
    `status` TINYINT DEFAULT 1,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `customer_sources` (`name`, `sort_order`) VALUES
('推流', 1), ('分配', 2), ('淘宝', 3), ('抖音', 4), ('微信', 5), ('转介绍', 6), ('展会', 7), ('其他', 8);

-- 跟进记录
CREATE TABLE IF NOT EXISTS `customer_followups` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `customer_id` INT NOT NULL,
    `user_id` INT NOT NULL COMMENT '跟进人',
    `follow_type` ENUM('电话','微信','面谈','拜访','短信','邮件','其他') DEFAULT '电话',
    `content` TEXT NOT NULL COMMENT '跟进内容',
    `attachment` VARCHAR(500) DEFAULT '' COMMENT '附件路径',
    `attachment_name` VARCHAR(255) DEFAULT '' COMMENT '附件原始文件名',
    `next_follow_at` DATETIME DEFAULT NULL COMMENT '计划下次跟进时间',
    `result` ENUM('待跟进','有意向','已成交','无意向') DEFAULT '待跟进',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT NULL COMMENT '最后修改时间',
    `updated_by` INT DEFAULT NULL COMMENT '最后修改人ID',
    INDEX `idx_customer` (`customer_id`),
    INDEX `idx_user` (`user_id`),
    INDEX `idx_next` (`next_follow_at`),
    INDEX `idx_created` (`created_at`),
    INDEX `idx_created_customer` (`created_at`, `customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 客户转移记录
CREATE TABLE IF NOT EXISTS `customer_transfer_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `customer_id` INT NOT NULL,
    `from_user_id` INT DEFAULT NULL COMMENT '原归属(NULL=公海)',
    `to_user_id` INT DEFAULT NULL COMMENT '新归属(NULL=公海)',
    `action` VARCHAR(50) NOT NULL DEFAULT '' COMMENT 'to_pool/claim/assign/transfer',
    `operator_id` INT NOT NULL COMMENT '操作人',
    `remark` VARCHAR(500) DEFAULT '',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_customer` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 打印模板
CREATE TABLE IF NOT EXISTS `print_templates` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `type` VARCHAR(30) NOT NULL DEFAULT 'sales_order' COMMENT '模板类型：sales_order/sales_outstock/purchase_order/purchase_instock/quote/product_catalog',
    `content` TEXT COMMENT 'HTML模板内容',
    `is_default` TINYINT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 系统设置
CREATE TABLE IF NOT EXISTS `system_settings` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `setting_key` VARCHAR(100) NOT NULL UNIQUE,
    `setting_value` TEXT,
    `description` VARCHAR(255) DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`, `description`) VALUES
('captcha_enabled', '0', '登录验证码开关：1开启/0关闭'),
('crm_pool_days', '30', '公海自动回收天数：多久不跟进自动归入公海（0=关闭）'),
('crm_claim_hours', '72', '认领后未跟进强制回收小时数：认领后几小时内不写跟进强制放回公海（0=关闭）'),
('crm_pool_last_check', '', '公海回收最后一次检查时间'),
-- 2026-11-12 全新安装修复：modules/system/settings.php 会直接读这些键，缺失时 PHP 8 抛
-- 「Undefined array key」并把警告文本拼进 input 的 value 属性（授权服务器配置区曾显示乱码）。
-- ⚠️ site_name 故意不预置：settings.php 用 `?? SITE_NAME` 回落到 install 时填写的常量，
--    预置成空串会覆盖常量、页面显示为空
('company_name', '', '公司名称（打印/导出抬头）'),
('company_address', '', '公司地址（打印抬头）'),
('company_phone', '', '公司电话（打印抬头）'),
('low_stock_days', '30', '低库存预警天数'),
('items_per_page', '20', '列表每页条数'),
('timezone', 'Asia/Shanghai', '系统时区（PHP 时区标识符）'),
('print_tracking_code', '1', '打印是否带溯源码：1开启/0关闭'),
('allow_negative_stock', '0', '是否允许负库存：1允许/0禁止'),
('auth_server_url', 'http://auth.92q.net/', '授权服务器地址'),
('auth_api_key', '', '授权服务器 API Key'),
('auth_api_secret', '', '授权服务器 API Secret');

-- 插入默认角色
INSERT IGNORE INTO `roles` (`id`, `name`, `description`, `permissions`) VALUES 
-- admin：perm_code_list() 全集（鉴权时短路放行，此 JSON 仅兜底：防 admin 用户改绑其它角色时出现权限真空）
(1, 'admin', '超级管理员', '["dashboard","master_data","product_view","product_edit","product_category","warehouse_view","customer_view","customer_edit","supplier_view","supplier_edit","warehouse_edit","purchase_order","purchase_instock","purchase_return","purchase_reconcile","sales_quote","sales_contract","sales_order","sales_outstock","sales_return","sales_reconcile","print_template","sales_outstock_create","sales_outstock_undo","sales_outstock_all","sales_receive","inventory_view","inventory_log","transfer_manage","check_manage","loss_manage","finance_arpay","finance_receive","finance_payment","finance_aging","report_sales","report_purchase","report_inventory","report_performance","report_io","system_users","system_roles","system_logs","system_settings","system_init","readonly","crm_customer_view","crm_customer_edit","crm_pool_claim","crm_pool_manage","crm_followup_view","crm_followup_add","crm_followup_edit","crm_source_manage","crm_report","crm_setting","tracking_view","tracking_edit","tracking_status","tracking_all","crm_view_all","sales_view_all"]'),
(2, 'warehouse', '仓库人员', '["dashboard","inventory_view","inventory_log","transfer_manage","check_manage","loss_manage","product_view","sales_outstock_create","sales_outstock_all"]'),
(3, 'purchase', '采购人员', '["dashboard","purchase_order","purchase_instock","purchase_return","purchase_reconcile","product_view","supplier_view"]'),
(4, 'sales', '销售人员', '["dashboard","sales_order","sales_return","sales_reconcile","sales_quote","sales_contract","sales_receive","product_view","customer_view","report_sales","crm_customer_view","crm_customer_edit","crm_pool_claim","crm_followup_view","crm_followup_add","crm_report"]'),
(5, 'finance', '财务人员', '["dashboard","finance_arpay","finance_receive","finance_payment","finance_aging","report_sales","report_purchase","report_inventory"]'),
-- viewer：全部查看类权限码，配合 readonly（只读账号开关）= 能看一切、改不了任何东西
(6, 'viewer', '只读用户', '["dashboard","product_view","warehouse_view","customer_view","supplier_view","sales_quote","sales_contract","sales_order","sales_outstock","sales_return","sales_reconcile","purchase_order","purchase_instock","purchase_return","purchase_reconcile","inventory_view","inventory_log","finance_arpay","finance_receive","finance_payment","finance_aging","report_sales","report_purchase","report_inventory","report_performance","report_io","system_logs","readonly"]');

-- 打印默认模板
INSERT IGNORE INTO `print_templates` (`name`, `type`, `content`, `is_default`) VALUES
('销售单模板A（含单价金额）', 'sales_order',
'<div style="font-family:SimSun;max-width:800px;margin:0 auto;padding:20px;">
<h2 style="text-align:center;margin-bottom:5px;">{company_name}</h2>
<h3 style="text-align:center;margin-top:0;margin-bottom:15px;">销售单</h3>
<div style="display:flex;justify-content:space-between;margin-bottom:8px;font-size:14px;">
<div>单号：{bill_no}</div><div>日期：{bill_date}</div>
</div>
<div style="font-size:14px;margin-bottom:8px;">
<div>客户：{customer_name}　　电话：{customer_phone}</div>
<div>地址：{customer_address}</div>
</div>
<table border="1" cellpadding="6" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:13px;">
<thead><tr><th>序号</th><th>商品名称</th><th>规格</th><th>单位</th><th>数量</th><th>单价</th><th>金额</th><th>备注</th></tr></thead>
<tbody>{items}</tbody>
<tfoot><tr><td colspan="7" align="right">合计金额：</td><td>{total_amount}</td></tr></tfoot>
</table>
<div style="margin-top:40px;font-size:13px;display:flex;justify-content:space-between;flex-wrap:wrap;">
<div>制单人：{user_name}</div><div>审核人：___________</div><div>客户签字：___________</div><div>业务签字：___________</div>
</div>
</div>', 1),
('销售单模板B（不含单价金额）', 'sales_order',
'<div style="font-family:SimSun;max-width:800px;margin:0 auto;padding:20px;">
<h2 style="text-align:center;margin-bottom:5px;">{company_name}</h2>
<h3 style="text-align:center;margin-top:0;margin-bottom:15px;">销售单（送货单）</h3>
<div style="display:flex;justify-content:space-between;margin-bottom:8px;font-size:14px;">
<div>单号：{bill_no}</div><div>日期：{bill_date}</div>
</div>
<div style="font-size:14px;margin-bottom:8px;">
<div>客户：{customer_name}　　电话：{customer_phone}</div>
<div>地址：{customer_address}</div>
</div>
<table border="1" cellpadding="6" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:13px;">
<thead><tr><th>序号</th><th>商品名称</th><th>规格</th><th>单位</th><th>数量</th><th>备注</th></tr></thead>
<tbody>{items}</tbody>
</table>
<div style="margin-top:40px;font-size:13px;display:flex;justify-content:space-between;flex-wrap:wrap;">
<div>制单人：{user_name}</div><div>审核人：___________</div><div>客户签字：___________</div><div>业务签字：___________</div>
</div>
</div>', 0);
INSERT INTO `print_templates` (`name`, `type`, `content`, `is_default`) VALUES
('默认销售出库单（含单价金额）', 'sales_outstock',
'<div style="font-family:SimSun;max-width:800px;margin:0 auto;padding:20px;">
<h2 style="text-align:center;margin-bottom:5px;">{company_name}</h2>
<h3 style="text-align:center;margin-top:0;margin-bottom:15px;">销售出库单</h3>
<div style="display:flex;justify-content:space-between;margin-bottom:8px;font-size:14px;">
<div>单号：{bill_no}</div><div>日期：{bill_date}</div>
</div>
<div style="font-size:14px;margin-bottom:8px;">
<div>客户：{customer_name}　　电话：{customer_phone}</div>
<div>地址：{customer_address}　　仓库：{warehouse_name}</div>
</div>
<table border="1" cellpadding="6" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:13px;">
<thead><tr><th>序号</th><th>商品名称</th><th>规格</th><th>单位</th><th>数量</th><th>单价</th><th>金额</th><th>备注</th></tr></thead>
<tbody>{items}</tbody>
<tfoot><tr><td colspan="7" align="right">合计金额：</td><td>{total_amount}</td></tr></tfoot>
</table>
<div style="margin-top:40px;font-size:13px;display:flex;justify-content:space-between;flex-wrap:wrap;">
<div>制单人：{user_name}</div><div>审核人：___________</div><div>客户签字：___________</div><div>业务签字：___________</div>
</div>
</div>', 1),
('默认销售出库单（不含单价金额）', 'sales_outstock',
'<div style="font-family:SimSun;max-width:800px;margin:0 auto;padding:20px;">
<h2 style="text-align:center;margin-bottom:5px;">{company_name}</h2>
<h3 style="text-align:center;margin-top:0;margin-bottom:15px;">销售出库单（送货单）</h3>
<div style="display:flex;justify-content:space-between;margin-bottom:8px;font-size:14px;">
<div>单号：{bill_no}</div><div>日期：{bill_date}</div>
</div>
<div style="font-size:14px;margin-bottom:8px;">
<div>客户：{customer_name}　　电话：{customer_phone}</div>
<div>地址：{customer_address}　　仓库：{warehouse_name}</div>
</div>
<table border="1" cellpadding="6" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:13px;">
<thead><tr><th>序号</th><th>商品名称</th><th>规格</th><th>单位</th><th>数量</th><th>备注</th></tr></thead>
<tbody>{items}</tbody>
</table>
<div style="margin-top:40px;font-size:13px;display:flex;justify-content:space-between;flex-wrap:wrap;">
<div>制单人：{user_name}</div><div>审核人：___________</div><div>客户签字：___________</div><div>业务签字：___________</div>
</div>
</div>', 0);

-- ========== 售后追踪模块 ==========

-- 追踪状态管理表
CREATE TABLE IF NOT EXISTS `tracking_statuses` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(50) NOT NULL COMMENT '状态名称',
    `sort_order` INT NOT NULL DEFAULT 0 COMMENT '排序',
    `status` TINYINT NOT NULL DEFAULT 1 COMMENT '启用状态 1启用 0禁用',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='追踪状态管理';

-- 追踪码主表
CREATE TABLE IF NOT EXISTS `tracking_codes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tracking_no` VARCHAR(100) NOT NULL UNIQUE COMMENT '追踪码',
    `order_id` INT NOT NULL DEFAULT 0 COMMENT '关联销售订单ID',
    `outstock_id` INT NOT NULL DEFAULT 0 COMMENT '关联出库单ID',
    `password` VARCHAR(100) NOT NULL DEFAULT '888888' COMMENT '查询密码',
    `products_type` ENUM('all','selected') NOT NULL DEFAULT 'all' COMMENT '追踪产品：全部/选中',
    `tracking_data` LONGTEXT COMMENT 'JSON，快照所有展示字段（系统读取+手动输入）',
    `status_id` INT NOT NULL DEFAULT 0 COMMENT '当前状态ID',
    `after_sales_employee_id` INT NOT NULL DEFAULT 0 COMMENT '售后人员ID',
    `qrcode_path` VARCHAR(255) DEFAULT '' COMMENT '二维码图片路径',
    `remark` VARCHAR(500) DEFAULT '' COMMENT '备注',
    `user_id` INT NOT NULL DEFAULT 0 COMMENT '制单人ID',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='售后追踪码';

-- 追踪产品明细表
CREATE TABLE IF NOT EXISTS `tracking_code_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tracking_id` INT NOT NULL COMMENT '关联追踪码ID',
    `order_item_id` INT NOT NULL DEFAULT 0 COMMENT '关联销售订单明细ID',
    `product_id` INT NOT NULL DEFAULT 0 COMMENT '商品ID',
    `product_name` VARCHAR(200) DEFAULT '' COMMENT '商品名称(快照)',
    `sku` VARCHAR(50) DEFAULT '' COMMENT 'SKU(快照)',
    `spec` VARCHAR(100) DEFAULT '' COMMENT '规格(快照)',
    `unit_name` VARCHAR(20) DEFAULT '' COMMENT '单位(快照)',
    `quantity` DECIMAL(12,2) DEFAULT 0 COMMENT '数量',
    `price` DECIMAL(12,2) DEFAULT 0 COMMENT '单价',
    `amount` DECIMAL(12,2) DEFAULT 0 COMMENT '金额',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='追踪产品明细';

-- 流程记录表（状态更新时间线）
CREATE TABLE IF NOT EXISTS `tracking_processes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tracking_id` INT NOT NULL COMMENT '关联追踪码ID',
    `status_id` INT NOT NULL DEFAULT 0 COMMENT '状态ID',
    `content` TEXT COMMENT '流程说明',
    `images` TEXT COMMENT 'JSON，上传图片路径数组',
    `is_newest` TINYINT NOT NULL DEFAULT 0 COMMENT '是否最新标记 1是 0否',
    `user_id` INT NOT NULL DEFAULT 0 COMMENT '操作人ID',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='追踪流程记录';

-- 售后信息表
CREATE TABLE IF NOT EXISTS `tracking_after_sales` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tracking_id` INT NOT NULL COMMENT '关联追踪码ID',
    `content` TEXT COMMENT '售后信息',
    `images` TEXT COMMENT 'JSON，上传图片路径数组',
    `user_id` INT NOT NULL DEFAULT 0 COMMENT '操作人ID',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='售后信息记录';

-- 预置默认状态数据
INSERT INTO `tracking_statuses` (`name`, `sort_order`, `status`) VALUES
('已发货', 1, 1),
('运输中', 2, 1),
('已到场地', 3, 1),
('已交货', 4, 1),
('待调试', 5, 1),
('订单完成', 6, 1);

-- 销售合同表（合同不自建明细，商品明细即所关联报价单的明细，打印时作为附件渲染）
CREATE TABLE IF NOT EXISTS `sales_contracts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `contract_no` VARCHAR(100) NOT NULL UNIQUE COMMENT '合同编号 HT+日期+序号',
    `customer_id` INT NOT NULL DEFAULT 0 COMMENT '甲方（客户）',
    `party_a_name` VARCHAR(200) DEFAULT '' COMMENT '甲方签约主体名称（企业客户默认公司名称，空=回落客户名称）',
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
    `party_a_info` TEXT COMMENT '顶部甲方信息（默认联动客户，可改）',
    `party_b_info` TEXT COMMENT '顶部乙方信息（默认联动公司，可改）',
    `party_a_sign` TEXT COMMENT '甲方签章区文本（地址/联系人等合并，可换行）',
    `party_b_sign` TEXT COMMENT '乙方签章区文本（账号/开户行等合并，可换行）',
    `hotline` VARCHAR(50) DEFAULT '' COMMENT '技术支持热线',
    `terms` TEXT COMMENT '其他约定',
    `status` ENUM('draft','confirmed','executing','completed','terminated') NOT NULL DEFAULT 'draft',
    `sign_date` DATE DEFAULT NULL COMMENT '签约日期',
    `effective_date` DATE DEFAULT NULL COMMENT '生效日期',
    `expiry_date` DATE DEFAULT NULL COMMENT '到期日期',
    `attachment` TEXT DEFAULT NULL COMMENT '盖章扫描件（JSON数组：path/name/time，多文件）',
    `employee_id` INT DEFAULT 0 COMMENT '业务员',
    `remark` TEXT,
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_customer` (`customer_id`),
    INDEX `idx_status` (`status`),
    INDEX `idx_quote` (`quote_id`),
    INDEX `idx_sign_date` (`sign_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='销售合同';

-- 合同付款方式表
CREATE TABLE IF NOT EXISTS `contract_payment_types` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL COMMENT '付款方式名称',
    `code` VARCHAR(30) NOT NULL UNIQUE COMMENT '方式代码 full/deposit',
    `template` TEXT COMMENT '条款模板，支持 {total_amount} {deposit_amount} 等变量',
    `need_deposit` TINYINT NOT NULL DEFAULT 0 COMMENT '是否需填定金金额',
    `need_days` TINYINT NOT NULL DEFAULT 0 COMMENT '是否需填备货周期',
    `sort` INT NOT NULL DEFAULT 0,
    `status` TINYINT NOT NULL DEFAULT 1,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='合同付款方式';

-- 预置付款方式
INSERT IGNORE INTO `contract_payment_types` (`name`, `code`, `template`, `need_deposit`, `need_days`, `sort`, `status`) VALUES
('全款发货', 'full', '甲方应支付合同全款 ¥{total_amount}（大写：{total_amount_cn}）。全款到达乙方指定账户后 {prep_days} 个工作日内备货完毕并安排发货。', 0, 1, 1, 1),
('定金+余款', 'deposit', '合同签订后甲方支付定金 ¥{deposit_amount}（大写：{deposit_amount_cn}），乙方收款后合同生效并安排备货；发货前甲方支付合同余款 ¥{balance_amount}（大写：{balance_amount_cn}），乙方收到后安排发货。', 1, 0, 2, 1);

-- ======================================================================
-- 以下表原先只在 includes/migration.php 里创建（靠后台页面访问时自动迁移）。
-- 全新安装若没触发迁移就会缺表，页面直接报「Table doesn't exist」（2026-11-12 盘点补全）。
-- 建在这里后，全新安装 = schema.sql 即完整结构；迁移仍服务老库升级，幂等不冲突。
-- ======================================================================

-- 迁移记录表（run_migrations 也会建，这里预建避免并发首请求重复建表）
CREATE TABLE IF NOT EXISTS `_migrations` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `migration_key` VARCHAR(100) NOT NULL UNIQUE,
    `executed_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 销售出库单收款状态变更日志
CREATE TABLE IF NOT EXISTS `sales_outstock_paylogs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `outstock_id` INT NOT NULL,
    `from_status` VARCHAR(20) DEFAULT '',
    `to_status` VARCHAR(20) DEFAULT '',
    `remark` TEXT,
    `user_name` VARCHAR(50) DEFAULT '',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_outstock` (`outstock_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 收款核销明细（一笔收款可核销多张订单，负数=退款红冲）
CREATE TABLE IF NOT EXISTS `receipt_allocations` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `receipt_id` INT NOT NULL COMMENT '收款单ID',
    `customer_id` INT NOT NULL DEFAULT 0 COMMENT '客户ID',
    `order_id` INT NOT NULL DEFAULT 0 COMMENT '销售订单ID，0=未核销预收款',
    `amount` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '核销金额，负数表示退款红冲',
    `refund_of` INT NOT NULL DEFAULT 0 COMMENT '退款红冲指向的原核销行ID，0=原始核销行',
    `remark` VARCHAR(500) DEFAULT '' COMMENT '备注',
    `source` VARCHAR(20) NOT NULL DEFAULT 'cash' COMMENT 'cash=实收核销 rebate=返款折让',
    `user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_receipt` (`receipt_id`),
    INDEX `idx_order` (`order_id`),
    INDEX `idx_customer` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 返款折让申请（销售提交、管理员审批；批准时生成 amount=0 的 ZK 折让收款单承载核销）
CREATE TABLE IF NOT EXISTS `receipt_rebate_applies` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `receipt_id` INT NOT NULL DEFAULT 0 COMMENT '来源收款单ID，0=独立申请',
    `customer_id` INT NOT NULL DEFAULT 0 COMMENT '客户ID',
    `order_id` INT NOT NULL DEFAULT 0 COMMENT '核销的订单ID',
    `amount` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '申请折让金额',
    `reason` VARCHAR(200) DEFAULT '' COMMENT '申请理由',
    `status` VARCHAR(20) NOT NULL DEFAULT 'pending' COMMENT 'pending/approved/rejected',
    `approve_amount` DECIMAL(12,2) DEFAULT 0 COMMENT '批准时最终金额',
    `approve_reason` VARCHAR(200) DEFAULT '' COMMENT '批准时最终理由',
    `approve_remark` VARCHAR(500) DEFAULT '' COMMENT '审批备注/驳回原因',
    `rebate_receipt_id` INT NOT NULL DEFAULT 0 COMMENT '批准后生成的折让收款单ID',
    `apply_user_id` INT DEFAULT 0,
    `approve_user_id` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `approved_at` DATETIME DEFAULT NULL,
    INDEX `idx_status` (`status`),
    INDEX `idx_order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 付款核销明细（结构与收款核销对称）
CREATE TABLE IF NOT EXISTS `payment_allocations` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 乙方主体预设（原「销售合同乙方签章预设」，2026-11-13 升级）：
-- 一套预设两种取法——报价单只取 company_name/company_address（模板只有这两个占位符），
-- 合同签章取 content 整块（含户名/账号/开户行，原样打印）
CREATE TABLE IF NOT EXISTS `contract_sign_presets` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL COMMENT '预设名称（下拉显示用）',
    `company_name` VARCHAR(200) NOT NULL DEFAULT '' COMMENT '报价单抬头：公司名称',
    `company_address` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '报价单抬头：公司地址',
    `content` TEXT COMMENT '乙方签章文本（整块，支持换行）',
    `is_default` TINYINT NOT NULL DEFAULT 0 COMMENT '是否默认预设（新建合同时自动带出）',
    `sort` INT NOT NULL DEFAULT 0,
    `status` TINYINT NOT NULL DEFAULT 1,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='乙方主体预设（报价抬头+合同签章）';

-- 客户列表个人标记（置顶/标红，每人各自一套，不互相挤位置）
CREATE TABLE IF NOT EXISTS `user_customer_flags` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='客户列表个人标记（置顶/标红）';

-- 收款用途字典（定金/尾款/进度款/全款/押金/其他，管理员可维护）
CREATE TABLE IF NOT EXISTS `receipt_purposes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(20) NOT NULL COMMENT '用途代码，写入 receipts.purpose',
    `name` VARCHAR(50) NOT NULL COMMENT '显示名称',
    `sort` INT NOT NULL DEFAULT 0 COMMENT '排序，小的在前',
    `status` TINYINT NOT NULL DEFAULT 1 COMMENT '1=启用 0=停用（停用不下拉，但历史记录仍能显示名称）',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_code` (`code`),
    KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='收款用途（管理员可维护）';

-- 预置收款用途（INSERT IGNORE + uk_code：重复执行不覆盖管理员改过的名称）
-- code=pledge 是押金，deliberately 不用 deposit（deposit 是「定金」，老数据已在用）
INSERT IGNORE INTO `receipt_purposes` (`code`, `name`, `sort`, `status`) VALUES
('deposit', '定金', 10, 1),
('balance', '尾款', 20, 1),
('progress', '进度款', 30, 1),
('full', '全款', 40, 1),
('pledge', '押金', 50, 1),
('other', '其他', 90, 1);

-- 业务回收站（2026-12-12）：删除时写快照，管理员按原 ID 恢复。
-- 一期只注册 customer / followup；二期扩展报价/合同/订单/出库单，不改表结构。
CREATE TABLE IF NOT EXISTS `recycle_bin` (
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
    `active` TINYINT NULL DEFAULT 1 COMMENT '1=待恢复；恢复/清空后置 NULL（MySQL 唯一键忽略 NULL）',
    `restored_by` INT DEFAULT NULL,
    `restored_at` DATETIME DEFAULT NULL,
    `restore_report` TEXT,
    `purged_by` INT DEFAULT NULL,
    `purged_at` DATETIME DEFAULT NULL,
    UNIQUE KEY `uk_active` (`object_type`, `object_id`, `active`),
    KEY `idx_status_time` (`status`, `deleted_at`),
    KEY `idx_type` (`object_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='业务回收站';
