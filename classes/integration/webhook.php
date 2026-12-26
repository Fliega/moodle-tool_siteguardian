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

namespace tool_siteguardian\integration;

/**
 * Builds and sends the messages for Slack, Microsoft Teams and own programs.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class webhook {
    /** @var string[] Kinds of messages */
    public const FORMATS = ['slack', 'teams', 'json'];

    /** @var int Events in one message */
    private const EVENTS = 20;

    /**
     * Whether an address is set.
     *
     * @return bool
     */
    public static function is_ready(): bool {
        return secrets::get('webhookurl') !== '';
    }

    /**
     * Sends events.
     *
     * @param array[] $events With "rule", "state", "level", "title", "message", "todo" and "url"
     * @return array Result of sender::post()
     */
    public static function send(array $events): array {
        $format = self::format();
        $body = json_encode(self::body($format, $events), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $headers = [];
        $secret = secrets::get('webhooksecret');
        if ($secret !== '') {
            $headers[] = 'X-SiteGuardian-Signature: ' . self::sign($body, $secret, time());
        } else if ($format === 'json') {
            // Whoever receives this must be able to tell it from a forged message.
            return self::keep(['ok' => false, 'status' => 0, 'error' => 'send_nosecret']);
        }
        return self::keep(sender::post(secrets::get('webhookurl'), $body, $headers));
    }

    /**
     * Kind of message that is set.
     *
     * @return string
     */
    private static function format(): string {
        $format = get_config('tool_siteguardian', 'webhookformat');
        return in_array($format, self::FORMATS, true) ? $format : 'json';
    }

    /**
     * Signature with the time in it, so that an old message cannot be sent again later.
     *
     * @param string $body
     * @param string $secret
     * @param int $time
     * @return string
     */
    public static function sign(string $body, string $secret, int $time): string {
        return "t=$time,v1=" . hash_hmac('sha256', "$time.$body", $secret);
    }

    /**
     * Remembers the result for the page.
     *
     * @param array $result
     * @return array
     */
    private static function keep(array $result): array {
        set_config('lastdelivery', json_encode($result + ['time' => time()]), 'tool_siteguardian');
        return $result;
    }

    /**
     * Content of a message.
     *
     * @param string $format
     * @param array[] $events
     * @return array
     */
    public static function body(string $format, array $events): array {
        global $CFG;
        $more = max(0, count($events) - self::EVENTS);
        $events = array_slice($events, 0, self::EVENTS);
        $heading = get_string('webhook_heading', 'tool_siteguardian', preg_replace('~^https?://~', '', $CFG->wwwroot));
        $rest = $more ? get_string('webhook_more', 'tool_siteguardian', $more) : '';
        return match ($format) {
            'slack' => self::slack($heading, $events, $rest),
            'teams' => self::teams($heading, $events, $rest),
            default => [
                'source' => 'tool_siteguardian', 'site' => $CFG->wwwroot, 'time' => time(), 'events' => $events, 'more' => $more,
            ],
        };
    }

    /**
     * Message for Slack.
     *
     * @param string $heading
     * @param array[] $events
     * @param string $rest
     * @return array
     */
    private static function slack(string $heading, array $events, string $rest): array {
        // These three signs start links and mentions such as <!channel>.
        $clean = fn($text) => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
        $blocks = [['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => shorten_text($heading, 140, true)]]];
        foreach ($events as $event) {
            $text = $clean($event['label'] . ': ' . $event['message'] . "\n" . $event['todo']);
            $blocks[] = [
                'type' => 'section',
                'text' => ['type' => 'mrkdwn', 'text' => \core_text::substr($text, 0, 2500), 'verbatim' => true],
                'accessory' => [
                    'type' => 'button',
                    'text' => ['type' => 'plain_text', 'text' => get_string('open', 'tool_siteguardian')],
                    'url' => $event['url'],
                ],
            ];
        }
        if ($rest !== '') {
            $blocks[] = ['type' => 'context', 'elements' => [['type' => 'plain_text', 'text' => $rest]]];
        }
        return ['text' => $clean($heading), 'blocks' => $blocks];
    }

    /**
     * Message for Microsoft Teams.
     *
     * @param string $heading
     * @param array[] $events
     * @param string $rest
     * @return array
     */
    private static function teams(string $heading, array $events, string $rest): array {
        $clean = fn($text) => preg_replace('/([\\\\\x60*_\[\]()#~<>!|])/', '\\\\$1', $text);
        $colours = ['error' => 'Attention', 'warning' => 'Warning', 'notice' => 'Accent'];
        $body = [['type' => 'TextBlock', 'size' => 'Medium', 'weight' => 'Bolder', 'wrap' => true, 'text' => $clean($heading)]];
        foreach ($events as $event) {
            $body[] = [
                'type' => 'Container',
                'separator' => true,
                'items' => [
                    [
                        'type' => 'TextBlock', 'weight' => 'Bolder', 'wrap' => true, 'text' => $clean($event['label']),
                        'color' => $event['state'] === 'solved' ? 'Good' : $colours[$event['level']],
                    ],
                    ['type' => 'TextBlock', 'wrap' => true, 'text' => $clean($event['message'])],
                    ['type' => 'TextBlock', 'wrap' => true, 'isSubtle' => true, 'text' => $clean($event['todo'])],
                    ['type' => 'ActionSet', 'actions' => [[
                        'type' => 'Action.OpenUrl', 'title' => get_string('open', 'tool_siteguardian'), 'url' => $event['url'],
                    ]]],
                ],
            ];
        }
        if ($rest !== '') {
            $body[] = ['type' => 'TextBlock', 'wrap' => true, 'text' => $clean($rest)];
        }
        return ['type' => 'message', 'attachments' => [[
            'contentType' => 'application/vnd.microsoft.card.adaptive',
            'content' => [
                '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json', 'type' => 'AdaptiveCard', 'version' => '1.4',
                'body' => $body,
            ],
        ]]];
    }
}
