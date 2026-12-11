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

use local_dixeo\dto\operation_result;
use local_dixeo\external\service_factory;
use local_dixeo\service\module_generation_service;
use local_dixeo_editor\external\start_regenerate_module_content;
use local_dixeo_editor\local\editor_capability;
use local_dixeo_editor\local\editor_session_repository;
use local_dixeo_editor\output\embedded_editor;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');

/**
 * The Dixeo editor enforces the owning module's own edit capability on every entry point.
 *
 * @package    local_dixeo_editor
 * @category   test
 * @copyright  2026 Edunao SAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_dixeo_editor\local\editor_capability
 */
final class editor_capability_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Editing teacher. */
    private \stdClass $teacher;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        service_factory::reset();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $generator->get_plugin_generator('local_dixeo')->enable_dixeo((int) $this->course->id);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        // Accepted terms let the start service through whether the consent switch is on or off.
        $generator->get_plugin_generator('local_dixeo')->create_terms_acceptance(['userid' => $this->teacher->id]);
    }

    protected function tearDown(): void {
        service_factory::reset();
        parent::tearDown();
    }

    /**
     * Without mod/slideshow:manageslides the slide cannot be edited, even with the editor's own capabilities.
     */
    public function test_slideshow_refuses_without_manageslides(): void {
        [$cm, $slideid] = $this->create_slideshow_with_slide();
        $context = \context_module::instance((int) $cm->id);
        $this->prohibit_manageslides($context);
        $this->setUser($this->teacher);

        $this->assertTrue(has_capability('moodle/course:manageactivities', $context));
        $this->assertTrue(has_capability('local/dixeo:edit', $context));
        $this->assertFalse(editor_capability::can_edit_module($context));

        $this->assert_manageslides_required(fn() => editor_capability::require_edit_module($context));
    }

    /**
     * The start service refuses the slide before any edit job is submitted.
     */
    public function test_start_regenerate_refuses_slide_without_manageslides(): void {
        [$cm, $slideid] = $this->create_slideshow_with_slide();
        $context = \context_module::instance((int) $cm->id);
        $this->prohibit_manageslides($context);
        $this->setUser($this->teacher);
        $sessionid = (int) editor_session_repository::get_or_create_active((int) $cm->id, $slideid, (int) $this->teacher->id)->id;
        $this->set_module_generation_double(false);

        $this->assert_manageslides_required(
            fn() => start_regenerate_module_content::execute((int) $cm->id, 'Make it clearer', $sessionid, $slideid)
        );
    }

    /**
     * The embedded slide editor refuses the slide before it opens an editor session.
     */
    public function test_embedded_editor_refuses_slide_without_manageslides(): void {
        global $DB;

        [$cm, $slideid] = $this->create_slideshow_with_slide();
        $context = \context_module::instance((int) $cm->id);
        $this->prohibit_manageslides($context);
        $this->setUser($this->teacher);

        $this->assert_manageslides_required(fn() => embedded_editor::render($cm, $slideid, $context));
        $this->assertFalse($DB->record_exists('local_dixeo_editor_session', ['cmid' => $cm->id]));
    }

    /**
     * With mod/slideshow:manageslides the slide passes the capability check on every entry point.
     */
    public function test_slideshow_allows_with_manageslides(): void {
        global $PAGE;

        [$cm, $slideid] = $this->create_slideshow_with_slide();
        $context = \context_module::instance((int) $cm->id);
        $this->setUser($this->teacher);

        $this->assertTrue(editor_capability::can_edit_module($context));
        editor_capability::require_edit_module($context);

        $PAGE->set_url(new \moodle_url('/mod/slideshow/view.php', ['id' => $cm->id]));
        $PAGE->set_context($context);
        $rendered = embedded_editor::render($cm, $slideid, $context);
        $this->assertGreaterThan(0, $rendered['sessionid']);
        $this->assertNotEmpty($rendered['html']);

        $this->set_module_generation_double(true);
        $result = start_regenerate_module_content::execute(
            (int) $cm->id,
            'Make it clearer',
            $rendered['sessionid'],
            $slideid
        );
        $this->assertTrue($result['success']);
        $this->assertSame('job-slide', $result['data']['jobid']);
    }

    /**
     * Page modules declare no extra capability, so a slideshow prohibition does not affect them.
     */
    public function test_page_ignores_manageslides(): void {
        $this->require_slideshow();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $context = \context_module::instance((int) $page->cmid);
        $this->prohibit_manageslides(\context_course::instance((int) $this->course->id));
        $this->setUser($this->teacher);

        $this->assertFalse(has_capability('mod/slideshow:manageslides', $context));
        $this->assertTrue(editor_capability::can_edit_module($context));
        editor_capability::require_edit_module($context);
    }

    /**
     * Skip the test when mod_slideshow is not installed.
     */
    private function require_slideshow(): void {
        global $DB;

        if (!$DB->record_exists('modules', ['name' => 'slideshow'])) {
            $this->markTestSkipped('The mod_slideshow plugin is required for this test.');
        }
    }

    /**
     * Create a slideshow module with one slide in the test course.
     *
     * @return array{0: \stdClass, 1: int} Course module and slide id.
     */
    private function create_slideshow_with_slide(): array {
        global $DB;

        $this->require_slideshow();
        $this->setAdminUser();

        [, , , , $data] = prepare_new_moduleinfo_data($this->course, 'slideshow', 0);
        $data->name = 'Test slideshow';
        $info = add_moduleinfo($data, $this->course);
        $cm = get_coursemodule_from_id(false, $info->coursemodule, 0, false, MUST_EXIST);

        $slideid = $DB->insert_record('slideshow_slide', (object) [
            'slideshow' => $cm->instance,
            'name' => 'Slide 1',
            'content' => '<p>Test</p>',
            'contentformat' => FORMAT_HTML,
            'hidden' => 0,
            'sortorder' => 1,
            'timemodified' => time(),
        ]);

        return [$cm, (int) $slideid];
    }

    /**
     * Prohibit mod/slideshow:manageslides for the editing teacher role in a context.
     *
     * @param \context $context Context of the override.
     */
    private function prohibit_manageslides(\context $context): void {
        global $DB;

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('mod/slideshow:manageslides', CAP_PROHIBIT, $roleid, $context->id, true);
    }

    /**
     * Install a module generation double that must, or must not, receive the edit job.
     *
     * @param bool $expectcall Whether submit_edit_job is expected once.
     */
    private function set_module_generation_double(bool $expectcall): void {
        $modgenservice = $this->getMockBuilder(module_generation_service::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['submit_edit_job'])
            ->getMock();
        if ($expectcall) {
            $modgenservice->expects($this->once())
                ->method('submit_edit_job')
                ->willReturn(operation_result::pending('job-slide', 'pending', 0));
        } else {
            $modgenservice->expects($this->never())->method('submit_edit_job');
        }
        service_factory::set_test_module_generation_service($modgenservice);
    }

    /**
     * Assert that a call stops for the missing mod/slideshow:manageslides capability.
     *
     * @param callable $call Call to run.
     */
    private function assert_manageslides_required(callable $call): void {
        try {
            $call();
            $this->fail('A user without mod/slideshow:manageslides must be refused.');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
            $this->assertStringContainsString(
                get_capability_string('mod/slideshow:manageslides'),
                $e->getMessage()
            );
        }
    }
}
