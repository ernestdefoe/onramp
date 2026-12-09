<?php

namespace ErnestDefoe\Onramp;

use Flarum\Extension\ExtensionManager;
use Flarum\Group\Group;
use Flarum\User\Event\GroupsChanged;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Paying out: FoF Gamification points, a FoF Badges badge, Renown XP, a group.
 *
 * Each of these is idempotent on its own side — a point grant and an XP grant
 * are keyed, a badge is unique per member, a group is attached once — so a
 * reward can never be paid twice, even by two requests racing to complete the
 * same step, or after an admin resets the member's journey.
 *
 * 🚨 FoF and Renown are optional and resolved by NAME at the moment of
 * paying. Nothing here imports them, so Onramp loads the same with any of
 * them installed or none.
 */
class Rewards
{
    /** fof/gamification's point-grants seam (added to fof/gamification for this; absent from older versions). */
    public const POINT_GRANTS = 'FoF\Gamification\PointGrants';

    /** Renown's public XP API (Renown 1.6+). */
    public const XP_GRANTS = 'ErnestDefoe\Renown\Grants';

    /** Renown XP sources, registered in extend.php: one log line per step, one for the journey. */
    public const XP_STEP = 'onramp_step';

    public const XP_JOURNEY = 'onramp_journey';

    public function __construct(private ExtensionManager $extensions, private Container $container, private Dispatcher $events)
    {
    }

    public function pointsAvailable(): bool
    {
        return $this->extensions->isEnabled('fof-gamification') && class_exists(self::POINT_GRANTS);
    }

    public function xpAvailable(): bool
    {
        return $this->extensions->isEnabled('ernestdefoe-renown') && class_exists(self::XP_GRANTS); // standards-ok: Renown is not an optional dependency, a load-order cycle (Renown → Buzz, and Rosette → Trust Levels, list Onramp)
    }

    public function badgesAvailable(): bool
    {
        return $this->extensions->isEnabled('fof-badges') && class_exists('FoF\Badges\Badge');
    }

    /** @param string $key what the points are for, e.g. `step:12` — one grant per key, ever */
    public function points(User $user, int $points, string $key): void
    {
        if ($points !== 0 && $this->pointsAvailable()) {
            $this->container->make(self::POINT_GRANTS)->grant($user, 'onramp', $key, $points);
        }
    }

    /**
     * Renown XP, once per member and subject (a step's id; 0 for the journey).
     * Outside Renown's daily cap: a capped day would lose it for good.
     */
    public function xp(User $user, int $xp, string $source, int $subject): void
    {
        if ($xp > 0 && $this->xpAvailable()) {
            $this->container->make(self::XP_GRANTS)->award($user, $source, $subject, $xp);
        }
    }

    public function badge(User $user, ?int $badgeId): void
    {
        if (! $badgeId || ! $this->badgesAvailable()) {
            return;
        }

        $badge = \FoF\Badges\Badge::query()->find($badgeId);

        if ($badge) {
            $this->container->make('FoF\Badges\BadgeAwarder')->award($user, $badge, \FoF\Badges\UserBadge::GRANTED_BY_SYSTEM);
        }
    }

    public function group(User $user, int $groupId): void
    {
        // Never Admin, Guest or Member (ids 1–3): a journey is not a way to
        // hand out the keys to the forum, and the other two are implicit.
        if ($groupId <= Group::MEMBER_ID || ! Group::query()->whereKey($groupId)->exists()) {
            return;
        }

        $before = $user->groups()->get()->all();

        if (! in_array($groupId, array_map(fn (Group $g) => $g->id, $before), true)) {
            $user->groups()->attach($groupId);
            $user->unsetRelation('groups');
            // Ranks, Ladder and the like listen for this.
            $this->events->dispatch(new GroupsChanged($user, $before));
        }
    }
}
