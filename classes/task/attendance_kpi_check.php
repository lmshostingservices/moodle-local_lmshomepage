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
 * Part of the local_lmshomepage plugin.
 *
 * @package    local_lmshomepage
 * @copyright  2026 College Australia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_lmshomepage\task;

/**
 * Scheduled task: 3-stage attendance KPI check with escalating notifications.
 *
 * Risk zones (configurable in plugin settings):
 *   Low Risk    — attendance between risk_medium_threshold and attendance_kpi_threshold
 *   Medium Risk — attendance between risk_high_threshold and risk_medium_threshold
 *   High Risk   — attendance below risk_high_threshold
 *
 * For each zone, administrators can configure:
 *   - Whether to notify the student
 *   - Whether to CC the course teacher(s)
 *   - For High Risk: additional admin/manager CC email addresses
 *   - Days between repeat notifications at this level
 *   - A fully editable email subject and body (with placeholder support)
 *
 * Placeholder tokens supported in subject and body:
 *   {firstname}         Student first name
 *   {fullname}          Student full name
 *   {course}            Course full name
 *   {activity}          Attendance activity name
 *   {percentage}        Student's current attendance percentage
 *   {threshold}         KPI threshold (%)
 *   {sessions_attended} Number of sessions the student attended
 *   {sessions_total}    Total sessions taken so far
 *   {risk_level}        Human-readable risk level (Low Risk / Medium Risk / High Risk)
 *   {organisation}      Organisation name from plugin settings
 *   {teacher_firstname} Teacher's first name (teacher body only)
 *   {teacher_fullname}  Teacher's full name (teacher body only)
 */
