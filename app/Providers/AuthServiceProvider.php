<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;
use App\Models\Assistant;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Queue;
use App\Models\Survey;
use App\Policies\AssistantPolicy;
use App\Policies\ContactPolicy;
use App\Policies\ConversationPolicy;
use App\Policies\QueuePolicy;
use App\Policies\SurveyPolicy;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        Assistant::class => AssistantPolicy::class,
        Contact::class => ContactPolicy::class,
        Survey::class => SurveyPolicy::class,
        Conversation::class => ConversationPolicy::class,
        Queue::class => QueuePolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        $this->registerPolicies();

        // Register the manage-assistants gate
        Gate::define('manage-assistants', function ($user) {
            return $user->hasRole('system');
        });
    }
} 