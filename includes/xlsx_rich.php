<?php
/**
 * 富样式 Excel (.xlsx) 导出器（方案A，2026-11-04）
 *
 * 与 xlsx_helper.php 的关系：**独立实现、互不影响**。xlsx_helper 服务商品/客户/供应商
 * 等纯数据导出，保持最简；本文件专门服务"要长得像打印单"的场景（当前只有报价单导出），
 * 在它基础上补了三块能力：
 *   1. 样式系统：字体（大小/加粗/颜色）、填充背景、边框、对齐、换行、数字格式（¥金额）
 *   2. 合并单元格 + 列宽/行高
 *   3. 图片内嵌（xl/media/ + drawing.xml oneCellAnchor），拷走文件、断网图片都在
 *
 * 仍然纯 PHP（ZipArchive + 手拼 OOXML），零外部依赖，不引入 composer。
 * 用法：new xlsx_rich() → colWidth/style/cell/mergeCell/image/rowHeight → download(文件名)
 */

/** 0 基列号 → Excel 列字母（0→A, 25→Z, 26→AA, 702→AAA） */
function xr_col_letter($idx) {
    $idx = intval($idx) + 1;
    $s = '';
    while ($idx > 0) {
        $m = ($idx - 1) % 26;
        $s = chr(65 + $m) . $s;
        $idx = intdiv($idx - 1, 26);
    }
    return $s;
}

/** XML 文本转义（inlineStr 用，始终保留空格/换行由 xml:space="preserve" 负责） */
function xr_esc($s) {
    return htmlspecialchars((string)$s, ENT_XML1 | ENT_COMPAT, 'UTF-8');
}

class xlsx_rich {
    private $colWidths = [];
    private $rows = [];          // r => ['h'=>行高pt|null, 'cells'=>[c=>['v'=>值,'s'=>样式idx]]]
    private $merges = [];
    private $images = [];        // ['r','c','file','w','h','ext'] w/h 为缩放后像素
    private $maxRow = -1;
    private $maxCol = -1;

    private $fonts = [];   private $fontKey = [];
    private $fills = [];   private $fillKey = [];
    private $borders = []; private $borderKey = [];
    private $numFmts = []; private $numFmtKey = [];
    private $xfs = [];     private $xfKey = [];
    private $nextNumFmtId = 164;

    public function __construct() {
        // Excel 规定：fill 0=none 1=gray125、font 0 / border 0 / xf 0 为默认项，必须先占位
        $this->fonts[] = '<font><sz val="11"/><color rgb="FF000000"/><name val="微软雅黑"/></font>';
        $this->fills[] = '<fill><patternFill patternType="none"/></fill>';
        $this->fills[] = '<fill><patternFill patternType="gray125"/></fill>';
        $this->borders[] = '<border><left/><right/><top/><bottom/><diagonal/></border>';
        $this->xfs[] = '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>';
    }

    private function hex6($c) { return 'FF' . strtoupper(ltrim((string)$c, '#')); }