class attendance_kpi_check extends \core\task\scheduled_task {
    /**
     * Returns the task name shown to administrators.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_attendance_kpi_check', 'local_lmshomepage');
    }

    /**
     * Checks attendance in every course and sends the configured reminders.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        if (!get_config('local_lmshomepage', 'attendance_reminders_enabled')) {
            mtrace('local_lmshomepage: attendance reminders disabled — skipping.');
            return;
        }

        // Load global settings.

        $cfg = $this->load_config();

        mtrace("local_lmshomepage: attendance KPI check starting.");
        mtrace("  KPI threshold:     {$cfg['kpi']}%");
        mtrace("  Medium risk below: {$cfg['medium_threshold']}%");
        mtrace("  High risk below:   {$cfg['high_threshold']}%");

        // Guard: mod_attendance may not be installed on every site (it isn't
        // on Wombat). Without this check, get_records('attendance', ...)
        // throws a hard dml_read_exception ("Table 'mdl_attendance' doesn't
        // exist") which aborts the ENTIRE scheduled task run — 100% failure
        // rate, every run, confirmed live via mdl_task_log. This mirrors the
        // same table_exists() defensive pattern already used in
        // get_competencies_this_month.php and get_rpls_this_month.php for
        // their own optional-dependency tables.
        if (!$DB->get_manager()->table_exists('attendance')) {
            mtrace('local_lmshomepage: mod_attendance is not installed on this site — skipping attendance KPI check.');
            return;
        }

        $attendances = $DB->get_records('attendance', [], '', 'id, name, course, grade');

        $checked = 0;
        $skipped = 0;
        foreach ($attendances as $attendance) {
            // Guard: skip attendance records whose course no longer exists.
            // get_course() and context_course::instance() both throw hard
            // exceptions for missing courses — without this guard a single
            // orphaned row kills the entire task.
            if (!$DB->record_exists('course', ['id' => $attendance->course])) {
                mtrace("  Skipping attendance id={$attendance->id} — course id={$attendance->course} not found.");
                $skipped++;
                continue;
            }
            try {
                $this->check_attendance($attendance, $cfg);
                $checked++;
            } catch (\Throwable $e) {
                // Log and continue — one broken attendance must not abort the run.
                mtrace("  ERROR checking attendance id={$attendance->id} (course {$attendance->course}): " . $e->getMessage());
                $skipped++;
            }
        }

        mtrace("local_lmshomepage: attendance KPI check complete. Checked: {$checked}, skipped/errored: {$skipped}.");
    }

    // Config loader.

    /**
     * Loads the plugin settings, with defaults for anything not set.
     *
     * @return array Settings keyed by name.
     */
    private function load_config(): array {
        $g = function (string $key, $default) {
            $v = get_config('local_lmshomepage', $key);
            return ($v !== false && $v !== '') ? $v : $default;
        };

        $kpi    = (int) $g('attendance_kpi_threshold', 80);
        $medium = (int) $g('risk_medium_threshold', 70);
        $high   = (int) $g('risk_high_threshold', 60);

        // Sanity: ensure high < medium < kpi.
        if ($high >= $medium) {
            $high = max(0, $medium - 10);
        }
        if ($medium >= $kpi) {
            $medium = max(0, $kpi - 10);
        }

        $org = trim((string) $g('organisation_name', 'Training Support'));
        if ($org === '') {
            $org = 'Training Support';
        }

        return [
            'kpi'              => $kpi,
            'medium_threshold' => $medium,
            'high_threshold'   => $high,
            'organisation'     => $org,
            'support_email'    => (string) $g('support_email', ''),

            'low' => [
                'notify_student'  => (bool)(int) $g('low_risk_notify_student', 1),
                'cc_teacher'      => (bool)(int) $g('low_risk_cc_teacher', 0),
                'admin_email'     => (string) $g('low_risk_admin_email', ''),
                'reminder_days'   => max(0, (int) $g('low_risk_reminder_days', 14)),
                'subject'         => (string) $g('low_risk_subject', 'Attendance reminder — {course}'),
                'student_body'    => (string) $g('low_risk_student_body', $this->default_student_body('low')),
                'teacher_body'    => (string) $g('low_risk_teacher_body', $this->default_teacher_body('low')),
                'label'           => 'Low Risk',
            ],
            'medium' => [
                'notify_student'  => (bool)(int) $g('medium_risk_notify_student', 1),
                'cc_teacher'      => (bool)(int) $g('medium_risk_cc_teacher', 1),
                'admin_email'     => (string) $g('medium_risk_admin_email', ''),
                'reminder_days'   => max(0, (int) $g('medium_risk_reminder_days', 7)),
                'subject'         => (string) $g('medium_risk_subject', 'Important: Your attendance requires attention — {course}'),
                'student_body'    => (string) $g('medium_risk_student_body', $this->default_student_body('medium')),
                'teacher_body'    => (string) $g('medium_risk_teacher_body', $this->default_teacher_body('medium')),
                'label'           => 'Medium Risk',
            ],
            'high' => [
                'notify_student'  => (bool)(int) $g('high_risk_notify_student', 1),
                'cc_teacher'      => (bool)(int) $g('high_risk_cc_teacher', 1),
                'admin_email'     => (string) $g('high_risk_admin_email', ''),
                'reminder_days'   => max(0, (int) $g('high_risk_reminder_days', 3)),
                'subject'         => (string) $g('high_risk_subject', 'URGENT: Critical attendance level — {course}'),
                'student_body'    => (string) $g('high_risk_student_body', $this->default_student_body('high')),
                'teacher_body'    => (string) $g('high_risk_teacher_body', $this->default_teacher_body('high')),
                'label'           => 'High Risk',
            ],
        ];
    }

    // Attendance check per activity.

