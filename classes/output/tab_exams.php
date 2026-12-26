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

namespace tool_siteguardian\output;

use renderer_base;
use tool_siteguardian\audit\exam_forecast;
use tool_siteguardian\config;

/**
 * Tab about quizzes that many learners will take at the same time.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_exams extends tab {
    #[\Override]
    public function export_for_template(renderer_base $output): array {
        $forecast = exam_forecast::read();
        $limit = config::number('alertexam');
        $perhour = HOURSECS / exam_forecast::STEP;
        // Moodle counts in steps of 15 minutes. A bar shows the highest of an hour, so that it can be hit with a finger.
        $hours = array_map('max', array_chunk($forecast['buckets'], $perhour));
        $top = max(1, ...$hours);
        $scale = max($top, $limit <= 3 * $top ? $limit : 0);
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $bars = [];
        $rows = [];
        foreach ($hours as $i => $count) {
            $time = userdate($forecast['start'] + $i * HOURSECS, $format);
            $bars[] = [
                'height' => round(100 * $count / $scale, 1),
                'label' => $time . ': ' . $count,
                'high' => $count > $limit,
                'tick' => $i % 12 === 0 ? $time : '',
            ];
            if ($count) {
                $rows[] = ['time' => $time, 'count' => $count, 'high' => $count > $limit];
            }
        }
        $peak = $forecast['peak'];
        return [
            'haspeak' => $peak['count'] > 0,
            'peak' => $peak['count'],
            'peaktime' => userdate($peak['start'], $format),
            'peakcourses' => self::courses($peak['courses']),
            'limit' => $limit,
            'scale' => $scale,
            'limitline' => $limit <= $scale ? round(100 * $limit / $scale, 1) : '',
            'bars' => $bars,
            'rows' => $rows,
            'windows' => array_map(fn($window) => [
                'from' => userdate($window['from'], $format),
                'to' => userdate($window['to'], $format),
                'count' => $window['count'],
                'courses' => self::courses($window['courses']),
            ], $forecast['windows']),
            'haswindows' => (bool) $forecast['windows'],
        ];
    }

    /**
     * Names and addresses of courses.
     *
     * @param int[] $courses Expected learners by course
     * @return array[]
     */
    private static function courses(array $courses): array {
        global $DB;
        $rows = [];
        foreach ($courses as $id => $count) {
            $course = $DB->get_record('course', ['id' => $id], 'id, fullname');
            if ($course) {
                $options = ['context' => \core\context\course::instance($id), 'escape' => false];
                $rows[] = [
                    'name' => format_string($course->fullname, true, $options),
                    'count' => $count,
                    'url' => self::link('/mod/quiz/index.php', ['id' => $id]),
                ];
            }
        }
        return $rows;
    }
}
