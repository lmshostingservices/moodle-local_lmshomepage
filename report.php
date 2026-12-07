<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Attendance notification log — admin report (v2.2 — world-class redesign).
 * Site Administration → Reports → Attendance Notification Log.
 *
 * @package    local_lmshomepage
 * @copyright  2026 College Australia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

admin_externalpage_setup('local_lmshomepage_report');

// Explicit access control (admin_externalpage_setup() already enforces this, but
// make the requirement clear and self-contained on the page).
require_login();
require_capability('moodle/site:config', context_system::instance());

global $DB, $OUTPUT, $PAGE;

// Guard.
if (!$DB->get_manager()->table_exists('local_lmshomepage_log')) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('report_table_missing', 'local_lmshomepage'), \core\output\notification::NOTIFY_WARNING);
    echo $OUTPUT->footer();
    exit;
}

// Filter params.
$today         = date('Y-m-d');
$fdatefrom   = optional_param('date_from', date('Y-m-d', strtotime('-30 days')), PARAM_TEXT);
$fdateto     = optional_param('date_to', $today, PARAM_TEXT);
$frisklevel  = optional_param('risk_level', 'all', PARAM_ALPHAEXT);
$fcourseid    = optional_param('courseid', 0, PARAM_INT);
$freciptype  = optional_param('recipient_type', 'all', PARAM_ALPHAEXT);
$fstudent     = optional_param('student_name', '', PARAM_TEXT);
$fsort        = optional_param('sort', 'timesent', PARAM_ALPHA);
$fdir         = optional_param('dir', 'DESC', PARAM_ALPHA);
$fpage        = optional_param('page', 0, PARAM_INT);
$export        = optional_param('export', '', PARAM_ALPHA);

$sortcols = ['timesent', 'student_name', 'course_name', 'percentage', 'risk_level', 'recipient_type'];
if (!in_array($fsort, $sortcols, true)) {
    $fsort = 'timesent';
}
$fdir    = strtoupper($fdir) === 'ASC' ? 'ASC' : 'DESC';
$perpage = 50;

$tsfrom = (@strtotime($fdatefrom . ' 00:00:00')) ?: strtotime('-30 days midnight');
$tsto   = (@strtotime($fdateto   . ' 23:59:59')) ?: time();

// Date preset detection.
$weekfrom  = date('Y-m-d', strtotime('monday this week'));
$monthfrom = date('Y-m-01');
$yearfrom  = date('Y-01-01');

$activepreset = 'custom';
if ($fdatefrom === $today      && $fdateto === $today) {
    $activepreset = 'today';
} else if ($fdatefrom === $weekfrom  && $fdateto === $today) {
    $activepreset = 'week';
} else if ($fdatefrom === $monthfrom && $fdateto === $today) {
    $activepreset = 'month';
} else if ($fdatefrom === $yearfrom  && $fdateto === $today) {
    $activepreset = 'year';
}

// Build base WHERE (no risk filter — used for per-risk counts).
$basewhere  = ['timesent >= ?', 'timesent <= ?'];
$baseparams = [$tsfrom, $tsto];

if ($fcourseid > 0) {
    $basewhere[]  = 'courseid = ?';
    $baseparams[] = $fcourseid;
}
if ($freciptype !== 'all' && in_array($freciptype, ['student', 'teacher', 'admin'], true)) {
    $basewhere[]  = 'recipient_type = ?';
    $baseparams[] = $freciptype;
}
if ($fstudent !== '') {
    $basewhere[]  = $DB->sql_like('student_name', '?', false, false);
    $baseparams[] = '%' . $DB->sql_like_escape($fstudent) . '%';
}
$basesql = 'WHERE ' . implode(' AND ', $basewhere);

// Per-risk counts (for the filter buttons).
$riskcntrows = $DB->get_records_sql(
    "SELECT risk_level, COUNT(*) AS cnt FROM {local_lmshomepage_log} {$basesql} GROUP BY risk_level",
    $baseparams
);
$rc = ['all' => 0, 'low' => 0, 'medium' => 0, 'high' => 0];
foreach ($riskcntrows as $row) {
    $rc[$row->risk_level] = (int)$row->cnt;
    $rc['all'] += (int)$row->cnt;
}