    /**
     * Checks one attendance activity and notifies students below the threshold.
     *
     * @param \stdClass $attendance Attendance activity record.
     * @param array $cfg Plugin settings from load_config().
     * @return void
     */
    private function check_attendance(\stdClass $attendance, array $cfg): void {
        global $DB;

        $context = \context_course::instance($attendance->course);
        $course  = get_course($attendance->course);

        // Get activity-level KPI (completion condition), falling back to site-wide.
        $kpithreshold = $cfg['kpi'];
        $cm = get_coursemodule_from_instance('attendance', $attendance->id, $attendance->course);
        if ($cm) {
            $cmdata = $DB->get_record('course_modules', ['id' => $cm->id], 'completionattendance');
            if ($cmdata && !empty($cmdata->completionattendance)) {
                $kpithreshold = (int) $cmdata->completionattendance;
            }
        }

        // Students and teachers.
        $students = get_enrolled_users($context, 'mod/attendance:view', 0, 'u.id,u.firstname,u.lastname,u.email', null, 0, 0, true);
        $teachers  = get_enrolled_users(
            $context,
            'mod/attendance:takeattendances',
            0,
            'u.id,u.firstname,u.lastname,u.email',
            null,
            0,
            0,
            true
        );
        $fromuser = \core_user::get_noreply_user();

        foreach ($students as $student) {
            $stats = $this->get_student_attendance_stats($attendance->id, $student->id);
            if ($stats === null) {
                continue;
            }

            $pct       = $stats['percentage'];
            $attended  = $stats['present'];
            $total     = $stats['taken'];

            if ($pct >= $kpithreshold) {
                continue; // Meeting KPI — no notification needed.
            }

            // Determine risk level for this student.
            $riskkey = $this->get_risk_key($pct, $cfg, $kpithreshold);
            $stage    = $cfg[$riskkey];

            // Has a notification been sent at this level recently?
            if ($this->notification_sent_recently($student->id, $attendance->course, $riskkey, $stage['reminder_days'])) {
                mtrace("  Skipping {$student->firstname} {$student->lastname} ({$pct}% / {$stage['label']}) — notified recently.");
                continue;
            }

            mtrace("  Notifying {$student->firstname} {$student->lastname} — {$pct}% [{$stage['label']}] " .
                "(threshold: {$kpithreshold}%)");

            // Build shared placeholder values.
            $placeholders = [
                '{firstname}'         => $student->firstname,
                '{fullname}'          => fullname($student),
                '{course}'            => $course->fullname,
                '{activity}'          => $attendance->name,
                '{percentage}'        => (string) $pct,
                '{threshold}'         => (string) $kpithreshold,
                '{sessions_attended}' => (string) $attended,
                '{sessions_total}'    => (string) $total,
                '{risk_level}'        => $stage['label'],
                '{organisation}'      => $cfg['organisation'],
            ];

            // Base log fields shared across all recipients for this student.
            $logbase = [
                'timesent'      => time(),
                'userid'        => $student->id,
                'student_name'  => fullname($student),
                'student_email' => $student->email,
                'courseid'      => $course->id,
                'course_name'   => $course->fullname,
                'activity_name' => $attendance->name,
                'risk_level'    => $riskkey,
                'percentage'    => $pct,
                'kpi_threshold' => $kpithreshold,
            ];

            // Notify student.
            if ($stage['notify_student']) {
                $subject = $this->fill($stage['subject'], $placeholders);
                $body    = $this->fill($stage['student_body'], $placeholders);
                $this->send_moodle_message($fromuser, $student, $subject, $body, $course);
                $this->log_notification($logbase + [
                    'recipient_type'   => 'student',
                    'recipient_userid' => $student->id,
                    'recipient_name'   => fullname($student),
                    'subject'          => $subject,
                ]);
            }

            // Notify teacher(s).
            if ($stage['cc_teacher']) {
                foreach ($teachers as $teacher) {
                    $teacherplaceholders = $placeholders + [
                        '{teacher_firstname}' => $teacher->firstname,
                        '{teacher_fullname}'  => fullname($teacher),
                    ];
                    $tsubject = $this->build_teacher_subject($stage['label'], fullname($student), $course->fullname);
                    $tbody    = $this->fill($stage['teacher_body'], $teacherplaceholders);
                    $this->send_moodle_message($fromuser, $teacher, $tsubject, $tbody, $course);
                    $this->log_notification($logbase + [
                        'recipient_type'   => 'teacher',
                        'recipient_userid' => $teacher->id,
                        'recipient_name'   => fullname($teacher),
                        'subject'          => $tsubject,
                    ]);
                }
            }

            // Admin / manager CC (high risk only via PHP mail).
            if (!empty($stage['admin_email'])) {
                $adminemails = array_filter(array_map('trim', explode(',', $stage['admin_email'])));
                foreach ($adminemails as $adminaddr) {
                    if (validate_email($adminaddr)) {
                        $adminplaceholders = $placeholders + [
                            '{teacher_firstname}' => 'Manager',
                            '{teacher_fullname}'  => 'Manager',
                        ];
                        $asubject = $this->build_teacher_subject($stage['label'], fullname($student), $course->fullname);
                        $abody    = $this->fill($stage['teacher_body'], $adminplaceholders);
                        $this->send_external_email($adminaddr, $asubject, $abody, $cfg['support_email']);
                        $this->log_notification($logbase + [
                            'recipient_type'   => 'admin',
                            'recipient_userid' => 0,
                            'recipient_name'   => $adminaddr,
                            'subject'          => $asubject,
                        ]);
                    }
                }
            }

            // Record the notification.
            $this->record_notification($student->id, $attendance->course, $riskkey);
        }
    }

    // Risk level determination.

