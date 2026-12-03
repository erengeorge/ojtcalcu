<?php
require 'config.php';
requireLogin();

$user = getCurrentUser($pdo);
if (!$user) die("Session error. Please log in again.");

$format = strtolower(trim($_GET['format'] ?? 'csv'));

// ── Date range ──────────────────────────────────────────────────────────────
if (isset($_GET['start'], $_GET['end'])) {
    $start_date = $_GET['start'];
    $end_date   = $_GET['end'];
} else {
    $stmt_range = $pdo->prepare("SELECT MIN(log_date) AS earliest, MAX(log_date) AS latest FROM time_logs WHERE user_id = ?");
    $stmt_range->execute([$user['id']]);
    $lr = $stmt_range->fetch();
    $start_date = $lr['earliest'] ? date('Y-m-01', strtotime($lr['earliest'])) : date('Y-m-01');
    $end_date   = $lr['latest']   ? max(date('Y-m-t', strtotime($lr['latest'])), date('Y-m-t')) : date('Y-m-t');
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)) $start_date = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date))   $end_date   = date('Y-m-t');

// ── Logs in selected range ──────────────────────────────────────────────────
$stmt = $pdo->prepare("SELECT log_date, hours, time_in, time_out, lunch_start, lunch_end, remarks
                        FROM time_logs WHERE user_id=? AND log_date>=? AND log_date<=?
                        ORDER BY log_date ASC");
$stmt->execute([$user['id'], $start_date, $end_date]);
$logs = $stmt->fetchAll();

// All-time total + required
$required  = floatval($user['required_hours'] ?? 0);
$stmt_all  = $pdo->prepare("SELECT COALESCE(SUM(hours),0) AS t FROM time_logs WHERE user_id=?");
$stmt_all->execute([$user['id']]);
$total_all = floatval($stmt_all->fetch()['t'] ?? 0);

$range_total = array_sum(array_column($logs, 'hours'));
$full_name   = trim($user['full_name'] ?? 'Trainee');
$fmt_start   = date('M j, Y', strtotime($start_date));
$fmt_end     = date('M j, Y', strtotime($end_date));
$basename    = 'OJT Report - ' . $full_name . ' - ' . $fmt_start . ' to ' . $fmt_end;

// ── Route ───────────────────────────────────────────────────────────────────
switch ($format) {
    case 'excel': doExcel(); break;
    case 'pdf':   doPdf();   break;
    case 'docx':  doDocx();  break;
    default:      doCsv();   break;
}
exit;

// ────────────────────────────────────────────────────────────────────────────
// SHARED HELPERS
// ────────────────────────────────────────────────────────────────────────────
function fmtHrs($h) {
    $hh = (int)floor($h); $mm = (int)round(($h - $hh) * 60);
    if ($mm === 60) { $hh++; $mm = 0; }
    if ($hh > 0 && $mm > 0) return "{$hh}h {$mm}m";
    if ($hh > 0)             return "{$hh}h";
    if ($mm > 0)             return "{$mm}m";
    return "0h";
}
function xe($s) { return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8'); }
function he($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// ── Status helper ────────────────────────────────────────────────────────────
function logStatus($log) {
    $h = floatval($log['hours']);
    if (!empty($log['time_in']) && empty($log['time_out']) && $h <= 0) return 'Pending';
    if ($h === 0.0) return 'Absent';
    if ($h < 6)     return 'Partial';
    return 'Full';
}

// ────────────────────────────────────────────────────────────────────────────
// CSV
// ────────────────────────────────────────────────────────────────────────────
function doCsv() {
    global $logs, $user, $start_date, $end_date, $range_total, $required, $total_all, $basename;

    $remaining = max(0, $required - $total_all);
    $progress  = $required > 0 ? min(100, round(($total_all / $required) * 100, 1)) : 0;

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $basename . '.csv"');
    header('Pragma: no-cache');
    echo "\xEF\xBB\xBF"; // UTF-8 BOM
    $out = fopen('php://output', 'w');

    fputcsv($out, ['OJT Calcu - Time Log Export']);
    fputcsv($out, []);
    fputcsv($out, ['Name',       $user['full_name'] ?? '']);
    fputcsv($out, ['Username',   '@' . ($user['username'] ?? '')]);
    fputcsv($out, ['Period',     $start_date . ' to ' . $end_date]);
    fputcsv($out, ['Required',   fmtHrs($required)]);
    fputcsv($out, ['Logged',     fmtHrs($total_all) . ' (' . $progress . '% complete)']);
    fputcsv($out, ['Remaining',  fmtHrs($remaining)]);
    fputcsv($out, ['Exported',   date('Y-m-d H:i')]);
    fputcsv($out, []);
    fputcsv($out, ['Date', 'Hours (decimal)', 'Hours', 'Time In', 'Time Out', 'Lunch Start', 'Lunch End', 'Status', 'Remarks']);

    foreach ($logs as $log) {
        $h = floatval($log['hours']);
        fputcsv($out, [
            $log['log_date'],
            number_format($h, 2),
            fmtHrs($h),
            $log['time_in']     ?? '',
            $log['time_out']    ?? '',
            $log['lunch_start'] ?? '',
            $log['lunch_end']   ?? '',
            logStatus($log),
            $log['remarks']     ?? '',
        ]);
    }

    fputcsv($out, []);
    fputcsv($out, ['TOTAL', number_format($range_total, 2), fmtHrs($range_total)]);
    fputcsv($out, []);
    fputcsv($out, ['Exported from OJT Calcu', date('Y-m-d H:i')]);
    fclose($out);
}

// ────────────────────────────────────────────────────────────────────────────
// EXCEL  -  SpreadsheetML via ZipArchive, no Composer
// Styles: 0=normal  1=header(green+white)  2=bold  3=green-lt  4=muted/stripe
// ────────────────────────────────────────────────────────────────────────────
function xlsxLetter($n) {
    $s = '';
    while ($n > 0) { $n--; $s = chr(65 + $n % 26) . $s; $n = intdiv($n, 26); }
    return $s;
}
function xlsxRef($col, $row) { return xlsxLetter($col) . $row; }
function sc($col, $row, $val, $style = 0) {
    $s = $style ? ' s="' . $style . '"' : '';
    return '<c r="' . xlsxRef($col,$row) . '" t="inlineStr"' . $s . '><is><t>' . xe($val) . '</t></is></c>';
}
function nc($col, $row, $val, $style = 0) {
    $s = $style ? ' s="' . $style . '"' : '';
    return '<c r="' . xlsxRef($col,$row) . '"' . $s . '><v>' . xe($val) . '</v></c>';
}

function doExcel() {
    global $logs, $user, $start_date, $end_date, $range_total, $required, $total_all, $basename;

    $remaining = max(0, $required - $total_all);
    $progress  = $required > 0 ? min(100, round(($total_all / $required) * 100, 1)) : 0;

    $ri = 1; $rowsXml = '';

    // Title
    $rowsXml .= '<row r="' . $ri . '">' . sc(1,$ri,'OJT Calcu - Time Log Export',1) . '</row>'; $ri++;
    $rowsXml .= '<row r="' . $ri++ . '"></row>';

    // Summary
    foreach ([
        ['Name',       $user['full_name'] ?? ''],
        ['Username',   '@' . ($user['username'] ?? '')],
        ['Period',     $start_date . ' to ' . $end_date],
        ['Required',   fmtHrs($required)],
        ['Logged',     fmtHrs($total_all) . ' (' . $progress . '% complete)'],
        ['Remaining',  fmtHrs($remaining)],
        ['Exported',   date('Y-m-d H:i')],
    ] as [$label, $val]) {
        $rowsXml .= '<row r="' . $ri . '">' . sc(1,$ri,$label,2) . sc(2,$ri,$val) . '</row>'; $ri++;
    }
    $rowsXml .= '<row r="' . $ri++ . '"></row>';

    // Column headers
    $headers = ['Date','Hours (dec)','Hours','Time In','Time Out','Lunch In','Lunch Out','Status','Remarks'];
    $cells = '';
    foreach ($headers as $ci => $h) $cells .= sc($ci+1,$ri,$h,1);
    $rowsXml .= '<row r="' . $ri++ . '">' . $cells . '</row>';

    // Data rows
    foreach ($logs as $i => $log) {
        $h  = floatval($log['hours']);
        $st = ($i % 2 === 1) ? 4 : 0;
        $cells = sc(1,$ri,$log['log_date'],$st)
               . nc(2,$ri,number_format($h,2),$st)
               . sc(3,$ri,fmtHrs($h),$st)
               . sc(4,$ri,$log['time_in']??'',$st)
               . sc(5,$ri,$log['time_out']??'',$st)
               . sc(6,$ri,$log['lunch_start']??'',$st)
               . sc(7,$ri,$log['lunch_end']??'',$st)
               . sc(8,$ri,logStatus($log),$st)
               . sc(9,$ri,$log['remarks']??'',$st);
        $rowsXml .= '<row r="' . $ri++ . '">' . $cells . '</row>';
    }

    // Totals
    $rowsXml .= '<row r="' . $ri++ . '"></row>';
    $cells = sc(1,$ri,'TOTAL',2) . nc(2,$ri,number_format($range_total,2),2) . sc(3,$ri,fmtHrs($range_total),2);
    $rowsXml .= '<row r="' . $ri++ . '">' . $cells . '</row>';

    // Footer
    $rowsXml .= '<row r="' . $ri++ . '"></row>';
    $rowsXml .= '<row r="' . $ri . '">' . sc(1,$ri,'Exported from OJT Calcu - '.date('Y-m-d H:i'),4) . '</row>';

    // ── XML ──
    $CT = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml"  ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml"          ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/styles.xml"            ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>';
    $RELS = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>';
    $WB_RELS = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles"   Target="styles.xml"/>
</Relationships>';
    $WB = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"
          xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets><sheet name="Time Logs" sheetId="1" r:id="rId1"/></sheets>
</workbook>';

    // Styles:
    //  Font 0=normal(#1c1917)  1=white bold(header)  2=bold(#1c1917)  3=muted(#78716c)  4=bold green(#355c41)
    //  Fill 0=none  1=gray125(req)  2=sage-green(#4a7c59)  3=sage-lt(#edf3ef)  4=warm-stripe(#f5f3ef)
    //  xf   0=normal  1=header  2=bold  3=green-lt  4=muted-stripe
    $ST = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="5">
    <font><sz val="11"/><name val="Calibri"/><color rgb="FF1C1917"/></font>
    <font><sz val="11"/><name val="Calibri"/><b/><color rgb="FFFFFFFF"/></font>
    <font><sz val="11"/><name val="Calibri"/><b/><color rgb="FF1C1917"/></font>
    <font><sz val="11"/><name val="Calibri"/><color rgb="FF78716C"/></font>
    <font><sz val="11"/><name val="Calibri"/><b/><color rgb="FF355C41"/></font>
  </fonts>
  <fills count="5">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FF4A7C59"/><bgColor indexed="64"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFEDF3EF"/><bgColor indexed="64"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFF5F3EF"/><bgColor indexed="64"/></patternFill></fill>
  </fills>
  <borders count="2">
    <border><left/><right/><top/><bottom/><diagonal/></border>
    <border>
      <left   style="thin"><color rgb="FFC5D9CB"/></left>
      <right  style="thin"><color rgb="FFC5D9CB"/></right>
      <top    style="thin"><color rgb="FFC5D9CB"/></top>
      <bottom style="thin"><color rgb="FFC5D9CB"/></bottom>
      <diagonal/>
    </border>
  </borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="5">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>
    <xf numFmtId="0" fontId="2" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1"/>
    <xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFill="1" applyBorder="1"/>
    <xf numFmtId="0" fontId="3" fillId="4" borderId="0" xfId="0" applyFont="1" applyFill="1"/>
  </cellXfs>
</styleSheet>';

    $SH = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <cols>
    <col min="1" max="1" width="14" customWidth="1"/>
    <col min="2" max="2" width="13" customWidth="1"/>
    <col min="3" max="3" width="11" customWidth="1"/>
    <col min="4" max="5" width="11" customWidth="1"/>
    <col min="6" max="7" width="12" customWidth="1"/>
    <col min="8" max="8" width="11" customWidth="1"/>
    <col min="9" max="9" width="40" customWidth="1"/>
  </cols>
  <sheetData>' . $rowsXml . '</sheetData>
</worksheet>';

    $tmp = tempnam(sys_get_temp_dir(), 'ojt_') . '.xlsx';
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { header('HTTP/1.1 500'); die('ZipArchive unavailable.'); }
    $zip->addFromString('[Content_Types].xml',        $CT);
    $zip->addFromString('_rels/.rels',                $RELS);
    $zip->addFromString('xl/workbook.xml',            $WB);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $WB_RELS);
    $zip->addFromString('xl/worksheets/sheet1.xml',   $SH);
    $zip->addFromString('xl/styles.xml',              $ST);
    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $basename . '.xlsx"');
    header('Content-Length: ' . filesize($tmp));
    header('Pragma: no-cache');
    readfile($tmp);
    unlink($tmp);
}

