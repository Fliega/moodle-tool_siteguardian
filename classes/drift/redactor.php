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

namespace tool_siteguardian\drift;

/**
 * Decides which settings are secret, and which are only the memory of Moodle and change by themselves.
 *
 * A secret is replaced with a keyed fingerprint. It changes with the secret, but nobody can find the secret by trying, because the
 * key never leaves this site. In case of doubt a setting counts as secret.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class redactor {
    /** @var string Names of settings that contain a secret */
    private const SECRET = '/pass|pwd|pw$|secret|token|key|salt|credential|private|signature|cert|siteidentifier|hash'
        . '|oauth|bearer|(auth|access)_?code|license|webhook|dsn|siteadmins/i';

    /** @var string Names that sound like a secret but are only limits and switches */
    private const HARMLESS = '/^(password(policy\w*|reuselimit|change\w*)|minpassword\w+|maxconsecutiveidentchars|tokenduration'
        . '|pwresettime|protectusernames|keeptagnamecase|keepdeleted\w*|allowguestmymoodle|certificate_?enabled|keyboard\w*'
        . '|authpreventaccountcreation|sessioncookiepath|maxkeylength|forcelogin\w*'
        . '|proxybypass|licenses|sitedefaultlicense|passtype|qrkeyttl'
        . '|message_provider_\w+_(enabled|locked))$/i';

    /** @var string Values that are a secret whatever the name says: encrypted, a private key, or an address with a password */
    private const SECRETVALUE = '~^(sodium|openssl-[a-z0-9-]+):|-----BEGIN|://[^/\s:@]*:[^/\s@]+@~i';

    /** @var string Names of settings that Moodle changes by itself */
    private const VOLATILE = '/^(version|release|branch|allversionshash|allcomponenthash|themerev|jsrev|templaterev'
        . '|langrev|backup_release|backup_version|filterrev|localcachedirpurged|scheduledtaskreset'
        . '|adminsetuppending|digestmailtimelast'
        . '|cron_lasthost'
        . '|registered|registration\w*|upgraderunning|outagelessupgrade|cachesrev|behat\w*|statslast\w*|updateminmaturity)$'
        . '|(^|_)last(_?cron|_?run|_?time|_?check|_?sync|_?update|_?updated|_?fetch|_?fetched|_?clean|_?cleanup|_?scan|_?processed'
        . '|_?id|_?modified|interval|start|finish)?(_\w+)?$|timelast|notifylast|cursor|lastcron|heartbeat/i';

    /** @var string[] What this plugin remembers for itself */
    private const OWN = ['missingcursor', 'alertedroles', 'alertstate', 'lastdelivery', 'lasttest', 'instanceuuid', 'scanwaiting'];

    /** @var string Key of the fingerprints */
    private readonly string $key;

    /**
     * Constructor.
     */
    public function __construct() {
        $secret = get_config('tool_siteguardian', 'hashsecret');
        if (!$secret) {
            $secret = random_string(64);
            set_config('hashsecret', $secret, 'tool_siteguardian');
        }
        $this->key = hash_hmac('sha256', 'configuration', $secret);
    }

    /**
     * Whether Moodle changes a setting by itself.
     *
     * @param string $plugin Empty for a setting of Moodle
     * @param string $name
     * @param string $value
     * @return bool
     */
    public static function is_volatile(string $plugin, string $name, string $value): bool {
        // A point in time of the last years is something that Moodle has noted, not something that a person has set.
        return preg_match(self::VOLATILE, $name) || preg_match('/^1[4-9]\d{8}$/', $value)
            || $plugin === 'tool_siteguardian' && in_array($name, self::OWN, true);
    }

    /**
     * Whether a setting must not be shown.
     *
     * @param string $name
     * @param string $value
     * @return bool
     */
    public static function is_secret(string $name, string $value): bool {
        // A switch is no secret, even if its name sounds like one.
        return preg_match(self::SECRETVALUE, $value) || !in_array($value, ['0', '1'], true) && (
            preg_match(self::SECRET, $name) && !preg_match(self::HARMLESS, $name) || in_array($name, self::declared(), true)
        );
    }

    /**
     * Names of settings for which additional plugins show a password field.
     *
     * @return string[]
     */
    private static function declared(): array {
        static $names = null;
        if ($names === null) {
            $names = [];
            foreach (\core_plugin_manager::instance()->get_plugins() as $plugins) {
                foreach ($plugins as $plugin) {
                    $file = $plugin->rootdir . '/settings.php';
                    if ($plugin->rootdir && !$plugin->is_standard() && is_readable($file)) {
                        array_push($names, ...self::password_fields((string) file_get_contents($file)));
                    }
                }
            }
        }
        return $names;
    }

    /**
     * Names of the password fields in a file with settings.
     *
     * @param string $code
     * @return string[]
     */
    public static function password_fields(string $code): array {
        $pattern = '~admin_setting_(?:configpasswordunmask|encryptedpassword)\w*\s*\(\s*[\'"](?:\w+/)?(\w+)[\'"]~';
        return preg_match_all($pattern, $code, $found) ? array_values(array_unique($found[1])) : [];
    }

    /**
     * The value for a file: as it is, or a fingerprint.
     *
     * @param string $name
     * @param string $value
     * @return string
     */
    public function value(string $name, string $value): string {
        return $value !== '' && self::is_secret($name, $value) ? $this->fingerprint($value) : $value;
    }

    /**
     * Fingerprint of a secret.
     *
     * @param string $value
     * @return string
     */
    public function fingerprint(string $value): string {
        return 'sha256:' . substr(hash_hmac('sha256', $value, $this->key), 0, 16);
    }

    /**
     * Tells which key was used, without revealing it. Fingerprints of two sites cannot be compared.
     *
     * @return string
     */
    public function key_id(): string {
        return substr(hash('sha256', $this->key), 0, 12);
    }

    /**
     * Whether a value is a fingerprint.
     *
     * @param mixed $value
     * @return bool
     */
    public static function is_fingerprint($value): bool {
        return is_string($value) && preg_match('/^sha256:[0-9a-f]{16}$/', $value);
    }
}
