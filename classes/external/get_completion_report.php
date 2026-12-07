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
 * External function: local_lmshomepage_get_completion_report  (v2.11.43)
 *
 * Returns one row per enrolled student with per-activity and course-level
 * completion data for a single Moodle course.
 *
 * @package    local_lmshomepage
 * @copyright  2026 College Australia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_lmshomepage\external;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/externallib.php');

/**
 * Web service local_lmshomepage_get_completion_report.
 */
class get_completion_report extends \external_api {
    /**
     * Describes the parameters of local_lmshomepage_get_completion_report.
     *
     * @return \external_function_parameters
     */
    public static function execute_parameters(): \external_function_parameters {
        return new \external_function_parameters([
            'courseid' => new \external_value(PARAM_INT, 'Course ID', VALUE_REQUIRED),
            'group_id' => new \external_value(PARAM_INT, 'Group filter (0=all)', VALUE_DEFAULT, 0),
            'trainer_userid' => new \external_value(PARAM_INT, 'Trainer filter (0=all)', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Runs local_lmshomepage_get_completion_report.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group filter (0=all).
     * @param int $traineruserid Trainer filter (0=all).
     * @return array
     */
    public static function execute(int $courseid, int $groupid = 0, int $traineruserid = 0): array {
        global $DB;

        self::validate_context(\context_system::instance());
        self::validate_parameters(self::execute_parameters(), [
            'courseid'        => $courseid,
            'group_id'        => $groupid,
            'trainer_userid'  => $traineruserid,
        ]);

        if ($courseid <= 1) {
            return [];
        }

        // 1. Course context.
        try {
            $ctx = $DB->get_record_sql(
                "SELECT id FROM {context} WHERE contextlevel = 50 AND instanceid = :cid LIMIT 1",
                ['cid' => $courseid]
            );
        } catch (\dml_exception $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        } catch (\Throwable $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }
        if (!$ctx) {
            return [];
        }
        $contextid = (int) $ctx->id;

        // 2. Enrolled students.
        // Split into two simple queries to eliminate any GROUP BY / subquery
        // issue: first get distinct student IDs, then get their enrol dates.
        //
        // Query 2a: all non-teacher enrolled student IDs (no aggregate, no subquery)
        try {
            $teacherids = [];
            $teacherrows = $DB->get_records_sql("
                SELECT DISTINCT ra2.userid
                  FROM {role_assignments} ra2
                  JOIN {role} r2 ON r2.id = ra2.roleid
                 WHERE r2.shortname IN ('manager','coursecreator','editingteacher','teacher')
                   AND ra2.contextid = :ctxid
            ", ['ctxid' => $contextid]);
            foreach ($teacherrows as $tr) {
                $teacherids[(int)$tr->userid] = true;
            }
        } catch (\dml_exception $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        } catch (\Throwable $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }

        // Query 2b: enrolled users with their enrol dates.
        try {
            $enrolrows = $DB->get_records_sql("
                SELECT u.id,
                       u.firstname,
                       u.lastname,
                       COALESCE(u.idnumber, '') AS idnumber,
                       COALESCE(u.email,    '') AS email,
                       ue.timestart,
                       ue.timecreated
                  FROM {user_enrolments} ue
                  JOIN {enrol} e ON e.id = ue.enrolid AND e.courseid = :courseid
                  JOIN {user}  u ON u.id = ue.userid
                               AND u.deleted   = 0
                               AND u.suspended = 0
                               AND u.id        != 1
                               AND u.username  != 'guest'
                 WHERE ue.status = 0
                   AND (ue.timeend = 0 OR ue.timeend > :now)
                 ORDER BY u.lastname, u.firstname
            ", ['courseid' => $courseid, 'now' => time()]);
        } catch (\dml_exception $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        } catch (\Throwable $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }

        // Build studentRows: deduplicate by userid, take minimum enrol date.
        $studentrows = [];
        foreach ($enrolrows as $r) {
            $uid = (int) $r->id;
            if (isset($teacherids[$uid])) {
                continue;  // Skip teachers.
            }
            $date = (int)$r->timestart > 0 ? (int)$r->timestart : (int)$r->timecreated;
            if (!isset($studentrows[$uid])) {
                $studentrows[$uid] = [
                    'firstname'  => (string) $r->firstname,
                    'lastname'   => (string) $r->lastname,
                    'idnumber'   => (string) $r->idnumber,
                    'email'      => (string) $r->email,
                    'enrol_date' => $date,
                ];
            } else {
                // Keep earliest non-zero date.
                if ($date > 0 && ($studentrows[$uid]['enrol_date'] === 0 || $date < $studentrows[$uid]['enrol_date'])) {
                    $studentrows[$uid]['enrol_date'] = $date;
                }
            }
        }

        if (empty($studentrows)) {
            return [];
        }

        $allstudentids = array_keys($studentrows);

        // 3. Activity definitions via direct SQL.
        $actdefs = [];

        try {
            $cmrows = $DB->get_records_sql("
                SELECT cm.id       AS cmid,
                       m.name      AS modname,
                       cm.instance AS instance
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                 WHERE cm.course     = :courseid
                   AND cm.completion > 0
                 ORDER BY cm.section, cm.id
            ", ['courseid' => $courseid]);
        } catch (\dml_exception $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        } catch (\Throwable $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }

        $bymodname = [];
        foreach ($cmrows as $cm) {
            $bymodname[(string)$cm->modname][(int)$cm->instance] = (int)$cm->cmid;
        }

        foreach ($bymodname as $modname => $instancemap) {
            if (empty($instancemap) || !preg_match('/^[a-z][a-z0-9_]*$/', $modname)) {
                continue;
            }
            try {
                [$insqlm, $inparamsm] = $DB->get_in_or_equal(
                    array_keys($instancemap),
                    SQL_PARAMS_NAMED,
                    'minst'
                );
                $namerows = $DB->get_records_sql(
                    "SELECT id, name FROM {{$modname}} WHERE id $insqlm",
                    $inparamsm
                );
                foreach ($namerows as $nr) {
                    $cmid = $instancemap[(int)$nr->id] ?? null;
                    if ($cmid !== null) {
                        $actdefs[$cmid] = ['name' => (string)$nr->name, 'modname' => $modname];
                    }
                }
            } catch (\Throwable $e) {
                // Module table absent — use placeholder.
                foreach ($instancemap as $instid => $cmid) {
                    $actdefs[$cmid] = ['name' => $modname . '_' . $instid, 'modname' => $modname];
                }
            }
        }

        // 3b. Restrict to course-completion-criteria activities.
        // The report must list ONLY activities that are ticked under the
        // course's "Course completion" settings — i.e. rows in
        // course_completion_criteria with criteriatype = 4
        // (COMPLETION_CRITERIA_TYPE_ACTIVITY).  Any completion-tracked activity
        // that is NOT a course-completion criterion (a forum, a practice quiz,
        // etc. that merely has its own activity-completion rule) is dropped.
        //
        // moduleinstance stores the course-module id (cm.id) for activity
        // criteria.  As a defensive measure — in case a site stored the module
        // instance id instead — an unmatched moduleinstance is also resolved
        // through $byModname[module][instance] → cmid.
        //
        // Fallback policy (v2.11.34):
        // • query succeeds, ≥1 criterion → keep ONLY those activities
        // • query succeeds, 0 criteria   → keep NO activity columns
        // (an un-ticked activity must never appear — per requirement).
        // Previous behaviour showed ALL completion-tracked activities
        // here, which is why non-criteria forums/quizzes leaked in.
        // • query THROWS (table missing / inaccessible) → keep all actDefs
        // (an infrastructure fault, not a configuration statement).
        $criteriarows = null;
        try {
            // Select id first so get_records_sql keys on the unique criteria row
            // id (never collides), not on moduleinstance.
            $criteriarows = $DB->get_records_sql("
                SELECT id,
                       module         AS modname,
                       moduleinstance AS moduleinstance
                  FROM {course_completion_criteria}
                 WHERE course       = :courseid
                   AND criteriatype = 4
            ", ['courseid' => $courseid]);
        } catch (\Throwable $e) {
            $criteriarows = null; // Leave actDefs unfiltered — see fallback policy.
        }

        if (is_array($criteriarows)) {
            $criteriacmids = [];
            foreach ($criteriarows as $cr) {
                $mi = (int)$cr->moduleinstance;
                if (isset($actdefs[$mi])) {
                    $criteriacmids[$mi] = true;                // Moduleinstance = cmid (standard).
                } else {
                    $modname = (string)$cr->modname;
                    $cmid = $bymodname[$modname][$mi] ?? null; // Moduleinstance = module instance id.
                    if ($cmid !== null) {
                        $criteriacmids[$cmid] = true;
                    }
                }
            }
            // Strict: only criteria activities survive (empty set → no columns).
            $actdefs = array_filter(
                $actdefs,
                static fn($cmid) => isset($criteriacmids[$cmid]),
                ARRAY_FILTER_USE_KEY
            );
        }

        // 4. Groups.
        try {
            $grouprows = $DB->get_records_sql("
                SELECT gm.userid,
                       g.id   AS group_id,
                       g.name AS group_name
                  FROM {groups}         g
                  JOIN {groups_members} gm ON gm.groupid = g.id
                 WHERE g.courseid = :courseid
                 ORDER BY g.name
            ", ['courseid' => $courseid]);
        } catch (\dml_exception $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        } catch (\Throwable $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }

        $studentgroupid   = [];
        $studentgroupname = [];
        foreach ($grouprows as $r) {
            $uid = (int)$r->userid;
            if (!isset($studentgroupid[$uid])) {
                $studentgroupid[$uid]   = (int)$r->group_id;
                $studentgroupname[$uid] = (string)$r->group_name;
            }
        }

        // 5. Trainers per group.
        $trainerbygroup   = [];
        $traineridbygroup = [];
        try {
            $trainerrows = $DB->get_records_sql("
                SELECT DISTINCT gm.groupid,
                       u.id                              AS trainer_id,
                       u.lastname                        AS trainer_lastname,
                       u.firstname                       AS trainer_firstname,
                       " . $DB->sql_concat('u.firstname', "' '", 'u.lastname') . "  AS trainer_name
                  FROM {role_assignments} ra
                  JOIN {role}           r   ON r.id = ra.roleid
                                          AND r.shortname IN ('editingteacher','teacher')
                  JOIN {user}           u   ON u.id = ra.userid AND u.deleted = 0
                  JOIN {groups_members} gm  ON gm.userid = u.id
                  JOIN {groups}         g   ON g.id = gm.groupid AND g.courseid = :courseid
                 WHERE ra.contextid = :ctxid
                 ORDER BY gm.groupid, u.lastname, u.firstname
            ", ['courseid' => $courseid, 'ctxid' => $contextid]);
        } catch (\dml_exception $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        } catch (\Throwable $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }
        foreach ($trainerrows as $r) {
            $gid = (int)$r->groupid;
            if (!isset($trainerbygroup[$gid])) {
                $trainerbygroup[$gid]   = (string)$r->trainer_name;
                $traineridbygroup[$gid] = (int)$r->trainer_id;
            }
        }

        // 6 & 7. Group / trainer filters.
        if ($groupid > 0) {
            $allstudentids = array_values(array_filter(
                $allstudentids,
                fn($uid) => ($studentgroupid[$uid] ?? 0) === $groupid
            ));
            if (empty($allstudentids)) {
                return [];
            }
        }
        if ($traineruserid > 0) {
            $trainergroups = array_keys(array_filter($traineridbygroup, fn($tid) => $tid === $traineruserid));
            if (empty($trainergroups)) {
                return [];
            }
            $allstudentids = array_values(array_filter(
                $allstudentids,
                fn($uid) => in_array($studentgroupid[$uid] ?? -1, $trainergroups, true)
            ));
            if (empty($allstudentids)) {
                return [];
            }
        }

        // 8. Activity completions.
        // Query only course_modules_completion (no JOIN) — join conditions on
        // course and completion>0 were causing dml_read_exception on this
        // PostgreSQL server.  Filter to completion-tracked CMs in PHP instead.
        // Uses timemodified (present in all Moodle versions) as the date field
        // since timecompleted was added in Moodle 3.11 and may be absent.
        //
        // IMPORTANT: get_recordset_sql() is used here (not get_records_sql).
        // get_records_sql() keys rows by the first column value — with userid
        // as first column, only ONE completion record per student would survive
        // when a student has completions across multiple activities.
        $actcompmap = [];
        if (!empty($allstudentids)) {
            // 8a: use recordset so every (userid, cmid) row is processed
            try {
                [$insql, $inparams] = $DB->get_in_or_equal($allstudentids, SQL_PARAMS_NAMED, 'uid');
                $actcomprs = $DB->get_recordset_sql("
                    SELECT cmc.userid,
                           cmc.coursemoduleid              AS cmid,
                           cmc.completionstate             AS state,
                           COALESCE(cmc.timemodified,   0) AS initial_completed_date
                      FROM {course_modules_completion} cmc
                     WHERE cmc.userid $insql
                       AND cmc.completionstate > 0
                ", $inparams);
            } catch (\dml_exception $e) {
                debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
                return [];
            } catch (\Throwable $e) {
                debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
                return [];
            }

            // Build map: userid => cmid => {state, initial_completed_date}
            // Only keep rows whose cmid is a tracked activity (from $actDefs).
            $trackedcmids = array_keys($actdefs);
            foreach ($actcomprs as $r) {
                $uid  = (int)$r->userid;
                $cmid = (int)$r->cmid;
                if (empty($trackedcmids) || in_array($cmid, $trackedcmids, true)) {
                    $actcompmap[$uid][$cmid] = [
                        'state'                  => (int)$r->state,
                        'initial_completed_date' => (int)$r->initial_completed_date,
                    ];
                }
            }
            $actcomprs->close();
        }

        // 8b. Gradebook fallback — ALL graded criteria activities.
        // v2.11.33: generalised from quiz-only to every graded module.
        //
        // Students who completed a graded activity BEFORE activity-completion
        // tracking was enabled have no mdl_course_modules_completion record
        // (state=0 above) even though their grade exists in mdl_grade_grades.
        // The previous version only rescued quizzes (component='mod_quiz'), so
        // assignments, SCORM packages, workshops, lessons and H5P activities
        // that were completion criteria still rendered blank for those students.
        //
        // This version matches EVERY activity grade item (itemtype='mod') back
        // to its cmid via (itemmodule, iteminstance) → $byModname, then derives
        // pass/fail from the grade:
        // gradepass > 0, finalgrade >= gradepass → state 2 (Pass)
        // gradepass > 0, finalgrade <  gradepass → state 3 (Not Passed)
        // gradepass = 0, finalgrade > 0          → state 1 (Complete)
        // finalgrade not set                     → leave as state 0
        //
        // v2.11.36: when the activity has a "grade to pass" threshold, the grade
        // is AUTHORITATIVE — a plain "Complete" (state 1) record from Step 8a is
        // upgraded to Passed/Not Passed so quizzes read the same as assignments.
        // (A quiz whose completion rule is "mark complete on submit" stores
        // completionstate=1; without this step it shows "Complete" while an
        // assignment with "require passing grade" shows Passed/Not Passed.)
        // A native Pass/Fail (2/3) is never changed; an activity with no pass
        // threshold keeps its existing completion state.
        if (!empty($allstudentids)) {
            // Instance IDs of every criteria activity that has a module instance.
            // Keyed set avoids duplicate IDs across modules in the IN() filter.
            $critinstset = [];
            foreach ($bymodname as $modname => $instancemap) {
                foreach ($instancemap as $instid => $cmid) {
                    if (isset($actdefs[$cmid])) {
                        $critinstset[(int)$instid] = true;
                    }
                }
            }
            $critinst = array_keys($critinstset);

            if (!empty($critinst)) {
                // IMPORTANT: get_recordset_sql() (not get_records_sql) — the latter
                // keys rows by the first column, collapsing every student's grade
                // to a single row per activity.  Recordset iterates all rows.
                //
                // itemtype='mod' limits to activity grade items; iteminstance is
                // filtered to criteria instances.  A cross-module instance-id clash
                // (e.g. quiz 5 vs assign 5) is resolved safely in PHP below because
                // the (itemmodule, iteminstance) pair is matched against $byModname.
                // ORDER BY itemnumber prefers the primary grade item for modules
                // that create several (e.g. workshop: submission + assessment).
                try {
                    [$iinsql, $iinparams]  = $DB->get_in_or_equal($critinst, SQL_PARAMS_NAMED, 'ginst');
                    [$guinsql, $guinparams] = $DB->get_in_or_equal($allstudentids, SQL_PARAMS_NAMED, 'guid');
                    $graders = $DB->get_recordset_sql("
                        SELECT gi.id                            AS gradeitemid,
                               gi.itemmodule                    AS modname,
                               gi.iteminstance                  AS instance,
                               COALESCE(gi.gradepass, 0)        AS gradepass,
                               gg.userid,
                               gg.finalgrade,
                               COALESCE(gg.timemodified, 0)     AS grade_date
                          FROM {grade_items}  gi
                          JOIN {grade_grades} gg ON gg.itemid = gi.id
                         WHERE gi.courseid    = :gcourseid
                           AND gi.itemtype    = 'mod'
                           AND gi.iteminstance $iinsql
                           AND gg.userid       $guinsql
                           AND gg.finalgrade  IS NOT NULL
                         ORDER BY gi.itemnumber ASC
                    ", array_merge(['gcourseid' => $courseid], $iinparams, $guinparams));
                } catch (\Throwable $e) {
                    $graders = null; // Degrade gracefully — step 8a data still shown.
                }

                if ($graders !== null) {
                    foreach ($graders as $gr) {
                        $modname  = (string)$gr->modname;
                        $instance = (int)$gr->instance;
                        // Resolve this grade item back to a course-module id.
                        $cmid = $bymodname[$modname][$instance] ?? null;
                        if ($cmid === null || !isset($actdefs[$cmid])) {
                            continue;                 // Not a criteria activity column.
                        }
                        $uid   = (int)$gr->userid;
                        $grade = (float)$gr->finalgrade;
                        $pass  = (float)$gr->gradepass;

                        $existingstate = $actcompmap[$uid][$cmid]['state'] ?? 0;
                        $existingdate  = $actcompmap[$uid][$cmid]['initial_completed_date'] ?? 0;

                        if ($pass > 0) {
                            // When "Grade to pass" is set → grade decides pass/fail.
                            // Upgrade a missing (0) or plain Complete (1) record to
                            // Passed/Not Passed; never touch a native Pass/Fail (2/3).
                            if ($existingstate === 0 || $existingstate === 1) {
                                $actcompmap[$uid][$cmid] = [
                                    'state'                  => ($grade >= $pass) ? 2 : 3,
                                    // Keep the real activity-completion date if one
                                    // already existed; otherwise use the grade date.
                                    'initial_completed_date' => $existingdate ?: (int)$gr->grade_date,
                                ];
                            }
                        } else {
                            // No pass threshold — pass/fail can't be derived.
                            // Only fill a genuine gap (no record) as Complete.
                            if ($existingstate === 0 && $grade > 0) {
                                $actcompmap[$uid][$cmid] = [
                                    'state'                  => 1,
                                    'initial_completed_date' => (int)$gr->grade_date,
                                ];
                            }
                        }
                    }
                    $graders->close();
                }
            }
        }

        // 9. Course completions.
        // course_completions columns: id, userid, course, timeenrolled,
        // timestarted, timecompleted, reaggregate — NO timemodified column.
        // Filter timecompleted IS NOT NULL in WHERE so COALESCE(,0) is safe.
        try {
            [$insql2, $inparams2] = $DB->get_in_or_equal($allstudentids, SQL_PARAMS_NAMED, 'cid');
            $coursecomprows = $DB->get_records_sql("
                SELECT userid,
                       COALESCE(timecompleted, 0) AS course_initial_completed_date
                  FROM {course_completions}
                 WHERE course = :courseid
                   AND timecompleted IS NOT NULL
                   AND userid $insql2
            ", array_merge(['courseid' => $courseid], $inparams2));
        } catch (\dml_exception $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        } catch (\Throwable $e) {
            debugging('lmshomepage_get_completion_report: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }

        $coursecompmap = [];
        foreach ($coursecomprows as $r) {
            $coursecompmap[(int)$r->userid] = (int)$r->course_initial_completed_date;
        }

        // 10. Assemble.
        $result = [];
        foreach ($allstudentids as $uid) {
            $s     = $studentrows[$uid];
            $gid   = $studentgroupid[$uid] ?? 0;
            $gname = $studentgroupname[$uid] ?? '';
            $trainer = $gid > 0 ? ($trainerbygroup[$gid] ?? '') : '';

            $myactcomp = $actcompmap[$uid] ?? [];
            $actlist   = [];
            foreach ($actdefs as $cmid => $def) {
                $comp     = $myactcomp[$cmid] ?? null;
                $actlist[] = [
                    'cmid'                   => $cmid,
                    'name'                   => $def['name'],
                    'modname'                => $def['modname'],
                    'state'                  => $comp ? $comp['state'] : 0,
                    'initial_completed_date' => $comp ? $comp['initial_completed_date'] : 0,
                ];
            }

            $result[] = [
                'userid'                        => (int) $uid,
                'fullname'                      => trim($s['firstname'] . ' ' . $s['lastname']),
                'idnumber'                      => $s['idnumber'],
                'email'                         => $s['email'],
                'group_name'                    => $gname,
                'trainer_name'                  => $trainer,
                'enrol_date'                    => $s['enrol_date'],
                'course_completed'              => isset($coursecompmap[$uid]) ? 1 : 0,
                'course_initial_completed_date' => $coursecompmap[$uid] ?? 0,
                'activity_completions'          => $actlist,
            ];
        }

        return $result;
    }

    /**
     * Describes the value returned by local_lmshomepage_get_completion_report.
     *
     * @return \external_multiple_structure
     */
    public static function execute_returns(): \external_multiple_structure {
        return new \external_multiple_structure(
            new \external_single_structure([
                'userid'       => new \external_value(PARAM_INT, 'Student user ID'),
                'fullname'     => new \external_value(PARAM_TEXT, 'Student full name'),
                'idnumber'     => new \external_value(PARAM_TEXT, 'Student ID number'),
                'email'        => new \external_value(PARAM_TEXT, 'Student email'),
                'group_name'   => new \external_value(PARAM_TEXT, 'Group name'),
                'trainer_name' => new \external_value(PARAM_TEXT, 'Trainer name'),
                'enrol_date'   => new \external_value(PARAM_INT, 'Enrolment date (unix ts)'),
                'course_completed'              => new \external_value(PARAM_INT, '1=completed'),
                'course_initial_completed_date' => new \external_value(PARAM_INT, 'Course completion date (unix ts)'),
                'activity_completions' => new \external_multiple_structure(
                    new \external_single_structure([
                        'cmid'                   => new \external_value(PARAM_INT, 'CM ID'),
                        'name'                   => new \external_value(PARAM_TEXT, 'Activity name'),
                        'modname'                => new \external_value(PARAM_TEXT, 'Module type'),
                        'state'                  => new \external_value(PARAM_INT, 'Completion state 0-3'),
                        'initial_completed_date' => new \external_value(PARAM_INT, 'First completion date'),
                    ])
                ),
            ])
        );
    }
}
