<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Notifications\EmailPreferences;
use App\Domain\Access\Models\Role;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Chatbots\Models\ChatbotFlow;
use App\Domain\Chatbots\Services\DataTriggers;
use App\Domain\Conversions\Models\MetaDataset;
use App\Domain\Conversions\Services\ConversionTriggers;
use App\Domain\Crm\Listeners\ContactOwnerFromAssignment;
use App\Domain\Crm\Models\CrmStage;
use App\Domain\Crm\Models\NextStep;
use App\Domain\Crm\Models\Segment;
use App\Domain\Data\Models\DataExport;
use App\Domain\Developer\Services\EmitMessageWebhooks;
use App\Domain\Forms\Form;
use App\Domain\Growth\Links\WaLink;
use App\Domain\Growth\Models\GrowthSite;
use App\Domain\Identity\Models\PlatformAdmin;
use App\Domain\Identity\Models\User;
use App\Domain\Messaging\Events\ConversationAssigned;
use App\Domain\Messaging\Events\MessageStored;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboxTeam;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notifications\Services\PushNewMessage;
use App\Domain\Plans\Models\Plan;
use App\Domain\Plans\Models\PlanVersion;
use App\Domain\Platform\Models\ImpersonationSession;
use App\Domain\Templates\Models\MessageTemplate;
use App\Domain\Tenancy\Models\Invitation;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Timeline\Enquiry;
use App\Domain\Timeline\TimelineHooks;
use App\Domain\WhatsApp\Events\MetaAccessRejected;
use App\Domain\WhatsApp\Jobs\VerifyMetaAccess;
use App\Domain\WhatsApp\Models\EmbeddedSignupAttempt;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Domain\WhatsApp\Models\PlatformMetaToken;
use App\Domain\WhatsApp\Models\WabaAccount;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Every portal sign-in (password, code, remember-me, support session) records when it happened,
        // so "Sign out everywhere" can end the sessions that started earlier.
        Event::listen(Login::class, function (Login $event): void {
            if ($event->guard === 'web' && $event->user instanceof User && app()->bound('request') && request()->hasSession()) {
                request()->session()->put(User::SIGNED_IN_AT, now()->timestamp);
            }
        });

        // Customer webhooks: message.* events follow the same event that updates the inbox.
        Event::listen(MessageStored::class, EmitMessageWebhooks::class);
        // A customer wrote: a phone notification to whoever should answer.
        Event::listen(MessageStored::class, PushNewMessage::class);
        Event::listen(ConversationAssigned::class, ContactOwnerFromAssignment::class);
        // Settings › Email notifications: a switched-off category is not emailed to that person.
        Event::listen(NotificationSending::class, [EmailPreferences::class, 'handle']);

        // Meta refused a call for lack of access: check, once per account every few minutes, whether the customer removed us.
        Event::listen(MetaAccessRejected::class, function (MetaAccessRejected $event): void {
            if (Cache::add('meta-access-check:'.$event->objectId, 1, 300)) {
                VerifyMetaAccess::dispatch($event->objectId, $event->metaCode);
            }
        });

        // Chatbot "data change" triggers: a new tag or a changed field can start a flow. Never breaks a contact save.
        Contact::saved(function (Contact $contact): void {
            try {
                DataTriggers::saved($contact);
            } catch (Throwable $e) {
                report($e);
            }
            // Conversions to Meta: a tag that counts as a lead (flagged workspaces only; guarded inside).
            ConversionTriggers::contactSaved($contact);
        });

        // Short, stable morph keys — class names never leak into the database.
        Relation::enforceMorphMap([
            'user' => User::class,
            'platform_admin' => PlatformAdmin::class,
            'tenant' => Tenant::class,
            'membership' => TenantMembership::class,
            'invitation' => Invitation::class,
            'role' => Role::class,
            'plan' => Plan::class,
            'plan_version' => PlanVersion::class,
            'subscription' => Subscription::class,
            'impersonation' => ImpersonationSession::class,
            'waba_account' => WabaAccount::class,
            'phone_number' => PhoneNumber::class,
            'platform_meta_token' => PlatformMetaToken::class,
            'signup_attempt' => EmbeddedSignupAttempt::class,
            'contact' => Contact::class,
            'enquiry' => Enquiry::class,
            'data_export' => DataExport::class,
            'crm_stage' => CrmStage::class,
            'segment' => Segment::class,
            'next_step' => NextStep::class,
            'conversation' => Conversation::class,
            'message' => Message::class,
            'message_template' => MessageTemplate::class,
            'campaign' => Campaign::class,
            'chatbot_flow' => ChatbotFlow::class,
            'inbox_team' => InboxTeam::class,
            'growth_site' => GrowthSite::class,
            'meta_dataset' => MetaDataset::class,
            'wa_link' => WaLink::class,
            'form' => Form::class,
        ]);

        // The contact timeline is written from the records that already exist (batch 6a).
        TimelineHooks::register();

        // Strict mode minus preventAccessingMissingAttributes: freshly created models only hold the
        // columns they were inserted with, so nullable columns would throw on read after create().
        // Staging behaves exactly like production, so what passes there behaves the same when released.
        $productionLike = $this->app->environment('production', 'staging');
        Model::preventLazyLoading(! $productionLike);
        Model::preventSilentlyDiscardingAttributes(! $productionLike);
        DB::prohibitDestructiveCommands($this->app->isProduction());

        $this->configureRateLimiting();
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            $key = $request->user()?->getAuthIdentifier()
                ? 'u:'.$request->user()->getAuthIdentifier().'|t:'.(Context::get('tenant_id') ?? '-')
                : 'ip:'.$request->ip();

            return Limit::perMinute((int) config('engage.api.rate_limit_per_minute', 300))->by($key);
        });

        // Agents typing in the inbox; campaigns do not go through the HTTP API.
        RateLimiter::for('messaging', fn (Request $request) => Limit::perMinute(120)->by('m:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Per-number message throughput is enforced in SendThroughput (called by SendWhatsappMessage).

        RateLimiter::for('admin-login', fn (Request $request) => Limit::perMinute(10)->by('admin:'.$request->ip()));

        RateLimiter::for('auth', function (Request $request) {
            $perMinute = (int) config('engage.api.login_attempts_per_minute', 10);

            return [
                Limit::perMinute($perMinute)->by('ip:'.$request->ip()),
                Limit::perMinute($perMinute)->by('email:'.mb_strtolower((string) $request->input('email'))),
            ];
        });
    }
}
