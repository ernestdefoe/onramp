<?php

use Flarum\Database\Migration;

/**
 * Renown XP per step (0 = none), beside points and a badge: each reward is
 * set on its own and any combination works.
 */
return Migration::addColumns('onramp_steps', [
    'xp' => ['integer', 'unsigned' => true, 'default' => 0],
]);