    /**
     * 注册一个样式并返回样式号（相同参数去重复用）。
     * $spec 可用键：size(号) bold(加粗) color(前景hex) bg(背景hex)
     *               border('all'四边 | 'bottom'仅下边 | 默认无边框)
     *               halign(left/center/right) valign(top/center/bottom)
     *               wrap(自动换行) fmt('money'=¥#,##0.00 / 'num2'=#,##0.00 / 'int' / 'text')
     */
    public function style(array $spec) {
        $size  = max(6, intval($spec['size'] ?? 11));
        $bold  = !empty($spec['bold']);
        $color = $this->hex6($spec['color'] ?? '000000');
        $bg    = (isset($spec['bg']) && $spec['bg'] !== '') ? $this->hex6($spec['bg']) : null;
        $border = $spec['border'] ?? 'none';
        $halign = $spec['halign'] ?? null;
        $valign = $spec['valign'] ?? 'center';
        $wrap  = !empty($spec['wrap']);
        $fmt   = $spec['fmt'] ?? null;

        // ---- font ----
        $fk = md5($size.'|'.($bold?1:0).'|'.$color);
        if (!isset($this->fontKey[$fk])) {
            $this->fontKey[$fk] = count($this->fonts);
            $this->fonts[] = '<font>' . ($bold ? '<b/>' : '')
                . '<sz val="'.$size.'"/><color rgb="'.$color.'"/><name val="微软雅黑"/></font>';
        }
        $fontId = $this->fontKey[$fk];

        // ---- fill ----
        if ($bg !== null) {
            $fik = 'bg' . $bg;
            if (!isset($this->fillKey[$fik])) {
                $this->fillKey[$fik] = count($this->fills);
                $this->fills[] = '<fill><patternFill patternType="solid"><fgColor rgb="'.$bg
                    . '"/><bgColor indexed="64"/></patternFill></fill>';
            }
            $fillId = $this->fillKey[$fik];
        } else {
            $fillId = 0;
        }

        // ---- border ----
        if ($border !== 'none') {
            $bk = $border;
            if (!isset($this->borderKey[$bk])) {
                $thin = ' style="thin"><color rgb="FF000000"/></';
                if ($border === 'all') {
                    $bxml = '<border><left'.$thin.'left><right'.$thin.'right><top'.$thin.'top><bottom'.$thin.'bottom><diagonal/></border>';
                } elseif ($border === 'bottom') {
                    $bxml = '<border><left/><right/><top/><bottom'.$thin.'bottom><diagonal/></border>';
                } else {
                    $bxml = '<border><left/><right/><top/><bottom/><diagonal/></border>';
                }
                $this->borderKey[$bk] = count($this->borders);
                $this->borders[] = $bxml;
            }
            $borderId = $this->borderKey[$bk];
        } else {
            $borderId = 0;
        }

        // ---- 数字格式 ----
        $numFmtId = 0;
        if ($fmt === 'num2')      { $numFmtId = 4; }   // 内置 #,##0.00
        elseif ($fmt === 'int')   { $numFmtId = 1; }   // 内置 0
        elseif ($fmt === 'text')  { $numFmtId = 49; }  // 内置 @ 文本
        elseif ($fmt === 'money') {                    // 自定义 ¥#,##0.00
            if (!isset($this->numFmtKey['money'])) {
                $this->numFmtKey['money'] = $this->nextNumFmtId;
                $this->numFmts[] = '<numFmt numFmtId="'.$this->nextNumFmtId.'" formatCode="&quot;¥&quot;#,##0.00"/>';
                $this->nextNumFmtId++;
            }
            $numFmtId = $this->numFmtKey['money'];
        }

        // ---- xf（样式入口）----
        $xk = md5(serialize([$fontId, $fillId, $borderId, $numFmtId, $halign, $valign, $wrap]));
        if (!isset($this->xfKey[$xk])) {
            $this->xfKey[$xk] = count($this->xfs);
            $attrs = 'numFmtId="'.$numFmtId.'" fontId="'.$fontId.'" fillId="'.$fillId
                . '" borderId="'.$borderId.'" xfId="0"';
            if ($numFmtId != 0) $attrs .= ' applyNumberFormat="1"';
            if ($fontId != 0)   $attrs .= ' applyFont="1"';
            if ($fillId != 0)   $attrs .= ' applyFill="1"';
            if ($borderId != 0) $attrs .= ' applyBorder="1"';
            $align = '';
            if ($halign || $valign || $wrap) {
                $attrs .= ' applyAlignment="1"';
                $a = '';
                if ($halign) $a .= ' horizontal="'.$halign.'"';
                if ($valign) $a .= ' vertical="'.$valign.'"';
                if ($wrap)   $a .= ' wrapText="1"';
                $align = '<alignment'.$a.'/>';
            }
            $this->xfs[] = '<xf '.$attrs.'>'.$align.'</xf>';
        }
        return $this->xfKey[$xk];
    }

    /** 设置列宽（单位=字符，Excel 与打印模板的 width 同语义） */
    public function colWidth($c, $w) {
        $this->colWidths[intval($c)] = floatval($w);
        if ($c > $this->maxCol) $this->maxCol = $c;
    }

    public function rowHeight($r, $pt) {
        $r = intval($r);
        $this->ensureRow($r);
        $this->rows[$r]['h'] = floatval($pt);
    }

    private function ensureRow($r) {
        if (!isset($this->rows[$r])) $this->rows[$r] = ['h' => null, 'cells' => []];
    }

    /** 写单元格。数值类型（int/float）写数字单元格（Excel 里可直接求和）；字符串一律按文本保留 */
    public function cell($r, $c, $v, $style = 0) {
        $r = intval($r); $c = intval($c);
        $this->ensureRow($r);
        $this->rows[$r]['cells'][$c] = ['v' => $v, 's' => intval($style)];
        if ($r > $this->maxRow) $this->maxRow = $r;
        if ($c > $this->maxCol) $this->maxCol = $c;
    }

