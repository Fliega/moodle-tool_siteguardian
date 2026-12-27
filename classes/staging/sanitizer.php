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

namespace tool_siteguardian\staging;

use tool_siteguardian\drift\redactor;

/**
 * Takes the people, the secrets and the ways out of a copy of a site.
 *
 * The ways out are closed first: if the script stops half way, the copy can no longer write to anybody. It can be started again.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sanitizer {
    /** @var string Address for everything that has to be one. The domain can never exist (RFC 2606) */
    private const DOMAIN = '@example.invalid';

    /** @var int Rows that are changed at once */
    private const BATCH = 10000;

    /** @var string[] Tables that are emptied: sessions, keys, devices, messages, the search index, queues and logs with names */
    private const EMPTY = [
        'auth_lti_linked_login', 'auth_oauth2_linked_login', 'badge_backpack', 'badge_backpack_oauth2', 'badge_external',
        'config_log', 'enrol_lti_app_registration', 'enrol_lti_lti2_share_key', 'events_queue', 'events_queue_handlers',
        'external_tokens', 'log', 'log_queries', 'lti_access_tokens', 'message', 'message_airnotifier_devices',
        'message_popup_notifications', 'message_read', 'messageinbound_datakeys', 'messageinbound_messagelist', 'mnet_log',
        'mnet_session', 'mnet_sso_access_control', 'notifications', 'oauth2_access_token', 'oauth2_refresh_token',
        'oauth2_server_client_access_tokens', 'oauth2_server_client_auth_codes', 'oauth2_server_client_refresh_tokens',
        'oauth2_server_client_secrets', 'oauth2_system_account', 'portfolio_instance_user', 'portfolio_mahara_queue',
        'portfolio_tempdata', 'registration_hubs', 'reportbuilder_user_filter', 'repository_onedrive_access',
        'rest_api_tokens', 'search_simpledb_index', 'sessions', 'sms_messages', 'task_adhoc', 'task_log', 'tool_mfa',
        'tool_mfa_secrets', 'user_devices', 'user_password_history', 'user_password_resets', 'user_private_key',
    ];

    /** @var string[] Columns of a user that are emptied */
    private const PERSONAL = [
        'idnumber', 'phone1', 'phone2', 'institution', 'department', 'address', 'city', 'country', 'description', 'secret',
        'imagealt', 'lastnamephonetic', 'firstnamephonetic', 'middlename', 'alternatename', 'moodlenetprofile',
    ];

    /** @var string[] Tables with settings as name and value */
    private const SETTINGS = [
        'config', 'config_plugins', 'repository_instance_config', 'portfolio_instance_config', 'lti_types_config',
        'adminpresets_it', 'adminpresets_it_a',
    ];

    /** @var string[][] Columns with keys and passwords, by table. An empty address stops grades from being sent to another system */
    private const KEYS = [
        'bigbluebuttonbn' => ['moderatorpass', 'viewerpass', 'guestpassword'],
        'course_request' => ['password'],
        'enrol' => ['password'],
        'enrol_lti_lti2_consumer' => ['secret'],
        'enrol_lti_tools' => ['secret'],
        'enrol_lti_users' => ['serviceurl', 'consumerkey', 'consumersecret'],
        'groups' => ['enrolmentkey'],
        'lesson' => ['password'],
        'lesson_overrides' => ['password'],
        'lti' => ['password', 'resourcekey'],
        'lti_tool_proxies' => ['secret'],
        'oauth2_issuer' => ['clientsecret'],
        'quiz' => ['password'],
        'quiz_overrides' => ['password'],
        'quizaccess_seb_quizsettings' => ['quitpassword'],
        'repository_instances' => ['username', 'password'],
    ];

    /** @var string[][] Columns with names, addresses, reasons and notes about people, by table */
    private const CONTACTS = [
        'adminpresets' => ['author'],
        'assign_overrides' => ['reason'],
        'badge' => ['issuercontact', 'imageauthorname', 'imageauthoremail'],
        'badge_endorsement' => ['issuername', 'issueremail', 'claimcomment'],
        'course_request' => ['reason'],
        'enrol_paypal' => ['business', 'receiver_email', 'memo'],
        'files' => ['author'],
        'lesson_overrides' => ['reason'],
        'oauth2_issuer' => ['systememail'],
        'quiz_overrides' => ['reason'],
        'reportbuilder_report' => ['conditiondata'],
        'tool_dataprivacy_request' => ['comments', 'dpocomment'],
        'tool_policy_acceptances' => ['note'],
    ];

    /** @var string[] Tables with a switch and an own field for keys */
    private const SERVICES = ['ai_providers', 'payment_gateways', 'sms_gateways'];

    /** @var string[] Columns with the IP address of a person */
    private const ADDRESSES = ['ip', 'lastip', 'firstip', 'createdfromip', 'lastaccessip'];

    /** @var string Names of columns that sound like personal data or a secret */
    private const SUSPICIOUS = '/mail|phone|firstname|lastname|fullname|username|address|birth|secret|token|password/';

    /** @var string[] Settings that sound like a secret but are needed */
    private const NEEDED = ['siteidentifier', 'siteadmins', 'hashsecret'];

    /** @var string[] Settings with a name of a person or of an account */
    private const NAMES = ['supportname', 'smtpuser', 'messageinbound_hostuser', 'proxyuser'];

    /** @var string One or more e-mail addresses and nothing else */
    private const MAIL = '/^\s*[^\s@,;]+@[^\s@,;]+\.[a-z]{2,}([\s,;]+[^\s@,;]+@[^\s@,;]+\.[a-z]{2,})*[\s,;]*$/i';

    /** @var string[][] Settings that stop messages and other connections, by plugin */
    private const SWITCHES = [
        'core' => ['noemailever' => 1, 'smtphosts' => '', 'smtpuser' => '', 'smtppass' => '', 'messageinbound_enabled' => 0],
        // Files in the cloud can still be read with keys that only read, but never written or deleted.
        'tool_objectfs' => ['enabletasks' => 0, 'deletelocal' => 0, 'deleteexternal' => 0],
        'tool_siteguardian' => ['metricsenabled' => 0, 'saas_enabled' => 0, 'alertstate' => '', 'lastdelivery' => ''],
    ];

    /** @var int[] People who stay as they are */
    private array $keep = [];

    /** @var bool Whether only the numbers are wanted */
    private bool $dryrun = true;

    /**
     * Constructor.
     *
     * @param string[] $allowlist Usernames of people who stay as they are
     */
    public function __construct(array $allowlist) {
        global $CFG, $DB;
        foreach ($allowlist as $username) {
            $id = $DB->get_field('user', 'id', ['username' => $username, 'mnethostid' => $CFG->mnet_localhost_id, 'deleted' => 0]);
            if (!$id) {
                // A typing mistake would lock out the person who runs this.
                throw new \moodle_exception('error_allowlist', 'tool_siteguardian', '', $username);
            }
            $this->keep[] = (int) $id;
        }
        $this->keep[] = (int) $CFG->siteguest;
    }

    /**
     * Does all steps, or counts what they would change.
     *
     * @param bool $dryrun
     * @param string[] $sources Old addresses that are replaced in texts
     * @return \Generator|int[] Number of rows by step
     */
    public function run(bool $dryrun, array $sources): \Generator {
        global $CFG;
        $this->dryrun = $dryrun;
        yield 'settings: ways out closed' => $this->switches();
        yield 'settings: secrets and contacts emptied' => $this->secrets();
        foreach (self::KEYS as $table => $columns) {
            yield "$table: keys and passwords" => $this->update($table, array_fill_keys($columns, ''), '1 = 1', []);
        }
        foreach (self::CONTACTS as $table => $columns) {
            yield "$table: names and addresses" => $this->update($table, array_fill_keys($columns, ''), '1 = 1', []);
        }
        // Addresses of private calendars contain a key.
        $calendars = ['url' => '', 'pollinterval' => 0];
        yield 'event_subscriptions: addresses' => $this->update('event_subscriptions', $calendars, "url <> ''", []);
        foreach (self::SERVICES as $table) {
            yield "$table: switched off" => $this->update($table, ['enabled' => 0, 'config' => '{}'], '1 = 1', []);
        }
        yield 'message_processors: switched off' => $this->update('message_processors', ['enabled' => 0], "name <> 'popup'", []);
        foreach (self::EMPTY as $table) {
            yield "$table: emptied" => $this->delete($table, '1 = 1', []);
        }
        yield 'user: names and addresses' => $this->people();
        yield 'user_info_data: values' => $this->profile_fields();
        yield 'user_preferences: addresses and numbers' => $this->preferences();
        $texts = array_fill_keys(['subject', 'fullmessage', 'fullmessagehtml', 'smallmessage'], 'Text removed');
        $texts['customdata'] = null;
        yield 'messages: texts' => $this->update('messages', $texts, '1 = 1', []);
        // Notes that teachers write about learners.
        $texts = array_fill_keys(['subject', 'summary', 'content'], 'Text removed');
        yield 'post: notes about people' => $this->update('post', $texts, "module = 'notes'", []);
        yield 'logstore_standard_log: details' => $this->update('logstore_standard_log', ['other' => 'null'], '1 = 1', []);
        foreach ($this->address_columns() as [$table, $column]) {
            yield "$table: IP addresses" => $this->update($table, [$column => '0.0.0.0'], "$column IS NOT NULL", []);
        }
        foreach ($sources as $source) {
            if (str_contains($CFG->wwwroot, $source)) {
                // Each run would add the rest of the new address once more.
                continue;
            }
            yield "columns searched for $source" => $this->replace_address($source);
        }
        if (!$dryrun) {
            set_config('sanitizedtime', time(), 'tool_siteguardian');
            purge_all_caches();
        }
    }

    /**
     * Closes the ways out: e-mail, uploads into the cloud, and the connections of this plugin.
     *
     * @return int
     */
    private function switches(): int {
        $count = 0;
        foreach (self::SWITCHES as $plugin => $settings) {
            if ($plugin !== 'core' && !\core_plugin_manager::instance()->get_plugin_info($plugin)) {
                continue;
            }
            foreach ($settings as $name => $value) {
                $count++;
                if (!$this->dryrun) {
                    set_config($name, $value, $plugin === 'core' ? null : $plugin);
                }
            }
        }
        return $count;
    }

    /**
     * Empties passwords, tokens, keys, e-mail addresses and the name of the contact in the settings of Moodle, of plugins, and of
     * tools and repositories. Moodle needs a sender, so this one gets the default of the copy.
     *
     * @return int
     */
    private function secrets(): int {
        global $CFG, $DB;
        $count = 0;
        $sender = 'noreply@' . get_host_from_url($CFG->wwwroot);
        $sender = validate_email($sender) ? $sender : 'noreply' . self::DOMAIN;
        foreach (self::SETTINGS as $table) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            $recordset = $DB->get_recordset($table);
            foreach ($recordset as $record) {
                $value = (string) $record->value;
                $isvolatile = redactor::is_volatile($record->plugin ?? '', $record->name, $value);
                $isneeded = in_array($record->name, self::NEEDED, true) || $isvolatile;
                $iscontact = in_array($record->name, self::NAMES, true) || preg_match(self::MAIL, $value);
                $new = $record->name === 'noreplyaddress' ? $sender : '';
                $isprivate = $iscontact || redactor::is_secret($record->name, $value);
                if (!in_array($value, ['', $new], true) && !$isneeded && $isprivate) {
                    $count++;
                    if (!$this->dryrun) {
                        $DB->set_field($table, 'value', $new, ['id' => $record->id]);
                    }
                }
            }
            $recordset->close();
        }
        return $count;
    }

    /**
     * Gives everybody a name that follows from the id, so that the same person has the same name in every copy.
     *
     * @return int
     */
    private function people(): int {
        global $DB;
        $columns = $DB->get_columns('user');
        $values = array_fill_keys(array_intersect(self::PERSONAL, array_keys($columns)), '');
        $values += ['firstname' => 'Person', 'password' => AUTH_PASSWORD_NOT_CACHED, 'picture' => 0, 'emailstop' => 1];
        $values['lastip'] = '0.0.0.0';
        [$where, $params] = $this->others('id');
        if (!$this->dryrun) {
            // Somebody may already have one of the new names, and names have to be unique.
            $like = $DB->sql_like('username', '?');
            $clash = $DB->get_fieldset_select('user', 'id', "$like AND $where", ['person-%', ...$params]);
            foreach ($clash as $id) {
                $DB->set_field('user', 'username', 'free-' . strtolower(random_string(20)), ['id' => $id]);
            }
        }
        return $this->update('user', $values, $where, $params, [
            'username' => $DB->sql_concat("'person-'", 'id'),
            'lastname' => $DB->sql_concat("''", 'id'),
            'email' => $DB->sql_concat("'person-'", 'id', "'" . self::DOMAIN . "'"),
        ]);
    }

    /**
     * Empties the own profile fields. Text fields get a text that follows from the id.
     *
     * @return int
     */
    private function profile_fields(): int {
        global $DB;
        [$where, $params] = $this->others('userid');
        $count = $this->update('user_info_data', ['data' => ''], $where, $params);
        $ids = $DB->get_fieldset_select('user_info_field', 'id', "datatype IN ('text', 'textarea')");
        if ($ids) {
            [$in, $more] = $DB->get_in_or_equal($ids);
            $text = ['data' => $DB->sql_concat("'Value '", 'userid')];
            $this->update('user_info_data', [], "$where AND fieldid $in", [...$params, ...$more], $text);
        }
        return $count;
    }

    /**
     * Deletes preferences that hold an address, a number or a key.
     *
     * @return int
     */
    private function preferences(): int {
        global $DB;
        [$where, $params] = $this->others('userid');
        $names = ['%mail%', '%phone%', '%mobile%', '%token%', '%secret%', '%sms%', 'message\_processor\_%'];
        $likes = array_fill(0, count($names), $DB->sql_like('name', '?', false));
        return $this->delete('user_preferences', "$where AND (" . implode(' OR ', $likes) . ')', [...$params, ...$names]);
    }

    /**
     * Condition for everybody who does not stay as they are.
     *
     * @param string $column
     * @return array
     */
    private function others(string $column): array {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal($this->keep, SQL_PARAMS_QM, '', false);
        return ["$column $in", $params];
    }

    /**
     * Columns with IP addresses, also those of additional plugins.
     *
     * @return array[]
     */
    private function address_columns(): array {
        global $DB;
        $found = [];
        foreach ($DB->get_tables() as $table) {
            if ($table === 'user' || in_array($table, self::EMPTY, true)) {
                continue;
            }
            foreach ($DB->get_columns($table) as $column) {
                if (in_array($column->name, self::ADDRESSES, true) && in_array($column->meta_type, ['C', 'X'], true)) {
                    $found[] = [$table, $column->name];
                }
            }
        }
        return $found;
    }

    /**
     * Columns of additional plugins that sound like personal data. This script does not know them, so a person has to look.
     *
     * @return string[]
     */
    public static function unknown_columns(): array {
        global $DB;
        $known = [];
        $manager = \core_plugin_manager::instance();
        $found = [];
        foreach ($manager->get_plugins() as $plugins) {
            foreach ($plugins as $plugin) {
                $isknown = $plugin->is_standard() || $plugin->component === 'tool_siteguardian';
                $path = $isknown || !$plugin->rootdir ? '' : $plugin->rootdir . '/db/install.xml';
                $file = $path && is_readable($path) ? new \xmldb_file($path) : null;
                if ($file && $file->loadXMLStructure()) {
                    foreach ($file->getStructure()->getTables() as $table) {
                        $known[] = $table->getName();
                    }
                }
            }
        }
        foreach (array_intersect($known, $DB->get_tables()) as $table) {
            foreach ($DB->get_columns($table) as $column) {
                if (
                    preg_match(self::SUSPICIOUS, $column->name) && in_array($column->meta_type, ['C', 'X'], true)
                ) {
                    $found[] = "$table.{$column->name}";
                }
            }
        }
        sort($found);
        return $found;
    }

    /**
     * Folders of the data folder that hold files with names of people and that a copy does not need.
     *
     * @return string[]
     */
    public static function personal_folders(): array {
        global $CFG;
        $found = [];
        foreach (['sessions', 'temp', 'trashdir'] as $folder) {
            $path = "$CFG->dataroot/$folder";
            $files = is_readable($path) ? new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            ) : [];
            foreach ($files as $file) {
                if ($file->isFile() && $file->getSize()) {
                    $found[] = $folder;
                    break;
                }
            }
        }
        return $found;
    }

    /**
     * Secrets in config.php, which this script cannot change.
     *
     * @return string[] Names only
     */
    public static function forced_secrets(): array {
        global $CFG;
        $found = [];
        foreach ($CFG->config_php_settings ?? [] as $name => $value) {
            $isknown = in_array($name, ['dbpass', 'passwordsaltmain'], true);
            if (is_scalar($value) && (string) $value !== '' && !$isknown && redactor::is_secret($name, (string) $value)) {
                $found[] = $name;
            }
        }
        foreach ($CFG->forced_plugin_settings ?? [] as $plugin => $settings) {
            foreach ((array) $settings as $name => $value) {
                if (is_scalar($value) && (string) $value !== '' && redactor::is_secret($name, (string) $value)) {
                    $found[] = "$plugin/$name";
                }
            }
        }
        return $found;
    }

    /**
     * Empties a table, if it is there.
     *
     * @param string $table
     * @param string $where
     * @param array $params
     * @return int
     */
    private function delete(string $table, string $where, array $params): int {
        global $DB;
        if (!$DB->get_manager()->table_exists($table)) {
            return 0;
        }
        $count = $DB->count_records_select($table, $where, $params);
        if ($count && !$this->dryrun) {
            $DB->delete_records_select($table, $where, $params);
        }
        return $count;
    }

    /**
     * Changes columns of a table in parts, if table and columns are there.
     *
     * @param string $table
     * @param array $values New values by column
     * @param string $where
     * @param array $params
     * @param string[] $expressions SQL by column, only from this class
     * @return int
     */
    private function update(string $table, array $values, string $where, array $params, array $expressions = []): int {
        global $DB;
        if (!$DB->get_manager()->table_exists($table)) {
            return 0;
        }
        $values = array_intersect_key($values, $DB->get_columns($table));
        $count = $DB->count_records_select($table, $where, $params);
        if (!$count || $this->dryrun || !$values && !$expressions) {
            return $count;
        }
        $set = array_map(fn($column) => "$column = ?", array_keys($values));
        foreach ($expressions as $column => $sql) {
            $set[] = "$column = $sql";
        }
        $sql = "UPDATE {{$table}} SET " . implode(', ', $set) . " WHERE id >= ? AND id < ? AND $where";
        $range = $DB->get_record_sql("SELECT MIN(id) AS lowest, MAX(id) AS highest FROM {{$table}}");
        for ($id = (int) $range->lowest; $id <= $range->highest; $id += self::BATCH) {
            $DB->execute($sql, [...array_values($values), $id, $id + self::BATCH, ...$params]);
        }
        return $count;
    }

    /**
     * Replaces the old address of the site in all texts, as the tool "Search and replace" of Moodle does.
     *
     * @param string $source
     * @return int Number of columns that were looked at
     */
    private function replace_address(string $source): int {
        global $CFG, $DB;
        require_once($CFG->libdir . '/adminlib.php');
        $count = 0;
        // The settings of this plugin and the journal keep the old address.
        $skipped = 'tool_siteguardian_auditlog, tool_siteguardian_snapshots';
        foreach ($DB->get_tables() as $table) {
            if (!db_should_replace($table, '', $skipped)) {
                continue;
            }
            foreach ($DB->get_columns($table) as $column) {
                if (db_should_replace($table, $column->name)) {
                    $count++;
                    if (!$this->dryrun) {
                        $DB->replace_all_text($table, $column, $source, $CFG->wwwroot);
                    }
                }
            }
        }
        foreach ($this->dryrun ? [] : get_plugin_list_with_function('block', 'global_db_replace') as $function) {
            ob_start();
            $function($source, $CFG->wwwroot);
            ob_end_clean();
        }
        return $count;
    }
}
