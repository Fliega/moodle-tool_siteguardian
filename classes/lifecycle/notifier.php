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

use tool_siteguardian\audit\security_scanner;
use tool_siteguardian\text;

/**
 * Sends messages.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notifier {
    /**
     * Tells the teachers of a course that it will be deleted.
     *
     * @param int $courseid
     * @param int $due Time before which nothing happens
     * @return int Number of messages
     */
    public static function course_notice(int $courseid, int $due): int {
        $course = get_course($courseid);
        $context = \core\context\course::instance($courseid);
        $url = new \moodle_url('/course/view.php', ['id' => $courseid]);
        $count = 0;
        $teachers = get_enrolled_users($context, 'moodle/course:update', 0, 'u.*', null, 0, 0, true);
        foreach ($teachers as $user) {
            $values = (object) [
                'course' => text::name($course->fullname, $context),
                'date' => userdate($due, self::text('strftimedate', null, $user, 'langconfig'), $user->timezone),
                'days' => \tool_siteguardian\config::number('recentdays'),
                'url' => $url->out(false),
            ];
            $count += self::send('coursenotice', $user, $values, $url, $values->course);
        }
        if ($teachers && !$count) {
            throw new \moodle_exception('error_notice', 'tool_siteguardian', '', $courseid);
        }
        return $count;
    }

    /**
     * Tells the teachers of an activity about a very large file.
     *
     * Work of learners is mentioned without the file name, which may contain a name.
     *
     * @param \stdClass $file Row of storage_scanner::large_files()
     * @return int Number of messages
     */
    public static function large_file(\stdClass $file): int {
        [$course, $cm] = get_course_and_cm_from_cmid((int) $file->cmid);
        $count = 0;
        $submission = $file->component === 'assignsubmission_file';
        foreach (get_enrolled_users($cm->context, 'moodle/course:manageactivities', 0, 'u.*', null, 0, 0, true) as $user) {
            $values = (object) [
                'course' => text::name($course->fullname, $cm->context),
                'activity' => text::name($cm->name, $cm->context),
                'file' => $submission ? self::text('message_submission', null, $user) : $file->filename,
                'size' => display_size((int) $file->filesize),
                'url' => $cm->url ? $cm->url->out(false) : (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
            ];
            $count += self::send('largefile', $user, $values, new \moodle_url($values->url), $values->activity);
        }
        return $count;
    }

    /**
     * Tells the administrators about far-reaching rights that they have not heard of yet. If nobody could be told, it is
     * tried again the next time.
     *
     * @return int[] Number of new rights and of messages
     */
    public static function role_news(): array {
        $new = count(security_scanner::unreported());
        $sent = $new ? self::role_alert($new) : 0;
        if (!$new || $sent) {
            security_scanner::mark_reported();
        }
        return [$new, $sent];
    }

    /**
     * Tells the site administrators about new far-reaching rights.
     *
     * @param int $number
     * @return int Number of messages
     */
    private static function role_alert(int $number): int {
        $url = new \moodle_url('/admin/tool/siteguardian/index.php', ['tab' => 'security']);
        $count = 0;
        foreach (get_admins() as $user) {
            $values = (object) ['number' => $number, 'url' => $url->out(false)];
            $count += self::send('rolealert', $user, $values, $url, self::text('tab_security', null, $user));
        }
        return $count;
    }

    /**
     * Text in the language of a person.
     *
     * @param string $name
     * @param mixed $values
     * @param \stdClass $user
     * @param string $component
     * @return string
     */
    private static function text(string $name, $values, \stdClass $user, string $component = 'tool_siteguardian'): string {
        return get_string_manager()->get_string($name, $component, $values, $user->lang ?: null);
    }

    /**
     * Sends one message.
     *
     * @param string $name Name of the message provider
     * @param \stdClass $user
     * @param \stdClass $values Plain text
     * @param \moodle_url $url
     * @param string $urlname
     * @return int 1 if it was sent
     */
    private static function send(string $name, \stdClass $user, \stdClass $values, \moodle_url $url, string $urlname): int {
        $text = self::text('message_' . $name, $values, $user);
        $message = new \core\message\message();
        $message->component = 'tool_siteguardian';
        $message->name = $name;
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->subject = self::text('message_' . $name . '_subject', $values, $user);
        $message->fullmessage = $text;
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = text_to_html(s($text), false, false, true);
        $message->smallmessage = $message->subject;
        $message->notification = 1;
        $message->contexturl = $url->out(false);
        $message->contexturlname = $urlname;
        try {
            return message_send($message) ? 1 : 0;
        } catch (\Throwable $e) {
            // The others still have to hear of it.
            debugging('Message to user ' . $user->id . ': ' . $e->getMessage(), DEBUG_NORMAL);
            return 0;
        }
    }
}
