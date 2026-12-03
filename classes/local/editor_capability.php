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

namespace local_dixeo_editor\local;

use local_dixeo_editor\activity\activity_adapter_factory;

/**
 * Module-context capability checks for Dixeo editor operations.
 *
 * Editing requires, in the module context:
 *  1. moodle/course:manageactivities;
 *  2. local/dixeo:edit;
 *  3. the extra edit capability declared by the module type's adapter, if any
 *     (for example mod/slideshow:manageslides for slideshow slides).
 *
 * Every editor entry point goes through this class, so the owning module's own
 * write capability applies whether the editor is opened from the module or directly.
 *
 * @package    local_dixeo_editor
 * @copyright  2026 Edunao SAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class editor_capability {
    /**
     * Require the editor's capabilities and the module's extra edit capability in the module context.
     *
     * @param \context_module $context
     * @return void
     * @throws \required_capability_exception When a required capability is missing.
     * @throws \moodle_exception invalidcoursemodule when the course module cannot be resolved.
     */
    public static function require_edit_module(\context_module $context): void {
        require_capability('moodle/course:manageactivities', $context);
        require_capability('local/dixeo:edit', $context);

        $extra = self::extra_capability($context);
        if ($extra !== null) {
            require_capability($extra, $context);
        }
    }

    /**
     * Whether the user can use Dixeo editor features on the module.
     *
     * The module's extra edit capability applies only to module contexts; an
     * unresolvable course module is refused.
     *
     * @param \context $context Module or compatible context.
     * @return bool
     */
    public static function can_edit_module(\context $context): bool {
        if (!has_capability('moodle/course:manageactivities', $context)) {
            return false;
        }
        if (!has_capability('local/dixeo:edit', $context)) {
            return false;
        }

        try {
            $extra = self::extra_capability($context);
        } catch (\moodle_exception $e) {
            return false;
        }
        return $extra === null || has_capability($extra, $context);
    }

    /**
     * Extra edit capability of the module behind a context.
     *
     * The course module is read from modinfo (request-cached), so this costs no query on hot paths.
     *
     * @param \context $context Module or compatible context.
     * @return string|null Capability name, or null for non-module contexts and modules without an extra capability.
     * @throws \moodle_exception invalidcoursemodule when the course module cannot be resolved.
     */
    private static function extra_capability(\context $context): ?string {
        if ((int) $context->contextlevel !== CONTEXT_MODULE) {
            return null;
        }

        $coursecontext = $context->get_course_context(false);
        $cm = $coursecontext
            ? (get_fast_modinfo((int) $coursecontext->instanceid)->cms[(int) $context->instanceid] ?? null)
            : null;
        if ($cm === null) {
            throw new \moodle_exception('invalidcoursemodule', 'error');
        }
        return activity_adapter_factory::edit_capability_for_modname((string) $cm->modname);
    }
}
