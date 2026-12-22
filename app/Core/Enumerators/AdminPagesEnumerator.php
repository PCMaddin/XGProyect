<?php

declare(strict_types=1);

namespace App\Core\Enumerators;

abstract class AdminPagesEnumerator
{
    public const SECTIONS = [
        'configuration',
        'information',
        'edition',
        'tools',
        'maintenance',
    ];

    public const CONFIGURATION = [
        'server',
        'mailing',
        'modules',
        'planets',
        'expeditions',
        'registration',
        'statistics',
        'premium',
    ];

    public const INFORMATION = [
        'tasks',
        'errors',
        'fleets',
        'messages',
        'suspicions',
    ];

    public const EDITION = [
        'users',
        // the pages behind a player: research and dark matter, planets, moons
        'userprogress',
        'userplanet',
        'usermoon',
        'bots',
        'alliances',
        'languages',
        'changelog',
        'permissions',
    ];

    public const TOOLS = [
        'backup',
        'announcement',
        'ban',
        'rebuildhighscores',
        'update',
    ];

    public const MAINTENANCE = [
        'repair',
        'reset',
    ];
}