    /**
     * Returns 'low', 'medium', or 'high'.
     * Note: uses the activity-specific $kpi_threshold for the top boundary.
     *
     * @param int $pct Attendance percentage.
     * @param array $cfg Plugin settings from load_config().
     * @param int $kpithreshold KPI threshold for this activity.
     * @return string
     */
    private function get_risk_key(int $pct, array $cfg, int $kpithreshold): string {
        if ($pct < $cfg['high_threshold']) {
            return 'high';
        }
        if ($pct < $cfg['medium_threshold']) {
            return 'medium';
        }
        return 'low'; // Between medium_threshold and kpi_threshold.
    }

    // Attendance stats.

    /**
     * Returns a student's attendance figures for one attendance activity.
     *
     * @param int $attendanceid Attendance activity id.
     * @param int $userid Student user id.
     * @return array|null Attendance figures, or null when there are no taken sessions.
     */
    private function get_student_attendance_stats(int $attendanceid, int $userid): ?array {
        global $DB;

        $sessionids = $DB->get_fieldset_select('attendance_sessions', 'id', 'attendanceid = ?', [$attendanceid]);
        if (empty($sessionids)) {
            return null;
        }

        [$insql, $params] = $DB->get_in_or_equal($sessionids);
        $taken = $DB->count_records_select('attendance_sessions', "id {$insql} AND lasttaken > 0", $params);
        if ($taken === 0) {
            return null;
        }

        [$insql2, $params2] = $DB->get_in_or_equal($sessionids);
        $params2[] = $userid;
        $logs = $DB->get_records_select('attendance_log', "sessionid {$insql2} AND studentid = ?", $params2, '', 'statusid');

        if (empty($logs)) {
            return ['percentage' => 0, 'taken' => $taken, 'present' => 0];
        }

        $statuses = $DB->get_records('attendance_statuses', ['attendanceid' => $attendanceid], '', 'id, grade');
        $presentstatuses = [];
        foreach ($statuses as $s) {
            if ((float) $s->grade > 0) {
                $presentstatuses[$s->id] = true;
            }
        }

        $present = 0;
        foreach ($logs as $log) {
            if (isset($presentstatuses[$log->statusid])) {
                $present++;
            }
        }

        return ['percentage' => (int) round(($present / $taken) * 100), 'taken' => $taken, 'present' => $present];
    }

    // Notification throttle.

    /**
     * Whether this student was already notified at this risk level recently.
     *
     * @param int $userid Student user id.
     * @param int $courseid Course id.
     * @param string $risklevel Risk level.
     * @param int $days How many days count as recent.
     * @return bool
     */
    private function notification_sent_recently(int $userid, int $courseid, string $risklevel, int $days): bool {
        global $DB;
        if ($days <= 0) {
            return false; // No throttle — always send.
        }
        $since = time() - ($days * DAYSECS);
        return $DB->record_exists_select(
            'local_lmshomepage_reminders',
            'userid = ? AND courseid = ? AND risk_level = ? AND timesent > ?',
            [$userid, $courseid, $risklevel, $since]
        );
    }

    /**
     * Writes one sent notification to the report log.
     *
     * @param array $data Log record fields.
     * @return void
     */
    private function log_notification(array $data): void {
        global $DB;
        try {
            $DB->insert_record('local_lmshomepage_log', (object) $data);
        } catch (\Exception $e) {
            // Non-fatal — log to trace but don't abort the task.
            mtrace("  Warning: could not write to notification log: " . $e->getMessage());
        }
    }

    /**
     * Records that a student was notified, for the throttle.
     *
     * @param int $userid Student user id.
     * @param int $courseid Course id.
     * @param string $risklevel Risk level.
     * @return void
     */
    private function record_notification(int $userid, int $courseid, string $risklevel): void {
        global $DB;
        // Remove any stale record for this risk level, then insert fresh.
        $DB->delete_records(
            'local_lmshomepage_reminders',
            ['userid' => $userid, 'courseid' => $courseid, 'risk_level' => $risklevel]
        );
        $DB->insert_record('local_lmshomepage_reminders', [
            'userid'     => $userid,
            'courseid'   => $courseid,
            'risk_level' => $risklevel,
            'timesent'   => time(),
        ]);
    }

    // Message sending.

