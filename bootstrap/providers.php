<?php

use App\Modules\Billing\BillingServiceProvider;
use App\Modules\ChallengeTypes\ChallengeTypesServiceProvider;
use App\Modules\Chat\ChatServiceProvider;
use App\Modules\Content\ContentServiceProvider;
use App\Modules\Core\CoreServiceProvider;
use App\Modules\Family\FamilyServiceProvider;
use App\Modules\Goals\GoalsServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Lessons\Generation\LessonGenerationServiceProvider;
use App\Modules\Lessons\LessonsServiceProvider;
use App\Modules\Notifications\NotificationsServiceProvider;
use App\Modules\Play\PlayServiceProvider;
use App\Modules\Policy\PolicyServiceProvider;
use App\Modules\Scoring\ScoringServiceProvider;
use App\Modules\Support\SupportServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\HorizonServiceProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    HorizonServiceProvider::class,

    // Domain modules (app/Modules/<Name>)
    CoreServiceProvider::class,
    PolicyServiceProvider::class,
    IdentityServiceProvider::class,
    FamilyServiceProvider::class,
    ChallengeTypesServiceProvider::class,
    ContentServiceProvider::class,
    PlayServiceProvider::class,
    LessonsServiceProvider::class,
    LessonGenerationServiceProvider::class,
    ScoringServiceProvider::class,
    GoalsServiceProvider::class,
    BillingServiceProvider::class,
    NotificationsServiceProvider::class,
    ChatServiceProvider::class,
    SupportServiceProvider::class,
];
