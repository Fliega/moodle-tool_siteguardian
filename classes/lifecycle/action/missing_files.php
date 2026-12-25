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

namespace tool_siteguardian\lifecycle\action;

use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\audit\storage_scanner;
use tool_siteguardian\lifecycle\candidate;

/**
 * Removes entries of files whose content is gone.
 *
 * If many contents are missing at once, the disk is probably not connected. Then nothing is offered for removal.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class missing_files extends base {
    /** @var int Share of the checked contents, in percent, from which the storage itself is in doubt */
    private const DOUBT = 10;

    /** @var int Number of missing contents that is never in doubt */
    private const HARMLESS = 20;

    #[\Override]
    public function find(?array $ids = null): iterable {
        global $DB;
        $result = snapshot_store::metrics('storage')['missing'] ?? [];
        $hashes = $result['hashes'] ?? [];
        if (!$hashes) {
            return;
        }
        if (self::in_doubt($result)) {
            $this->skipped['storage'] = count($hashes);
            return;
        }
        $wanted = $ids === null ? null : array_flip($ids);
        foreach (array_chunk(storage_scanner::filter_missing($hashes), 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk);
            $recordset = $DB->get_recordset_select(
                'files',
                "contenthash $in AND filesize > 0 AND referencefileid IS NULL",
                $params,
                'id',
                'id, filename, component, filearea, filesize'
            );
            foreach ($recordset as $record) {
                if ($wanted === null || isset($wanted[$record->id])) {
                    yield new candidate(
                        (string) $record->id,
                        $record->filename,
                        $record->component . ' / ' . $record->filearea,
                        0,
                        (int) $record->id
                    );
                }
            }
            $recordset->close();
        }
    }

    /**
     * Whether so much is missing that the storage itself seems to be the problem.
     *
     * @param array $result Part "missing" of the storage scan
     * @return bool
     */
    public static function in_doubt(array $result): bool {
        $found = (int) ($result['found'] ?? 0);
        return $found > self::HARMLESS && $found * 100 > self::DOUBT * max(1, (int) ($result['checked'] ?? 0));
    }

    #[\Override]
    public function execute(candidate $candidate, int $userid): int {
        $file = get_file_storage()->get_file_by_id($candidate->targetid);
        if ($file && storage_scanner::filter_missing([$file->get_contenthash()])) {
            $file->delete();
        }
        return 0;
    }
}