    /**
     * Sends a notification through the Moodle messaging API.
     *
     * @param \stdClass $from Sender.
     * @param \stdClass $to Recipient.
     * @param string $subject Subject.
     * @param string $body Plain text body.
     * @param \stdClass $course Course the message is about.
     * @return void
     */
    private function send_moodle_message(
        \stdClass $from,
        \stdClass $to,
        string $subject,
        string $body,
        \stdClass $course
    ): void {
        $msg                    = new \core\message\message();
        $msg->component         = 'local_lmshomepage';
        $msg->name              = 'attendance_reminder';
        $msg->userfrom          = $from;
        $msg->userto            = $to;
        $msg->subject           = $subject;
        $msg->fullmessage       = $body;
        $msg->fullmessageformat = FORMAT_PLAIN;
        $msg->fullmessagehtml   = nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'));
        $msg->smallmessage      = $subject;
        $msg->notification      = 1;
        $msg->contexturl        = (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false);
        $msg->contexturlname    = $course->fullname;
        try {
            message_send($msg);
        } catch (\Throwable $e) {
            // Message_send() can throw if the message provider is not yet
            // registered or if the messaging subsystem is misconfigured.
            // Log and continue — this must not propagate back to the task loop.
            mtrace("  Warning: message_send() failed for user id={$to->id}: " . $e->getMessage());
        }
    }

    /**
     * Send a plain-text email to an external address (e.g. admin CC).
     * Uses Moodle's email_to_user() with a fabricated user object.
     *
     * @param string $toemail Recipient email address.
     * @param string $subject Subject.
     * @param string $body Plain text body.
     * @param string $replyto Optional reply-to address.
     */
    private function send_external_email(string $toemail, string $subject, string $body, string $replyto = ''): void {
        // Clone the cached support-user object so we don't corrupt Moodle's internal
        // reference when overriding the email address for this specific recipient.
        $fake              = clone \core_user::get_support_user();
        $fake->email       = $toemail;
        $fake->firstname   = '';
        $fake->lastname    = 'Admin';
        $fake->mailformat  = 0; // Plain text.
        $fake->maildisplay = 0;

        $from = \core_user::get_noreply_user();
        if ($replyto && validate_email($replyto)) {
            $from->email = $replyto;
        }

        email_to_user($fake, $from, $subject, $body, '', '', '', true);
    }

    // Placeholder substitution.

    /**
     * Replaces placeholders in a message template.
     *
     * @param string $template Template text.
     * @param array $placeholders Placeholder => value.
     * @return string
     */
    private function fill(string $template, array $placeholders): string {
        return str_replace(array_keys($placeholders), array_values($placeholders), $template);
    }

    /**
     * Builds the subject line for trainer notifications.
     *
     * @param string $risklabel Risk label.
     * @param string $studentname Student name.
     * @param string $coursename Course name.
     * @return string
     */
    private function build_teacher_subject(string $risklabel, string $studentname, string $coursename): string {
        return "[{$risklabel}] Attendance alert — {$studentname} in {$coursename}";
    }

    // Fallback default bodies (used if DB config is blank).

    /**
     * Default student message body for a risk level.
     *
     * @param string $level Risk level.
     * @return string
     */
    private function default_student_body(string $level): string {
        $bodies = [
            'low'    => "Hi {firstname},\n\nYour attendance in {course} is {percentage}%, " .
                "which is below the required {threshold}%.\n\n" .
                "You have attended {sessions_attended} of {sessions_total} sessions. " .
                "Please attend upcoming sessions to stay on track.\n\nKind regards,\n{organisation}",
            'medium' => "Hi {firstname},\n\nIMPORTANT: Your attendance in {course} has dropped to {percentage}%, " .
                "significantly below the required {threshold}%.\n\n" .
                "You have attended {sessions_attended} of {sessions_total} sessions. " .
                "Please contact your trainer immediately and attend all remaining sessions.\n\nKind regards,\n{organisation}",
            'high'   => "Hi {firstname},\n\nURGENT: Your attendance in {course} is critically low at {percentage}% " .
                "(required: {threshold}%). You have attended only {sessions_attended} of {sessions_total} sessions.\n\n" .
                "Immediate action is required. Please contact your trainer today.\n\nKind regards,\n{organisation}",
        ];
        return $bodies[$level] ?? $bodies['low'];
    }

    /**
     * Default trainer message body for a risk level.
     *
     * @param string $level Risk level.
     * @return string
     */
    private function default_teacher_body(string $level): string {
        $labels = ['low' => 'Low Risk', 'medium' => 'Medium Risk', 'high' => 'HIGH RISK'];
        $label  = $labels[$level] ?? 'At Risk';
        return "Hi {teacher_firstname},\n\n[{$label}] {fullname} has an attendance rate of {percentage}% in {course} " .
            "(required: {threshold}%). Sessions attended: {sessions_attended} of {sessions_total}.\n\n" .
            "This notification was sent automatically by the LMS attendance monitoring system.";
    }
}
