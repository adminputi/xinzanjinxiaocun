<?php
/**
 * 业务回收站（一期：CRM 客户 + 跟进记录）
 *
 * 设计要点：
 * 1. 删除前写完整快照到 recycle_bin，业务表仍按原逻辑物理删除；
 * 2. 恢复按原 ID 写回，冲突先阻止，不静默覆盖；
 * 3. 附件移动到隔离目录（不直接 unlink），恢复时移回，失败按 manifest 反向补偿；
 * 4. 不给业务表加 deleted_at，不改现有列表/报表 SQL 口径。
 */

function recycle_bin_ensure_ready() {
    static $done = false;
    if ($done) return;
    require_once __DIR__ . '/migration.php';
    // 表已存在说明迁移跑过了，不必每次都全量检查（老库首次访问由各入口的 run_migrations 负责）
    try {
        $pdo = getDB();
        $probe = $pdo->query("SELECT 1 FROM recycle_bin LIMIT 1");
        if ($probe !== false) {
            $done = true;
            return;
        }
    } catch (Exception $e) {
        // 表不存在则继续跑迁移
    }
    run_migrations();
    $done = true;
}

function recycle_bin_quarantine_dir() {
    $dir = dirname(__DIR__) . '/uploads/_recycle_bin';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $ht = $dir . '/.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, "# 回收站隔离区：禁止 Web 直接访问\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
    return $dir;
}

function recycle_bin_physical_path($relative) {
    $relative = str_replace('\\', '/', trim((string)$relative));
    if ($relative === '' || strpos($relative, '..') !== false || strpos($relative, 'uploads/') !== 0) {
        return '';
    }
    return dirname(__DIR__) . '/' . $relative;
}

function recycle_bin_table_columns($pdo, $table) {
    static $cache = [];
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    if (isset($cache[$table])) return $cache[$table];
    $cols = [];
    try {
        $st = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        $cols = $st ? $st->fetchAll(PDO::FETCH_COLUMN) : [];
    } catch (Exception $e) {
        // SQLite（本地验证环境）用 PRAGMA 兜底
        try {
            $st = $pdo->query("PRAGMA table_info(`{$table}`)");
            $cols = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
            $cols = array_column($cols, 'name');
        } catch (Exception $e2) {
            $cols = [];
        }
    }
    $cache[$table] = $cols;
    return $cols;
}

function recycle_bin_insert_row($pdo, $table, array $row, $keepId = true) {
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $cols = recycle_bin_table_columns($pdo, $table);
    if (!$cols) throw new Exception("回收站无法读取表结构：$table");

    if (!$keepId) unset($row['id']);
    $use = [];
    foreach ($cols as $c) {
        if (array_key_exists($c, $row)) $use[] = $c;
    }
    if (!$use) throw new Exception("回收站快照与目标表列不匹配：$table");

    $names = [];
    $marks = [];
    foreach ($use as $c) {
        $names[] = '`' . $c . '`';
        $marks[] = '?';
    }
    $vals = [];
    foreach ($use as $c) {
        $vals[] = $row[$c];
    }
    $sql = "INSERT INTO `{$table}` (" . implode(',', $names) . ') VALUES (' . implode(',', $marks) . ')';
    $pdo->prepare($sql)->execute($vals);
}

function recycle_bin_rows_equal($a, $b) {
    if (!is_array($a) || !is_array($b)) return false;
    $keys = array_unique(array_merge(array_keys($a), array_keys($b)));
    foreach ($keys as $k) {
        $va = array_key_exists($k, $a) ? $a[$k] : null;
        $vb = array_key_exists($k, $b) ? $b[$k] : null;
        if ((string)$va !== (string)$vb) return false;
    }
    return true;
}

function recycle_bin_file_ref_count($pdo, $path) {
    $path = trim((string)$path);
    if ($path === '') return 0;
    $n = 0;
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM customer_followups WHERE attachment=?");
        $st->execute([$path]);
        $n += intval($st->fetchColumn());
    } catch (Exception $e) {}
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM sales_contracts WHERE attachment=? OR attachment LIKE ?");
        $st->execute([$path, '%' . $path . '%']);
        $n += intval($st->fetchColumn());
    } catch (Exception $e) {}
    return $n;
}

function recycle_bin_insert_entry($pdo, $type, $objectId, $title, $originalNo, array $snapshot, $source) {
    recycle_bin_ensure_ready();
    $chk = $pdo->prepare("SELECT id FROM recycle_bin WHERE object_type=? AND object_id=? AND active=1 LIMIT 1");
    $chk->execute([$type, intval($objectId)]);
    if ($chk->fetch()) {
        throw new Exception('该对象已在回收站中，请勿重复删除');
    }
    $st = $pdo->prepare("INSERT INTO recycle_bin
        (object_type, object_id, object_title, original_no, snapshot_json, file_manifest,
         deleted_by, deleted_by_name, deleted_at, source, ip_address, status, active)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,'pending',1)");
    $st->execute([
        $type,
        intval($objectId),
        mb_substr((string)$title, 0, 240),
        (string)$originalNo,
        json_encode($snapshot, JSON_UNESCAPED_UNICODE),
        '',
        intval(get_user_id()),
        get_user_name(),
        date('Y-m-d H:i:s'),
        (string)$source,
        function_exists('get_client_ip') ? get_client_ip() : '',
    ]);
    return intval($pdo->lastInsertId());
}

function recycle_bin_quarantine_files($pdo, $entryId, array $paths) {
    $dir = recycle_bin_quarantine_dir() . '/' . intval($entryId);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);

    $manifest = [];
    $moved = [];
    try {
        foreach ($paths as $path) {
            $path = trim((string)$path);
            if ($path === '') continue;
            $src = recycle_bin_physical_path($path);
            if ($src === '' || !file_exists($src)) {
                $manifest[] = [
                    'original' => $path,
                    'quarantine' => '',
                    'name' => basename(str_replace('\\', '/', $path)),
                    'sha256' => '',
                    'shared' => false,
                    'moved' => false,
                    'missing' => true,
                ];
                continue;
            }
            // 共享路径不移动，避免断掉另一条记录的引用
            $refs = recycle_bin_file_ref_count($pdo, $path);
            if ($refs > 1) {
                $manifest[] = [
                    'original' => $path,
                    'quarantine' => '',
                    'name' => basename($src),
                    'sha256' => hash_file('sha256', $src),
                    'shared' => true,
                    'moved' => false,
                    'missing' => false,
                ];
                continue;
            }
            $name = basename($src);
            $rel = 'uploads/_recycle_bin/' . intval($entryId) . '/' . $name;
            $dst = recycle_bin_physical_path($rel);
            if (!$dst) throw new Exception('附件隔离路径不合法');
            if (file_exists($dst)) {
                // 极端同名：追加序号，避免覆盖别的隔离文件
                $i = 1;
                $part = pathinfo($name, PATHINFO_FILENAME);
                $ext = pathinfo($name, PATHINFO_EXTENSION);
                do {
                    $name2 = $part . '_' . $i . ($ext !== '' ? '.' . $ext : '');
                    $rel = 'uploads/_recycle_bin/' . intval($entryId) . '/' . $name2;
                    $dst = recycle_bin_physical_path($rel);
                    $i++;
                } while (file_exists($dst));
            }
            $hash = hash_file('sha256', $src);
            if (!@rename($src, $dst)) {
                throw new Exception('附件隔离失败：' . $path);
            }
            $moved[] = ['from' => $src, 'to' => $dst];
            $manifest[] = [
                'original' => $path,
                'quarantine' => $rel,
                'name' => $name,
                'sha256' => $hash,
                'shared' => false,
                'moved' => true,
                'missing' => false,
            ];
        }
    } catch (Exception $e) {
        recycle_bin_rollback_files($moved);
        throw $e;
    }

    $pdo->prepare("UPDATE recycle_bin SET file_manifest=? WHERE id=?")
        ->execute([json_encode($manifest, JSON_UNESCAPED_UNICODE), intval($entryId)]);

    // 供调用方在后续 DELETE 失败时补偿：DB 回滚后把附件移回原路径
    if (!isset($GLOBALS['recycle_bin_captured_files'])) $GLOBALS['recycle_bin_captured_files'] = [];
    $GLOBALS['recycle_bin_captured_files'][intval($entryId)] = $moved;
    return $manifest;
}

