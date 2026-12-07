<?php

namespace Shoutbox\Shout;

use Concrete\Core\Database\Connection\Connection;
use Concrete\Core\User\User;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * The participants of an event (community_event_manager) as an audience next to the user groups: everybody who
 * holds a place at the event, or only who is checked in right now. Nothing is copied into user groups, the
 * participant list is read when the access is checked. Without the event manager there are no such audiences.
 */
class EventAudiences
{
    public const PARTICIPANTS = 'participants';
    public const PRESENT = 'present';

    /** events show in the settings until this many days after their end */
    protected const KEEP_DAYS = 14;

    /** @var Connection */
    protected $db;

    /** @var array<int, array<int, string>> uID => eventID => participant status */
    protected $statuses = [];

    public function __construct(Connection $db)
    {
        $this->db = $db;
    }

    public function isAvailable(): bool
    {
        return class_exists(\CommunityEventManager\Entity\Participant::class);
    }

    /**
     * The audiences to choose from: the events with a signup that are coming up, running or just over, and whatever
     * is selected already.
     *
     * @param string[] $selected keys that stay listed
     *
     * @return array<string, string> key => label
     */
    public function options(array $selected = []): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        $eventIDs = [];
        foreach ($selected as $key) {
            $parsed = self::parse($key);
            if ($parsed !== null) {
                $eventIDs[] = $parsed[0];
            }
        }
        $options = [];
        try {
            $sql = 'SELECT id, name FROM cemEvents WHERE (signupEnabled = 1 AND status = ? AND COALESCE(endsAt, startsAt) >= ?)';
            $params = ['published', date('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400)];
            if ($eventIDs !== []) {
                $sql .= ' OR id IN (' . implode(',', array_fill(0, count($eventIDs), '?')) . ')';
                $params = array_merge($params, $eventIDs);
            }
            foreach ($this->db->fetchAllAssociative($sql . ' ORDER BY startsAt, id', $params) as $row) {
                $options[self::key((int) $row['id'], self::PARTICIPANTS)] = t('%s: participants', $row['name']);
                $options[self::key((int) $row['id'], self::PRESENT)] = t('%s: checked in right now', $row['name']);
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $options;
    }

    /**
     * @param string[] $keys
     */
    public function isMember(User $user, array $keys): bool
    {
        if ($keys === [] || !$user->isRegistered() || !$this->isAvailable()) {
            return false;
        }
        $statuses = $this->statusesOf((int) $user->getUserID());
        foreach ($keys as $key) {
            $parsed = self::parse($key);
            $status = $parsed !== null ? ($statuses[$parsed[0]] ?? null) : null;
            if ($status === null) {
                continue;
            }
            if ($parsed[1] === self::PRESENT ? $status === \CommunityEventManager\Entity\Participant::STATUS_ATTENDING : in_array($status, \CommunityEventManager\Entity\Participant::PLACE_STATUSES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keep the well-formed keys of a posted list.
     *
     * @param mixed[] $keys
     *
     * @return string[]
     */
    public static function clean(array $keys): array
    {
        $clean = [];
        foreach ($keys as $key) {
            $parsed = is_scalar($key) ? self::parse((string) $key) : null;
            if ($parsed !== null) {
                $clean[] = self::key($parsed[0], $parsed[1]);
            }
        }

        return array_values(array_unique($clean));
    }

    public static function key(int $eventID, string $kind): string
    {
        return 'event:' . $eventID . ':' . $kind;
    }

    /**
     * @return array{0: int, 1: string}|null event id and kind
     */
    public static function parse(string $key): ?array
    {
        if (preg_match('/^event:(\d+):(' . self::PARTICIPANTS . '|' . self::PRESENT . ')$/', $key, $m) !== 1) {
            return null;
        }

        return [(int) $m[1], $m[2]];
    }

    /**
     * @return array<int, string> eventID => status
     */
    protected function statusesOf(int $uID): array
    {
        if (!isset($this->statuses[$uID])) {
            $this->statuses[$uID] = [];
            try {
                foreach ($this->db->fetchAllAssociative('SELECT eventID, status FROM cemParticipants WHERE uID = ?', [$uID]) as $row) {
                    $this->statuses[$uID][(int) $row['eventID']] = (string) $row['status'];
                }
            } catch (\Throwable $e) {
                // event manager tables missing: nobody is a participant
            }
        }

        return $this->statuses[$uID];
    }
}
