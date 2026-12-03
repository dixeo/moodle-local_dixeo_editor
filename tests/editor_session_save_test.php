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

use local_dixeo_editor\activity\activity_adapter_factory;
use local_dixeo_editor\local\editor_session_repository;

/**
 * Saving through the activity adapter only accepts the current user's editor session for the same course module.
 *
 * @package    local_dixeo_editor
 * @category   test
 * @copyright  2026 Edunao SAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_dixeo_editor\activity\base_activity_adapter::save_content
 */
final class editor_session_save_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Editing teacher who saves the page. */
    private \stdClass $teachera;

    /** @var \stdClass Editing teacher who owns another session. */
    private \stdClass $teacherb;

    /** @var \stdClass Page course module being saved. */
    private \stdClass $cm;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->teachera = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->teacherb = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->cm = $this->create_page_cm();
    }

    /**
     * Another user's session for the same module is refused before the page or the session changes.
     */
    public function test_save_refuses_another_users_session(): void {
        global $DB;

        $sessionid = $this->create_session((int) $this->cm->id, (int) $this->teacherb->id, [
            'resultjobid' => 'job-of-teacher-b',
            'resulthtml' => '<p>Applied result of teacher B</p>',
        ]);
        $before = $DB->get_record('page', ['id' => $this->cm->instance], '*', MUST_EXIST);

        $this->setUser($this->teachera);
        $this->assert_save_refused($sessionid);

        $after = $DB->get_record('page', ['id' => $this->cm->instance], '*', MUST_EXIST);
        $this->assertSame($before->content, $after->content);
        $this->assertSame($before->timemodified, $after->timemodified);

        $session = $DB->get_record(editor_session_repository::TABLE, ['id' => $sessionid], '*', MUST_EXIST);
        $this->assertSame(editor_session_repository::STATUS_ACTIVE, $session->status);
        $this->assertSame('job-of-teacher-b', $session->resultjobid);
        $this->assertSame('<p>Applied result of teacher B</p>', $session->resulthtml);
    }

    /**
     * The user's own session opened for another module is refused.
     */
    public function test_save_refuses_own_session_of_another_module(): void {
        global $DB;

        $othercm = $this->create_page_cm();
        $sessionid = $this->create_session((int) $othercm->id, (int) $this->teachera->id, []);
        $before = $DB->get_record('page', ['id' => $this->cm->instance], '*', MUST_EXIST);

        $this->setUser($this->teachera);
        $this->assert_save_refused($sessionid);

        $after = $DB->get_record('page', ['id' => $this->cm->instance], '*', MUST_EXIST);
        $this->assertSame($before->content, $after->content);
        $this->assertSame(
            editor_session_repository::STATUS_ACTIVE,
            $DB->get_field(editor_session_repository::TABLE, 'status', ['id' => $sessionid], MUST_EXIST)
        );
    }

    /**
     * The user's own session for this module saves the content and finalises the session.
     */
    public function test_save_with_own_session_finalises_it(): void {
        global $DB;

        $sessionid = $this->create_session((int) $this->cm->id, (int) $this->teachera->id, []);

        $this->setUser($this->teachera);
        $this->adapter()->save_content('<p>Saved by teacher A</p>', FORMAT_HTML, 0, [], $sessionid);

        $this->assertStringContainsString(
            'Saved by teacher A',
            (string) $DB->get_field('page', 'content', ['id' => $this->cm->instance], MUST_EXIST)
        );
        $this->assertSame(
            editor_session_repository::STATUS_SAVED,
            $DB->get_field(editor_session_repository::TABLE, 'status', ['id' => $sessionid], MUST_EXIST)
        );
    }

    /**
     * A save without a session id stores the content.
     */
    public function test_save_without_session(): void {
        global $DB;

        $this->setUser($this->teachera);
        $this->adapter()->save_content('<p>Saved without session</p>', FORMAT_HTML, 0, []);

        $this->assertStringContainsString(
            'Saved without session',
            (string) $DB->get_field('page', 'content', ['id' => $this->cm->instance], MUST_EXIST)
        );
    }

    /**
     * Assert that saving the page with the given session id stops with error:nopermissions.
     *
     * @param int $sessionid Editor session id.
     */
    private function assert_save_refused(int $sessionid): void {
        try {
            $this->adapter()->save_content('<p>Overwritten</p>', FORMAT_HTML, 0, [], $sessionid);
            $this->fail('Expected a nopermissions exception.');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
            $this->assertSame('error', $e->module);
        }
    }

    /**
     * Build the activity adapter for the page under test.
     *
     * @return \local_dixeo_editor\activity\activity_adapter_interface
     */
    private function adapter(): activity\activity_adapter_interface {
        global $DB;

        return (new activity_adapter_factory($DB))->create((int) $this->cm->id, null);
    }

    /**
     * Create a page in the course.
     *
     * @return \stdClass Course module.
     */
    private function create_page_cm(): \stdClass {
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'content' => '<p>Original</p>',
            'contentformat' => FORMAT_HTML,
        ]);
        return get_coursemodule_from_instance('page', $page->id, $this->course->id, false, MUST_EXIST);
    }

    /**
     * Insert an active editor session.
     *
     * @param int $cmid Course module id.
     * @param int $userid Session owner.
     * @param array $fields Field overrides.
     * @return int Session id.
     */
    private function create_session(int $cmid, int $userid, array $fields): int {
        global $DB;

        $now = time();
        return (int) $DB->insert_record(editor_session_repository::TABLE, (object) array_merge([
            'cmid' => $cmid,
            'slideid' => null,
            'userid' => $userid,
            'status' => editor_session_repository::STATUS_ACTIVE,
            'timecreated' => $now,
            'timemodified' => $now,
        ], $fields));
    }
}