function recycle_bin_rollback_capture($entryId) {
    $key = intval($entryId);
    if (!empty($GLOBALS['recycle_bin_captured_files'][$key])) {
        recycle_bin_rollback_files($GLOBALS['recycle_bin_captured_files'][$key]);
        unset($GLOBALS['recycle_bin_captured_files'][$key]);
    }
}

function recycle_bin_rollback_files(array $moved) {
    foreach (array_reverse($moved) as $pair) {
        $from = $pair['from'];
        $to = $pair['to'];
        if (file_exists($to) && !file_exists($from)) {
            $dir = dirname($from);
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            @rename($to, $from);
        }
    }
}

function recycle_bin_restore_files(array $manifest, array &$moved, $renameOnConflict = false, array &$renamed = []) {
    foreach ($manifest as $f) {
        if (empty($f['moved']) || empty($f['quarantine'])) continue;
        $src = recycle_bin_physical_path($f['quarantine']);
        $dst = recycle_bin_physical_path($f['original']);
        if ($src === '' || $dst === '') throw new Exception('附件恢复路径不合法');
        if (!file_exists($src)) {
            if (file_exists($dst)) continue;
            throw new Exception('隔离附件不存在：' . $f['quarantine']);
        }
        if (file_exists($dst)) {
            if (!$renameOnConflict) throw new Exception('附件原路径已被占用：' . $f['original']);
            // 降级恢复专用：原路径被别的单据占用时另存一份，绝不覆盖现有文件。
            $originalRel = str_replace('\\', '/', (string)$f['original']);
            $dirRel = dirname($originalRel);
            if ($dirRel === '.' || $dirRel === '') $dirRel = 'uploads';
            $base = basename($dst);
            $part = pathinfo($base, PATHINFO_FILENAME);
            $ext = pathinfo($base, PATHINFO_EXTENSION);
            $i = 1;
            do {
                $newRel = $dirRel . '/' . $part . '_r' . $i . ($ext !== '' ? '.' . $ext : '');
                $newDst = recycle_bin_physical_path($newRel);
                $i++;
            } while ($newDst && file_exists($newDst));
            $renamed[$originalRel] = $newRel;
            $dst = $newDst;
        }
        $dir = dirname($dst);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        if (!@rename($src, $dst)) throw new Exception('附件恢复失败：' . $f['original']);
        $moved[] = ['from' => $src, 'to' => $dst];

        $expect = $f['sha256'] ?? '';
        if ($expect !== '' && hash_file('sha256', $dst) !== $expect) {
            throw new Exception('附件恢复后校验失败：' . $f['original']);
        }
    }
}

function recycle_bin_customer_orphans($pdo, $customerId) {
    $checks = [
        '跟进记录' => 'customer_followups',
        '转移记录' => 'customer_transfer_logs',
        '置顶标红' => 'user_customer_flags',
        '报价单' => 'sales_quotes',
        '销售订单' => 'sales_orders',
        '销售出库' => 'sales_outstocks',
        '销售退货' => 'sales_returns',
        '收款单' => 'receipts',
        '收款核销' => 'receipt_allocations',
        '销售合同' => 'sales_contracts',
        '折让申请' => 'receipt_rebate_applies',
    ];
    $out = [];
    foreach ($checks as $label => $table) {
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE customer_id=?");
            $st->execute([intval($customerId)]);
            $n = intval($st->fetchColumn());
            if ($n > 0) $out[] = ['label' => $label, 'table' => $table, 'count' => $n];
        } catch (Exception $e) {}
    }
    return $out;
}

