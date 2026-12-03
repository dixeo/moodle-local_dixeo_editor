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
 * Library functions for the Dixeo Editor plugin.
 *
 * @package    local_dixeo_editor
 * @copyright  2025 Edunao SAS (contact@edunao.com)
 * @author     Pierre FACQ <pierre.facq@edunao.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_dixeo_editor\local\editor_capability;

/** @var string Path to the content edition page. */
define('LOCAL_DIXEO_EDITOR_CONTENT_EDIT_PATH', '/local/dixeo_editor/content_edition.php');

/**
 * Serve draft editor image files.
 *
 * @param stdClass $course
 * @param stdClass $cm
 * @param context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return bool
 */
function local_dixeo_editor_pluginfile(
    $course,
    $cm,
    $context,
    $filearea,
    $args,
    $forcedownload,
    array $options = []
) {
    global $USER;

    if ($context->contextlevel !== CONTEXT_MODULE) {
        return false;
    }

    $draftareas = ['draft_page', 'draft_label', 'draft_slideshow'];
    if (!in_array($filearea, $draftareas, true)) {
        return false;
    }

    require_login($course, true, $cm);
    if (!editor_capability::can_edit_module($context)) {
        return false;
    }

    $itemid = (int) array_shift($args);
    // Draft itemid is the editor session id — only the session owner may fetch drafts.
    $session = \local_dixeo_editor\local\editor_session_repository::get($itemid);
    if (
        !$session
        || (int) $session->userid !== (int) $USER->id
        || (int) $session->cmid !== (int) $cm->id
    ) {
        return false;
    }

    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';

    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'local_dixeo_editor', $filearea, $itemid, $filepath, $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }

    send_stored_file($file, 0, 0, $forcedownload, $options);
}

/**
 * Extend course navigation with Dixeo editor hooks when editing a page activity.
 *
 * @param navigation_node $navigation Navigation node.
 * @param stdClass $course Course record.
 * @param context $context Course context.
 */
function local_dixeo_editor_extend_navigation_course(navigation_node $navigation, stdClass $course, context $context) {
    global $PAGE;

    // The editor is a Dixeo feature, so its scripts stay unloaded while Dixeo is off.
    if (!\local_dixeo\external\service_factory::get_settings_config()->enabled_for($context)) {
        return;
    }

    // The course edit menu needs a page context, which this callback receives.
    if (strpos($PAGE->pagetype, 'course-view') === 0 && $PAGE->user_is_editing()) {
        $PAGE->requires->js_call_amd('local_dixeo_editor/action_menu_edit', 'init');
    }
}

/**
 * Add the Dixeo AI Editor entry to a page activity's settings navigation.
 *
 * The activity secondary navigation is built from these nodes, so the entry appears in the
 * activity menu on Moodle 4.5 (server-rendered tabs) and 5.x (tabs rendered by the core Nav component).
 *
 * @param settings_navigation $settingsnav Settings navigation.
 * @param context $context Current page context.
 */
function local_dixeo_editor_extend_settings_navigation(settings_navigation $settingsnav, context $context): void {
    global $PAGE;

    if ($context->contextlevel != CONTEXT_MODULE || $PAGE->cm === null || $PAGE->cm->modname !== 'page') {
        return;
    }
    // The editor is a Dixeo feature, so its entry is omitted while Dixeo is off.
    if (!\local_dixeo\external\service_factory::get_settings_config()->enabled_for($context)) {
        return;
    }
    if (!editor_capability::can_edit_module($context)) {
        return;
    }
    $modulesettings = $settingsnav->find('modulesettings', navigation_node::TYPE_SETTING);
    if (!$modulesettings || $modulesettings->get('aiedit')) {
        return;
    }

    $node = navigation_node::create(
        get_string('editcontent', 'local_dixeo_editor'),
        new moodle_url(LOCAL_DIXEO_EDITOR_CONTENT_EDIT_PATH, ['cmid' => $PAGE->cm->id]),
        navigation_node::TYPE_SETTING,
        null,
        'aiedit'
    );
    $modulesettings->add_node($node, $modulesettings->get('modedit') ? 'modedit' : null);
}

