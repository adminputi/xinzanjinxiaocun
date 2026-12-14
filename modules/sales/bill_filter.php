<?php
/**
 * 销售单据列表：业务员 / 状态筛选
 *
 * 报价、合同、订单、出库四个列表都要「搜业务员 + 按业务员筛 + 按状态筛」，
 * 逻辑一样，抽一份共用：以后加筛选条件只改这里。
 *
 * 两个口径说明：
 * 1. 单据里存的是 employee_id（users.id），不是业务员名字。所以「搜业务员」
 *    必须 JOIN users 才能按 real_name 匹配——四个列表的 COUNT 查询原本都没
 *    JOIN users，调用本文件的条件前要记得给 COUNT 也补上 JOIN，否则会报
 *    Unknown column 'u.real_name'（列表查询本来就有 JOIN，只漏了 COUNT）。
 * 2. 出库单特殊：除了 employee_id，还有 salesperson_name 这个直接存名字的
 *    文本字段（列表里显示的就是它），历史单据存在 employee_id=0 但名字有值
 *    的情况，所以出库单两边都认，避免筛出来漏单。
 */

if (!function_exists('sales_emp_options')) {
    /**
     * 业务员下拉选项：只列「在这张单据表里实际出现过」的业务员
     *
     * 不列整个 users 表：离职的、从没开过单的人占一屏，选了也必定是空结果。
     *
     * @param PDO    $pdo
     * @param string $table   单据表名
     * @param string $idCol   业务员字段
     * @param string $nameCol 可选：直接存名字的文本字段（出库单的 salesperson_name）
     * @param string $scopeJoin  可选：可见范围 JOIN 子句（如 " LEFT JOIN customers c ON c.id=t.customer_id"），
     *                           传了就必须同时传 $scopeWhere；用于受限角色只列出「他可见单据里出现过的业务员」，
     *                           避免 F12/下拉里看到自己看不到的单据的业务员名单（2026-11-25）
     * @param string $scopeWhere 可选：可见范围条件（引用别名 t / c），如 " (c.owner_id=? OR t.user_id=?)"
     * @param array  $scopeParams 可选：$scopeWhere 的绑定参数
     * @return array 业务员名字列表（已去重、已排序）
     */
    function sales_emp_options($pdo, $table, $idCol = 'employee_id', $nameCol = null,
                               $scopeJoin = '', $scopeWhere = '', $scopeParams = [])
    {
        $names = [];
        $scopeSql = $scopeWhere !== '' ? " WHERE $scopeWhere" : '';

        $st = $pdo->prepare("SELECT DISTINCT u.real_name
                           FROM `$table` t
                           JOIN users u ON u.id = t.$idCol
                           $scopeJoin$scopeSql" . ($scopeWhere !== '' ? " AND t.$idCol > 0" : " WHERE t.$idCol > 0"));
        if ($st) {
            $st->execute($scopeParams);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) {
                if (trim((string)$n) !== '') $names[trim((string)$n)] = true;
            }
        }

        if ($nameCol) {
            $st = $pdo->prepare("SELECT DISTINCT t.$nameCol
                               FROM `$table` t
                               $scopeJoin" . ($scopeWhere !== '' ? " WHERE $scopeWhere AND IFNULL(t.$nameCol,'') <> ''" : " WHERE IFNULL(t.$nameCol,'') <> ''"));
            if ($st) {
                $st->execute($scopeParams);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) {
                    if (trim((string)$n) !== '') $names[trim((string)$n)] = true;
                }
            }
        }

        $names = array_keys($names);
        sort($names, SORT_STRING);
        return $names;
    }
}

if (!function_exists('sales_emp_cond')) {
    /**
     * 按业务员名字筛单据的 WHERE 条件（不含 AND，调用方自己包）
     *
     * 传进来的是名字，要反查 users.id 再去匹配 employee_id；
     * 出库单额外把 salesperson_name 也并上。
     *
     * @return array{cond:string,params:array}
     */
    function sales_emp_cond($pdo, $emp, $alias, $idCol = 'employee_id', $nameCol = null)
    {
        $emp = trim((string)$emp);
        if ($emp === '') return ['cond' => '', 'params' => []];

        $eid = 0;
        $st  = $pdo->prepare("SELECT id FROM users WHERE real_name=? LIMIT 1");
        $st->execute([$emp]);
        $eid = intval($st->fetchColumn());

        $parts  = [];
        $params = [];
        if ($eid > 0) { $parts[] = "$alias.$idCol = ?"; $params[] = $eid; }
        if ($nameCol) { $parts[] = "$alias.$nameCol = ?"; $params[] = $emp; }

        // 名字既不在 users 里、也没存成文本 → 注定查不到，直接给个不成立的条件
        if (!$parts) return ['cond' => '1=0', 'params' => []];

        return ['cond' => '(' . implode(' OR ', $parts) . ')', 'params' => $params];
    }
}

