<?php

namespace ErnestDefoe\Onramp\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\Onramp\Journeys;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * The Dossier and Backdrop steps: each ticks itself through the other
 * extension's own endpoints, counts what is already there when a journey
 * starts, and is hidden while its extension is off.
 */
class ProfileStepsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const CAROL = 3;
    private const DAVE = 4;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ernestdefoe-dossier', 'ernestdefoe-backdrop', 'ernestdefoe-onramp');
        $this->setting('ernestdefoe-backdrop.presets', json_encode([['id' => 'sky', 'file' => 'presets/sky.webp', 'x' => 50, 'y' => 50, 'zoom' => 1]]));

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => self::CAROL, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now(), 'avatar_url' => null],
                ['id' => self::DAVE, 'username' => 'dave', 'email' => 'dave@machine.local', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now()->subYear(), 'avatar_url' => null, 'backdrop_cover' => 'presets/sky.webp'],
            ],
            'group_user' => [
                ['user_id' => self::CAROL, 'group_id' => Group::MEMBER_ID],
                ['user_id' => self::DAVE, 'group_id' => Group::MEMBER_ID],
            ],
            // Dave filled in three sections before Onramp knew him.
            'dossiers' => [
                ['user_id' => self::DAVE, 'headline' => 'Backend developer', 'open_to' => json_encode(['mentoring'])],
            ],
            'dossier_entries' => [
                ['user_id' => self::DAVE, 'section' => 'languages', 'position' => 1, 'data' => json_encode(['name' => 'English', 'level' => 'C2', 'percent' => null])],
            ],
        ]);
    }

    private function journeys(): Journeys
    {
        return $this->app()->getContainer()->make(Journeys::class);
    }

    /** Just these steps, in this order. */
    private function steps(array $rows): void
    {
        $this->app();
        $this->database()->table('onramp_steps')->delete();
        foreach ($rows as $i => $row) {
            $this->database()->table('onramp_steps')->insert($row + ['position' => $i, 'is_enabled' => true, 'points' => 0, 'is_required' => false]);
        }
    }

    private function done(int $user, int $step): bool
    {
        return $this->database()->table('onramp_progress')->where(['user_id' => $user, 'step_id' => $step])->whereNotNull('completed_at')->exists();
    }

    private function api(string $method, string $path, int $as, array $body = []): array
    {
        $response = $this->send($this->request($method, $path, ['authenticatedAs' => $as, 'json' => $body]));

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    #[Test]
    public function filling_in_dossier_sections_ticks_the_step_at_its_count(): void
    {
        $this->steps([['id' => 10, 'type' => 'dossier', 'config' => json_encode(['count' => 2])]]);
        $this->journeys()->start(User::query()->findOrFail(self::CAROL));

        [$status] = $this->api('PATCH', '/api/dossiers/'.self::CAROL, self::CAROL, ['headline' => 'Designer']);
        $this->assertSame(200, $status);
        $this->assertFalse($this->done(self::CAROL, 10), 'one section of two');

        // Visibility alone fills nothing in.
        $this->api('PATCH', '/api/dossiers/'.self::CAROL, self::CAROL, ['visibility' => ['skills' => 'members']]);
        $this->assertFalse($this->done(self::CAROL, 10));

        [$status, $body] = $this->api('POST', '/api/dossiers/'.self::CAROL.'/entries', self::CAROL, [
            'section' => 'links', 'kind' => 'website', 'url' => 'https://example.com',
        ]);
        $this->assertSame(201, $status, json_encode($body));
        $this->assertTrue($this->done(self::CAROL, 10), 'a second section, saved as an entry');
        $this->assertSame([10], $body['meta']['onramp']['completed'], 'and the response says so');
    }

    #[Test]
    public function an_empty_count_asks_for_three_sections_and_never_more_than_there_are(): void
    {
        $this->steps([
            ['id' => 10, 'type' => 'dossier', 'config' => null],
            ['id' => 11, 'type' => 'dossier', 'config' => json_encode(['count' => 50])],
        ]);
        $this->journeys()->start(User::query()->findOrFail(self::DAVE));

        // Dave's about, open-to and languages: three, so the default is met at once.
        $this->assertTrue($this->done(self::DAVE, 10));
        $this->assertFalse($this->done(self::DAVE, 11));

        [, $body] = $this->api('GET', '/api/onramp', self::DAVE);
        $this->assertSame(7, collect($body['data']['steps'])->firstWhere('id', 11)['target'], 'capped at the seven sections a member fills in');
        $this->assertSame(3, collect($body['data']['steps'])->firstWhere('id', 11)['progress']);
    }

    #[Test]
    public function choosing_a_backdrop_cover_ticks_the_step(): void
    {
        $this->steps([['id' => 20, 'type' => 'backdrop', 'config' => null]]);
        $this->journeys()->start(User::query()->findOrFail(self::CAROL));
        $this->assertFalse($this->done(self::CAROL, 20));

        [$status, $body] = $this->api('POST', '/api/users/'.self::CAROL.'/backdrop/preset', self::CAROL, ['preset' => 'sky']);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertTrue($this->done(self::CAROL, 20));
        $this->assertSame([20], $body['meta']['onramp']['completed'] ?? null, 'the response tells the member straight away');
    }

    #[Test]
    public function a_cover_chosen_before_the_journey_counts_when_it_starts(): void
    {
        $this->steps([['id' => 20, 'type' => 'backdrop', 'config' => null]]);
        $this->journeys()->start(User::query()->findOrFail(self::DAVE));

        $this->assertTrue($this->done(self::DAVE, 20));
    }

    #[Test]
    public function other_saves_of_a_member_never_look_at_the_backdrop_step(): void
    {
        $this->steps([['id' => 20, 'type' => 'backdrop', 'config' => null]]);
        $carol = User::query()->findOrFail(self::CAROL);
        $this->journeys()->start($carol);

        // Saved behind Backdrop's back: only a change to the cover is a reason to look.
        $this->database()->table('users')->where('id', self::CAROL)->update(['backdrop_cover' => 'presets/sky.webp']);
        $carol->refresh();
        $carol->setAttribute('last_seen_at', Carbon::now())->save();

        $this->assertFalse($this->done(self::CAROL, 20));
    }
}
