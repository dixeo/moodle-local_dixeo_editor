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

namespace local_dixeo_editor;

use local_dixeo\external\service_factory;
use local_dixeo\repository\image\job_repository;
use local_dixeo\service\image\content\editor_draft_fileareas;
use local_dixeo\service\job_service;
use local_dixeo_editor\local\editor_session_repository;
use local_dixeo_editor\privacy\provider;
use local_dixeo_editor\task\cleanup_editor_sessions;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');

/**
 * Editor sessions are removed with their course module, so no row outlives the privacy provider's reach.
 *
 * @package    local_dixeo_editor
 * @category   test
 * @copyright  2026 Edunao SAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_dixeo_editor\local\editor_session_repository
 * @covers     \local_dixeo_editor\task\cleanup_editor_sessions
 * @covers     ::local_dixeo_editor_pre_course_module_delete
 */
final class editor_session_lifecycle_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Editing teacher who owns the sessions. */
    private \stdClass $teacher;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        service_factory::reset();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        set_config('categorybinenable', 0, 'tool_recyclebin');
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
    }

    protected function tearDown(): void {
        service_factory::reset();
        parent::tearDown();
    }

    /**
     * Deleting the module deletes its sessions and fails their jobs locally, without calling Dixeo.
     */
    public function test_module_deletion_deletes_sessions_without_remote_cancel(): void {
        global $DB;

        $cm = $this->create_page_cm();
        $sessionid = $this->create_session((int) $cm->id, ['resulthtml' => '<p>AI edit</p>']);
        $this->create_draft_file((int) $cm->id, $sessionid);
        $jobid = $this->create_pending_job((int) $cm->id, $sessionid, 'remote-module-delete');
        $this->set_job_service_double(0);

        $this->assertCount(1, provider::get_contexts_for_userid((int) $this->teacher->id)->get_contextids());

        $this->delete_cm($cm);

        $this->assertFalse($DB->record_exists(editor_session_repository::TABLE, ['cmid' => $cm->id]));
        $this->assertSame(job_repository::STATUS_FAILED, $DB->get_field('local_dixeo_image_job', 'status', ['id' => $jobid]));
        $this->assertEmpty(provider::get_contexts_for_userid((int) $this->teacher->id)->get_contextids());
    }

    /**
     * The task deletes a session whose module no longer exists, and fails and cancels its job.
     */
    public function test_task_deletes_orphaned_session_and_cancels_its_job(): void {
        global $DB;

        $cm = $this->create_page_cm();
        $orphancmid = (int) $cm->id;
        $DB->delete_records('course_modules', ['id' => $orphancmid]);
        $sessionid = $this->create_session($orphancmid, ['resulthtml' => '<p>AI edit</p>']);
        $jobid = $this->create_pending_job($orphancmid, $sessionid, 'remote-orphan');
        $this->set_job_service_double(1, 'remote-orphan');

        $this->assertSame([$sessionid], editor_session_repository::get_orphaned_ids());

        (new cleanup_editor_sessions())->execute();

        $this->assertFalse($DB->record_exists(editor_session_repository::TABLE, ['id' => $sessionid]));
        $this->assertSame(job_repository::STATUS_FAILED, $DB->get_field('local_dixeo_image_job', 'status', ['id' => $jobid]));
    }

    /**
     * Course deletion leaves the sessions of its modules to the task, which deletes them.
     */
    public function test_task_deletes_sessions_left_by_course_deletion(): void {
        global $DB;

        $cm = $this->create_page_cm();
        $sessionid = $this->create_session((int) $cm->id, []);
        $this->set_job_service_double(0);

        delete_course($this->course, false);
        (new cleanup_editor_sessions())->execute();

        $this->assertFalse($DB->record_exists(editor_session_repository::TABLE, ['id' => $sessionid]));
    }

    /**
     * A stale active session of an existing module is still discarded, not deleted, and loses its draft files.
     */
    public function test_task_discards_stale_session_of_existing_module(): void {
        global $DB;

        $cm = $this->create_page_cm();
        $sessionid = $this->create_session((int) $cm->id, [
            'timemodified' => time() - cleanup_editor_sessions::STALE_ACTIVE_SECONDS - HOURSECS,
        ]);
        $this->create_draft_file((int) $cm->id, $sessionid);
        $this->set_job_service_double(0);

        (new cleanup_editor_sessions())->execute();

        $this->assertSame(
            editor_session_repository::STATUS_DISCARDED,
            $DB->get_field(editor_session_repository::TABLE, 'status', ['id' => $sessionid], MUST_EXIST)
        );
        $this->assertSame(0, $this->count_draft_files((int) $cm->id, $sessionid));
    }

    /**
     * Create a page in the test course.
     *
     * @return \stdClass Course module record.
     */
    private function create_page_cm(): \stdClass {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        return get_coursemodule_from_instance('page', $page->id, $this->course->id, false, MUST_EXIST);
    }

    /**
     * Insert an active editor session for the teacher.
     *
     * @param int $cmid Course module id.
     * @param array $fields Field overrides.
     * @return int Session id.
     */
    private function create_session(int $cmid, array $fields): int {
        global $DB;

        $now = time();
        return (int) $DB->insert_record(editor_session_repository::TABLE, (object) array_merge([
            'cmid' => $cmid,
            'slideid' => null,
            'userid' => (int) $this->teacher->id,
            'status' => editor_session_repository::STATUS_ACTIVE,
            'timecreated' => $now,
            'timemodified' => $now,
        ], $fields));
    }

    /**
     * Store a draft image in the session's page draft area.
     *
     * @param int $cmid Course module id.
     * @param int $sessionid Session id.
     */
    private function create_draft_file(int $cmid, int $sessionid): void {
        get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($cmid)->id,
            'component' => editor_draft_fileareas::COMPONENT,
            'filearea' => editor_draft_fileareas::for_modname('page'),
            'itemid' => $sessionid,
            'filepath' => '/',
            'filename' => 'draft.png',
        ], 'image');
        $this->assertSame(1, $this->count_draft_files($cmid, $sessionid));
    }

    /**
     * Number of files in the session's page draft area.
     *
     * @param int $cmid Course module id.
     * @param int $sessionid Session id.
     * @return int
     */
    private function count_draft_files(int $cmid, int $sessionid): int {
        return count(get_file_storage()->get_area_files(
            \context_module::instance($cmid)->id,
            editor_draft_fileareas::COMPONENT,
            editor_draft_fileareas::for_modname('page'),
            $sessionid,
            'id',
            false
        ));
    }

    /**
     * Insert a pending editor draft image job bound to a session.
     *
     * @param int $cmid Course module id.
     * @param int $sessionid Session id.
     * @param string $remotejobid Dixeo job id.
     * @return int Image job id.
     */
    private function create_pending_job(int $cmid, int $sessionid, string $remotejobid): int {
        global $DB;

        $now = time();
        return (int) $DB->insert_record('local_dixeo_image_job', (object) [
            'target_kind' => 'content',
            'placeholderid' => 'ph-' . $sessionid,
            'contextid' => 0,
            'component' => editor_draft_fileareas::COMPONENT,
            'filearea' => editor_draft_fileareas::for_modname('page'),
            'itemid' => $sessionid,
            'filepath' => '/',
            'filename' => 'draft-' . $sessionid . '.png',
            'locationhash' => sha1('editor-session-lifecycle-' . $sessionid),
            'courseid' => (int) $this->course->id,
            'targettable' => job_repository::TARGETTABLE_EDITOR_SESSION,
            'targetid' => $sessionid,
            'cmid' => $cmid,
            'origin' => job_repository::ORIGIN_EDITOR_DRAFT,
            'jobid' => $remotejobid,
            'status' => job_repository::STATUS_PENDING,
            'userid' => (int) $this->teacher->id,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Install a job service double that expects a number of remote cancels.
     *
     * @param int $calls Expected cancel_job() calls.
     * @param string|null $remotejobid Expected Dixeo job id when a call is expected.
     */
    private function set_job_service_double(int $calls, ?string $remotejobid = null): void {
        $jobservice = $this->getMockBuilder(job_service::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['cancel_job'])
            ->getMock();
        $expectation = $jobservice->expects($this->exactly($calls))->method('cancel_job');
        if ($remotejobid !== null) {
            $expectation->with($remotejobid);
        }
        $expectation->willReturn(['status' => 'cancelled']);
        service_factory::set_test_job_service($jobservice);
    }

    /**
     * Delete a course module through the core module deletion path of this Moodle version.
     *
     * @param \stdClass $cm Course module record.
     */
    private function delete_cm(\stdClass $cm): void {
        if (method_exists(\core_courseformat\local\cmactions::class, 'delete')) {
            \core_courseformat\formatactions::cm((int) $cm->course)->delete((int) $cm->id);
            return;
        }
        course_delete_module((int) $cm->id);
    }
}
