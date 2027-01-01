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
 * Moves old rows of the two largest logs from the database into compressed files.
 *
 * A row is deleted only after the file with it was closed, read again from the disk and compared: the checksum and the number of
 * rows. Exactly the rows in the file are deleted, by their ids.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class log_archiver {
    /** @var string[] Column with the time, by table. No other table can be named */
    public const TABLES = ['logstore_standard_log' => 'timecreated', 'grade_grades_history' => 'timemodified'];

    /** @var int Rows in one file */
    public const ROWS = 100000;

    /** @var int Shortest time that rows stay in the database, in months of 30 days */
    public const MINMONTHS = 3;

    /**
     * Constructor.
     *
     * @param string $table
     * @param int $cutoff
     * @param int $batch
     * @param int $rows
     */
    public function __construct(
        /** @var string Name of the table */
        private readonly string $table,
        /** @var int Rows up to this time are moved */
        private readonly int $cutoff,
        /** @var int Rows that are deleted at once */
        private readonly int $batch,
        /** @var int Rows in one file */
        private readonly int $rows
    ) {
        if (!isset(self::TABLES[$table]) || $cutoff > time() - self::MINMONTHS * 30 * DAYSECS || $batch < 1 || $rows < 1) {
            throw new \invalid_parameter_exception('Wrong table or time');
        }
    }

    /**
     * Folder of the files. It is below the data folder, where no browser gets, and only config.php can name another place.
     *
     * @return string
     */
    public static function folder(): string {
        global $CFG;
        $folder = rtrim((string) ($CFG->tool_siteguardian_archivedir ?? $CFG->dataroot . '/siteguardian_archive'), '/');
        if (!is_dir($folder) && !@mkdir($folder, 0700, true)) {
            throw new \moodle_exception('error_archivefolder', 'tool_siteguardian', '', $folder);
        }
        $real = realpath($folder);
        $web = realpath($CFG->dirroot);
        if (!$real || !is_writable($real) || $real === $web || str_starts_with($real, $web . '/')) {
            throw new \moodle_exception('error_archivefolder', 'tool_siteguardian', '', $folder);
        }
        return $real;
    }

    /**
     * Rows that would be moved.
     *
     * @return int
     */
    public function count(): int {
        global $DB;
        return $DB->count_records_select($this->table, self::TABLES[$this->table] . ' < ?', [$this->cutoff]);
    }

    /**
     * Moves the rows, one file after another.
     *
     * @param int $maxfiles So many files at most, 0 for all
     * @param callable|null $progress Gets a message for each file
     * @return array "files", "rows" and "bytes"
     */
    public function run(int $maxfiles = 0, ?callable $progress = null): array {
        $lock = \core\lock\lock_config::get_lock_factory('tool_siteguardian')->get_lock('archive_' . $this->table, 0);
        if (!$lock) {
            throw new \moodle_exception('error_busy', 'tool_siteguardian');
        }
        $result = ['files' => 0, 'rows' => 0, 'bytes' => 0];
        try {
            $this->finish_earlier($progress);
            while (!$maxfiles || $result['files'] < $maxfiles) {
                $name = $this->write();
                if ($name === null) {
                    break;
                }
                $manifest = $this->prune($name);
                $result['files']++;
                $result['rows'] += $manifest['rows'];
                $result['bytes'] += $manifest['bytes'];
                if ($progress) {
                    $progress("$name.jsonl.gz: {$manifest['rows']} rows, " . display_size($manifest['bytes']));
                }
            }
        } finally {
            $lock->release();
            if ($result['files']) {
                // Also after a problem, because these rows have left the table.
                audit_log::add('log_archive', $this->table, $result['rows'], 0, false, 0);
            }
        }
        return $result;
    }

    /**
     * Finishes files of a run that was interrupted between writing and deleting. Half files are removed.
     *
     * @param callable|null $progress
     */
    private function finish_earlier(?callable $progress): void {
        $folder = self::folder();
        foreach (glob("$folder/{$this->table}-*.part") ?: [] as $file) {
            // The rows of a file that never got its final name are all still in the database.
            $path = preg_replace('/(\.json)?\.part$/', '', $file);
            if (!file_exists("$path.jsonl.gz") && file_exists("$path.json")) {
                unlink("$path.json");
            }
            unlink($file);
        }
        foreach (glob("$folder/{$this->table}-*.json") ?: [] as $file) {
            $manifest = json_decode((string) file_get_contents($file), true);
            if (is_array($manifest) && empty($manifest['deleted'])) {
                $this->prune(basename($file, '.json'));
                if ($progress) {
                    $progress(basename($file, '.json') . ' of an earlier run is finished.');
                }
            }
        }
    }

    /**
     * Writes one file.
     *
     * @return string|null Name without ending, or null if there is nothing left
     */
    private function write(): ?string {
        global $DB;
        $time = self::TABLES[$this->table];
        $name = $this->table . '-' . gmdate('Ymd-His') . '-' . strtolower(random_string(6));
        $path = self::folder() . '/' . $name;
        $recordset = $DB->get_recordset_select($this->table, "$time < ?", [$this->cutoff], 'id', '*', 0, $this->rows);
        if (!$recordset->valid()) {
            $recordset->close();
            return null;
        }
        $mask = umask(0077);
        $handle = gzopen("$path.part", 'wb6');
        umask($mask);
        $rows = 0;
        $written = $handle !== false;
        foreach ($recordset as $record) {
            $line = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            $written = $written && gzwrite($handle, $line) === strlen($line);
            if (!$written) {
                break;
            }
            $rows++;
        }
        $recordset->close();
        if (!$written || !gzclose($handle)) {
            throw new \moodle_exception('error_archivewrite', 'tool_siteguardian', '', $name);
        }
        self::sync("$path.part", $name);
        $this->save_manifest($name, [
            'table' => $this->table, 'cutoff' => $this->cutoff, 'rows' => $rows, 'bytes' => (int) filesize("$path.part"),
            'sha256' => hash_file('sha256', "$path.part"), 'created' => time(), 'deleted' => 0,
        ]);
        if (!rename("$path.part", "$path.jsonl.gz")) {
            throw new \moodle_exception('error_archivewrite', 'tool_siteguardian', '', $name);
        }
        return $name;
    }

    /**
     * Checks a file and deletes its rows from the database.
     *
     * @param string $name
     * @return array The manifest
     */
    private function prune(string $name): array {
        global $DB;
        $manifest = self::verify($name);
        if ($manifest['table'] !== $this->table) {
            throw new \moodle_exception('error_archivecheck', 'tool_siteguardian', '', $name);
        }
        $time = self::TABLES[$this->table];
        // Young rows cannot be in the file. If somebody has changed it, they still stay.
        $limit = min((int) $manifest['cutoff'], time() - self::MINMONTHS * 30 * DAYSECS);
        foreach (self::ids($name, $this->batch) as $ids) {
            [$in, $params] = $DB->get_in_or_equal($ids);
            $DB->delete_records_select($this->table, "id $in AND $time < ?", [...$params, $limit]);
        }
        $manifest['deleted'] = time();
        $this->save_manifest($name, $manifest);
        return $manifest;
    }

    /**
     * Reads a file from the disk and compares it with its manifest.
     *
     * @param string $name Name without ending
     * @return array The manifest
     */
    public static function verify(string $name): array {
        $path = self::folder() . '/' . clean_param($name, PARAM_FILE);
        $manifest = json_decode((string) @file_get_contents("$path.json"), true);
        $isfine = is_array($manifest) && is_file("$path.jsonl.gz")
            && hash_equals((string) $manifest['sha256'], (string) hash_file('sha256', "$path.jsonl.gz"));
        if ($isfine) {
            $rows = 0;
            foreach (self::ids($name, 1000) as $ids) {
                $rows += count($ids);
            }
            $isfine = $rows === $manifest['rows'];
        }
        if (!$isfine) {
            throw new \moodle_exception('error_archivecheck', 'tool_siteguardian', '', $name);
        }
        return $manifest;
    }

    /**
     * Ids in a file.
     *
     * @param string $name
     * @param int $size
     * @return \Generator|int[][]
     */
    private static function ids(string $name, int $size): \Generator {
        $handle = gzopen(self::folder() . '/' . $name . '.jsonl.gz', 'rb');
        if (!$handle) {
            throw new \moodle_exception('error_archivecheck', 'tool_siteguardian', '', $name);
        }
        try {
            $ids = [];
            while (($line = gzgets($handle)) !== false) {
                $record = json_decode($line, true);
                if (!isset($record['id']) || !is_numeric($record['id'])) {
                    throw new \moodle_exception('error_archivecheck', 'tool_siteguardian', '', $name);
                }
                $ids[] = (int) $record['id'];
                if (count($ids) === $size) {
                    yield $ids;
                    $ids = [];
                }
            }
            if ($ids) {
                yield $ids;
            }
        } finally {
            gzclose($handle);
        }
    }

    /**
     * Writes the description of a file. It is replaced as a whole, so that a crash never leaves half of it.
     *
     * @param string $name
     * @param array $manifest
     */
    private function save_manifest(string $name, array $manifest): void {
        $path = self::folder() . '/' . $name . '.json';
        $mask = umask(0077);
        $written = file_put_contents("$path.part", json_encode($manifest, JSON_PRETTY_PRINT));
        umask($mask);
        if ($written) {
            self::sync("$path.part", $name);
        }
        if (!$written || !rename("$path.part", $path)) {
            throw new \moodle_exception('error_archivewrite', 'tool_siteguardian', '', $name);
        }
    }

    /**
     * Waits until a file is on the disk and not only in the memory of the server, where a power failure would destroy it.
     *
     * @param string $path
     * @param string $name Name for the message
     */
    private static function sync(string $path, string $name): void {
        $handle = fopen($path, 'r+b');
        $isfine = $handle && fsync($handle);
        if ($handle) {
            fclose($handle);
        }
        if (!$isfine) {
            throw new \moodle_exception('error_archivewrite', 'tool_siteguardian', '', $name);
        }
    }

    /**
     * All finished files.
     *
     * @return array[] Manifests by name, the newest first
     */
    public static function files(): array {
        $files = [];
        foreach (glob(self::folder() . '/*.json') ?: [] as $file) {
            $manifest = json_decode((string) file_get_contents($file), true);
            if (is_array($manifest) && isset($manifest['table'], $manifest['created'], $manifest['rows'], $manifest['bytes'])) {
                $files[basename($file, '.json')] = $manifest;
            }
        }
        uasort($files, fn($a, $b) => $b['created'] <=> $a['created']);
        return $files;
    }

    /**
     * Deletes files that are older than allowed. The logs hold personal data, which must not be kept for ever.
     *
     * @param int $months
     * @return int Number of files
     */
    public static function expire(int $months): int {
        $count = 0;
        foreach (self::files() as $name => $manifest) {
            if ($months > 0 && !empty($manifest['deleted']) && $manifest['created'] < time() - $months * 30 * DAYSECS) {
                @unlink(self::folder() . "/$name.jsonl.gz");
                unlink(self::folder() . "/$name.json");
                $count++;
            }
        }
        if ($count) {
            audit_log::add('log_archive_expire', "Files older than $months months", $count, 0, false, 0);
        }
        return $count;
    }
}