function recycle_bin_capture_customer($pdo, $customerId, $source = '') {
    recycle_bin_ensure_ready();
    $st = $pdo->prepare("SELECT * FROM customers WHERE id=?");
    $st->execute([intval($customerId)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new Exception('客户不存在，无法写入回收站');

    $childTables = [
        'customer_followups' => "SELECT * FROM customer_followups WHERE customer_id=? ORDER BY id",
        'customer_transfer_logs' => "SELECT * FROM customer_transfer_logs WHERE customer_id=? ORDER BY id",
        'user_customer_flags' => "SELECT * FROM user_customer_flags WHERE customer_id=? ORDER BY id",
    ];
    $children = [];
    $files = [];
    foreach ($childTables as $table => $sql) {
        try {
            $q = $pdo->prepare($sql);
            $q->execute([intval($customerId)]);
            $children[$table] = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            $children[$table] = [];
        }
    }
    foreach ($children['customer_followups'] as $f) {
        if (!empty($f['attachment'])) $files[] = $f['attachment'];
    }
    $files = array_values(array_unique($files));

    $snapshot = [
        'version' => 1,
        'object' => ['table' => 'customers', 'id' => intval($customerId), 'row' => $row],
        'children' => $children,
        'files' => $files,
        'orphans' => recycle_bin_customer_orphans($pdo, $customerId),
    ];
    $entryId = recycle_bin_insert_entry(
        $pdo,
        'customer',
        intval($customerId),
        $row['name'] ?? ('客户#' . $customerId),
        $row['code'] ?? '',
        $snapshot,
        $source
    );
    recycle_bin_quarantine_files($pdo, $entryId, $files);
    return $entryId;
}

function recycle_bin_capture_followup($pdo, $followupId, $source = '') {
    recycle_bin_ensure_ready();
    $st = $pdo->prepare("SELECT * FROM customer_followups WHERE id=?");
    $st->execute([intval($followupId)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new Exception('跟进记录不存在，无法写入回收站');

    $title = '跟进#' . $followupId;
    try {
        $c = $pdo->prepare("SELECT name FROM customers WHERE id=?");
        $c->execute([intval($row['customer_id'])]);
        $cname = $c->fetchColumn();
        if ($cname) $title = $cname . ' - 跟进#' . $followupId;
    } catch (Exception $e) {}

    $files = !empty($row['attachment']) ? [$row['attachment']] : [];
    $snapshot = [
        'version' => 1,
        'object' => ['table' => 'customer_followups', 'id' => intval($followupId), 'row' => $row],
        'children' => [],
        'files' => $files,
        'orphans' => [],
    ];
    $entryId = recycle_bin_insert_entry(
        $pdo,
        'followup',
        intval($followupId),
        $title,
        '',
        $snapshot,
        $source
    );
    recycle_bin_quarantine_files($pdo, $entryId, $files);
    return $entryId;
}

/* =====================================================================
 * 二期：销售单据（报价 / 合同 / 订单 / 出库）
 *
 * 与一期共用一个 recycle_bin 表和附件隔离目录；snapshot 用 version=2，
 * 多存 children / upstream / post_delete / no_field 等字段。
 * 重要口径：状态重算函数（recalc_order_ship_status / sync_order_received）
 * 只做校验报告，绝不在恢复时盲目覆盖快照状态。
 * ===================================================================== */

function recycle_bin_sales_types() {
    return ['quote', 'contract', 'sales_order', 'sales_outstock'];
}

function recycle_bin_sales_config($type) {
    $map = [
        'quote' => [
            'table' => 'sales_quotes', 'label' => '销售报价', 'prefix' => 'BJ', 'no_field' => 'bill_no',
            'children' => [
                'sales_quote_items' => ['where' => 'quote_id=?', 'fk' => 'quote_id'],
                'doc_fees'          => ['where' => "doc_type='quote' AND doc_id=?", 'fk' => 'doc_id'],
            ],
        ],
        'contract' => [
            'table' => 'sales_contracts', 'label' => '销售合同', 'prefix' => 'HT', 'no_field' => 'contract_no',
            'children' => [
                'doc_fees' => ['where' => "doc_type='contract' AND doc_id=?", 'fk' => 'doc_id'],
            ],
        ],
        'sales_order' => [
            'table' => 'sales_orders', 'label' => '销售订单', 'prefix' => 'XS', 'no_field' => 'bill_no',
            'children' => [
                'sales_order_items' => ['where' => 'order_id=?', 'fk' => 'order_id'],
                'doc_fees'          => ['where' => "doc_type='order' AND doc_id=?", 'fk' => 'doc_id'],
            ],
        ],
        'sales_outstock' => [
            'table' => 'sales_outstocks', 'label' => '销售出库', 'prefix' => 'CK', 'no_field' => 'bill_no',
            'children' => [
                'sales_outstock_items' => ['where' => 'outstock_id=?', 'fk' => 'outstock_id'],
                // 收款变更日志随单据物理删除，快照必须留住，否则恢复后收款历史凭空消失
                'sales_outstock_paylogs' => ['where' => 'outstock_id=?', 'fk' => 'outstock_id'],
                'doc_fees'          => ['where' => "doc_type='outstock' AND doc_id=?", 'fk' => 'doc_id'],
            ],
        ],
    ];
    return $map[$type] ?? null;
}

function recycle_bin_sales_select_ref($pdo, $table, $id) {
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$table);
    $id = intval($id);
    if ($table === '' || $id <= 0) return null;
    try {
        $st = $pdo->prepare("SELECT * FROM `{$table}` WHERE id=? LIMIT 1");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Exception $e) {
        return null;
    }
}

function recycle_bin_sales_count($pdo, $sql, array $params) {
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return intval($st->fetchColumn());
    } catch (Exception $e) {
        return 0;
    }
}

function recycle_bin_sales_files($type, array $row) {
    if ($type !== 'contract') return [];
    $raw = (string)($row['attachment'] ?? '');
    $files = [];
    if (function_exists('contract_attachments')) {
        foreach (contract_attachments($raw) as $a) {
            $p = trim((string)($a['path'] ?? ''));
            if ($p !== '') $files[] = $p;
        }
    } elseif ($raw !== '' && $raw[0] !== '[') {
        $files[] = $raw;
    } elseif ($raw !== '') {
        $arr = json_decode($raw, true);
        if (is_array($arr)) {
            foreach ($arr as $a) {
                if (!empty($a['path'])) $files[] = (string)$a['path'];
            }
        }
    }
    return array_values(array_unique($files));
}

function recycle_bin_sales_orphans($pdo, $type, $id) {
    $checks = [];
    if ($type === 'quote') {
        $checks = ['销售合同' => ['sales_contracts', 'quote_id']];
    } elseif ($type === 'contract') {
        $checks = [
            '来源报价' => ['sales_quotes', 'contract_id'],
            '销售订单' => ['sales_orders', 'contract_id'],
        ];
    } elseif ($type === 'sales_order') {
        $checks = [
            '销售出库'   => ['sales_outstocks', 'order_id'],
            '销售报价'   => ['sales_quotes', 'order_id'],
            '收款单'     => ['receipts', 'order_id'],
            '收款核销'   => ['receipt_allocations', 'order_id'],
            '折让申请'   => ['receipt_rebate_applies', 'order_id'],
            '售后追踪码' => ['tracking_codes', 'order_id'],
        ];
    } elseif ($type === 'sales_outstock') {
        $checks = ['售后追踪码' => ['tracking_codes', 'outstock_id']];
    }
    $out = [];
    foreach ($checks as $label => $def) {
        $table = preg_replace('/[^a-zA-Z0-9_]/', '', $def[0]);
        $col = preg_replace('/[^a-zA-Z0-9_]/', '', $def[1]);
        if ($table === '' || $col === '') continue;
        $n = recycle_bin_sales_count($pdo, "SELECT COUNT(*) FROM `{$table}` WHERE `{$col}`=?", [intval($id)]);
        if ($n > 0) $out[] = ['label' => $label, 'table' => $table, 'count' => $n];
    }
    return $out;
}

function recycle_bin_sales_upstream($pdo, $type, array $row) {
    $refs = [];
    if ($type === 'contract') {
        $qid = intval($row['quote_id'] ?? 0);
        if ($qid > 0) {
            $q = recycle_bin_sales_select_ref($pdo, 'sales_quotes', $qid);
            if ($q) $refs['quote'] = ['table' => 'sales_quotes', 'id' => $qid, 'row' => $q];
        }
    } elseif ($type === 'sales_order') {
        $cid = intval($row['contract_id'] ?? 0);
        if ($cid > 0) {
            $c = recycle_bin_sales_select_ref($pdo, 'sales_contracts', $cid);
            if ($c) {
                $refs['contract'] = ['table' => 'sales_contracts', 'id' => $cid, 'row' => $c];
                $qid = intval($c['quote_id'] ?? 0);
                if ($qid > 0) {
                    $q = recycle_bin_sales_select_ref($pdo, 'sales_quotes', $qid);
                    if ($q) $refs['quote'] = ['table' => 'sales_quotes', 'id' => $qid, 'row' => $q];
                }
            }
        } else {
            // 报价直转订单的链路：删除订单会让报价退回 withdrawn / order_id=NULL，必须一起快照
            try {
                $st = $pdo->prepare("SELECT * FROM sales_quotes WHERE order_id=? LIMIT 1");
                $st->execute([intval($row['id'] ?? 0)]);
                $q = $st->fetch(PDO::FETCH_ASSOC);
                if ($q) $refs['quote'] = ['table' => 'sales_quotes', 'id' => intval($q['id']), 'row' => $q];
            } catch (Exception $e) {}
        }
    } elseif ($type === 'sales_outstock') {
        $oid = intval($row['order_id'] ?? 0);
        if ($oid > 0) {
            $o = recycle_bin_sales_select_ref($pdo, 'sales_orders', $oid);
            if ($o) $refs['order'] = ['table' => 'sales_orders', 'id' => $oid, 'row' => $o];
        }
    }
    return $refs;
}

function recycle_bin_capture_sales($pdo, $type, $docId, $source = '') {
    recycle_bin_ensure_ready();
    $cfg = recycle_bin_sales_config($type);
    if (!$cfg) throw new Exception('未知销售单据类型：' . $type);
    $docId = intval($docId);

    $st = $pdo->prepare("SELECT * FROM `{$cfg['table']}` WHERE id=?");
    $st->execute([$docId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new Exception('单据不存在，无法写入回收站');

    $children = [];
    foreach ($cfg['children'] as $tbl => $child) {
        try {
            $q = $pdo->prepare("SELECT * FROM `{$tbl}` WHERE {$child['where']} ORDER BY id");
            $q->execute([$docId]);
            $children[$tbl] = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            $children[$tbl] = [];
        }
    }

    $files = recycle_bin_sales_files($type, $row);
    $snapshot = [
        'version' => 2,
        'object'  => ['table' => $cfg['table'], 'id' => $docId, 'row' => $row],
        'children' => $children,
        'upstream' => recycle_bin_sales_upstream($pdo, $type, $row),
        'post_delete' => [],
        'files' => $files,
        'orphans' => recycle_bin_sales_orphans($pdo, $type, $docId),
        'no_field' => $cfg['no_field'],
        'prefix' => $cfg['prefix'],
    ];

    $title = (string)($row[$cfg['no_field']] ?? ($cfg['label'] . '#' . $docId));
    try {
        $c = $pdo->prepare("SELECT name FROM customers WHERE id=?");
        $c->execute([intval($row['customer_id'] ?? 0)]);
        $cname = $c->fetchColumn();
        if ($cname) $title = $cname . ' · ' . $title;
    } catch (Exception $e) {}

    $entryId = recycle_bin_insert_entry(
        $pdo,
        $type,
        $docId,
        $title,
        (string)($row[$cfg['no_field']] ?? ''),
        $snapshot,
        $source
    );
    recycle_bin_quarantine_files($pdo, $entryId, $files);
    return $entryId;
}

function recycle_bin_capture_quote($pdo, $id, $source = '') { return recycle_bin_capture_sales($pdo, 'quote', $id, $source); }
function recycle_bin_capture_contract($pdo, $id, $source = '') { return recycle_bin_capture_sales($pdo, 'contract', $id, $source); }
function recycle_bin_capture_sales_order($pdo, $id, $source = '') { return recycle_bin_capture_sales($pdo, 'sales_order', $id, $source); }
function recycle_bin_capture_outstock($pdo, $id, $source = '') { return recycle_bin_capture_sales($pdo, 'sales_outstock', $id, $source); }

/**
 * 物理删除完成后记录“删除后状态”。
 * 恢复时只有当前上游状态仍与这里一致才允许原样写回，避免覆盖删除后的正常业务操作。
 */
function recycle_bin_record_sales_post_delete($pdo, $entryId, $type, array $extraRefs = []) {
    recycle_bin_ensure_ready();
    $entry = recycle_bin_load_entry($pdo, $entryId);
    $snap = $entry['_snapshot'];
    $refs = $snap['upstream'] ?? [];
    foreach ($extraRefs as $key => $ref) $refs[$key] = $ref;

    $post = [];
    foreach ($refs as $key => $ref) {
        $table = (string)($ref['table'] ?? '');
        $id = intval($ref['id'] ?? 0);
        $row = recycle_bin_sales_select_ref($pdo, $table, $id);
        if ($row) $post[$key] = ['table' => $table, 'id' => $id, 'row' => $row];
    }
    $snap['post_delete'] = $post;
    $pdo->prepare("UPDATE recycle_bin SET snapshot_json=? WHERE id=?")
        ->execute([json_encode($snap, JSON_UNESCAPED_UNICODE), intval($entryId)]);
}

function recycle_bin_sales_state_fields($table) {
    $map = [
        'sales_quotes'    => ['status', 'order_id', 'contract_id'],
        'sales_contracts' => ['status'],
        'sales_orders'    => ['status', 'received_amount', 'pay_status'],
    ];
    return $map[$table] ?? [];
}

function recycle_bin_sales_state_values($pdo, array $ref) {
    $row = recycle_bin_sales_select_ref($pdo, $ref['table'] ?? '', $ref['id'] ?? 0);
    $out = [];
    if (!$row) return $out;
    foreach (recycle_bin_sales_state_fields($ref['table'] ?? '') as $f) {
        $out[$f] = array_key_exists($f, $row) ? (string)$row[$f] : '';
    }
    return $out;
}

function recycle_bin_sales_state_matches($pdo, array $ref, array $expectedRow) {
    $cur = recycle_bin_sales_state_values($pdo, $ref);
    if (!$cur) return false;
    $fields = recycle_bin_sales_state_fields($ref['table'] ?? '');
    if (!$fields) return true;
    foreach ($fields as $f) {
        $exp = array_key_exists($f, $expectedRow) ? (string)$expectedRow[$f] : '';
        if (($cur[$f] ?? '') !== $exp) return false;
    }
    return true;
}

function recycle_bin_rewrite_file_refs($row, array $renamed) {
    if (!$renamed || !is_array($row)) return $row;
    foreach ($row as $k => $v) {
        if (!is_string($v) || $v === '') continue;
        if (isset($renamed[$v])) {
            $row[$k] = $renamed[$v];
            continue;
        }
        if ($v[0] === '[') {
            $arr = json_decode($v, true);
            if (!is_array($arr)) continue;
            $changed = false;
            foreach ($arr as $i => $a) {
                if (is_array($a) && isset($a['path']) && isset($renamed[$a['path']])) {
                    $arr[$i]['path'] = $renamed[$a['path']];
                    $changed = true;
                }
            }
            if ($changed) $row[$k] = json_encode($arr, JSON_UNESCAPED_UNICODE);
        }
    }
    return $row;
}

function recycle_bin_sales_append_note($row, $note) {
    $old = trim((string)($row['remark'] ?? ''));
    $row['remark'] = $old === '' ? $note : ($old . ' ' . $note);
    return $row;
}

function recycle_bin_sales_precheck($pdo, $entry, array &$conflicts, array &$warnings, array &$orphans) {
    $type = $entry['object_type'];
    $cfg = recycle_bin_sales_config($type);
    if (!$cfg) { $conflicts[] = '未知销售单据类型：' . $type; return; }

    $snap = $entry['_snapshot'];
    $obj = $snap['object'] ?? [];
    $row = $obj['row'] ?? [];
    $objId = intval($obj['id'] ?? $entry['object_id']);
    $table = $cfg['table'];

    if (recycle_bin_sales_count($pdo, "SELECT COUNT(*) FROM `{$table}` WHERE id=?", [$objId]) > 0) {
        $conflicts[] = $cfg['label'] . ' ID ' . $objId . ' 已被占用';
    }
    $no = trim((string)($row[$cfg['no_field']] ?? ''));
    if ($no !== '' && recycle_bin_sales_count($pdo, "SELECT COUNT(*) FROM `{$table}` WHERE {$cfg['no_field']}=?", [$no]) > 0) {
        $conflicts[] = '单号 ' . $no . ' 已被占用';
    }

    foreach ($cfg['children'] as $tbl => $child) {
        foreach ($snap['children'][$tbl] ?? [] as $cr) {
            $cid = intval($cr['id'] ?? 0);
            if ($cid <= 0) continue;
            try {
                $q = $pdo->prepare("SELECT * FROM `{$tbl}` WHERE id=?");
                $q->execute([$cid]);
                $exist = $q->fetch(PDO::FETCH_ASSOC);
            } catch (Exception $e) { $exist = false; }
            if ($exist && !recycle_bin_rows_equal($exist, $cr)) {
                $conflicts[] = '关联明细 ' . $tbl . ' ID ' . $cid . ' 已存在且内容被改过';
            }
        }
    }

    // 删除后状态被改动过 → 原样恢复会覆盖别人的新操作，必须阻止（降级恢复仍可用）
    foreach ($snap['upstream'] ?? [] as $key => $ref) {
        if (empty($snap['post_delete'][$key])) continue;
        if (!recycle_bin_sales_state_matches($pdo, $snap['post_delete'][$key], $snap['post_delete'][$key]['row'])) {
            $conflicts[] = '删除后上游状态已变化（' . $key . '），原样恢复会覆盖后续操作';
        }
    }

    if ($type === 'quote') {
        $cid = intval($row['customer_id'] ?? 0);
        if ($cid > 0 && recycle_bin_sales_count($pdo, "SELECT COUNT(*) FROM customers WHERE id=?", [$cid]) === 0) {
            $warnings[] = '原客户 ID ' . $cid . ' 已不存在，恢复后非管理员可能看不到该报价';
        }
        if (!empty($row['contract_id']) && !recycle_bin_sales_select_ref($pdo, 'sales_contracts', $row['contract_id'])) {
            $warnings[] = '快照中的来源合同已不存在，原样恢复会保留失效的合同 ID';
        }
    } elseif ($type === 'contract') {
        $qid = intval($row['quote_id'] ?? 0);
        $quote = recycle_bin_sales_select_ref($pdo, 'sales_quotes', $qid);
        if (!$quote) {
            $conflicts[] = '来源报价单 ID ' . $qid . ' 不存在，合同恢复后没有明细来源';
        } else {
            $occupied = recycle_bin_sales_count($pdo, "SELECT COUNT(*) FROM sales_contracts WHERE quote_id=? AND id<>?", [$qid, $objId]);
            if ($occupied > 0) $conflicts[] = '来源报价单已被另一份合同占用';
        }
        $tplId = intval($row['template_id'] ?? 0);
        if ($tplId > 0 && !recycle_bin_sales_select_ref($pdo, 'print_templates', $tplId)) {
            $warnings[] = '原合同模板 ID ' . $tplId . ' 已不存在，打印时会回落默认模板';
        }
        $orders = recycle_bin_sales_count($pdo, "SELECT COUNT(*) FROM sales_orders WHERE contract_id=? AND status<>'cancelled'", [$objId]);
        if ($orders > 0) $warnings[] = '合同 ID 下已有 ' . $orders . ' 张有效订单，恢复合同会重新接通履约链';
    } elseif ($type === 'sales_order') {
        $cid = intval($row['customer_id'] ?? 0);
        if ($cid > 0 && recycle_bin_sales_count($pdo, "SELECT COUNT(*) FROM customers WHERE id=?", [$cid]) === 0) {
            $warnings[] = '原客户 ID ' . $cid . ' 已不存在，恢复后非管理员可能看不到该订单';
        }
        $contractRef = $snap['upstream']['contract'] ?? null;
        $quoteRef = $snap['upstream']['quote'] ?? null;
        if ($contractRef && !recycle_bin_sales_select_ref($pdo, $contractRef['table'], $contractRef['id'])) {
            $conflicts[] = '来源合同 ID ' . intval($contractRef['id']) . ' 不存在';
        }
        if ($quoteRef) {
            if (!recycle_bin_sales_select_ref($pdo, $quoteRef['table'], $quoteRef['id'])) {
                $conflicts[] = '来源报价单 ID ' . intval($quoteRef['id']) . ' 不存在';
            } else {
                $held = recycle_bin_sales_count($pdo, "SELECT COUNT(*) FROM sales_quotes WHERE id=? AND order_id<>? AND order_id IS NOT NULL", [$quoteRef['id'], $objId]);
                if ($held > 0) $conflicts[] = '来源报价单已被另一张订单占用';
            }
        }
        // 校验器：只报告差异，绝不在这里写回任何金额/状态
        $alloc = 0.0;
        try {
            $st = $pdo->prepare("SELECT COALESCE(SUM(a.amount),0) FROM receipt_allocations a JOIN receipts r ON r.id=a.receipt_id WHERE a.order_id=? AND r.status='confirmed'");
            $st->execute([$objId]);
            $alloc = floatval($st->fetchColumn());
        } catch (Exception $e) {}
        if (abs($alloc - floatval($row['received_amount'] ?? 0)) > 0.01) {
            $warnings[] = '快照已收金额 ¥' . format_money_for_recycle($row['received_amount'] ?? 0)
                . ' 与当前核销合计 ¥' . format_money_for_recycle($alloc) . ' 不一致，按快照恢复（未调用收款重算）';
        }
        $contractId = intval($row['contract_id'] ?? 0);
        if ($contractId > 0) {
            $cancelled = recycle_bin_sales_count($pdo, "SELECT COUNT(*) FROM sales_orders WHERE contract_id=? AND status='cancelled'", [$contractId]);
            if ($cancelled > 0) $warnings[] = '来源合同下仍有 ' . $cancelled . ' 张已取消订单，首次转单的费用/优惠口径请以合同详情为准';
        }
    } elseif ($type === 'sales_outstock') {
        if (($row['status'] ?? '') !== 'cancelled') {
            $conflicts[] = '快照状态不是「已撤销」，不能从回收站恢复有效出库单';
        }
        $oid = intval($row['order_id'] ?? 0);
        if ($oid > 0 && !recycle_bin_sales_select_ref($pdo, 'sales_orders', $oid)) {
            $warnings[] = '关联订单 ID ' . $oid . ' 已不存在，恢复后按手工出库显示';
        }
        $warnings[] = '恢复后出库单仍为「已撤销」，不会重复扣减或回滚库存';
    }

    $orphans = recycle_bin_sales_orphans($pdo, $type, $objId);
    if ($orphans) {
        $labels = [];
        foreach ($orphans as $o) $labels[] = $o['label'] . '(' . $o['count'] . ')';
        $warnings[] = '发现仍引用该单据 ID 的数据：' . implode('、', $labels);
    }
}

function format_money_for_recycle($v) {
    return function_exists('format_money') ? format_money($v) : number_format(floatval($v), 2, '.', '');
}

function recycle_bin_sales_restore_original($pdo, $entry, array $moved, array &$report) {
    $snap = $entry['_snapshot'];
    $cfg = recycle_bin_sales_config($entry['object_type']);
    $obj = $snap['object'] ?? [];
    recycle_bin_insert_row($pdo, $cfg['table'], $obj['row']);

    foreach ($cfg['children'] as $tbl => $child) {
        foreach ($snap['children'][$tbl] ?? [] as $row) {
            $cid = intval($row['id'] ?? 0);
            if ($cid <= 0) continue;
            $exist = recycle_bin_sales_count($pdo, "SELECT COUNT(*) FROM `{$tbl}` WHERE id=?", [$cid]);
            if ($exist === 0) recycle_bin_insert_row($pdo, $tbl, $row);
        }
    }

    $restored = [];
    foreach ($snap['upstream'] ?? [] as $key => $ref) {
        // 出库单撤销/删除不改订单状态，恢复时不得回头覆盖订单当前的收款/出库状态
        if ($entry['object_type'] === 'sales_outstock') break;
        if (empty($snap['post_delete'][$key])) continue;
        $table = (string)($ref['table'] ?? '');
        $fields = recycle_bin_sales_state_fields($table);
        if (!$fields || !recycle_bin_sales_state_matches($pdo, $snap['post_delete'][$key], $snap['post_delete'][$key]['row'])) {
            continue;
        }
        $sets = []; $vals = [];
        foreach ($fields as $f) {
            if (!array_key_exists($f, $ref['row'])) continue;
            $sets[] = "`{$f}`=?";
            $vals[] = $ref['row'][$f];
        }
        if (!$sets) continue;
        $vals[] = intval($ref['id']);
        $pdo->prepare("UPDATE `{$table}` SET " . implode(',', $sets) . " WHERE id=?")->execute($vals);
        $restored[] = $key;
    }
    $report['upstream_restored'] = $restored;
}

function recycle_bin_sales_new_no($pdo, $type) {
    $cfg = recycle_bin_sales_config($type);
    if (!$cfg) throw new Exception('未知销售单据类型');
    $prefix = (string)($cfg['prefix'] ?: 'DJ');
    for ($i = 0; $i < 5; $i++) {
        $no = function_exists('generate_bill_no')
            ? generate_bill_no($prefix)
            : $prefix . date('Ymd') . substr((string)intval(microtime(true) * 1000), -4) . str_pad((string)mt_rand(1, 99), 2, '0', STR_PAD_LEFT);
        if (recycle_bin_sales_count($pdo, "SELECT COUNT(*) FROM `{$cfg['table']}` WHERE {$cfg['no_field']}=?", [$no]) === 0) return $no;
    }
    throw new Exception('无法生成不冲突的新单号');
}

function recycle_bin_sales_downgrade_row($pdo, $type, array $row, $newNo, $entryId, array $renamed) {
    $cfg = recycle_bin_sales_config($type);
    $new = $row;
    unset($new['id']);
    $new[$cfg['no_field']] = $newNo;
    $now = date('Y-m-d H:i:s');
    $new['created_at'] = $now;
    if (array_key_exists('updated_at', $new)) $new['updated_at'] = $now;
    $note = '原单号：' . (string)($row[$cfg['no_field']] ?? '') . '（回收站降级恢复 #' . intval($entryId) . '）';
    $new = recycle_bin_sales_append_note($new, $note);

    if ($type === 'quote') {
        $new['status'] = 'draft';
        $new['order_id'] = null;
        $new['contract_id'] = null;
        $new['total_amount'] = 0;
    } elseif ($type === 'contract') {
        $qid = intval($row['quote_id'] ?? 0);
        $quoteOk = $qid > 0 && recycle_bin_sales_select_ref($pdo, 'sales_quotes', $qid);
        $occupied = $quoteOk ? recycle_bin_sales_count($pdo, "SELECT COUNT(*) FROM sales_contracts WHERE quote_id=?", [$qid]) : 0;
        $new['quote_id'] = ($quoteOk && $occupied === 0) ? $qid : 0;
        $new['status'] = 'draft';
        $new['total_amount'] = 0;
        $new['deposit_amount'] = 0;
        $new['balance_amount'] = 0;
    } elseif ($type === 'sales_order') {
        $cid = intval($row['contract_id'] ?? 0);
        $new['contract_id'] = ($cid > 0 && recycle_bin_sales_select_ref($pdo, 'sales_contracts', $cid)) ? $cid : null;
        $new['status'] = 'draft';
        $new['total_amount'] = 0;
        $new['received_amount'] = 0;
        $new['pay_status'] = 'unpaid';
        $new['cancel_reason'] = null;
    } elseif ($type === 'sales_outstock') {
        $oid = intval($row['order_id'] ?? 0);
        $new['order_id'] = ($oid > 0 && recycle_bin_sales_select_ref($pdo, 'sales_orders', $oid)) ? $oid : 0;
        $new['status'] = 'draft';
        $new['total_amount'] = 0;
        $new['pay_status'] = 'unpaid';
        $new['pay_updated_at'] = null;
        $new['pay_remark'] = $note;
    }
    return recycle_bin_rewrite_file_refs($new, $renamed);
}

function recycle_bin_sales_restore_downgrade($pdo, $entry, array $renamed, array &$report) {
    $snap = $entry['_snapshot'];
    $cfg = recycle_bin_sales_config($entry['object_type']);
    $obj = $snap['object'] ?? [];
    $row = $obj['row'] ?? [];
    $newNo = recycle_bin_sales_new_no($pdo, $entry['object_type']);
    $newRow = recycle_bin_sales_downgrade_row($pdo, $entry['object_type'], $row, $newNo, $entry['id'], $renamed);
    recycle_bin_insert_row($pdo, $cfg['table'], $newRow, false);
    $newId = intval($pdo->lastInsertId());

    foreach ($cfg['children'] as $tbl => $child) {
        foreach ($snap['children'][$tbl] ?? [] as $cr) {
            $cr = recycle_bin_rewrite_file_refs($cr, $renamed);
            unset($cr['id']);
            $cr[$child['fk']] = $newId;
            if ($tbl === 'sales_order_items') $cr['shipped_qty'] = 0;
            recycle_bin_insert_row($pdo, $tbl, $cr, false);
        }
    }

    $report['mode'] = 'downgrade';
    $report['new_id'] = $newId;
    $report['new_no'] = $newNo;
    $report['original_no'] = $entry['original_no'];
    $report['note'] = '新单号 + 草稿状态恢复；金额/收款/出库等派生字段已重置，原单号写入备注。订单与合同的上游状态未改动。';
}

function recycle_bin_load_entry($pdo, $entryId) {
    recycle_bin_ensure_ready();
    $st = $pdo->prepare("SELECT * FROM recycle_bin WHERE id=?");
    $st->execute([intval($entryId)]);
    $entry = $st->fetch(PDO::FETCH_ASSOC);
    if (!$entry) throw new Exception('回收站记录不存在');
    $entry['_snapshot'] = json_decode($entry['snapshot_json'] ?: '{}', true);
    if (!is_array($entry['_snapshot'])) $entry['_snapshot'] = [];
    $entry['_manifest'] = json_decode($entry['file_manifest'] ?: '[]', true);
    if (!is_array($entry['_manifest'])) $entry['_manifest'] = [];
    return $entry;
}

function recycle_bin_precheck($pdo, $entryId) {
    $entry = recycle_bin_load_entry($pdo, $entryId);
    $snap = $entry['_snapshot'];
    $conflicts = [];
    $warnings = [];
    $orphans = [];

    if ($entry['status'] !== 'pending') {
        $conflicts[] = '该记录已恢复或已彻底删除，不能重复恢复';
    }

    $obj = $snap['object'] ?? [];
    $objId = intval($obj['id'] ?? $entry['object_id']);
    $table = $obj['table'] ?? '';

    if ($table === 'customers') {
        $st = $pdo->prepare("SELECT COUNT(*) FROM customers WHERE id=?");
        $st->execute([$objId]);
        if (intval($st->fetchColumn()) > 0) $conflicts[] = '客户 ID ' . $objId . ' 已被占用';

        $childChecks = [
            'customer_followups' => '跟进记录',
            'customer_transfer_logs' => '转移记录',
        ];
        foreach ($childChecks as $tbl => $label) {
            foreach ($snap['children'][$tbl] ?? [] as $row) {
                $q = $pdo->prepare("SELECT * FROM `{$tbl}` WHERE id=?");
                $q->execute([intval($row['id'])]);
                $exist = $q->fetch(PDO::FETCH_ASSOC);
                if ($exist && !recycle_bin_rows_equal($exist, $row)) {
                    $conflicts[] = $label . ' ID ' . intval($row['id']) . ' 已存在且内容被改过';
                }
            }
        }
        foreach ($snap['children']['user_customer_flags'] ?? [] as $flag) {
            $q = $pdo->prepare("SELECT id FROM user_customer_flags WHERE user_id=? AND customer_id=? LIMIT 1");
            $q->execute([intval($flag['user_id']), intval($flag['customer_id'])]);
            if ($q->fetch()) {
                $warnings[] = '用户 ' . intval($flag['user_id']) . ' 的置顶/标红已存在，恢复时保留现有标记';
            }
        }

        $orphans = recycle_bin_customer_orphans($pdo, $objId);
        if ($orphans) {
            $labels = [];
            foreach ($orphans as $o) $labels[] = $o['label'] . '(' . $o['count'] . ')';
            $warnings[] = '发现仍引用该客户 ID 的孤儿数据：' . implode('、', $labels);
        }
        $custRow = $obj['row'] ?? [];
        if (!empty($custRow['owner_id'])) {
            $u = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id=?");
            $u->execute([intval($custRow['owner_id'])]);
            if (intval($u->fetchColumn()) === 0) {
                $warnings[] = '原归属人已不存在，恢复后非管理员可能看不到该客户';
            }
        }
        if (intval($custRow['in_pool'] ?? 0) === 1) {
            $warnings[] = '原客户在公海，恢复后不会出现在客户资料列表，只在公海池显示';
        } else {
            $warnings[] = '恢复后 last_followed_at 将重置为当前时间，避免刚恢复就被公海自动回收';
        }
    } elseif ($table === 'customer_followups') {
        $st = $pdo->prepare("SELECT COUNT(*) FROM customer_followups WHERE id=?");
        $st->execute([$objId]);
        if (intval($st->fetchColumn()) > 0) $conflicts[] = '跟进 ID ' . $objId . ' 已被占用';

        $cid = intval($obj['row']['customer_id'] ?? 0);
        if ($cid > 0) {
            $c = $pdo->prepare("SELECT COUNT(*) FROM customers WHERE id=?");
            $c->execute([$cid]);
            if (intval($c->fetchColumn()) === 0) {
                $conflicts[] = '所属客户 ID ' . $cid . ' 不存在，请先恢复客户';
            }
        }
    } elseif (in_array($entry['object_type'], recycle_bin_sales_types(), true)) {
        recycle_bin_sales_precheck($pdo, $entry, $conflicts, $warnings, $orphans);
    } else {
        $conflicts[] = '未知回收站对象类型：' . $table;
    }

    foreach ($entry['_manifest'] as $f) {
        if (empty($f['moved']) || empty($f['original'])) continue;
        $dst = recycle_bin_physical_path($f['original']);
        if ($dst && file_exists($dst)) {
            $conflicts[] = '附件原路径已被占用：' . $f['original'];
        }
    }

    return [
        'ok' => empty($conflicts),
        'entry' => $entry,
        'conflicts' => $conflicts,
        'warnings' => $warnings,
        'orphans' => $orphans,
    ];
}

function recycle_bin_finish_entry($pdo, $entryId, $status, array $report, $byColumn, $atColumn) {
    // Q12=A：恢复后只保留审计摘要，释放 snapshot_json / file_manifest 大字段
    $pdo->prepare("UPDATE recycle_bin SET status=?, active=NULL, snapshot_json='{}', file_manifest=NULL, {$byColumn}=?, {$atColumn}=?, restore_report=? WHERE id=?")
        ->execute([$status, intval(get_user_id()), date('Y-m-d H:i:s'), json_encode($report, JSON_UNESCAPED_UNICODE), intval($entryId)]);
}

function recycle_bin_restore($pdo, $entryId, $mode = 'original') {
    recycle_bin_ensure_ready();
    if (!in_array($mode, ['original', 'downgrade'], true)) {
        throw new Exception('未知恢复方式：' . $mode);
    }
    $entry = recycle_bin_load_entry($pdo, $entryId);
    if ($entry['status'] !== 'pending') {
        throw new Exception('该记录已恢复或已彻底删除，不能重复恢复');
    }
    $check = recycle_bin_precheck($pdo, $entryId);
    if ($mode === 'original' && !$check['ok']) {
        throw new Exception('恢复预检未通过：' . implode('；', $check['conflicts']));
    }
    $isSales = in_array($entry['object_type'], recycle_bin_sales_types(), true);
    if ($mode === 'downgrade' && !$isSales) {
        throw new Exception('降级恢复仅适用于销售单据');
    }
    $entry = $check['entry'];
    $snap = $entry['_snapshot'];
    $obj = $snap['object'] ?? [];
    $table = $obj['table'] ?? '';

    $started = !$pdo->inTransaction();
    if ($started) $pdo->beginTransaction();
    $moved = [];
    $renamed = [];
    $extraReport = [];
    try {
        // 降级恢复时原附件路径可能已被占用：改名移回并把新路径写进新单据快照字段
        recycle_bin_restore_files($entry['_manifest'], $moved, $mode === 'downgrade', $renamed);

        if ($isSales) {
            if ($mode === 'downgrade') {
                recycle_bin_sales_restore_downgrade($pdo, $entry, $renamed, $extraReport);
            } else {
                recycle_bin_sales_restore_original($pdo, $entry, $moved, $extraReport);
            }
        } elseif ($mode === 'downgrade') {
            throw new Exception('降级恢复仅适用于销售单据');
        } elseif ($table === 'customers') {
            recycle_bin_insert_row($pdo, 'customers', $obj['row']);

            foreach ($snap['children']['customer_followups'] ?? [] as $row) {
                $q = $pdo->prepare("SELECT COUNT(*) FROM customer_followups WHERE id=?");
                $q->execute([intval($row['id'])]);
                if (intval($q->fetchColumn()) === 0) recycle_bin_insert_row($pdo, 'customer_followups', $row);
            }
            foreach ($snap['children']['customer_transfer_logs'] ?? [] as $row) {
                $q = $pdo->prepare("SELECT COUNT(*) FROM customer_transfer_logs WHERE id=?");
                $q->execute([intval($row['id'])]);
                if (intval($q->fetchColumn()) === 0) recycle_bin_insert_row($pdo, 'customer_transfer_logs', $row);
            }
            foreach ($snap['children']['user_customer_flags'] ?? [] as $row) {
                $q = $pdo->prepare("SELECT id FROM user_customer_flags WHERE user_id=? AND customer_id=? LIMIT 1");
                $q->execute([intval($row['user_id']), intval($row['customer_id'])]);
                if (!$q->fetch()) recycle_bin_insert_row($pdo, 'user_customer_flags', $row, false);
            }
            $custRow = $obj['row'] ?? [];
            if (intval($custRow['in_pool'] ?? 0) !== 1 && !empty($custRow['owner_id'])) {
                $pdo->prepare("UPDATE customers SET last_followed_at=? WHERE id=?")
                    ->execute([date('Y-m-d H:i:s'), intval($obj['id'])]);
            }
        } elseif ($table === 'customer_followups') {
            recycle_bin_insert_row($pdo, 'customer_followups', $obj['row']);
            $cid = intval($obj['row']['customer_id'] ?? 0);
            if ($cid > 0) {
                $pdo->prepare("UPDATE customers SET last_followed_at=? WHERE id=? AND in_pool=0")
                    ->execute([date('Y-m-d H:i:s'), $cid]);
            }
        }

        $report = [
            'mode' => $mode,
            'object_type' => $entry['object_type'],
            'object_id' => intval($entry['object_id']),
            'original_no' => $entry['original_no'],
            'conflicts' => $check['conflicts'],
            'warnings' => $check['warnings'],
            'precheck_conflicts' => $check['conflicts'],
            'orphans' => $check['orphans'],
            'restored_files' => count($moved),
            'renamed_files' => $renamed,
        ];
        if ($extraReport) $report = array_merge($report, $extraReport);
        recycle_bin_finish_entry($pdo, intval($entryId), 'restored', $report, 'restored_by', 'restored_at');
        // 附件已移回，清掉可能留下的空隔离目录
        recycle_bin_delete_dir(recycle_bin_quarantine_dir() . '/' . intval($entryId));
        $logMode = $mode === 'downgrade' ? '降级恢复' : '恢复';
        add_log(get_user_id(), 'restore', 'recycle_bin', $logMode . '回收站记录 #' . intval($entryId)
            . '（' . $entry['object_type'] . '#' . intval($entry['object_id']) . '）');
        if ($started) $pdo->commit();
        return $report;
    } catch (Exception $e) {
        if ($started && $pdo->inTransaction()) $pdo->rollBack();
        recycle_bin_rollback_files($moved);
        throw $e;
    }
}

function recycle_bin_purge($pdo, $entryId) {
    recycle_bin_ensure_ready();
    $entry = recycle_bin_load_entry($pdo, $entryId);
    if (($entry['status'] ?? 'pending') !== 'pending') {
        throw new Exception('不是待恢复记录或记录不存在');
    }

    // DB 状态先落地，再删隔离文件。
    // 原顺序是先删文件后改状态：中途失败会让回收站仍显示「可恢复」但附件已经没了。
    $started = !$pdo->inTransaction();
    try {
        if ($started) $pdo->beginTransaction();
        $st = $pdo->prepare("UPDATE recycle_bin SET status='purged', active=NULL, snapshot_json='{}', file_manifest=NULL, purged_by=?, purged_at=? WHERE id=? AND status='pending'");
        $st->execute([intval(get_user_id()), date('Y-m-d H:i:s'), intval($entryId)]);
        if ($st->rowCount() !== 1) {
            throw new Exception('记录状态已变化，未能锁定待删除记录');
        }
        if ($started) $pdo->commit();
    } catch (Exception $e) {
        if ($started && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    // 文件删除失败不影响 DB 的彻底删除语义，只留下孤儿隔离文件待运维清理，
    // 绝不再让「文件已删、DB 仍可恢复」这种危险状态出现。
    $failedFiles = [];
    foreach ($entry['_manifest'] as $f) {
        if (empty($f['moved']) || empty($f['quarantine'])) continue;
        $path = recycle_bin_physical_path($f['quarantine']);
        if ($path && file_exists($path) && !@unlink($path)) {
            $failedFiles[] = basename($path);
        }
    }
    recycle_bin_delete_dir(recycle_bin_quarantine_dir() . '/' . intval($entryId));
    add_log(get_user_id(), 'purge', 'recycle_bin', '彻底删除回收站记录 #' . intval($entryId)
        . ($failedFiles ? '；隔离文件删除失败需人工清理: ' . implode(', ', $failedFiles) : ''));
}

/**
 * 批量彻底删除：只处理 pending，单条失败不中断整批。
 * 复用 recycle_bin_purge() 的单条语义（删隔离附件 + 清快照 + 写单条日志）。
 *
 * @return array ['ok'=>[成功的ID], 'failed'=>[['id'=>ID,'msg'=>原因]], 'total'=>提交数]
 */
function recycle_bin_batch_purge($pdo, array $ids) {
    recycle_bin_ensure_ready();
    $clean = [];
    foreach ($ids as $rid) {
        $rid = intval($rid);
        if ($rid > 0 && !in_array($rid, $clean, true)) $clean[] = $rid;
    }
    // 列表当前上限 200，批量同步限制，避免一次请求无限膨胀
    $clean = array_slice($clean, 0, 200);
    $ok = []; $failed = [];
    if (!$clean) return ['ok' => $ok, 'failed' => $failed, 'total' => 0];

    $ph = implode(',', array_fill(0, count($clean), '?'));
    $st = $pdo->prepare("SELECT id FROM recycle_bin WHERE id IN ($ph) AND status='pending'");
    $st->execute($clean);
    $pending = array_flip(array_column($st->fetchAll(PDO::FETCH_ASSOC), 'id'));

    foreach ($clean as $rid) {
        if (!isset($pending[$rid])) {
            $failed[] = ['id' => $rid, 'msg' => '不是待恢复记录或记录不存在'];
            continue;
        }
        try {
            recycle_bin_purge($pdo, $rid);
            $ok[] = $rid;
        } catch (Exception $e) {
            $failed[] = ['id' => $rid, 'msg' => $e->getMessage()];
        }
    }
    if ($ok) {
        add_log(get_user_id(), 'batch_purge', 'recycle_bin',
            '批量彻底删除 ' . count($ok) . ' 条待恢复记录：#' . implode(',#', $ok));
    }
    return ['ok' => $ok, 'failed' => $failed, 'total' => count($clean)];
}

function recycle_bin_delete_dir($dir) {
    if (!is_dir($dir)) return;
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            if ($file->isDir()) @rmdir($file->getPathname());
            else @unlink($file->getPathname());
        }
        @rmdir($dir);
    } catch (Exception $e) {}
}

function recycle_bin_clear_history($pdo) {
    recycle_bin_ensure_ready();
    $ids = $pdo->query("SELECT id FROM recycle_bin WHERE status IN ('restored','purged')")->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) return 0;
    $ids = array_map('intval', $ids);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $pdo->prepare("DELETE FROM recycle_bin WHERE id IN ($ph)")->execute($ids);
    $base = recycle_bin_quarantine_dir();
    foreach ($ids as $id) {
        recycle_bin_delete_dir($base . '/' . $id);
    }
    add_log(get_user_id(), 'clear_history', 'recycle_bin', '清理回收站历史记录 ' . count($ids) . ' 条（已恢复/已彻底删除）');
    return count($ids);
}

function recycle_bin_clear_all($pdo) {
    recycle_bin_ensure_ready();
    $pdo->exec("DELETE FROM recycle_bin");
    recycle_bin_delete_dir(recycle_bin_quarantine_dir());
}