    /**
     * 合并单元格。$v/$style 写入左上角，同时给范围内其余格补同样式（空值）——
     * 合并区的边框取自各成员格的样式，缺格会掉边框，所以必须补齐
     */
    public function mergeCell($r1, $c1, $r2, $c2, $v = '', $style = 0) {
        $r1 = intval($r1); $c1 = intval($c1); $r2 = intval($r2); $c2 = intval($c2);
        for ($r = $r1; $r <= $r2; $r++) {
            for ($c = $c1; $c <= $c2; $c++) {
                $this->cell($r, $c, ($r === $r1 && $c === $c1) ? $v : '', $style);
            }
        }
        $this->merges[] = [$r1, $c1, $r2, $c2];
    }

    /**
     * 在 (r,c) 格内嵌图片。两种缩放模式：
     *   $fit='box'   （默认）等比缩放到 maxW×maxH 框内，且不放大 → 大图/小图宽度不一致
     *   $fit='width' 固定宽度 = maxW 像素，高度按原图比例（允许放大）→ 所有图片宽度一致
     * 返回 ['w'=>px,'h'=>px]（缩放后，调用方据此撑行高）；文件不存在/不可识别返回 null
     */
    public function image($r, $c, $filePath, $maxW = 100, $maxH = 75, $fit = 'box') {
        $filePath = (string)$filePath;
        if ($filePath === '' || !is_file($filePath)) return null;
        $info = @getimagesize($filePath);
        if (!$info || empty($info[0]) || empty($info[1])) return null;
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'bmp'], true)) return null;
        if ($fit === 'width') {
            $scale = $maxW / $info[0];              // 只按宽度算，高度自然等比
        } else {
            $scale = min($maxW / $info[0], $maxH / $info[1], 1);
        }
        $w = max(1, (int)round($info[0] * $scale));
        $h = max(1, (int)round($info[1] * $scale));
        $this->images[] = ['r' => intval($r), 'c' => intval($c), 'file' => $filePath, 'w' => $w, 'h' => $h, 'ext' => $ext];
        return ['w' => $w, 'h' => $h];
    }

    /** 组装 xlsx 并作为下载输出 */
    public function download($filename) {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        @ob_start();

        $tmpDir = __DIR__ . '/../uploads/tmp/';
        if (!is_dir($tmpDir)) @mkdir($tmpDir, 0755, true);
        $tmpFile = $tmpDir . 'xlsxr_' . uniqid() . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @ob_end_clean();
            die('无法创建Excel文件');
        }

        // ================= styles.xml =================
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        if ($this->numFmts) {
            $styles .= '<numFmts count="'.count($this->numFmts).'">'.implode('', $this->numFmts).'</numFmts>';
        }
        $styles .= '<fonts count="'.count($this->fonts).'">'.implode('', $this->fonts).'</fonts>'
            . '<fills count="'.count($this->fills).'">'.implode('', $this->fills).'</fills>'
            . '<borders count="'.count($this->borders).'">'.implode('', $this->borders).'</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="'.count($this->xfs).'">'.implode('', $this->xfs).'</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
        $zip->addFromString('xl/styles.xml', $styles);

        // ================= 图片：media + drawing =================
        $drawingXml = '';
        $mediaDefaults = [];
        if ($this->images) {
            $ctypes = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
                       'gif' => 'image/gif', 'bmp' => 'image/bmp'];
            $anchors = '';
            $dRels = '';
            foreach ($this->images as $i => $img) {
                $n = $i + 1;
                $mediaName = 'image' . $n . '.' . $img['ext'];
                $zip->addFile($img['file'], 'xl/media/' . $mediaName);
                $mediaDefaults[$img['ext']] = $ctypes[$img['ext']];
                $rid = 'rId' . $n;
                $dRels .= '<Relationship Id="'.$rid.'"'
                    . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
                    . ' Target="../media/'.$mediaName.'"/>';
                // EMU：1 像素 = 9525 EMU。锚点留 2~4px 内边距让图片不顶死边框
                $cx = $img['w'] * 9525;
                $cy = $img['h'] * 9525;
                $anchors .= '<xdr:oneCellAnchor>'
                    . '<xdr:from><xdr:col>'.$img['c'].'</xdr:col><xdr:colOff>38100</xdr:colOff>'
                    . '<xdr:row>'.$img['r'].'</xdr:row><xdr:rowOff>28575</xdr:rowOff></xdr:from>'
                    . '<xdr:ext cx="'.$cx.'" cy="'.$cy.'"/>'
                    . '<xdr:pic><xdr:nvPicBlock><xdr:cNvPr id="'.($n + 1).'" name="图片 '.$n.'"/><xdr:cNvPicPr/></xdr:nvPicBlock>'
                    . '<xdr:blipFill><a:blip r:embed="'.$rid.'"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
                    . '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm>'
                    . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic>'
                    . '<xdr:clientData/></xdr:oneCellAnchor>';
            }
            $drawingXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"'
                . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
                . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . $anchors . '</xdr:wsDr>';
            $zip->addFromString('xl/drawings/drawing1.xml', $drawingXml);
            $zip->addFromString('xl/drawings/_rels/drawing1.xml.rels',
                '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . $dRels . '</Relationships>');
            // worksheet → drawing 的关系（sheet 的 rId1）
            $zip->addFromString('xl/worksheets/_rels/sheet1.xml.rels',
                '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1"'
                . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing"'
                . ' Target="../drawings/drawing1.xml"/></Relationships>');
        }

        // ================= sheet1.xml =================
        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>';
        if ($this->colWidths) {
            ksort($this->colWidths);
            $sheet .= '<cols>';
            foreach ($this->colWidths as $ci => $w) {
                $sheet .= '<col min="'.($ci + 1).'" max="'.($ci + 1)
                    . '" width="'.round($w, 2).'" customWidth="1"/>';
            }
            $sheet .= '</cols>';
        }
        $sheet .= '<sheetData>';
        for ($r = 0; $r <= $this->maxRow; $r++) {
            $sheet .= '<row r="'.($r + 1).'"';
            if (isset($this->rows[$r]['h'])) {
                $sheet .= ' ht="'.round($this->rows[$r]['h'], 2).'" customHeight="1"';
            }
            $sheet .= '>';
            $cells = $this->rows[$r]['cells'] ?? [];
            ksort($cells);
            foreach ($cells as $ci => $cd) {
                $ref = xr_col_letter($ci) . ($r + 1);
                $sattr = $cd['s'] ? ' s="'.$cd['s'].'"' : '';
                $v = $cd['v'];
                if (is_int($v) || is_float($v)) {
                    $sheet .= '<c r="'.$ref.'"'.$sattr.'><v>' . (is_float($v) ? round($v, 6) : $v) . '</v></c>';
                } else {
                    $sheet .= '<c r="'.$ref.'"'.$sattr.' t="inlineStr"><is><t xml:space="preserve">'
                        . xr_esc($v) . '</t></is></c>';
                }
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData>';
        if ($this->merges) {
            $sheet .= '<mergeCells count="'.count($this->merges).'">';
            foreach ($this->merges as $m) {
                $sheet .= '<mergeCell ref="'.xr_col_letter($m[1]).($m[0] + 1)
                    . ':'.xr_col_letter($m[3]).($m[2] + 1).'"/>';
            }
            $sheet .= '</mergeCells>';
        }
        $sheet .= '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
            . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>';
        if ($drawingXml) $sheet .= '<drawing r:id="rId1"/>';
        $sheet .= '</worksheet>';
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);

        // ================= workbook + 包级文件 =================
        $zip->addFromString('xl/workbook.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="报价单" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>';
        foreach ($mediaDefaults as $ext => $ctype) {
            $ct .= '<Default Extension="'.$ext.'" ContentType="'.$ctype.'"/>';
        }
        $ct .= '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        if ($drawingXml) {
            $ct .= '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
        }
        $ct .= '</Types>';
        $zip->addFromString('[Content_Types].xml', $ct);
        $zip->addFromString('_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');

        if ($zip->close() !== true) {
            @ob_end_clean();
            die('Excel文件生成失败');
        }

        // ================= 输出 =================
        $fileSize = filesize($tmpFile);
        @ob_clean();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        // 中文文件名双保险：filename 兜底 ASCII，filename* 按 RFC 5987 传 UTF-8
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $filename);
        if ($ascii !== $filename) {
            header('Content-Disposition: attachment; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($filename));
        } else {
            header('Content-Disposition: attachment; filename="'.$filename.'"');
        }
        header('Content-Length: ' . $fileSize);
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
        readfile($tmpFile);
        @unlink($tmpFile);
        @ob_end_flush();
        exit;
    }
}
