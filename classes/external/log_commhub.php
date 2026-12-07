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
 * External function: local_lmshomepage_log_commhub
 *
 * Writes a single communication record to the local_lmshomepage_commhub
 * table. Called by the LMS Hosting Services server after every automated
 * notification is sent (M7 due-date reminder, M8 overdue escalations,
 * M9 trainer marking alerts).
 *
 * Usage (REST POST):
 *   wsfunction=local_lmshomepage_log_commhub
 *   studentid=1042
 *   student_name=Emma Thompson
 *   student_email=e.thompson@wombat.edu.au
 *   trainerid=678
 *   trainer_name=Sarah Mitchell
 *   courseid=12
 *   course_name=Certificate IV Community Services
 *   assessment_name=Assessment 1
 *   channel=email           (email | sms | moodle)
 *   message_subject=Friendly Reminder - Your assessment is due in 7 days
 *   message_body=Hi Emma...
 *   status=sent             (sent | failed | pending)
 *
 * Returns:
 *   { "id": 42, "success": true }
 *
 * @package    local_lmshomepage
 * @copyright  2026 College Australia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_lmshomepage\external;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/externallib.php');

/**
 * Web service local_lmshomepage_log_commhub.
 */
class log_commhub extends \external_api {
    /**
     * Describes the parameters of local_lmshomepage_log_commhub.
     *
     * @return \external_function_parameters
     */
    public static function execute_parameters(): \external_function_parameters {
        return new \external_function_parameters([
            'studentid'       => new \external_value(PARAM_INT, 'Student user ID'),
            'student_name'    => new \external_value(PARAM_TEXT, 'Student full name'),
            'student_email'   => new \external_value(PARAM_TEXT, 'Student email address'),
            'trainerid'       => new \external_value(PARAM_INT, 'Trainer user ID (0 if not applicable)', VALUE_DEFAULT, 0),
            'trainer_name'    => new \external_value(PARAM_TEXT, 'Trainer full name', VALUE_DEFAULT, ''),
            'courseid'        => new \external_value(PARAM_INT, 'Course ID', VALUE_DEFAULT, 0),
            'course_name'     => new \external_value(PARAM_TEXT, 'Course full name', VALUE_DEFAULT, ''),
            'assessment_name' => new \external_value(PARAM_TEXT, 'Assessment/activity name', VALUE_DEFAULT, ''),
            'channel'         => new \external_value(PARAM_TEXT, 'Delivery channel: email, sms, or moodle'),
            'message_subject' => new \external_value(PARAM_TEXT, 'Message subject line'),
            'message_body' => new \external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW — clean_text(FORMAT_HTML) sanitises this body before it is stored.
                'Full message body (HTML preserved)',
            ),
            'status' => new \external_value(
                PARAM_TEXT,
                'Delivery status: sent, failed, or pending',
                VALUE_DEFAULT,
                'sent',
            ),
        ]);
    }

    /**
     * Insert a communication record into local_lmshomepage_commhub.
     *
     * @param int $studentid Student user ID.
     * @param string $studentname Student full name.
     * @param string $studentemail Student email address.
     * @param int $trainerid Trainer user ID (0 if not applicable)
     * @param string $trainername Trainer full name.
     * @param int $courseid Course ID.
     * @param string $coursename Course full name.
     * @param string $assessmentname Assessment/activity name.
     * @param string $channel Delivery channel: email, sms, or moodle.
     * @param string $messagesubject Message subject line.
     * @param string $messagebody Full message body (HTML preserved)
     * @param string $status Delivery status: sent, failed, or pending.
     * @return array { id, success }
     */
    public static function execute(
        int $studentid,
        string $studentname,
        string $studentemail,
        int $trainerid = 0,
        string $trainername = '',
        int $courseid = 0,
        string $coursename = '',
        string $assessmentname = '',
        string $channel = 'email',
        string $messagesubject = '',
        string $messagebody = '',
        string $status = 'sent'
    ): array {
        global $DB;

        self::validate_context(\context_system::instance());
        self::validate_parameters(self::execute_parameters(), [
            'studentid'       => $studentid,
            'student_name'    => $studentname,
            'student_email'   => $studentemail,
            'trainerid'       => $trainerid,
            'trainer_name'    => $trainername,
            'courseid'        => $courseid,
            'course_name'     => $coursename,
            'assessment_name' => $assessmentname,
            'channel'         => $channel,
            'message_subject' => $messagesubject,
            'message_body'    => $messagebody,
            'status'          => $status,
        ]);

        // Cap free-text lengths to prevent oversized writes.
        $messagesubject = substr($messagesubject, 0, 500);
        $messagebody    = substr($messagebody, 0, 10000);

        // Validate channel.
        $allowedchannels = ['email', 'sms', 'moodle'];
        if (!in_array($channel, $allowedchannels)) {
            $channel = 'email';
        }

        // Validate status.
        $allowedstatuses = ['sent', 'failed', 'pending'];
        if (!in_array($status, $allowedstatuses)) {
            $status = 'sent';
        }

        $record = (object) [
            'timesent'        => time(),
            'studentid'       => $studentid,
            'student_name'    => $studentname,
            'student_email'   => $studentemail,
            'trainerid'       => $trainerid,
            'trainer_name'    => $trainername,
            'courseid'        => $courseid,
            'course_name'     => $coursename,
            'assessment_name' => $assessmentname,
            'channel'         => $channel,
            'message_subject' => $messagesubject,
            // Sanitise the HTML body: strips scripts/unsafe markup while preserving
            // structural formatting (paragraphs, lists, tables, links, bold, etc.).
            'message_body'    => clean_text($messagebody, FORMAT_HTML),
            'status'          => $status,
        ];

        try {
            $id = $DB->insert_record('local_lmshomepage_commhub', $record);
            return ['id' => (int) $id, 'success' => true];
        } catch (\dml_exception $e) {
            return ['id' => 0, 'success' => false];
        }
    }

    /**
     * Describes the value returned by local_lmshomepage_log_commhub.
     *
     * @return \external_single_structure
     */
    public static function execute_returns(): \external_single_structure {
        return new \external_single_structure([
            'id'      => new \external_value(PARAM_INT, 'ID of the inserted commhub record (0 on failure)'),
            'success' => new \external_value(PARAM_BOOL, 'true if the record was inserted successfully'),
        ]);
    }
}
