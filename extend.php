<?php

/*
 * Onramp — onboarding quests that turn new sign-ups into regulars.
 *
 * The shape of the extension: events say "look again at this member", the
 * tracker looks once at the end of the request, a step is counted from the
 * forum's own records, and the browser hears about it in the same response.
 */

use ErnestDefoe\Onramp\Api;
use ErnestDefoe\Onramp\Config;
use ErnestDefoe\Onramp\Console;
use ErnestDefoe\Onramp\Http\EvaluateAfterRequest;
use ErnestDefoe\Onramp\Integration\Badges\BadgesProvider;
use ErnestDefoe\Onramp\Listener;
use ErnestDefoe\Onramp\Notification;
use ErnestDefoe\Onramp\OnrampServiceProvider;
use ErnestDefoe\Onramp\Presenter;
use Flarum\Api\Context;
use Flarum\Api\Resource\ForumResource;
use Flarum\Api\Resource\UserResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\User\Event\Registered;
use Flarum\User\User;
use Illuminate\Console\Scheduling\Event;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        // 🚨 The lazy pages' chunks. Without this they are never published
        // and /onramp is a ChunkLoadError — while forum.js loads fine.
        ->jsDirectory(__DIR__.'/js/dist/forum')
        ->css(__DIR__.'/less/forum.less')
        // A pasted /onramp link loads. The staff tab on a profile rides on
        // core's own /u/{username}/{filter} route.
        ->route('/onramp', 'onramp'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/less/admin.less'),

    new Extend\Locales(__DIR__.'/locale'),

    (new Extend\View())->namespace('ernestdefoe-onramp', __DIR__.'/views'),

    (new Extend\ServiceProvider())
        ->register(OnrampServiceProvider::class),

    (new Extend\Event())
        ->subscribe(Listener\TriggerSubscriber::class)
        ->listen(Registered::class, Listener\StartOnRegister::class),

    // After auth, so the request knows its actor; around the handler, so the
    // steps a request touched are looked at once it is done.
    (new Extend\Middleware('api'))->add(EvaluateAfterRequest::class),
    (new Extend\Middleware('forum'))->add(EvaluateAfterRequest::class),

    /*
     * 🚨 Static routes before `{id}` ones: FastRoute refuses a static route an
     * earlier variable route already matches, and the refusal is a 500 on
     * every API request while the route table is built.
     */
    (new Extend\Routes('api'))
        ->get('/onramp', 'onramp.journey', Api\JourneyController::class)
        ->post('/onramp/{action:skip|unskip|visit|close|reopen}', 'onramp.action', Api\StepActionController::class)
        ->get('/onramp/members/{id:[0-9]+}', 'onramp.member', Api\MemberController::class)
        ->post('/onramp/members/{id:[0-9]+}', 'onramp.member.manage', Api\MemberController::class)
        ->get('/onramp-admin/steps', 'onramp.admin.steps', Api\AdminStepsController::class)
        ->post('/onramp-admin/steps', 'onramp.admin.steps.create', Api\AdminStepsController::class)
        ->post('/onramp-admin/{what:order|import}', 'onramp.admin.steps.bulk', Api\AdminStepsController::class)
        ->patch('/onramp-admin/steps/{id:[0-9]+}', 'onramp.admin.steps.update', Api\AdminStepsController::class)
        ->delete('/onramp-admin/steps/{id:[0-9]+}', 'onramp.admin.steps.delete', Api\AdminStepsController::class)
        ->get('/onramp-admin/funnel', 'onramp.admin.funnel', Api\FunnelController::class)
        ->post('/onramp-admin/start-existing', 'onramp.admin.start', Api\StartExistingController::class),

    (new Extend\Notification())
        ->type(Notification\StepCompletedBlueprint::class, ['alert'])
        ->type(Notification\GraduatedBlueprint::class, ['alert'])
        ->type(Notification\ReminderBlueprint::class, ['alert', 'email']),

    (new Extend\Console())
        ->command(Console\StartCommand::class)
        ->command(Console\RemindCommand::class)
        ->schedule(Console\RemindCommand::class, function (Event $event): void {
            $event->hourly()->withoutOverlapping();
        }),

    /*
     * 🚨 String literals, never Config:: constants: extend.php is read while a
     * deploy swaps vendor/, and autoloading one of Onramp's own classes here
     * fatals every request until it's done. These are the only defaults:
     * Config reads them through the settings repository.
     */
    (new Extend\Settings())
        ->default('ernestdefoe-onramp.enabled', true)
        ->default('ernestdefoe-onramp.launcher', true)
        ->default('ernestdefoe-onramp.reward_points', 25)
        ->default('ernestdefoe-onramp.reward_xp', 0)
        ->default('ernestdefoe-onramp.reward_badge', 0)
        ->default('ernestdefoe-onramp.reward_group', 0)
        ->default('ernestdefoe-onramp.reminders', true)
        ->default('ernestdefoe-onramp.reminder_days', '3,7,14')
        ->default('ernestdefoe-onramp.close_after', 30),

    (new Extend\Model(User::class))
        ->cast('onramp_open', 'boolean'),

    /*
     * 🚨 The member's own journey rides on their own user, which every page
     * already loads — and only while it is open. A graduate, an old-timer
     * who never had one, and every guest cost nothing: `onramp_open` is a
     * column on the row already in memory, checked before any query.
     */
    (new Extend\ApiResource(UserResource::class))
        ->fields(fn () => [
            Schema\Arr::make('onramp')
                ->visible(fn (User $user, Context $context) => $context->getActor()->id === $user->id && resolve(Config::class)->enabled())
                ->get(fn (User $user) => $user->onramp_open ? resolve(Presenter::class)->summary($user) : null),
        ]),

    (new Extend\ApiResource(ForumResource::class))
        ->fields(fn () => [
            Schema\Boolean::make('canViewOnrampMembers')
                ->get(fn ($forum, Context $context) => $context->getActor()->hasPermission('onramp.viewMembers')),
        ]),

    (new Extend\Conditional())
        ->whenExtensionEnabled('fof-badges', fn () => [
            (new Extend\ServiceProvider())->register(BadgesProvider::class),
        ])
        // Renown XP as a reward. Its sources sit outside Renown's daily cap: a step
        // or the journey pays once, so a capped day would lose that XP for good.
        // String literals, not Rewards::XP_*: see the 🚨 on Settings above.
        // 🚨 Renown and Dossier are NOT in composer.json's optional-dependencies:
        // Buzz, Rosette → Trust Levels and Syllabus → Brainstorm list Onramp, so
        // listing them back is a load-order cycle and Flarum aborts migrate and
        // enable. Nothing here needs them booted first: the XpSource extender
        // waits for Renown's binding, and the Dossier step only reads its tables.
        ->whenExtensionEnabled('ernestdefoe-renown', fn () => [ // standards-ok: listing Renown in optional-dependencies is a cycle (Buzz and Rosette → Trust Levels list Onramp)
            (new \ErnestDefoe\Renown\Extend\XpSource('onramp_step', 'ernestdefoe-onramp.lib.renown.step'))->outsideDailyCap(),
            (new \ErnestDefoe\Renown\Extend\XpSource('onramp_journey', 'ernestdefoe-onramp.lib.renown.journey'))->outsideDailyCap(),
        ]),
];