// Full WHERE (with risk filter).
$where  = $basewhere;
$params = $baseparams;
if ($frisklevel !== 'all' && in_array($frisklevel, ['low', 'medium', 'high'], true)) {
    $where[]  = 'risk_level = ?';
    $params[] = $frisklevel;
}
$wheresql = 'WHERE ' . implode(' AND ', $where);

// CSV export.
if ($export === 'csv') {
    $rows  = $DB->get_records_sql("SELECT * FROM {local_lmshomepage_log} {$wheresql} ORDER BY {$fsort} {$fdir}", $params);
    $rl    = ['low' => 'Low Risk', 'medium' => 'Medium Risk', 'high' => 'High Risk'];
    $fname = 'attendance_notifications_' . date('Y-m-d_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Cache-Control: no-cache');
    header('Pragma: no-cache');
    header('Expires: 0');
    $fh = fopen('php://output', 'w');
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, [
        'Date', 'Time', 'Student Name', 'Student Email', 'Course', 'Activity', 'Attendance %',
        'KPI Threshold %', 'Risk Level', 'Recipient Type', 'Recipient Name', 'Email Subject',
    ]);
    foreach ($rows as $r) {
        fputcsv($fh, [
            date('d/m/Y', $r->timesent), date('H:i:s', $r->timesent),
            $r->student_name, $r->student_email, $r->course_name, $r->activity_name,
            $r->percentage . '%', $r->kpi_threshold . '%',
            $rl[$r->risk_level] ?? ucfirst($r->risk_level),
            ucfirst($r->recipient_type), $r->recipient_name, $r->subject,
        ]);
    }
    fclose($fh);
    exit;
}

// Fetch display data.
$totalcount = $DB->count_records_sql("SELECT COUNT(*) FROM {local_lmshomepage_log} {$wheresql}", $params);
$records     = $DB->get_records_sql(
    "SELECT * FROM {local_lmshomepage_log} {$wheresql} ORDER BY {$fsort} {$fdir} LIMIT {$perpage} OFFSET " . ($fpage * $perpage),
    $params
);

// Stats aggregation (from base — not filtered by risk level for consistency).
$allstats      = $DB->get_records_sql("SELECT * FROM {local_lmshomepage_log} {$basesql}", $baseparams);
$todaystart    = mktime(0, 0, 0);
$todaycount    = count(array_filter($allstats, static fn($r) => $r->timesent >= $todaystart));
$uniquestudents = count(array_unique(array_column(array_values((array)$allstats), 'userid')));

// Courses for advanced filter.
$allcourses = $DB->get_records_sql("SELECT DISTINCT courseid, course_name FROM {local_lmshomepage_log} ORDER BY course_name", []);

// Last notification time.
$latest = $DB->get_record_sql("SELECT MAX(timesent) AS ts FROM {local_lmshomepage_log}", []);
$latestts = $latest ? (int)$latest->ts : 0;

// URL builder helpers. The overriding values go on the left of "+" so they win over $filterbase.
$reporturl  = new moodle_url('/local/lmshomepage/report.php');
$filterbase = [
    'sort' => $fsort,
    'dir' => $fdir,
    'date_from' => $fdatefrom,
    'date_to' => $fdateto,
    'courseid' => $fcourseid,
    'recipient_type' => $freciptype,
    'student_name' => $fstudent,
];

