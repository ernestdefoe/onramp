<?php

namespace ErnestDefoe\Onramp\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\Onramp\Journeys;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * Renown XP as a reward, through Renown's own grant API: per step and for
 * finishing, beside a badge or alone, paid once per member however often the
 * journey is started over or the step ticked again, never taken back, and
 * outside Renown's daily cap.
 */
class RenownRewardsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const CAROL = 3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-badges', 'ernestdefoe-renown', 'ernestdefoe-onramp');
        $this->setting('ernestdefoe-onramp.reward_xp', '50');
        $this->setting('ernestdefoe-onramp.reward_badge', '2');
        // Only Onramp's XP, so the totals read plainly: no XP for the reply or the day's visit.
        foreach (['reply', 'discussion', 'visit'] as $source) {
            $this->setting('ernestdefoe-renown.xp_'.$source, '0');
        }

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => self::CAROL, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now(), 'avatar_url' => null],
            ],
            'group_user' => [['user_id' => self::CAROL, 'group_id' => Group::MEMBER_ID]],
            Discussion::class => [
                ['id' => 1, 'title' => 'Open', 'created_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1, 'last_post_number' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Start</p></t>'],
            ],
            'fof_badges' => [
                ['id' => 1, 'name' => 'First words', 'slug' => 'first-words', 'icon' => 'fas fa-comment', 'is_active' => true],
                ['id' => 2, 'name' => 'Graduate', 'slug' => 'graduate', 'icon' => 'fas fa-graduation-cap', 'is_active' => true],
            ],
            'group_permission' => [['group_id' => Group::MEMBER_ID, 'permission' => 'postWithoutThrottle']],
        ]);
    }

    /** A badge award and Renown's rank-up each look up what they need once per award. */
    protected function allowedRepeatedQueries(): array
    {
        $shapes = [];
        foreach (['"', '`'] as $q) {
            $shapes[] = "notifications$q ({$q}created_at$q, {$q}data$q";
            $shapes[] = "fof_badges$q.{$q}id$q = ? limit";
        }

        return $shapes;
    }

    /** One required reply step paying 20 XP and a badge, and an optional avatar step paying 15 XP. */
    private function journey(): void
    {
        $this->app();
        $this->database()->table('onramp_steps')->delete();
        $this->database()->table('onramp_steps')->insert([
            ['id' => 10, 'type' => 'reply', 'position' => 0, 'is_enabled' => true, 'points' => 0, 'xp' => 20, 'badge_id' => 1, 'is_required' => true],
            ['id' => 11, 'type' => 'avatar', 'position' => 1, 'is_enabled' => true, 'points' => 0, 'xp' => 15, 'badge_id' => null, 'is_required' => false],
        ]);
    }

    private function journeys(): Journeys
    {
        return $this->app()->getContainer()->make(Journeys::class);
    }

    private function carol(): User
    {
        return User::query()->findOrFail(self::CAROL);
    }

    private function xp(): int
    {
        return (int) User::query()->whereKey(self::CAROL)->value('renown_xp');
    }

    /** @return array<string, int> source => XP from Onramp, from Renown's own log */
    private function log(): array
    {
        return $this->database()->table('renown_xp_log')->where('user_id', self::CAROL)->where('source', 'like', 'onramp_%')
            ->groupBy('source')->selectRaw('source, SUM(xp) as xp')->pluck('xp', 'source')->map(fn ($xp) => (int) $xp)->all();
    }

    private function reply(): array
    {
        $response = $this->send($this->request('POST', '/api/posts', ['authenticatedAs' => self::CAROL, 'json' => ['data' => [
            'type' => 'posts',
            'attributes' => ['content' => 'Hello there'],
            'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
        ]]]));
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true);
    }

    private function skipAvatar(): void
    {
        $response = $this->send($this->request('POST', '/api/onramp/skip', ['authenticatedAs' => self::CAROL, 'json' => ['step' => 11]]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_step_and_finishing_each_pay_their_xp_beside_their_badges(): void
    {
        $this->journey();
        $this->journeys()->start($this->carol());
        $this->skipAvatar();

        $body = $this->reply();

        $this->assertTrue($body['meta']['onramp']['graduated']);
        $this->assertSame(['onramp_journey' => 50, 'onramp_step' => 20], $this->log());
        $this->assertSame(70, $this->xp());
        $this->assertTrue($this->database()->table('fof_badge_user')->where(['user_id' => self::CAROL, 'badge_id' => 1])->exists(), 'the step badge too');
        $this->assertTrue($this->database()->table('fof_badge_user')->where(['user_id' => self::CAROL, 'badge_id' => 2])->exists(), 'the journey badge too');
    }

    #[Test]
    public function xp_is_paid_once_per_step_even_after_a_reset_and_never_taken_back(): void
    {
        $this->journey();
        $this->journeys()->start($this->carol());
        $this->skipAvatar();
        $this->reply();
        $this->assertSame(70, $this->xp());

        // An admin starts her over: XP already paid stays.
        $response = $this->send($this->request('POST', '/api/onramp/members/'.self::CAROL, ['authenticatedAs' => 1, 'json' => ['action' => 'reset']]));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(70, $this->xp(), 'a reset takes nothing back');

        // Her reply is still there, so starting over ticks the reply step again
        // at once; she skips the photo again and graduates a second time.
        $this->skipAvatar();
        $this->reply();
        $this->assertNotNull($this->database()->table('onramp_journeys')->where('user_id', self::CAROL)->value('completed_at'), 'graduated again');
        $this->assertSame(['onramp_journey' => 50, 'onramp_step' => 20], $this->log(), 'one log line per step and one for the journey, ever');
        $this->assertSame(70, $this->xp());

        // Staff ticking the photo step pays it, once.
        $this->database()->table('onramp_journeys')->where('user_id', self::CAROL)->update(['completed_at' => null]);
        $this->database()->table('onramp_progress')->where(['user_id' => self::CAROL, 'step_id' => 11])->delete();
        foreach ([1, 2] as $_) {
            $this->send($this->request('POST', '/api/onramp/members/'.self::CAROL, ['authenticatedAs' => 1, 'json' => ['action' => 'complete', 'step' => 11]]));
            $this->database()->table('onramp_progress')->where(['user_id' => self::CAROL, 'step_id' => 11])->delete();
            $this->database()->table('onramp_journeys')->where('user_id', self::CAROL)->update(['completed_at' => null]);
        }
        $this->assertSame(['onramp_journey' => 50, 'onramp_step' => 35], $this->log());
        $this->assertSame(85, $this->xp());
    }

    #[Test]
    public function onramp_xp_sits_outside_renowns_daily_cap(): void
    {
        $this->setting('ernestdefoe-renown.cap_daily', '10');
        $this->journey();
        $this->journeys()->start($this->carol());
        $this->skipAvatar();

        $this->reply();

        $this->assertSame(70, $this->xp(), 'neither the step nor finishing is clipped at 10');
    }

    #[Test]
    public function the_member_and_the_admin_see_the_xp(): void
    {
        $this->journey();
        $this->journeys()->start($this->carol());

        $journey = json_decode((string) $this->send($this->request('GET', '/api/onramp', ['authenticatedAs' => self::CAROL]))->getBody(), true)['data'];
        $this->assertSame(20, collect($journey['steps'])->firstWhere('id', 10)['xp']);
        $this->assertSame(50, $journey['reward']['xp']);

        $admin = json_decode((string) $this->send($this->request('GET', '/api/onramp-admin/steps', ['authenticatedAs' => 1]))->getBody(), true);
        $this->assertTrue($admin['meta']['xp']);
        $this->assertSame(15, collect($admin['data'])->firstWhere('id', 11)['xp']);

        $response = $this->send($this->request('PATCH', '/api/onramp-admin/steps/11', ['authenticatedAs' => 1, 'json' => ['attributes' => ['xp' => 100001]]]));
        $this->assertSame(422, $response->getStatusCode());
        $response = $this->send($this->request('PATCH', '/api/onramp-admin/steps/11', ['authenticatedAs' => 1, 'json' => ['attributes' => ['xp' => 30]]]));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(30, (int) $this->database()->table('onramp_steps')->where('id', 11)->value('xp'));
    }
}