/**
 * Add an edit-content button to the page context header.
 *
 * @param \moodle_page $page Current page.
 * @return string HTML for the edit button, or empty string.
 */
function local_dixeo_editor_add_button_to_context_header($page) {
    global $OUTPUT;

    $editicon = '';

    // The edit button is a Dixeo feature, so it is omitted while Dixeo is off.
    $courseid = (int) ($page->course->id ?? 0);
    $dixeocontext = $courseid > SITEID
        ? \context_course::instance($courseid)
        : \context_system::instance();
    if (!\local_dixeo\external\service_factory::get_settings_config()->enabled_for($dixeocontext)) {
        return $editicon;
    }

    if ($page->cm->modname !== 'page') {
        return $editicon;
    }

    // Check if page is the content edition page.
    $currentpath = $page->url->get_path();
    if (str_contains($currentpath, LOCAL_DIXEO_EDITOR_CONTENT_EDIT_PATH)) {
        return $editicon;
    }

    if (editor_capability::can_edit_module($page->cm->context)) {
        $editstring = get_string('editcontent', 'local_dixeo_editor');
        $editurl = new moodle_url(LOCAL_DIXEO_EDITOR_CONTENT_EDIT_PATH, ['cmid' => $page->cm->id]);
        $editicon = $OUTPUT->pix_icon('t/editstring', $editstring, 'core', ['class' => 'icon']);
        $editicon = html_writer::link(
            $editurl,
            $editicon,
            [
                'style' => 'padding: 10px 12px;',
                'class' => 'btn btn-secondary edit-button',
                'title' => $editstring,
            ]
        );
    }

    return $editicon;
}

/**
 * Add edit content button to the activity menu.
 *
 * @param \moodle_page $page Current page.
 * @return array List of action link data for the activity menu.
 */
function local_dixeo_editor_add_button_to_activity_menu($page) {
    global $OUTPUT;

    $actions = [];

    // The edit button is a Dixeo feature, so it is omitted while Dixeo is off.
    $courseid = (int) ($page->course->id ?? 0);
    $dixeocontext = $courseid > SITEID
        ? \context_course::instance($courseid)
        : \context_system::instance();
    if (!\local_dixeo\external\service_factory::get_settings_config()->enabled_for($dixeocontext)) {
        return $actions;
    }

    if ($page->cm->modname !== 'page') {
        return $actions;
    }

    // Check if page is the content edition page.
    $currentpath = $page->url->get_path();
    if (str_contains($currentpath, LOCAL_DIXEO_EDITOR_CONTENT_EDIT_PATH)) {
        return $actions;
    }

    if (!editor_capability::can_edit_module($page->cm->context)) {
        return $actions;
    }

    $text = get_string('editcontent', 'local_dixeo_editor');

    $actions[] = [
        'url' => new moodle_url(LOCAL_DIXEO_EDITOR_CONTENT_EDIT_PATH, ['cmid' => $page->cm->id]),
        'icon' => $OUTPUT->pix_icon('t/editstring', $text, 'core', ['class' => 'icon']),
        'params' => ['class' => 'btn btn-secondary edit-button', 'title' => $text, 'style' => 'padding: 13px 15px;'],
    ];

    return $actions;
}

/**
 * User preferences for AJAX / core_user repository (content editor layout).
 *
 * @return array
 */
function local_dixeo_editor_user_preferences(): array {
    return [
        'local_dixeo_editor_content_panel_state' => [
            'type' => PARAM_TEXT,
            'null' => NULL_ALLOWED,
            'default' => '',
            'permissioncallback' => [\core\user::class, 'is_current_user'],
        ],
    ];
}

/**
 * Delete the editor sessions of a course module before core removes it.
 *
 * @param stdClass $cm Course module record being deleted.
 */
function local_dixeo_editor_pre_course_module_delete($cm): void {
    \local_dixeo_editor\local\editor_session_repository::delete_for_cm((int) ($cm->id ?? 0));
}