if (!function_exists('sales_page_query')) {
    /**
     * 分页链接的查询串：保留当前所有筛选条件，只替换 page
     *
     * 原来订单、出库的分页写死成 ?page=N，一翻页搜索词就丢了；
     * 报价、合同只带了 search，加了业务员筛选后同样会丢。这里统一处理。
     *
     * @param int   $page
     * @param array $keep 要保留的参数名（其余忽略）
     * @return string 形如 "search=abc&employee=%E5%BC%A0%E4%B8%89&page=2"
     */
    function sales_page_query($page, $keep = [])
    {
        $out = [];
        foreach ($keep as $k) {
            $v = $_GET[$k] ?? '';
            if ($v === '' || $v === null) continue;
            if (is_array($v)) continue;
            $out[$k] = $v;
        }
        $out['page'] = $page;
        return htmlspecialchars(http_build_query($out), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('sales_status_select')) {
    /**
     * 状态筛选下拉：选项来自各页自己的 $statusLabels（值 => 中文），
     * 保证下拉里写的和列表里显示的是同一套说法。
     *
     * @param array  $labels   ['draft'=>'草稿', ...]
     * @param string $current  当前选中的值
     * @param string $allValue 「全部状态」选项的 value（默认 ''；出库/订单传 'all' 以区分
     *                          「默认视图（隐藏已撤销/已取消）」与「真·全部」）
     * @param string $allLabel 「全部状态」选项的显示文字
     * @return string HTML
     */
    function sales_status_select($labels, $current = '', $allValue = '', $allLabel = '全部状态')
    {
        $html = '<select name="status" class="form-control" style="width:auto;" onchange="this.form.submit()">'
              . '<option value="' . htmlspecialchars($allValue, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($allLabel, ENT_QUOTES, 'UTF-8') . '</option>';
        foreach ($labels as $val => $label) {
            $sel = ($current === (string)$val) ? ' selected' : '';
            $html .= '<option value="' . htmlspecialchars($val, ENT_QUOTES, 'UTF-8') . '"' . $sel . '>'
                   . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</option>';
        }
        $html .= '</select>';
        return $html;
    }
}

if (!function_exists('sales_emp_select')) {
    /**
     * 业务员筛选下拉：值就是业务员名字（出库单存在文本名没有 users.id 的情况，
     * 用 id 当值会漏掉历史单据，统一用名字最稳）
     */
    function sales_emp_select($options, $current = '')
    {
        $html = '<select name="employee" class="form-control" style="width:auto;" onchange="this.form.submit()">'
              . '<option value="">全部业务员</option>';
        foreach ($options as $name) {
            $sel = ($current === (string)$name) ? ' selected' : '';
            $html .= '<option value="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '"' . $sel . '>'
                   . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</option>';
        }
        $html .= '</select>';
        return $html;
    }
}

/* =====================================================================
 * 业务日期区间筛选（2026-12-12）
 * 客户对账用 date_from/date_to + BETWEEN；四张销售列表沿用同一组参数名。
 * 日期字段各页不同：quote_date / sign_date / order_date / outstock_date。
 * ===================================================================== */

if (!function_exists('sales_is_ymd')) {
    function sales_is_ymd($s) {
        $s = trim((string)$s);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return false;
        $p = explode('-', $s);
        return checkdate((int)$p[1], (int)$p[2], (int)$p[0]);
    }
}

if (!function_exists('sales_date_range')) {
    /**
     * 读取并校验 GET 的日期区间。
     * 起止倒挂时不静默交换，而是返回错误并清空日期条件（用户需自行修正）。
     *
     * @return array ['from','to','range','error']
     */
    function sales_date_range() {
        $from = trim((string)($_GET['date_from'] ?? ''));
        $to   = trim((string)($_GET['date_to'] ?? ''));
        $range = trim((string)($_GET['range'] ?? ''));
        $errors = [];

        if ($from !== '' && !sales_is_ymd($from)) { $errors[] = '开始日期格式不正确'; }
        if ($to !== '' && !sales_is_ymd($to)) { $errors[] = '结束日期格式不正确'; }
        if (!$errors && $from !== '' && $to !== '' && strcmp($from, $to) > 0) {
            $errors[] = '开始日期不能晚于结束日期，请修正后再查询';
        }
        if ($errors) {
            $from = ''; $to = ''; $range = '';
        }
        return ['from' => $from, 'to' => $to, 'range' => $range, 'error' => implode('；', $errors)];
    }
}

if (!function_exists('sales_date_condition')) {
    /**
     * 生成日期 BETWEEN 条件（不含 AND，调用方自己包进 $conditions）。
     * 只有起止都合法时才生效；否则返回空条件，保持原列表口径。
     */
    function sales_date_condition($alias, $field, $from, $to) {
        $alias = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$alias);
        $field = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$field);
        $from = trim((string)$from);
        $to   = trim((string)$to);
        if ($alias === '' || $field === '' || !sales_is_ymd($from) || !sales_is_ymd($to)) {
            return ['cond' => '', 'params' => []];
        }
        return ['cond' => "$alias.$field BETWEEN ? AND ?", 'params' => [$from, $to]];
    }
}

if (!function_exists('sales_date_inputs')) {
    /**
     * 两个日期框 + 本月/上月/近30天/全部快捷按钮 + 查询按钮。
     * 快捷按钮写入隐藏 range 供回显；手动改日期会清空 range。
     */
    function sales_date_inputs($from, $to, $range = '', $error = '') {
        $esc = function ($v, $flags = ENT_QUOTES, $enc = 'UTF-8') {
            return htmlspecialchars((string)$v, $flags, $enc);
        };
        // 快捷按钮的参数必须用单引号 JS 字符串：外层 onclick 属性本身是双引号，
        // 用 json_encode 的双引号会提前闭合属性，导致按钮点击无反应。
        $jsq = function ($v) {
            return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], (string)$v) . "'";
        };
        $from = (string)$from; $to = (string)$to;
        $prevFirst = date('Y-m-01', strtotime('first day of previous month'));
        $prevLast  = date('Y-m-t', strtotime('first day of previous month'));
        $presets = [
            'month'     => ['本月', date('Y-m-01'), date('Y-m-d')],
            'last_month'=> ['上月', $prevFirst, $prevLast],
            'last30'    => ['近30天', date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
            'all'       => ['全部', '', ''],
        ];

        $html = '<input type="hidden" name="range" id="salesDateRange" value="' . $esc((string)$range, ENT_QUOTES, 'UTF-8') . '">';
        $html .= '<input type="date" name="date_from" id="salesDateFrom" class="form-control" style="min-width:140px;" value="'
            . $esc($from, ENT_QUOTES, 'UTF-8') . '" onchange="var r=document.getElementById(\'salesDateRange\'); if(r) r.value=\'\';">';
        $html .= '<span>至</span>';
        $html .= '<input type="date" name="date_to" id="salesDateTo" class="form-control" style="min-width:140px;" value="'
            . $esc($to, ENT_QUOTES, 'UTF-8') . '" onchange="var r=document.getElementById(\'salesDateRange\'); if(r) r.value=\'\';">';
        foreach ($presets as $key => $def) {
            $cls = ($range === $key) ? 'btn btn-primary btn-sm' : 'btn btn-outline btn-sm';
            $html .= '<button type="button" class="' . $cls . '" onclick="salesApplyDate(this,'
                . $jsq($def[1]) . ',' . $jsq($def[2]) . ',' . $jsq($key) . ')">' . $def[0] . '</button>';
        }
        $html .= '<button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-search"></i> 查询</button>';
        if ($error !== '') {
            $html .= '<span style="color:var(--danger,#dc3545);font-size:12px;">' . $esc($error, ENT_QUOTES, 'UTF-8') . '</span>';
        }
        $html .= '<script>'
            . 'if (!window.salesApplyDate) { window.salesApplyDate = function (btn, from, to, range) {'
            . ' var form = btn.form;'
            . ' form.querySelector(\'input[name="date_from"]\').value = from;'
            . ' form.querySelector(\'input[name="date_to"]\').value = to;'
            . ' form.querySelector(\'input[name="range"]\').value = range;'
            . ' form.submit(); }; }'
            . '</script>';
        return $html;
    }
}