$riskurl = fn(string $r) => (new moodle_url($reporturl, ['risk_level' => $r, 'page' => 0] + $filterbase))->out(false);
$dateurl = fn(string $from, string $to) => (new moodle_url(
    $reporturl,
    ['date_from' => $from, 'date_to' => $to, 'risk_level' => $frisklevel, 'page' => 0] + $filterbase
))->out(false);
$sorturl = fn(string $col) => (new moodle_url(
    $reporturl,
    ['risk_level' => $frisklevel, 'sort' => $col, 'dir' => ($fsort === $col && $fdir === 'DESC') ? 'ASC' : 'DESC'] + $filterbase
))->out(false);
$pageurl = fn(int $p) => (new moodle_url($reporturl, ['risk_level' => $frisklevel, 'page' => $p] + $filterbase))->out(false);
$csvurl  = (new moodle_url($reporturl, ['risk_level' => $frisklevel, 'export' => 'csv'] + $filterbase))->out(false);

// Badge colours: label, text colour, background, border.
$riskstyles = [
    'low' => ['🟡 Low Risk', '#854d0e', '#fefce8', '#fde047'],
    'medium' => ['🟠 Medium Risk', '#9a3412', '#fff7ed', '#fb923c'],
    'high' => ['🔴 High Risk', '#7f1d1d', '#fef2f2', '#f87171'],
];
$recipstyles = [
    'student' => ['Student', '#1e3a8a', '#dbeafe', '#93c5fd'],
    'teacher' => ['Trainer', '#064e3b', '#d1fae5', '#6ee7b7'],
    'admin' => ['Admin', '#4c1d95', '#ede9fe', '#a78bfa'],
];

/**
 * Turns a [label, colour, background, border] style row into template context.
 *
 * @param array $style The style row.
 * @return array Template context for a badge.
 */
function local_lmshomepage_report_badge(array $style): array {
    [$label, $colour, $background, $border] = $style;
    return ['label' => $label, 'colour' => $colour, 'background' => $background, 'border' => $border];
}

// Risk level pills.
$riskpills = [];
$riskdefs = [
    'all' => ['All notifications', 'all'],
    'low' => ['🟡 Low Risk', 'low'],
    'medium' => ['🟠 Medium Risk', 'medium'],
    'high' => ['🔴 High Risk', 'high'],
];
foreach ($riskdefs as $key => [$label, $cls]) {
    $riskpills[] = [
        'url' => $riskurl($key),
        'cls' => $cls,
        'active' => $frisklevel === $key,
        'label' => $label,
        'count' => number_format($rc[$key] ?? 0),
    ];
}

// Date preset pills.
$datepills = [];
$datepresets = [
    ['Today', $today, $today, 'today'],
    ['This Week', $weekfrom, $today, 'week'],
    ['This Month', $monthfrom, $today, 'month'],
    ['This Year', $yearfrom, $today, 'year'],
];
foreach ($datepresets as [$plabel, $pfrom, $pto, $pkey]) {
    $datepills[] = ['url' => $dateurl($pfrom, $pto), 'active' => $activepreset === $pkey, 'label' => $plabel];
}

// Course and recipient filter options.
$courseoptions = [];
foreach ($allcourses as $c) {
    $courseoptions[] = [
        'id' => (int)$c->courseid,
        'name' => $c->course_name,
        'selected' => $fcourseid === (int)$c->courseid,
    ];
}
$recipoptions = [];
$reciplabels = ['all' => 'All recipients', 'student' => 'Student only', 'teacher' => 'Trainer only', 'admin' => 'Admin only'];
foreach ($reciplabels as $value => $label) {
    $recipoptions[] = ['value' => $value, 'label' => $label, 'selected' => $freciptype === $value];
}

// Sortable column headers.
$headers = [];
$sortcolumns = [
    'timesent' => 'Date / Time',
    'student_name' => 'Student',
    'course_name' => 'Course',
    'percentage' => 'Attendance',
    'risk_level' => 'Risk Level',
    'recipient_type' => 'Recipient',
];
foreach ($sortcolumns as $col => $label) {
    $headers[] = [
        'url' => $sorturl($col),
        'label' => $label,
        'arrow' => $fsort === $col ? ($fdir === 'DESC' ? ' ↓' : ' ↑') : '',
    ];
}

