<?php

namespace Shoutbox\Shout;

use Concrete\Core\User\Group\Group;
use Concrete\Core\User\User;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Who may read, shout and moderate: user groups and event participants (EventAudiences) from the settings;
 * administrators always moderate.
 */
class Access
{
    /** @var Settings */
    protected $settings;

    /** @var EventAudiences */
    protected $audiences;

    public function __construct(Settings $settings, EventAudiences $audiences)
    {
        $this->settings = $settings;
        $this->audiences = $audiences;
    }

    public function mayRead(User $user): bool
    {
        return $this->settings->isEnabled() && ($this->isAdmin($user) || $this->inGroups($user, $this->settings->getReadGroupIDs())
                || $this->audiences->isMember($user, $this->settings->getReadAudiences()));
    }

    public function mayShout(User $user): bool
    {
        return $this->settings->isEnabled() && $user->isRegistered()
            && ($this->isAdmin($user) || $this->inGroups($user, $this->settings->getShoutGroupIDs())
                || $this->audiences->isMember($user, $this->settings->getShoutAudiences()));
    }

    public function canModerate(User $user): bool
    {
        return $this->settings->isEnabled() && $user->isRegistered()
            && ($this->isAdmin($user) || $this->inGroups($user, $this->settings->getModeratorGroupIDs()));
    }

    public static function isAdmin(User $user): bool
    {
        if (!$user->isRegistered()) {
            return false;
        }
        if ($user->isSuperUser()) {
            return true;
        }
        $admins = Group::getByID(ADMIN_GROUP_ID);

        return $admins && $user->inGroup($admins);
    }

    /**
     * @param int[] $gIDs
     */
    protected function inGroups(User $user, array $gIDs): bool
    {
        foreach ($gIDs as $gID) {
            if ($gID === GUEST_GROUP_ID) {
                return true;
            }
            if ($gID === REGISTERED_GROUP_ID) {
                if ($user->isRegistered()) {
                    return true;
                }
                continue;
            }
            $group = Group::getByID($gID);
            if ($group && $user->isRegistered() && $user->inGroup($group)) {
                return true;
            }
        }

        return false;
    }
}
