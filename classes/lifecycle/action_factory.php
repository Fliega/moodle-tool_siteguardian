<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace tool_siteguardian\lifecycle;

/**
 * Creates actions by their name.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class action_factory {
    /** @var string[] Class of each action */
    private const ACTIONS = [
        'orphaned_drafts' => action\orphaned_drafts::class,
        'expired_recyclebin' => action\expired_recyclebin::class,
        'missing_files' => action\missing_files::class,
        'backup_retention' => action\backup_retention::class,
        'course_archive' => action\course_archive::class,
        'course_notice' => action\course_notice::class,
        'course_delete' => action\course_delete::class,
        'shell_archive' => action\shell_archive::class,
        'shell_delete' => action\shell_delete::class,
        'role_revocation' => action\role_revocation::class,
    ];

    /** @var string[] Actions that take their conditions from a policy */
    private const POLICY = ['backup_retention', 'course_archive', 'course_notice', 'course_delete'];

    /**
     * Names of the actions.
     *
     * @return string[]
     */
    public static function names(): array {
        return array_keys(self::ACTIONS);
    }

    /**
     * Whether an action needs a policy.
     *
     * @param string $name
     * @return bool
     */
    public static function needs_policy(string $name): bool {
        return in_array($name, self::POLICY, true);
    }

    /**
     * Creates an action.
     *
     * @param string $name
     * @param policy|null $policy
     * @return action\base
     */
    public static function create(string $name, ?policy $policy = null): action\base {
        $class = self::ACTIONS[$name] ?? null;
        if (!$class) {
            throw new \invalid_parameter_exception('Unknown action');
        }
        if (self::needs_policy($name) !== ($policy !== null) || $policy && $policy->action() !== $name) {
            throw new \invalid_parameter_exception('This action does not fit to the policy');
        }
        return new $class($policy);
    }
}