// ────────────────────────────────────────────────────────────────────────────
// PDF  -  Styled HTML matching OJT Calcu design system; browser prints to PDF
// ────────────────────────────────────────────────────────────────────────────
function doPdf() {
    global $logs, $user, $start_date, $end_date, $range_total, $required, $total_all;

    $remaining = max(0, $required - $total_all);
    $progress  = $required > 0 ? min(100, round(($total_all / $required) * 100, 1)) : 0;
    $name      = he($user['full_name'] ?? 'Trainee');
    $uname     = he($user['username']  ?? '');
    $period    = he($start_date . ' to ' . $end_date);
    $exported  = he(date('F j, Y \a\t H:i'));
    $count     = count($logs);
    $progW     = min(100, $progress) . '%';
    $rCol      = $remaining > 0 ? '#b45309' : '#355c41';
    $rHint     = $remaining > 0 ? 'hours to go' : 'all done 🎉';

    // Badge map
    $badges = [
        'Full'    => ['#dcf5e4','#355c41'],
        'Partial' => ['#fef9c3','#a16207'],
        'Absent'  => ['#fee2e2','#b91c1c'],
        'Pending' => ['#fef3c7','#92400e'],
    ];

    $tbody = '';
    foreach ($logs as $i => $log) {
        $h      = floatval($log['hours']);
        $status = logStatus($log);
        [$bgB,$fgB] = $badges[$status] ?? ['#f0ede8','#78716c'];
        $badge  = '<span style="background:' . $bgB . ';color:' . $fgB . ';font-size:10px;font-weight:700;padding:3px 9px;border-radius:99px;letter-spacing:.02em;white-space:nowrap;">' . $status . '</span>';
        $rowBg  = $i % 2 === 1 ? '#faf9f7' : '#ffffff';

        $tbody .= '<tr style="background:' . $rowBg . ';">'
            . '<td>' . he($log['log_date']) . '</td>'
            . '<td style="text-align:center;white-space:nowrap;">' . fmtHrs($h) . '</td>'
            . '<td style="text-align:center;white-space:nowrap;">' . (he($log['time_in'])     ?: '-') . '</td>'
            . '<td style="text-align:center;white-space:nowrap;">' . (he($log['time_out'])    ?: '-') . '</td>'
            . '<td style="text-align:center;white-space:nowrap;">' . (he($log['lunch_start']) ?: '-') . '</td>'
            . '<td style="text-align:center;white-space:nowrap;">' . (he($log['lunch_end'])   ?: '-') . '</td>'
            . '<td style="text-align:center;">' . $badge . '</td>'
            . '<td style="color:#78716c;font-size:11px;max-width:140px;">' . he($log['remarks'] ?? '') . '</td>'
            . '</tr>';
    }

    header('Content-Type: text/html; charset=UTF-8');
    header('Pragma: no-cache');
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width">
<title>OJT Report - <?= $name ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{font-family:"Outfit",sans-serif;font-size:13px;color:#1c1917;background:#f5f3ef;-webkit-font-smoothing:antialiased}

/* ── Print toolbar ── */
.bar{background:#fff;border-bottom:1px solid #e2ddd6;padding:11px 32px;display:flex;align-items:center;gap:10px;position:sticky;top:0;z-index:10;box-shadow:0 1px 4px rgba(0,0,0,.06)}
.bar-brand{display:flex;align-items:center;gap:7px;font-weight:700;font-size:14px;color:#4a7c59;letter-spacing:-.01em}
.bar-sep{color:#e2ddd6;margin:0 2px}
.bar-sub{font-size:12px;color:#78716c;margin-right:auto}
.btn{display:inline-flex;align-items:center;gap:6px;padding:8px 18px;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;border:none;font-family:inherit;transition:all .15s;text-decoration:none}
.btn-p{background:#4a7c59;color:#fff}.btn-p:hover{background:#355c41}
.btn-s{background:#f0ede8;color:#78716c;border:1px solid #e2ddd6}.btn-s:hover{background:#e2ddd6}

/* ── Page layout ── */
.pg{max-width:920px;margin:0 auto;padding:36px 40px 64px}

/* ── Top header card ── */
.hdr{background:#fff;border:1px solid #e2ddd6;border-radius:16px;padding:28px 32px;margin-bottom:20px;box-shadow:0 1px 3px rgba(0,0,0,.05);display:flex;justify-content:space-between;align-items:flex-start;gap:20px}
.hdr-l .eyebrow{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.12em;color:#a8a29e;margin-bottom:8px}
.hdr-l h1{font-size:22px;font-weight:700;color:#1c1917;letter-spacing:-.02em;line-height:1.1;margin-bottom:5px}
.hdr-l .period{display:flex;align-items:center;gap:5px;font-size:12px;color:#78716c}
.hdr-r{text-align:right;font-size:12px;color:#78716c;line-height:2}
.hdr-r .uname{color:#4a7c59;font-weight:600}

/* ── Stats strip ── */
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:20px}
.st{background:#fff;border:1px solid #e2ddd6;border-radius:12px;padding:16px 18px;box-shadow:0 1px 3px rgba(0,0,0,.04)}
.st-lbl{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.1em;color:#a8a29e;margin-bottom:6px}
.st-val{font-size:20px;font-weight:700;color:#1c1917;line-height:1}
.st-sub{font-size:11px;color:#a8a29e;margin-top:3px}
.st.accent{background:#edf3ef;border-color:#c5d9cb}
.st.accent .st-val{color:#355c41}
.prog{height:5px;background:#c5d9cb;border-radius:99px;overflow:hidden;margin-top:8px}
.prog-f{height:100%;background:linear-gradient(90deg,#4a7c59,#6fa882);border-radius:99px;transition:width .3s}

/* ── Section label ── */
.sec{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.12em;color:#a8a29e;margin-bottom:10px;display:flex;align-items:center;gap:8px}
.sec::after{content:"";flex:1;height:1px;background:#e2ddd6}

/* ── Table ── */
.tbl-wrap{background:#fff;border:1px solid #e2ddd6;border-radius:12px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.04);margin-bottom:24px}
table{width:100%;border-collapse:collapse;font-size:12px}
thead th{background:#4a7c59;color:#fff;padding:10px 12px;text-align:left;font-size:10px;font-weight:700;letter-spacing:.06em;white-space:nowrap;-webkit-print-color-adjust:exact;print-color-adjust:exact}
tbody td{padding:9px 12px;border-bottom:1px solid #f0ede8;vertical-align:middle}
tbody tr:last-child td{border-bottom:none}
tfoot td{padding:10px 12px;font-weight:700;font-size:12px;border-top:2px solid #e2ddd6;background:#edf3ef;color:#355c41;-webkit-print-color-adjust:exact;print-color-adjust:exact}

/* ── Footer ── */
.ftr{display:flex;align-items:center;justify-content:space-between;padding-top:16px;border-top:1px solid #e2ddd6;font-size:11px;color:#a8a29e}
.ftr-brand{display:flex;align-items:center;gap:6px;font-weight:700;color:#4a7c59;font-size:12px}

/* ── Print ── */
@media print {
  body{background:#fff}
  .bar{display:none!important}
  .pg{padding:16px 20px;max-width:100%}
  .stats{gap:8px}
  .st{padding:12px 14px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
  .hdr{padding:18px 22px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
  table{font-size:10px}
  thead th{padding:7px 9px;font-size:9px}
  tbody td,tfoot td{padding:6px 9px}
  .tbl-wrap{box-shadow:none}
  tr{page-break-inside:avoid}
}
</style>
</head>
<body>

<div class="bar">
  <div class="bar-brand">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
    OJT Calcu
  </div>
  <span class="bar-sep">|</span>
  <span class="bar-sub"><?= $name ?> &nbsp;·&nbsp; <?= $period ?></span>
  <button class="btn btn-p" onclick="window.print()">
    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
    Print / Save as PDF
  </button>
</div>

<div class="pg">

  <!-- Header card -->
  <div class="hdr">
    <div class="hdr-l">
      <div class="eyebrow">OJT Time Log Report</div>
      <h1><?= $name ?></h1>
      <div class="period">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
        <?= $period ?>
      </div>
    </div>
    <div class="hdr-r">
      <div style="font-size:14px;font-weight:700;color:#1c1917;"><?= $name ?></div>
      <div class="uname">@<?= $uname ?></div>
      <div>Exported <?= $exported ?></div>
    </div>
  </div>

  <!-- Stats strip -->
  <div class="stats">
    <div class="st">
      <div class="st-lbl">Required</div>
      <div class="st-val"><?= fmtHrs($required) ?></div>
      <div class="st-sub">total OJT hours</div>
    </div>
    <div class="st accent">
      <div class="st-lbl">Logged (All Time)</div>
      <div class="st-val"><?= fmtHrs($total_all) ?></div>
      <div class="st-sub"><?= $progress ?>% complete</div>
      <div class="prog"><div class="prog-f" style="width:<?= $progW ?>"></div></div>
    </div>
    <div class="st">
      <div class="st-lbl">Remaining</div>
      <div class="st-val" style="color:<?= $rCol ?>"><?= fmtHrs($remaining) ?></div>
      <div class="st-sub"><?= $rHint ?></div>
    </div>
    <div class="st">
      <div class="st-lbl">This Period</div>
      <div class="st-val"><?= fmtHrs($range_total) ?></div>
      <div class="st-sub"><?= $count ?> log <?= $count !== 1 ? 'entries' : 'entry' ?></div>
    </div>
  </div>

  <!-- Log table -->
  <div class="sec">Log Entries</div>
  <div class="tbl-wrap">
    <table>
      <thead>
        <tr>
          <th>Date</th>
          <th style="text-align:center">Hours</th>
          <th style="text-align:center">Time In</th>
          <th style="text-align:center">Time Out</th>
          <th style="text-align:center">Lunch In</th>
          <th style="text-align:center">Lunch Out</th>
          <th style="text-align:center">Status</th>
          <th>Remarks</th>
        </tr>
      </thead>
      <tbody><?= $tbody ?></tbody>
      <tfoot>
        <tr>
          <td>TOTAL</td>
          <td style="text-align:center"><?= fmtHrs($range_total) ?></td>
          <td colspan="6"></td>
        </tr>
      </tfoot>
    </table>
  </div>

  <!-- Footer -->
  <div class="ftr">
    <div class="ftr-brand">
      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
      Exported from OJT Calcu
    </div>
    <div><?= $exported ?></div>
  </div>

</div>
</body>
</html>
<?php
}

// ────────────────────────────────────────────────────────────────────────────
// DOCX  -  Office Open XML via ZipArchive, no Composer
// Design: sage-green accent (#4a7c59), Outfit-equivalent via Calibri,
//         warm off-white alternating rows, green table headers
// ────────────────────────────────────────────────────────────────────────────
function doDocx() {
    global $logs, $user, $start_date, $end_date, $range_total, $required, $total_all, $basename;

    $remaining = max(0, $required - $total_all);
    $progress  = $required > 0 ? min(100, round(($total_all / $required) * 100, 1)) : 0;

    // Shared thin border in sage-tint
    $bdr = '<w:top    w:val="single" w:sz="4" w:space="0" w:color="C5D9CB"/>'
         . '<w:left   w:val="single" w:sz="4" w:space="0" w:color="C5D9CB"/>'
         . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="C5D9CB"/>'
         . '<w:right  w:val="single" w:sz="4" w:space="0" w:color="C5D9CB"/>'
         . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="C5D9CB"/>'
         . '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="C5D9CB"/>';

    // Cell builder - style: 0=normal  1=white-bold(header)  2=bold  3=muted  4=green-bold(total)
    function dCell($text, $style = 0, $align = 'left') {
        $al = $align !== 'left' ? '<w:jc w:val="' . $align . '"/>' : '';
        switch ($style) {
            case 1:  $rpr = '<w:b/><w:bCs/><w:color w:val="FFFFFF"/><w:sz w:val="20"/><w:szCs w:val="20"/>'; break;
            case 2:  $rpr = '<w:b/><w:bCs/><w:color w:val="1C1917"/>'; break;
            case 3:  $rpr = '<w:color w:val="78716C"/><w:sz w:val="18"/><w:szCs w:val="18"/>'; break;
            case 4:  $rpr = '<w:b/><w:bCs/><w:color w:val="355C41"/>'; break;
            default: $rpr = '<w:color w:val="1C1917"/>'; break;
        }
        return '<w:tc>'
             . '<w:tcPr><w:tcW w:w="0" w:type="auto"/>'
             . '<w:tcMar>'
             . '<w:top w:w="70" w:type="dxa"/><w:left w:w="110" w:type="dxa"/>'
             . '<w:bottom w:w="70" w:type="dxa"/><w:right w:w="110" w:type="dxa"/>'
             . '</w:tcMar></w:tcPr>'
             . '<w:p><w:pPr>' . $al . '</w:pPr>'
             . '<w:r><w:rPr>' . $rpr . '</w:rPr>'
             . '<w:t xml:space="preserve">' . xe($text) . '</w:t>'
             . '</w:r></w:p></w:tc>';
    }

    // ── Summary table rows ────────────────────────────────────────────────────
    $metaRows = '';
    foreach ([
        ['Name',        $user['full_name'] ?? ''],
        ['Username',    '@' . ($user['username'] ?? '')],
        ['Period',      $start_date . ' to ' . $end_date],
        ['Required',    fmtHrs($required)],
        ['Logged',      fmtHrs($total_all) . ' (' . $progress . '% complete)'],
        ['Remaining',   fmtHrs($remaining)],
        ['This Period', fmtHrs($range_total) . ' - ' . count($logs) . ' log' . (count($logs) !== 1 ? 's' : '')],
        ['Exported',    date('F j, Y \a\t H:i')],
    ] as [$label, $val]) {
        $metaRows .= '<w:tr>'
            . '<w:trPr><w:trHeight w:val="340"/></w:trPr>'
            . dCell($label, 2)
            . dCell($val, 0)
            . '</w:tr>';
    }

    // ── Log table header ──────────────────────────────────────────────────────
    $hcols = ['Date','Hours','Time In','Time Out','Lunch In','Lunch Out','Status','Remarks'];
    $hCells = '';
    foreach ($hcols as $hc) $hCells .= dCell($hc, 1, 'center');
    $dataRows = '<w:tr>'
        . '<w:trPr><w:trHeight w:val="400"/><w:shd w:val="clear" w:color="auto" w:fill="4A7C59"/></w:trPr>'
        . $hCells . '</w:tr>';

    // ── Log data rows ─────────────────────────────────────────────────────────
    foreach ($logs as $i => $log) {
        $h      = floatval($log['hours']);
        $status = logStatus($log);
        $fill   = ($i % 2 === 1) ? 'FAF9F7' : 'FFFFFF';
        $dataRows .= '<w:tr>'
            . '<w:trPr><w:trHeight w:val="320"/><w:shd w:val="clear" w:color="auto" w:fill="' . $fill . '"/></w:trPr>'
            . dCell($log['log_date'])
            . dCell(fmtHrs($h), 0, 'center')
            . dCell($log['time_in']     ?? '-', 0, 'center')
            . dCell($log['time_out']    ?? '-', 0, 'center')
            . dCell($log['lunch_start'] ?? '-', 0, 'center')
            . dCell($log['lunch_end']   ?? '-', 0, 'center')
            . dCell($status,                    0, 'center')
            . dCell($log['remarks']     ?? '')
            . '</w:tr>';
    }

    // Totals row
    $dataRows .= '<w:tr>'
        . '<w:trPr><w:trHeight w:val="380"/><w:shd w:val="clear" w:color="auto" w:fill="EDF3EF"/></w:trPr>'
        . dCell('TOTAL', 4)
        . dCell(fmtHrs($range_total), 4, 'center')
        . '<w:tc><w:tcPr><w:tcW w:w="0" w:type="auto"/><w:gridSpan w:val="6"/></w:tcPr><w:p/></w:tc>'
        . '</w:tr>';

    // ── Document XML ──────────────────────────────────────────────────────────
    $DOC = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
            xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
<w:body>

  <!-- Eyebrow label -->
  <w:p>
    <w:pPr><w:spacing w:before="0" w:after="60"/></w:pPr>
    <w:r><w:rPr><w:b/><w:color w:val="A8A29E"/><w:sz w:val="16"/><w:szCs w:val="16"/></w:rPr>
      <w:t>OJT CALCU - TIME LOG REPORT</w:t>
    </w:r>
  </w:p>

  <!-- Name heading -->
  <w:p>
    <w:pPr><w:spacing w:before="0" w:after="60"/></w:pPr>
    <w:r><w:rPr><w:b/><w:sz w:val="44"/><w:szCs w:val="44"/><w:color w:val="1C1917"/></w:rPr>
      <w:t>' . xe($user['full_name'] ?? 'Trainee') . '</w:t>
    </w:r>
  </w:p>

  <!-- Period with bottom rule in accent green -->
  <w:p>
    <w:pPr>
      <w:spacing w:before="0" w:after="0"/>
      <w:pBdr><w:bottom w:val="single" w:sz="8" w:space="6" w:color="4A7C59"/></w:pBdr>
    </w:pPr>
    <w:r><w:rPr><w:color w:val="78716C"/><w:sz w:val="20"/><w:szCs w:val="20"/></w:rPr>
      <w:t>' . xe($start_date . ' to ' . $end_date) . '</w:t>
    </w:r>
  </w:p>

  <w:p><w:pPr><w:spacing w:before="240" w:after="0"/></w:pPr></w:p>

  <!-- Summary table -->
  <w:tbl>
    <w:tblPr>
      <w:tblStyle w:val="TableGrid"/>
      <w:tblW w:w="4600" w:type="dxa"/>
      <w:tblBorders>' . $bdr . '</w:tblBorders>
    </w:tblPr>
    <w:tblGrid>
      <w:gridCol w:w="1600"/>
      <w:gridCol w:w="3000"/>
    </w:tblGrid>
    ' . $metaRows . '
  </w:tbl>

  <!-- Section label: Log Entries -->
  <w:p>
    <w:pPr><w:spacing w:before="340" w:after="80"/></w:pPr>
    <w:r><w:rPr><w:b/><w:sz w:val="22"/><w:szCs w:val="22"/><w:color w:val="4A7C59"/></w:rPr>
      <w:t>Log Entries</w:t>
    </w:r>
  </w:p>

  <!-- Log entries table -->
  <w:tbl>
    <w:tblPr>
      <w:tblStyle w:val="TableGrid"/>
      <w:tblW w:w="0" w:type="auto"/>
      <w:tblBorders>' . $bdr . '</w:tblBorders>
    </w:tblPr>
    <w:tblGrid>
      <w:gridCol w:w="1200"/>
      <w:gridCol w:w="900"/>
      <w:gridCol w:w="900"/>
      <w:gridCol w:w="900"/>
      <w:gridCol w:w="900"/>
      <w:gridCol w:w="900"/>
      <w:gridCol w:w="900"/>
      <w:gridCol w:w="2700"/>
    </w:tblGrid>
    ' . $dataRows . '
  </w:tbl>

  <!-- Footer rule + branding -->
  <w:p>
    <w:pPr>
      <w:spacing w:before="400" w:after="0"/>
      <w:pBdr><w:top w:val="single" w:sz="4" w:space="4" w:color="E2DDD6"/></w:pBdr>
    </w:pPr>
  </w:p>
  <w:p>
    <w:pPr><w:spacing w:before="80" w:after="0"/></w:pPr>
    <w:r><w:rPr><w:b/><w:color w:val="4A7C59"/><w:sz w:val="18"/><w:szCs w:val="18"/></w:rPr>
      <w:t xml:space="preserve">Exported from OJT Calcu</w:t>
    </w:r>
    <w:r><w:rPr><w:color w:val="A8A29E"/><w:sz w:val="18"/><w:szCs w:val="18"/></w:rPr>
      <w:t xml:space="preserve">  ·  ' . xe(date('F j, Y \a\t H:i')) . '</w:t>
    </w:r>
  </w:p>

  <w:sectPr>
    <w:pgSz w:w="12240" w:h="15840"/>
    <w:pgMar w:top="800" w:right="800" w:bottom="800" w:left="800"/>
  </w:sectPr>
</w:body>
</w:document>';

    // ── Package ───────────────────────────────────────────────────────────────
    $CT = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml"  ContentType="application/xml"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
  <Override PartName="/word/styles.xml"   ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>
</Types>';
    $RELS = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>';
    $DOC_RELS = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>';
    $STYLES = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:style w:type="paragraph" w:styleId="Normal">
    <w:name w:val="Normal"/>
    <w:rPr><w:sz w:val="22"/><w:color w:val="1C1917"/></w:rPr>
  </w:style>
  <w:style w:type="table" w:styleId="TableGrid">
    <w:name w:val="Table Grid"/>
    <w:tblPr>
      <w:tblBorders>
        <w:top     w:val="single" w:sz="4" w:color="C5D9CB"/>
        <w:left    w:val="single" w:sz="4" w:color="C5D9CB"/>
        <w:bottom  w:val="single" w:sz="4" w:color="C5D9CB"/>
        <w:right   w:val="single" w:sz="4" w:color="C5D9CB"/>
        <w:insideH w:val="single" w:sz="4" w:color="C5D9CB"/>
        <w:insideV w:val="single" w:sz="4" w:color="C5D9CB"/>
      </w:tblBorders>
    </w:tblPr>
  </w:style>
</w:styles>';

    $tmp = tempnam(sys_get_temp_dir(), 'ojt_') . '.docx';
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { header('HTTP/1.1 500'); die('ZipArchive unavailable.'); }
    $zip->addFromString('[Content_Types].xml',          $CT);
    $zip->addFromString('_rels/.rels',                  $RELS);
    $zip->addFromString('word/document.xml',            $DOC);
    $zip->addFromString('word/_rels/document.xml.rels', $DOC_RELS);
    $zip->addFromString('word/styles.xml',              $STYLES);
    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="' . $basename . '.docx"');
    header('Content-Length: ' . filesize($tmp));
    header('Pragma: no-cache');
    readfile($tmp);
    unlink($tmp);
}