// Table rows.
$rows = [];
foreach ($records as $r) {
    $pct = (int)$r->percentage;
    $rows[] = [
        'risklevel' => $r->risk_level,
        'date' => date('j M Y', $r->timesent),
        'time' => date('H:i', $r->timesent),
        'studentname' => $r->student_name,
        'studentemail' => $r->student_email,
        'coursename' => $r->course_name,
        'activityname' => $r->activity_name,
        'pct' => $pct,
        'pctwidth' => min(100, max(0, $pct)),
        'pctcolour' => $pct < 60 ? '#ef4444' : ($pct < 70 ? '#f97316' : '#f59e0b'),
        'riskbadge' => local_lmshomepage_report_badge($riskstyles[$r->risk_level] ?? ['Unknown', '#374151', '#f3f4f6', '#d1d5db']),
        'recipbadge' => local_lmshomepage_report_badge(
            $recipstyles[$r->recipient_type] ?? [ucfirst($r->recipient_type), '#374151', '#f3f4f6', '#d1d5db']
        ),
        'recipientname' => $r->recipient_name,
        'subject' => $r->subject,
    ];
}

// Pagination.
$pagination = null;
if ($totalcount > $perpage) {
    $totalpages = (int)ceil($totalcount / $perpage);
    $start = max(0, $fpage - 3);
    $end = min($totalpages - 1, $fpage + 3);
    $pages = [];
    for ($i = $start; $i <= $end; $i++) {
        $pages[] = ['url' => $pageurl($i), 'number' => $i + 1, 'current' => $i === $fpage];
    }
    $pagination = [
        'prevurl' => $fpage > 0 ? $pageurl($fpage - 1) : null,
        'firsturl' => $start > 0 ? $pageurl(0) : null,
        'gapbefore' => $start > 1,
        'pages' => $pages,
        'gapafter' => $end < $totalpages - 2,
        'lasturl' => $end < $totalpages - 1 ? $pageurl($totalpages - 1) : null,
        'lastnumber' => $totalpages,
        'nexturl' => $fpage < $totalpages - 1 ? $pageurl($fpage + 1) : null,
        'currentnumber' => $fpage + 1,
        'totalpages' => $totalpages,
        'totalrecords' => number_format($totalcount),
    ];
}

$advancedactive = $fcourseid > 0 || $freciptype !== 'all' || $fstudent !== '' || $activepreset === 'custom';

$context = [
    'reporturl' => $reporturl->out(false),
    'csvurl' => $csvurl,
    'latestsent' => $latestts ? date('j M Y \a\t g:ia', $latestts) : '',
    'all' => number_format($rc['all']),
    'filteredrisk' => $frisklevel !== 'all' ? ucfirst($frisklevel) : '',
    'riskpills' => $riskpills,
    'datepills' => $datepills,
    'totalcount' => number_format($totalcount),
    'uniquestudents' => number_format($uniquestudents),
    'todaycount' => number_format($todaycount),
    'todaydate' => date('j M Y'),
    'high' => number_format($rc['high']),
    'medium' => number_format($rc['medium']),
    'low' => number_format($rc['low']),
    'highurl' => $riskurl('high'),
    'mediumurl' => $riskurl('medium'),
    'lowurl' => $riskurl('low'),
    'advancedactive' => $advancedactive,
    'sort' => $fsort,
    'dir' => $fdir,
    'risklevel' => $frisklevel,
    'datefrom' => $fdatefrom,
    'dateto' => $fdateto,
    'courses' => $courseoptions,
    'recipoptions' => $recipoptions,
    'student' => $fstudent,
    'shown' => number_format(min($totalcount, count($records))),
    'plural' => $totalcount !== 1,
    'presetlabel' => $activepreset !== 'custom' ? ucfirst($activepreset) : $fdatefrom . ' → ' . $fdateto,
    'coursefilter' => $fcourseid > 0,
    'hasrecords' => !empty($records),
    'headers' => $headers,
    'rows' => $rows,
    'pagination' => $pagination,
];

// Page output.
$PAGE->set_title('Attendance Notification Log');
$PAGE->set_heading('Attendance Notification Log');
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_lmshomepage/report', $context);
echo $OUTPUT->footer();
