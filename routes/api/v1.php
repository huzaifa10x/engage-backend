<?php

declare(strict_types=1);

use App\Domain\Access\Permission;
use App\Http\Controllers\Api\V1\AccountEmailController;
use App\Http\Controllers\Api\V1\ActiveTenantController;
use App\Http\Controllers\Api\V1\Analytics\AnalyticsController;
use App\Http\Controllers\Api\V1\Analytics\MarketingController;
use App\Http\Controllers\Api\V1\Analytics\SalesAnalyticsController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\Billing\BillingController;
use App\Http\Controllers\Api\V1\Campaigns\CampaignController;
use App\Http\Controllers\Api\V1\ChatbotController;
use App\Http\Controllers\Api\V1\ChatbotRunsController;
use App\Http\Controllers\Api\V1\ChatbotWelcomeController;
use App\Http\Controllers\Api\V1\Compliance\ComplianceController;
use App\Http\Controllers\Api\V1\Conversions\ConversionsController;
use App\Http\Controllers\Api\V1\Crm\ContactReviewController;
use App\Http\Controllers\Api\V1\Crm\CrmController;
use App\Http\Controllers\Api\V1\Crm\CrmSyncController;
use App\Http\Controllers\Api\V1\Crm\EnquiryController;
use App\Http\Controllers\Api\V1\Crm\PipelineController;
use App\Http\Controllers\Api\V1\Crm\StageController;
use App\Http\Controllers\Api\V1\DataController;
use App\Http\Controllers\Api\V1\DeveloperController;
use App\Http\Controllers\Api\V1\EmailPreferenceController;
use App\Http\Controllers\Api\V1\EntitlementController;
use App\Http\Controllers\Api\V1\FeedbackController;
use App\Http\Controllers\Api\V1\FormController;
use App\Http\Controllers\Api\V1\Growth\LeadController;
use App\Http\Controllers\Api\V1\Growth\LeadEvidenceController;
use App\Http\Controllers\Api\V1\Growth\MetaAdController;
use App\Http\Controllers\Api\V1\Growth\SalesController;
use App\Http\Controllers\Api\V1\Growth\SiteController;
use App\Http\Controllers\Api\V1\Growth\WaLinkController;
use App\Http\Controllers\Api\V1\ImpersonationController;
use App\Http\Controllers\Api\V1\IntegrationController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\Messaging\ContactController;
use App\Http\Controllers\Api\V1\Messaging\ConversationController;
use App\Http\Controllers\Api\V1\Messaging\FollowUpController;
use App\Http\Controllers\Api\V1\Messaging\InboxTeamController;
use App\Http\Controllers\Api\V1\Messaging\InboxToolsController;
use App\Http\Controllers\Api\V1\Messaging\MediaController;
use App\Http\Controllers\Api\V1\Messaging\MessageController;
use App\Http\Controllers\Api\V1\Messaging\PresenceController;
use App\Http\Controllers\Api\V1\Messaging\ReplyPromiseController;
use App\Http\Controllers\Api\V1\Messaging\ResolutionController;
use App\Http\Controllers\Api\V1\Messaging\StartConversationController;
use App\Http\Controllers\Api\V1\PublicSiteController;
use App\Http\Controllers\Api\V1\PushController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\TeamMemberController;
use App\Http\Controllers\Api\V1\Templates\TemplateController;
use App\Http\Controllers\Api\V1\TenantController;
use App\Http\Controllers\Api\V1\TimelineController;
use App\Http\Controllers\Api\V1\TrustedDeviceController;
use App\Http\Controllers\Api\V1\TwoFactorController;
use App\Http\Controllers\Api\V1\WhatsApp\AccountController as WhatsAppAccountController;
use App\Http\Controllers\Api\V1\WhatsApp\BusinessUsernameController;
use App\Http\Controllers\Api\V1\WhatsApp\PhoneNumberController;
use App\Http\Controllers\Api\V1\WhatsApp\SignupController;
use App\Http\Middleware\EnsureEmailVerified;
use App\Http\Middleware\EnsureFreshLogin;
use App\Http\Middleware\RequireOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Guest
|--------------------------------------------------------------------------
*/
/*
| Public website (no sign-in): the live plan catalog for the pricing page, and the demo/contact form.
*/
// The invitation page, before signing in: workspace, role, masked invited email, whether it is still valid.
Route::get('invitations/{token}', [InvitationController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:30,1')->name('invitations.show');
// Invited, no account yet: the short sign-up (name, password, terms) that joins that workspace.
Route::post('invitations/{token}/register', [InvitationController::class, 'register'])
    ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:auth')->name('invitations.register');

Route::prefix('public')->name('public.')->group(function () {
    Route::get('plans', [PublicSiteController::class, 'plans'])->middleware('throttle:120,1')->name('plans');
    Route::post('leads', [PublicSiteController::class, 'lead'])->middleware('throttle:6,1')->name('leads');
});

Route::middleware('throttle:auth')->prefix('auth')->name('auth.')->group(function () {
    Route::post('register', [AuthController::class, 'register'])->name('register');
    Route::post('login', [AuthController::class, 'login'])->name('login');
    Route::post('login/verify', [AuthController::class, 'loginVerify'])->name('login.verify');
    Route::post('login/code', [AuthController::class, 'loginCode'])->name('login.code');
    Route::post('login/two-factor', [AuthController::class, 'loginTwoFactor'])->name('login.two-factor');
    Route::post('login/two-factor/email', [AuthController::class, 'loginTwoFactorEmail'])->name('login.two-factor.email');
    Route::post('login/resend', [AuthController::class, 'loginResend'])->name('login.resend');
    Route::post('forgot-password', [AccountEmailController::class, 'forgot'])->name('password.forgot');
    Route::post('reset-password', [AccountEmailController::class, 'reset'])->name('password.reset');
    Route::post('impersonation', [ImpersonationController::class, 'store'])->name('impersonation.start');
});

/*
|--------------------------------------------------------------------------
| Authenticated, tenant optional (identity-level endpoints)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', EnsureFreshLogin::class, 'tenant:optional', 'throttle:api'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::post('auth/email/verify', [AccountEmailController::class, 'verify'])->name('auth.email.verify');
    Route::post('auth/email/resend', [AccountEmailController::class, 'resend'])->name('auth.email.resend');
    Route::delete('auth/impersonation', [ImpersonationController::class, 'destroy'])->name('auth.impersonation.stop');
    Route::get('me', [MeController::class, 'show'])->name('me');
    // Two-factor sign-in (authenticator app): required for workspace Owners.
    Route::get('auth/two-factor', [TwoFactorController::class, 'show'])->name('auth.two-factor');
    Route::post('auth/two-factor/setup', [TwoFactorController::class, 'setup'])->middleware('throttle:10,1')->name('auth.two-factor.setup');
    Route::post('auth/two-factor/confirm', [TwoFactorController::class, 'confirm'])->name('auth.two-factor.confirm');
    Route::post('auth/two-factor/replace', [TwoFactorController::class, 'replace'])->middleware('throttle:10,1')->name('auth.two-factor.replace');
    Route::post('auth/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->name('auth.two-factor.recovery-codes');
    Route::delete('auth/two-factor', [TwoFactorController::class, 'destroy'])->name('auth.two-factor.destroy');
    // Remember this device (30 days without a sign-in code) and the person's own email choices.
    Route::get('auth/remembered-devices', [TrustedDeviceController::class, 'show'])->name('auth.remembered-devices');
    Route::delete('auth/remembered-devices', [TrustedDeviceController::class, 'destroy'])->middleware('throttle:10,1')->name('auth.remembered-devices.forget');
    Route::get('me/email-preferences', [EmailPreferenceController::class, 'show'])->name('me.email-preferences');
    Route::put('me/email-preferences', [EmailPreferenceController::class, 'update'])->middleware('throttle:30,1')->name('me.email-preferences.update');
    Route::put('me/active-tenant', [ActiveTenantController::class, 'update'])->name('me.active-tenant');
    Route::post('invitations/{token}/accept', [InvitationController::class, 'accept'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->name('invitations.accept');
});

/*
|--------------------------------------------------------------------------
| Authenticated + tenant resolved (Authenticate → Resolve Tenant → Authorize → Entitlement → Action)
|--------------------------------------------------------------------------
*/
// The portal is limited per user, against abuse only (throttle:api). Plan allowances apply to the
// Public API alone (PlanRateLimit in routes/api/public.php), so a busy integration never slows agents.
Route::middleware(['auth:sanctum', EnsureFreshLogin::class, EnsureEmailVerified::class, 'tenant', RequireOwnerTwoFactor::class, 'throttle:api'])->group(function () {
    Route::get('tenant', [TenantController::class, 'show'])->name('tenant.show');
    // Phone notifications for the signed-in person (mobile brief).
    Route::get('push', [PushController::class, 'show'])->name('push.show');
    Route::post('push/subscriptions', [PushController::class, 'subscribe'])->middleware('throttle:20,1')->name('push.subscribe');
    Route::delete('push/subscriptions', [PushController::class, 'unsubscribe'])->name('push.unsubscribe');
    Route::post('push/test', [PushController::class, 'test'])->middleware('throttle:6,1')->name('push.test');
    Route::post('push/test/tapped', [PushController::class, 'tapped'])->name('push.test.tapped');
    Route::put('push/preferences', [PushController::class, 'preferences'])->name('push.preferences');
    // Settings › Data (batch 6, item 14): the Owner's exports and workspace deletion (checked in the controller).
    Route::get('data/exports', [DataController::class, 'exports'])->name('data.exports');
    Route::post('data/exports', [DataController::class, 'startExport'])->middleware('throttle:10,1')->name('data.exports.start');
    Route::get('data/exports/{export}/download', [DataController::class, 'download'])->whereUuid('export')->name('data.exports.download');
    Route::get('tenant/deletion', [DataController::class, 'deletion'])->name('tenant.deletion');
    Route::post('tenant/deletion', [DataController::class, 'requestDeletion'])->middleware('throttle:5,1')->name('tenant.deletion.request');
    Route::delete('tenant/deletion', [DataController::class, 'cancelDeletion'])->name('tenant.deletion.cancel');
    // The legal deletion request for one person: the only way a contact (and their chats) is deleted (batch 7).
    Route::post('data/contact-erasures', [DataController::class, 'eraseContact'])->middleware('throttle:20,1')->name('data.contact-erasures');
    Route::patch('tenant', [TenantController::class, 'update'])
        ->middleware('can:'.Permission::SettingsManage->value)->name('tenant.update');

    Route::get('tenant/entitlements', [EntitlementController::class, 'index'])->name('tenant.entitlements');
    Route::get('tenant/auto-reply', [TenantController::class, 'autoReply'])->name('tenant.auto-reply');
    /*
    | Developer: API keys, webhook endpoints, delivery log.
    */
    Route::middleware('can:'.Permission::DeveloperView->value)->prefix('developer')->name('developer.')->group(function () {
        Route::get('/', [DeveloperController::class, 'overview'])->name('overview');
        Route::get('api-keys', [DeveloperController::class, 'keys'])->name('keys');
        Route::get('webhooks', [DeveloperController::class, 'endpoints'])->name('webhooks');
        Route::get('deliveries', [DeveloperController::class, 'deliveries'])->name('deliveries');
    });
    Route::middleware('can:'.Permission::DeveloperManage->value)->prefix('developer')->name('developer.')->group(function () {
        Route::post('api-keys', [DeveloperController::class, 'createKey'])->middleware('throttle:20,1')->name('keys.create');
        Route::delete('api-keys/{apiKey}', [DeveloperController::class, 'revokeKey'])->name('keys.revoke');
        Route::post('webhooks', [DeveloperController::class, 'createEndpoint'])->name('webhooks.create');
        Route::patch('webhooks/{endpoint}', [DeveloperController::class, 'updateEndpoint'])->name('webhooks.update');
        Route::delete('webhooks/{endpoint}', [DeveloperController::class, 'deleteEndpoint'])->name('webhooks.delete');
        Route::post('webhooks/{endpoint}/rotate-secret', [DeveloperController::class, 'rotateSecret'])->name('webhooks.rotate');
        Route::post('webhooks/{endpoint}/test', [DeveloperController::class, 'testEndpoint'])->middleware('throttle:20,1')->name('webhooks.test');
        Route::post('deliveries/{delivery}/resend', [DeveloperController::class, 'resend'])->middleware('throttle:60,1')->name('deliveries.resend');
    });

    /*
    | Integrations: connected stores (Shopify, WooCommerce) and the message each store event sends.
    */
    Route::middleware('can:'.Permission::IntegrationsView->value)->prefix('integrations')->name('integrations.')->group(function () {
        Route::get('/', [IntegrationController::class, 'index'])->name('index');
        Route::get('{integration}', [IntegrationController::class, 'show'])->whereUuid('integration')->name('show');
        Route::get('{integration}/events', [IntegrationController::class, 'events'])->whereUuid('integration')->name('events');
    });
    Route::middleware('can:'.Permission::IntegrationsManage->value)->prefix('integrations')->name('integrations.')->group(function () {
        Route::post('shopify/install', [IntegrationController::class, 'shopifyInstall'])->middleware('throttle:20,1')->name('shopify.install');
        Route::post('woocommerce', [IntegrationController::class, 'connectWooCommerce'])->middleware('throttle:20,1')->name('woocommerce.connect');
        Route::post('woocommerce/plugin-key', [IntegrationController::class, 'pluginKey'])->middleware('throttle:20,1')->name('woocommerce.plugin-key');
        Route::patch('{integration}', [IntegrationController::class, 'update'])->whereUuid('integration')->name('update');
        Route::delete('{integration}', [IntegrationController::class, 'destroy'])->whereUuid('integration')->name('destroy');
        Route::put('{integration}/rules/{event}', [IntegrationController::class, 'saveRule'])->whereUuid('integration')->name('rules.save');
        Route::post('{integration}/rules/{event}/test', [IntegrationController::class, 'testRule'])->whereUuid('integration')->middleware('throttle:10,1')->name('rules.test');
    });

    /*
    | Integrations › Meta conversion reporting (Conversions to Meta). Workspaces with the conversions flag only.
    */
    Route::middleware('can:'.Permission::IntegrationsView->value)->prefix('conversions')->name('conversions.')->group(function () {
        Route::get('/', [ConversionsController::class, 'show'])->name('show');
        Route::get('events', [ConversionsController::class, 'events'])->name('events');
        Route::get('test-chats', [ConversionsController::class, 'testChats'])->name('test-chats');
    });
    Route::middleware('can:'.Permission::IntegrationsManage->value)->prefix('conversions')->name('conversions.')->group(function () {
        Route::post('accounts/{account}/reporting', [ConversionsController::class, 'reporting'])->middleware('throttle:10,1,conversions-reporting')->name('reporting');
        Route::put('rules', [ConversionsController::class, 'saveRules'])->name('rules');
        Route::post('test-event', [ConversionsController::class, 'testEvent'])->middleware('throttle:10,1,conversions-test')->name('test-event');
    });

    /*
    | Chatbots & Flows: bots built on a canvas, tested, reviewed, published and switched on per number.
    | view = see, test, comment, analytics · manage = edit drafts · publish = publish, switch on/off, approve.
    */
    Route::middleware('can:'.Permission::ChatbotsView->value)->prefix('chatbots')->name('chatbots.')->group(function () {
        Route::get('/', [ChatbotController::class, 'index'])->name('index');
        Route::get('options', [ChatbotController::class, 'options'])->name('options');
        Route::get('templates', [ChatbotController::class, 'templates'])->name('templates');
        Route::get('secrets', [ChatbotController::class, 'secrets'])->name('secrets');
        Route::get('workspace', [ChatbotController::class, 'workspace'])->name('workspace');
        Route::get('snippets', [ChatbotController::class, 'snippets'])->name('snippets');
        Route::get('runs', [ChatbotRunsController::class, 'index'])->name('runs');
        Route::get('start-rules', [ChatbotController::class, 'startRules'])->name('start-rules');
        Route::get('welcome', [ChatbotWelcomeController::class, 'index'])->name('welcome');
        Route::get('forms', [FormController::class, 'index'])->name('forms.index');
        Route::get('forms/{form}', [FormController::class, 'show'])->whereUuid('form')->name('forms.show');
        Route::get('forms/{form}/submissions', [FormController::class, 'submissions'])->whereUuid('form')->name('forms.submissions');
        Route::post('start-rules/test', [ChatbotController::class, 'testStartRules'])->middleware('throttle:60,1')->name('start-rules.test');
        Route::get('runs/{session}', [ChatbotRunsController::class, 'show'])->whereUuid('session')->name('runs.show');
        Route::get('{flow}', [ChatbotController::class, 'show'])->whereUuid('flow')->name('show');
        Route::get('{flow}/analytics', [ChatbotController::class, 'analytics'])->whereUuid('flow')->name('analytics');
        Route::get('{flow}/history', [ChatbotController::class, 'history'])->whereUuid('flow')->name('history');
        Route::get('{flow}/revisions', [ChatbotController::class, 'revisions'])->whereUuid('flow')->name('revisions');
        Route::get('{flow}/revisions/{revision}', [ChatbotController::class, 'revision'])->whereUuid('flow')->whereNumber('revision')->name('revisions.show');
        Route::get('{flow}/versions/{version}', [ChatbotController::class, 'version'])->whereUuid('flow')->whereNumber('version')->name('versions.show');
        Route::get('{flow}/export', [ChatbotController::class, 'export'])->whereUuid('flow')->name('export');
        Route::post('{flow}/test', [ChatbotController::class, 'test'])->whereUuid('flow')->middleware('throttle:120,1')->name('test');
        Route::get('{flow}/comments', [ChatbotController::class, 'comments'])->whereUuid('flow')->name('comments');
        Route::post('{flow}/comments', [ChatbotController::class, 'addComment'])->whereUuid('flow')->middleware('throttle:60,1')->name('comments.add');
        Route::patch('{flow}/comments/{comment}', [ChatbotController::class, 'updateComment'])->whereUuid(['flow', 'comment'])->name('comments.update');
        Route::delete('{flow}/comments/{comment}', [ChatbotController::class, 'deleteComment'])->whereUuid(['flow', 'comment'])->name('comments.delete');
    });
    Route::middleware('can:'.Permission::ChatbotsManage->value)->prefix('chatbots')->name('chatbots.')->group(function () {
        Route::post('/', [ChatbotController::class, 'store'])->name('store');
        Route::post('import', [ChatbotController::class, 'import'])->middleware('throttle:20,1')->name('import');
        Route::put('secrets', [ChatbotController::class, 'saveSecret'])->middleware('throttle:30,1')->name('secrets.save');
        Route::delete('secrets/{name}', [ChatbotController::class, 'deleteSecret'])->name('secrets.delete');
        Route::put('workspace', [ChatbotController::class, 'saveWorkspace'])->name('workspace.save');
        Route::put('start-rules/order', [ChatbotController::class, 'orderStartRules'])->name('start-rules.order');
        Route::post('forms', [FormController::class, 'store'])->middleware('throttle:30,1')->name('forms.store');
        Route::patch('forms/{form}', [FormController::class, 'update'])->whereUuid('form')->middleware('throttle:60,1')->name('forms.update');
        Route::post('forms/{form}/refresh', [FormController::class, 'refresh'])->whereUuid('form')->middleware('throttle:30,1')->name('forms.refresh');
        Route::put('snippets', [ChatbotController::class, 'saveSnippet'])->name('snippets.save');
        Route::delete('snippets/{snippet}', [ChatbotController::class, 'deleteSnippet'])->whereUuid('snippet')->name('snippets.delete');
        Route::patch('{flow}', [ChatbotController::class, 'update'])->whereUuid('flow')->name('update');
        Route::delete('{flow}', [ChatbotController::class, 'destroy'])->whereUuid('flow')->name('destroy');
        Route::post('{flow}/duplicate', [ChatbotController::class, 'duplicate'])->whereUuid('flow')->name('duplicate');
        Route::post('{flow}/archive', [ChatbotController::class, 'archive'])->whereUuid('flow')->name('archive');
        Route::post('{flow}/review', [ChatbotController::class, 'review'])->whereUuid('flow')->name('review');
    });
    Route::middleware('can:'.Permission::ChatbotsPublish->value)->prefix('chatbots')->name('chatbots.')->group(function () {
        Route::post('{flow}/publish', [ChatbotController::class, 'publish'])->whereUuid('flow')->name('publish');
        Route::put('welcome/{phoneNumber}', [ChatbotWelcomeController::class, 'update'])->middleware('throttle:30,1')->name('welcome.update');
        Route::post('forms/{form}/publish', [FormController::class, 'publish'])->whereUuid('form')->middleware('throttle:20,1')->name('forms.publish');
        Route::delete('forms/{form}', [FormController::class, 'destroy'])->whereUuid('form')->name('forms.destroy');
        Route::post('{flow}/activate', [ChatbotController::class, 'activate'])->whereUuid('flow')->name('activate');
        Route::delete('start-rules/{flow}', [ChatbotController::class, 'removeStartRule'])->whereUuid('flow')->name('start-rules.remove');
        Route::post('{flow}/versions/{version}/restore', [ChatbotController::class, 'restore'])->whereUuid('flow')->whereNumber('version')->name('versions.restore');
        Route::post('{flow}/webhook', [ChatbotController::class, 'webhookToken'])->whereUuid('flow')->name('webhook');
    });

    Route::get('tenant/inbox-settings', [InboxToolsController::class, 'inboxSettings'])->name('tenant.inbox-settings');
    Route::get('tenant/inbox-settings/check', [InboxToolsController::class, 'checkTime'])->name('tenant.inbox-settings.check');
    Route::get('inbox/hours-status', [InboxToolsController::class, 'hoursStatus'])->name('inbox.hours-status');
    Route::get('tenant/feedback', [FeedbackController::class, 'show'])->middleware('can:'.Permission::SettingsView->value)->name('tenant.feedback');
    Route::put('tenant/feedback', [FeedbackController::class, 'update'])->middleware('can:'.Permission::SettingsManage->value)->name('tenant.feedback.update');
    Route::get('analytics/feedback', [FeedbackController::class, 'report'])->middleware('can:'.Permission::AnalyticsView->value)->name('analytics.feedback');
    // The reply promise and the weekly missed-leads report (3.3, A3).
    // Flag for review and the weekly resolution review: people who manage the inbox (3.5).
    Route::post('resolutions/{resolution}/flag', [ResolutionController::class, 'flag'])->whereUuid('resolution')->middleware('can:'.Permission::InboxAssign->value)->name('resolutions.flag');
    Route::get('resolutions/review', [ResolutionController::class, 'review'])->middleware('can:'.Permission::InboxAssign->value)->name('resolutions.review');
    Route::get('tenant/reply-promise', [ReplyPromiseController::class, 'show'])->middleware('can:'.Permission::InboxView->value)->name('tenant.reply-promise');
    Route::put('tenant/reply-promise', [ReplyPromiseController::class, 'update'])->middleware('can:'.Permission::SettingsManage->value)->name('tenant.reply-promise.update');
    Route::get('conversations/{conversation}/wait-alerts', [ReplyPromiseController::class, 'alerts'])->middleware('can:'.Permission::InboxView->value)->name('conversations.wait-alerts');
    Route::get('reports/missed-leads', [ReplyPromiseController::class, 'report'])->middleware('can:'.Permission::AnalyticsView->value)->name('reports.missed-leads');
    Route::put('reports/missed-leads/baseline', [ReplyPromiseController::class, 'baseline'])->middleware('can:'.Permission::SettingsManage->value)->name('reports.missed-leads.baseline');
    Route::get('tenant/followups', [FollowUpController::class, 'show'])->middleware('can:'.Permission::SettingsView->value)->name('tenant.followups');
    Route::put('tenant/followups', [FollowUpController::class, 'update'])->middleware('can:'.Permission::SettingsManage->value)->name('tenant.followups.update');
    Route::put('tenant/inbox-settings', [InboxToolsController::class, 'updateInboxSettings'])
        ->middleware('can:'.Permission::SettingsManage->value)->name('tenant.inbox-settings.update');
    Route::put('tenant/auto-reply', [TenantController::class, 'updateAutoReply'])
        ->middleware('can:'.Permission::SettingsManage->value)->name('tenant.auto-reply.update');

    Route::get('roles', [RoleController::class, 'index'])
        ->middleware('can:'.Permission::TeamView->value)->name('roles.index');
    // Roles and permissions (batch 6, item 13): the editor's catalog, custom roles, phone visibility.
    Route::get('roles/catalog', [RoleController::class, 'catalog'])->middleware('can:'.Permission::TeamView->value)->name('roles.catalog');
    Route::middleware('can:'.Permission::TeamManage->value)->group(function () {
        Route::post('roles', [RoleController::class, 'store'])->name('roles.store');
        Route::put('roles/{role}', [RoleController::class, 'update'])->whereUuid('role')->name('roles.update');
        Route::delete('roles/{role}', [RoleController::class, 'destroy'])->whereUuid('role')->name('roles.destroy');
        Route::put('team/privacy', [RoleController::class, 'privacy'])->name('team.privacy');
    });

    Route::prefix('team')->name('team.')->group(function () {
        Route::get('members', [TeamMemberController::class, 'index'])
            ->middleware('can:'.Permission::TeamView->value)->name('members.index');
        Route::patch('members/{member}', [TeamMemberController::class, 'update'])
            ->middleware('can:'.Permission::TeamManage->value)->name('members.update');
        Route::delete('members/{member}', [TeamMemberController::class, 'destroy'])
            ->middleware('can:'.Permission::TeamManage->value)->name('members.destroy');

        Route::get('invitations', [InvitationController::class, 'index'])
            ->middleware('can:'.Permission::TeamView->value)->name('invitations.index');
        Route::post('invitations', [InvitationController::class, 'store'])
            ->middleware('can:'.Permission::TeamManage->value)->name('invitations.store');
        Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])
            ->middleware('can:'.Permission::TeamManage->value)->name('invitations.destroy');
    });

    Route::get('audit-logs', [AuditLogController::class, 'index'])
        ->middleware('can:'.Permission::AuditView->value)->name('audit-logs.index');

    /*
    | WhatsApp channels (Phase 2)
    */
    Route::prefix('whatsapp')->name('whatsapp.')->group(function () {
        Route::middleware('can:'.Permission::ChannelsManage->value)->group(function () {
            Route::post('signups', [SignupController::class, 'store'])->middleware('throttle:10,1')->name('signups.store');
            Route::get('signups/{attempt}', [SignupController::class, 'show'])->name('signups.show');
            Route::post('signups/{attempt}/complete', [SignupController::class, 'complete'])->middleware('throttle:10,1')->name('signups.complete');
            Route::post('signups/{attempt}/cancel', [SignupController::class, 'cancel'])->name('signups.cancel');
            Route::post('accounts/{account}/refresh', [WhatsAppAccountController::class, 'refresh'])->middleware('throttle:6,1')->name('accounts.refresh');
            Route::post('accounts/{account}/webhooks', [WhatsAppAccountController::class, 'reconnectWebhooks'])->middleware('throttle:6,1,wa-webhooks')->name('accounts.webhooks');
            Route::post('accounts/{account}/numbers/{number}/register', [WhatsAppAccountController::class, 'registerNumber'])->middleware('throttle:6,1,wa-register')->name('accounts.numbers.register');
            Route::post('accounts/{account}/marketing-messages', [WhatsAppAccountController::class, 'enrollMarketingMessages'])->middleware('throttle:6,1')->name('accounts.marketing-messages');
            Route::delete('accounts/{account}', [WhatsAppAccountController::class, 'destroy'])->name('accounts.destroy');
        });

        Route::get('accounts', [WhatsAppAccountController::class, 'index'])
            ->middleware('can:'.Permission::ChannelsView->value)->name('accounts.index');
    });

    // Scoped to the member's granted numbers (owners/admins: all).
    Route::get('phone-numbers', [PhoneNumberController::class, 'index'])->name('phone-numbers.index');
    Route::get('phone-numbers/{phoneNumber}', [PhoneNumberController::class, 'show'])->name('phone-numbers.show');
    // Settings › Numbers › the workspace's own WhatsApp @username, per number (Owners and Admins change it).
    Route::middleware('can:'.Permission::ChannelsView->value)->group(function () {
        Route::get('phone-numbers/{phoneNumber}/username', [BusinessUsernameController::class, 'show'])->middleware('throttle:30,1,wa-username-show')->name('phone-numbers.username.show');
        Route::get('phone-numbers/{phoneNumber}/username/suggestions', [BusinessUsernameController::class, 'suggestions'])->middleware('throttle:30,1,wa-username-suggest')->name('phone-numbers.username.suggestions');
        Route::post('phone-numbers/{phoneNumber}/username/check', [BusinessUsernameController::class, 'check'])->middleware('throttle:120,1,wa-username-check')->name('phone-numbers.username.check');
        Route::post('phone-numbers/{phoneNumber}/username', [BusinessUsernameController::class, 'store'])->middleware('throttle:10,1,wa-username-change')->name('phone-numbers.username.store');
        Route::delete('phone-numbers/{phoneNumber}/username', [BusinessUsernameController::class, 'destroy'])->middleware('throttle:10,1,wa-username-change')->name('phone-numbers.username.destroy');
    });
    Route::get('phone-numbers/{phoneNumber}/quality', [PhoneNumberController::class, 'quality'])
        ->middleware('can:'.Permission::ChannelsView->value)->name('phone-numbers.quality');
    // Channels → links and QR codes, website buttons (batch 5, item 2).
    Route::get('wa-links', [WaLinkController::class, 'index'])->middleware('can:'.Permission::ChannelsView->value)->name('wa-links.index');
    Route::middleware('can:'.Permission::ChannelsManage->value)->group(function () {
        Route::post('wa-links', [WaLinkController::class, 'store'])->middleware('throttle:60,1')->name('wa-links.store');
        Route::patch('wa-links/{waLink}', [WaLinkController::class, 'update'])->name('wa-links.update');
        Route::delete('wa-links/{waLink}', [WaLinkController::class, 'destroy'])->name('wa-links.destroy');
    });
    Route::get('phone-numbers/{phoneNumber}/profile-checklist', [PhoneNumberController::class, 'profileChecklist'])
        ->middleware(['can:'.Permission::ChannelsView->value, 'throttle:30,1,wa-profile-checklist'])->name('phone-numbers.profile-checklist');

    Route::middleware('can:'.Permission::TeamManage->value)->group(function () {
        Route::get('team/members/{member}/numbers', [PhoneNumberController::class, 'grants'])->name('team.members.numbers');
        Route::put('team/members/{member}/numbers', [PhoneNumberController::class, 'updateGrants'])->name('team.members.numbers.update');
    });

    /*
    | Message templates (Phase 4): mirrored from Meta per WhatsApp Business Account
    */
    Route::middleware('can:'.Permission::TemplatesView->value)->group(function () {
        Route::get('templates', [TemplateController::class, 'index'])->name('templates.index');
        Route::get('templates/{template}', [TemplateController::class, 'show'])->name('templates.show');
        Route::post('templates/sync', [TemplateController::class, 'sync'])->middleware('throttle:12,1')->name('templates.sync');
    });
    Route::post('templates', [TemplateController::class, 'store'])
        ->middleware(['can:'.Permission::TemplatesSubmit->value, 'throttle:30,1'])->name('templates.store');
    Route::patch('templates/{template}', [TemplateController::class, 'update'])
        ->middleware(['can:'.Permission::TemplatesSubmit->value, 'throttle:30,1'])->name('templates.update');
    Route::delete('templates/{template}', [TemplateController::class, 'destroy'])
        ->middleware('can:'.Permission::TemplatesCreate->value)->name('templates.destroy');

    /*
    | Billing (Batch 6): plan, invoice details, invoices. Every money action opens a Stripe-hosted page
    | (Checkout or the Customer Portal); the plan changes when Stripe's webhook confirms it.
    */
    Route::middleware('can:'.Permission::BillingView->value)->group(function () {
        Route::get('billing', [BillingController::class, 'show'])->name('billing.show');
        Route::get('billing/summary', [BillingController::class, 'show'])->name('billing.summary');
        Route::get('billing/invoices', [BillingController::class, 'invoices'])->name('billing.invoices');
        Route::get('billing/invoices/{invoice}/pdf', [BillingController::class, 'invoicePdf'])->middleware('throttle:30,1')->name('billing.invoices.pdf');
        Route::get('billing/payment-method', [BillingController::class, 'paymentMethod'])->name('billing.payment-method');
        Route::get('billing/payments', [BillingController::class, 'payments'])->name('billing.payments');
    });
    Route::middleware(['can:'.Permission::BillingManage->value, 'throttle:40,1'])->group(function () {
        Route::put('billing/details', [BillingController::class, 'updateDetails'])->name('billing.details');
        Route::post('billing/checkout', [BillingController::class, 'checkout'])->name('billing.checkout');
        Route::post('billing/portal', [BillingController::class, 'portal'])->name('billing.portal');
        Route::post('billing/return', [BillingController::class, 'confirmReturn'])->name('billing.return');
        Route::post('billing/switch-to-free', [BillingController::class, 'switchToFree'])->name('billing.switch-to-free');
    });

    /*
    | Compliance: consent ledger, opt-out keywords, retention, policy checks
    */
    Route::middleware('can:'.Permission::ComplianceView->value)->group(function () {
        Route::get('compliance/overview', [ComplianceController::class, 'overview'])->name('compliance.overview');
        Route::get('compliance/settings', [ComplianceController::class, 'settings'])->name('compliance.settings');
        Route::get('compliance/consent-events', [ComplianceController::class, 'consentEvents'])->name('compliance.consent-events');
        Route::get('compliance/consent-events/export', [ComplianceController::class, 'exportConsentEvents'])
            ->middleware('throttle:20,1')->name('compliance.consent-events.export');
    });
    Route::put('compliance/settings', [ComplianceController::class, 'updateSettings'])
        ->middleware('can:'.Permission::ComplianceManage->value)->name('compliance.settings.update');
    Route::post('conversations/{conversation}/consent-request', [ComplianceController::class, 'requestConsent'])
        ->middleware(['can:'.Permission::InboxReply->value, 'throttle:60,1'])->name('conversations.consent-request');

    /*
    | Campaigns (broadcasts) and analytics
    */
    Route::middleware('can:'.Permission::CampaignsView->value)->group(function () {
        Route::get('campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
        Route::get('campaigns/audience', [CampaignController::class, 'audience'])->name('campaigns.audience');
        Route::get('campaigns/{campaign}', [CampaignController::class, 'show'])->name('campaigns.show');
        Route::get('campaigns/{campaign}/recipients', [CampaignController::class, 'recipients'])->name('campaigns.recipients');
        Route::get('campaigns/{campaign}/export', [CampaignController::class, 'export'])->middleware('throttle:20,1')->name('campaigns.export');
        Route::post('campaigns/preview', [CampaignController::class, 'preview'])->name('campaigns.preview');
    });
    Route::middleware('can:'.Permission::CampaignsCreate->value)->group(function () {
        Route::post('campaigns', [CampaignController::class, 'store'])->name('campaigns.store');
        Route::patch('campaigns/{campaign}', [CampaignController::class, 'update'])->name('campaigns.update');
        Route::delete('campaigns/{campaign}', [CampaignController::class, 'destroy'])->name('campaigns.destroy');
        Route::post('campaigns/{campaign}/duplicate', [CampaignController::class, 'duplicate'])->name('campaigns.duplicate');
    });
    Route::middleware(['can:'.Permission::CampaignsSend->value, 'throttle:30,1'])->group(function () {
        Route::post('campaigns/{campaign}/launch', [CampaignController::class, 'launch'])->name('campaigns.launch');
        Route::post('campaigns/{campaign}/cancel', [CampaignController::class, 'cancel'])->name('campaigns.cancel');
        Route::post('campaigns/{campaign}/pause', [CampaignController::class, 'pause'])->name('campaigns.pause');
        Route::post('campaigns/{campaign}/resume', [CampaignController::class, 'resume'])->name('campaigns.resume');
        Route::post('campaigns/{campaign}/send-rest', [CampaignController::class, 'sendRest'])->name('campaigns.send-rest');
    });
    Route::get('analytics/overview', [AnalyticsController::class, 'overview'])
        ->middleware('can:'.Permission::AnalyticsView->value)->name('analytics.overview');
    Route::get('analytics/response-times', [AnalyticsController::class, 'responseTimes'])
        ->middleware('can:'.Permission::AnalyticsView->value)->name('analytics.response-times');

    // Analytics → Marketing (Growth Hub, CN-01): Owner and Admin; agents have no access.
    Route::middleware('can:'.Permission::GrowthView->value)->prefix('analytics/marketing')->name('analytics.marketing.')->group(function () {
        Route::get('overview', [MarketingController::class, 'overview'])->name('overview');
        Route::get('sources', [MarketingController::class, 'sources'])->name('sources');
        Route::get('campaigns', [MarketingController::class, 'campaigns'])->name('campaigns');
        Route::get('funnel', [MarketingController::class, 'funnel'])->name('funnel');
        Route::get('trend', [MarketingController::class, 'trend'])->name('trend');
        Route::get('stage-mapping', [MarketingController::class, 'mapping'])->name('stage-mapping');
        Route::get('export', [MarketingController::class, 'export'])->middleware('throttle:20,1')->name('export');
        Route::put('stage-mapping', [MarketingController::class, 'updateMapping'])
            ->middleware('can:'.Permission::GrowthManage->value)->name('stage-mapping.update');
    });

    /*
    | Growth Hub (R1): source evidence for a CRM contact. Behind the per-workspace flag.
    */
    Route::middleware('can:'.Permission::InboxView->value)->group(function () {
        Route::get('growth/leads', [LeadController::class, 'index'])->name('growth.leads.index');
        Route::get('growth/leads/summary', [LeadController::class, 'summary'])->name('growth.leads.summary');
    });
    Route::middleware('can:'.Permission::GrowthView->value)->group(function () {
        Route::get('growth/leads/unmatched-clicks', [LeadController::class, 'unmatchedClicks'])->name('growth.leads.unmatched');
        Route::get('growth/meta-ads', [MetaAdController::class, 'index'])->name('growth.meta-ads.index');
        // Meta conversions per ad (Conversions to Meta; workspaces with the conversions flag only, 404 otherwise).
        Route::get('growth/conversions', [ConversionsController::class, 'results'])->name('growth.conversions');
        Route::get('growth/leads/export', [LeadController::class, 'export'])
            ->middleware(['can:'.Permission::ContactsExport->value, 'throttle:20,1'])->name('growth.leads.export');
    });
    Route::put('growth/meta-ads/{ad}', [MetaAdController::class, 'update'])
        ->middleware('can:'.Permission::GrowthManage->value)->whereUuid('ad')->name('growth.meta-ads.update');
    // Tracking Setup › Websites: read with growth.view, change with growth.manage.
    Route::middleware('can:'.Permission::GrowthView->value)->group(function () {
        Route::get('growth/sites', [SiteController::class, 'index'])->name('growth.sites.index');
        Route::get('growth/sites/{site}', [SiteController::class, 'show'])->whereUuid('site')->name('growth.sites.show');
        Route::get('growth/sites/{site}/health', [SiteController::class, 'health'])->whereUuid('site')->name('growth.sites.health');
        Route::get('growth/sites/{site}/test', [SiteController::class, 'test'])->whereUuid('site')->name('growth.sites.test');
    });
    Route::middleware('can:'.Permission::GrowthManage->value)->group(function () {
        Route::post('growth/sites', [SiteController::class, 'store'])->middleware('throttle:20,1')->name('growth.sites.store');
        Route::patch('growth/sites/{site}', [SiteController::class, 'update'])->whereUuid('site')->name('growth.sites.update');
        Route::delete('growth/sites/{site}', [SiteController::class, 'destroy'])->whereUuid('site')->name('growth.sites.destroy');
        Route::post('growth/sites/{site}/verification-session', [SiteController::class, 'verification'])->whereUuid('site')->middleware('throttle:30,1')->name('growth.sites.verification');
        Route::post('growth/sites/{site}/test-session', [SiteController::class, 'startTest'])->whereUuid('site')->middleware('throttle:30,1')->name('growth.sites.test-session');
    });
    // Growth Hub › Sales and Analytics › Sales & Revenue (Engagement Plan step D): store orders matched to chats.
    Route::middleware('can:'.Permission::GrowthView->value)->group(function () {
        Route::get('growth/sales', [SalesController::class, 'index'])->name('growth.sales.index');
        Route::get('growth/sales/{order}', [SalesController::class, 'show'])->whereUuid('order')->name('growth.sales.show');
    });
    Route::post('growth/sales/{order}/review', [SalesController::class, 'review'])
        ->middleware('can:'.Permission::GrowthManage->value)->whereUuid('order')->name('growth.sales.review');
    Route::get('contacts/{contact}/orders', [SalesController::class, 'forContact'])
        ->middleware('can:'.Permission::InboxView->value)->whereUuid('contact')->name('contacts.orders');
    Route::get('analytics/sales', SalesAnalyticsController::class)
        ->middleware('can:'.Permission::AnalyticsView->value)->name('analytics.sales');

    Route::get('growth/leads/{contact}/evidence', LeadEvidenceController::class)
        ->middleware('can:'.Permission::GrowthView->value)->whereUuid('contact')->name('growth.leads.evidence');

    /*
    | Contacts & CRM: tags, custom fields, segments, import / export
    */
    Route::middleware('can:'.Permission::ContactsView->value)->group(function () {
        Route::get('tags', [CrmController::class, 'tags'])->name('tags.index');
        Route::get('contact-fields', [CrmController::class, 'fields'])->name('contact-fields.index');
        Route::get('segments', [CrmController::class, 'segmentsIndex'])->name('segments.index');
        Route::post('segments/preview', [CrmController::class, 'previewSegment'])->name('segments.preview');
        Route::get('segments/{segment}/activity', [CrmController::class, 'segmentActivity'])->name('segments.activity');
    });
    // Pipeline stages and stage history (CN-01): every change is logged.
    Route::middleware('can:'.Permission::ContactsView->value)->group(function () {
        Route::get('crm/stages', [StageController::class, 'index'])->name('crm.stages.index');
        Route::get('crm/pipeline', [PipelineController::class, 'show'])->name('crm.pipeline.show');
        Route::get('contacts/phone-check', [ContactReviewController::class, 'phoneCheck'])->name('contacts.phone-check');
        Route::get('contacts/{contact}/stage-history', [StageController::class, 'history'])->whereUuid('contact')->name('contacts.stage-history');
    });
    Route::middleware('can:'.Permission::ContactsUpdate->value)->group(function () {
        Route::post('contacts/{contact}/stage', [StageController::class, 'move'])->whereUuid('contact')->name('contacts.stage');
    });
    Route::middleware('can:'.Permission::SettingsManage->value)->group(function () {
        Route::put('crm/pipeline', [PipelineController::class, 'update'])->name('crm.pipeline.update');
        // Contacts to review after the phone clean-up (handoff VIII.2).
        Route::get('contacts/reviews', [ContactReviewController::class, 'index'])->name('contacts.reviews.index');
        Route::post('contacts/reviews/{review}/merge', [ContactReviewController::class, 'merge'])->whereUuid('review')->name('contacts.reviews.merge');
        Route::post('contacts/reviews/{review}/keep', [ContactReviewController::class, 'keep'])->whereUuid('review')->name('contacts.reviews.keep');
        // Settings › Contact fields: Owners and Admins (handoff VI.3).
        Route::post('contact-fields', [CrmController::class, 'storeField'])->name('contact-fields.store');
        Route::put('contact-fields/order', [CrmController::class, 'reorderFields'])->name('contact-fields.reorder');
        Route::patch('contact-fields/{field}', [CrmController::class, 'updateField'])->name('contact-fields.update');
        Route::delete('contact-fields/{field}', [CrmController::class, 'destroyField'])->name('contact-fields.destroy');
        Route::post('crm/stages', [StageController::class, 'store'])->name('crm.stages.store');
        Route::post('crm/stages/suggested', [StageController::class, 'suggest'])->name('crm.stages.suggest');
        Route::put('crm/stages/order', [StageController::class, 'reorder'])->name('crm.stages.reorder');
        Route::patch('crm/stages/{stage}', [StageController::class, 'update'])->whereUuid('stage')->name('crm.stages.update');
        Route::delete('crm/stages/{stage}', [StageController::class, 'destroy'])->whereUuid('stage')->name('crm.stages.destroy');
        Route::post('crm/stages/{stage}/restore', [StageController::class, 'restore'])->whereUuid('stage')->name('crm.stages.restore');
    });
    Route::middleware('can:'.Permission::ContactsUpdate->value)->group(function () {
        Route::post('tags', [CrmController::class, 'storeTag'])->name('tags.store');
        Route::delete('tags/{tag}', [CrmController::class, 'destroyTag'])->name('tags.destroy');
        Route::post('contacts/bulk-tag', [CrmController::class, 'bulkTag'])->name('contacts.bulk-tag');
        Route::post('contacts/bulk-edit', [CrmController::class, 'bulkEdit'])->middleware('throttle:30,1')->name('contacts.bulk-edit');
        Route::post('segments', [CrmController::class, 'storeSegment'])->name('segments.store');
        Route::patch('segments/{segment}', [CrmController::class, 'updateSegment'])->name('segments.update');
        Route::delete('segments/{segment}', [CrmController::class, 'destroySegment'])->name('segments.destroy');
        Route::post('segments/{segment}/follow-ups', [CrmController::class, 'segmentFollowUps'])->middleware('throttle:10,1')->name('segments.follow-ups');
    });
    Route::post('contacts/import', [CrmController::class, 'import'])
        ->middleware(['can:'.Permission::ContactsImport->value, 'throttle:20,1'])->name('contacts.import');
    Route::get('contacts/export/count', [CrmController::class, 'exportCount'])
        ->middleware(['can:'.Permission::ContactsExport->value, 'throttle:60,1'])->name('contacts.export.count');
    Route::get('contacts/export', [CrmController::class, 'export'])
        ->middleware(['can:'.Permission::ContactsExport->value, 'throttle:20,1'])->name('contacts.export');

    /*
    | Messaging (Phase 3): contacts, team inbox, sending, media
    */
    Route::middleware('can:'.Permission::ContactsView->value)->group(function () {
        Route::get('contacts', [ContactController::class, 'index'])->name('contacts.index');
        Route::get('contacts/count', [ContactController::class, 'count'])->name('contacts.count');
        Route::get('contacts/funnel', [ContactController::class, 'funnel'])->name('contacts.funnel');
        Route::get('contacts/{contact}', [ContactController::class, 'show'])->whereUuid('contact')->name('contacts.show');
    });
    Route::post('contacts', [ContactController::class, 'store'])->middleware('can:'.Permission::ContactsCreate->value)->name('contacts.store');
    Route::patch('contacts/{contact}', [ContactController::class, 'update'])->middleware('can:'.Permission::ContactsUpdate->value)->name('contacts.update');
    Route::get('contacts/{contact}/changes', [ContactController::class, 'changes'])->whereUuid('contact')->middleware('can:'.Permission::ContactsView->value)->name('contacts.changes');
    Route::get('contacts/{contact}/conversations', [ContactController::class, 'conversations'])->whereUuid('contact')->middleware('can:'.Permission::ContactsView->value)->name('contacts.conversations');
    Route::get('contacts/{contact}/duplicates', [ContactController::class, 'duplicates'])->whereUuid('contact')->middleware('can:'.Permission::ContactsView->value)->name('contacts.duplicates');
    Route::get('contacts/{contact}/consent-history', [ContactController::class, 'consentHistory'])->middleware('can:'.Permission::ContactsView->value)->name('contacts.consent-history');
    // Contact timeline and enquiries (batch 6a, item 0).
    Route::get('contacts/{contact}/timeline', [TimelineController::class, 'timeline'])->middleware('can:'.Permission::ContactsView->value)->name('contacts.timeline');
    Route::get('contacts/{contact}/enquiries', [TimelineController::class, 'enquiries'])->middleware('can:'.Permission::ContactsView->value)->name('contacts.enquiries');
    Route::post('contacts/{contact}/enquiries', [TimelineController::class, 'startEnquiry'])->middleware(['can:'.Permission::ContactsUpdate->value, 'throttle:30,1'])->name('contacts.enquiries.start');
    // Enquiries board, the enquiry card and next steps (3.3, B1).
    Route::get('crm/sync', [CrmSyncController::class, 'show'])->middleware('can:'.Permission::ContactsView->value)->name('crm.sync');
    Route::put('crm/sync', [CrmSyncController::class, 'update'])->middleware('can:'.Permission::SettingsManage->value)->name('crm.sync.update');
    Route::get('enquiries/board', [EnquiryController::class, 'board'])->middleware('can:'.Permission::ContactsView->value)->name('enquiries.board');
    Route::get('enquiries/{enquiry}', [EnquiryController::class, 'show'])->whereUuid('enquiry')->middleware('can:'.Permission::ContactsView->value)->name('enquiries.show');
    Route::patch('enquiries/{enquiry}', [EnquiryController::class, 'update'])->whereUuid('enquiry')->middleware('can:'.Permission::ContactsUpdate->value)->name('enquiries.update');
    Route::post('contacts/{contact}/current-enquiry', [EnquiryController::class, 'setCurrent'])->whereUuid('contact')->middleware('can:'.Permission::ContactsUpdate->value)->name('contacts.current-enquiry');
    Route::get('contacts/{contact}/next-steps', [EnquiryController::class, 'steps'])->whereUuid('contact')->middleware('can:'.Permission::ContactsView->value)->name('contacts.next-steps');
    Route::post('contacts/{contact}/next-steps', [EnquiryController::class, 'addStep'])->whereUuid('contact')->middleware('can:'.Permission::ContactsUpdate->value)->name('contacts.next-steps.store');
    Route::get('next-steps', [EnquiryController::class, 'allSteps'])->middleware('can:'.Permission::ContactsView->value)->name('next-steps.index');
    Route::patch('next-steps/{step}', [EnquiryController::class, 'updateStep'])->whereUuid('step')->middleware('can:'.Permission::ContactsUpdate->value)->name('next-steps.update');
    Route::get('tenant/enquiry-settings', [TimelineController::class, 'settings'])->middleware('can:'.Permission::SettingsView->value)->name('tenant.enquiry-settings');
    Route::put('tenant/enquiry-settings', [TimelineController::class, 'updateSettings'])->middleware('can:'.Permission::SettingsManage->value)->name('tenant.enquiry-settings.update');
    Route::post('contacts/{contact}/consent', [ContactController::class, 'consent'])->middleware('can:'.Permission::ContactsUpdate->value)->name('contacts.consent');

    Route::middleware('can:'.Permission::InboxView->value)->group(function () {
        Route::get('conversations', [ConversationController::class, 'index'])->name('conversations.index');
        Route::get('inbox/teams', [InboxTeamController::class, 'index'])->name('inbox.teams.index');
        Route::post('inbox/teams', [InboxTeamController::class, 'store'])->name('inbox.teams.store');
        Route::put('inbox/teams/{team}', [InboxTeamController::class, 'update'])->whereUuid('team')->name('inbox.teams.update');
        Route::delete('inbox/teams/{team}', [InboxTeamController::class, 'destroy'])->whereUuid('team')->name('inbox.teams.destroy');
        Route::get('conversations/counts', [ConversationController::class, 'counts'])->name('conversations.counts');
        // Available / Away (handoff II.3).
        Route::get('me/availability', [PresenceController::class, 'show'])->name('me.availability');
        Route::put('me/availability', [PresenceController::class, 'update'])->name('me.availability.update');
        Route::post('me/activity', [PresenceController::class, 'activity'])->middleware('throttle:30,1')->name('me.activity');
        Route::get('team/availability', [PresenceController::class, 'team'])->name('team.availability');
        Route::post('me/crm-usage', [PresenceController::class, 'usage'])->middleware('throttle:60,1')->name('me.crm-usage');
        Route::get('analytics/pilot-measures', [PresenceController::class, 'pilotMeasures'])->name('analytics.pilot-measures');
        Route::get('inbox/health', [ConversationController::class, 'health'])->name('inbox.health');
        Route::get('conversations/{conversation}', [ConversationController::class, 'show'])->name('conversations.show');
        Route::get('conversations/{conversation}/notes', [InboxToolsController::class, 'notes'])->name('conversations.notes');
        Route::get('canned-responses', [InboxToolsController::class, 'cannedResponses'])->name('canned-responses.index');
        Route::get('notifications', [InboxToolsController::class, 'notifications'])->name('notifications.index');
        Route::post('notifications/read', [InboxToolsController::class, 'readNotifications'])->name('notifications.read');
        Route::get('dashboard/summary', [InboxToolsController::class, 'dashboard'])->name('dashboard.summary');
        Route::patch('conversations/{conversation}', [ConversationController::class, 'update'])->name('conversations.update');
        Route::put('conversations/{conversation}/deal', [ConversationController::class, 'pinDeal'])->name('conversations.pin-deal');
        Route::get('conversations/{conversation}/assignees', [ConversationController::class, 'assignees'])->name('conversations.assignees');
        Route::post('conversations/{conversation}/read', [ConversationController::class, 'read'])->name('conversations.read');
        Route::post('conversations/{conversation}/unread', [ConversationController::class, 'unread'])->name('conversations.unread');
        Route::get('conversations/{conversation}/events', [ConversationController::class, 'events'])->name('conversations.events');
        Route::post('conversations/{conversation}/typing', [ConversationController::class, 'typing'])->middleware('throttle:60,1')->name('conversations.typing');
        Route::get('conversations/{conversation}/messages', [MessageController::class, 'index'])->name('conversations.messages.index');
        // The Resolved tab: one row per closure (3.5).
        Route::get('resolutions', [ResolutionController::class, 'index'])->name('resolutions.index');
        Route::get('media/{media}', [MediaController::class, 'show'])->name('media.show');
    });

    Route::middleware(['can:'.Permission::InboxReply->value, 'throttle:messaging'])->group(function () {
        Route::post('conversations/{conversation}/messages', [MessageController::class, 'store'])->name('conversations.messages.store');
        Route::post('conversations/{conversation}/request-phone', [MessageController::class, 'requestPhone'])->name('conversations.request-phone');
        Route::post('conversations/{conversation}/messages/{message}/retry', [MessageController::class, 'retry'])->whereUuid('message')->name('conversations.messages.retry');
        Route::post('conversations/{conversation}/bot/take-over', [ConversationController::class, 'takeOver'])->name('conversations.bot.take-over');
        Route::post('conversations/{conversation}/bot/hand-back', [ConversationController::class, 'handBack'])->name('conversations.bot.hand-back');
        Route::post('conversations/{conversation}/notes', [InboxToolsController::class, 'addNote'])->name('conversations.notes.store');
        Route::post('conversations/{conversation}/snooze', [InboxToolsController::class, 'snooze'])->name('conversations.snooze');
        Route::delete('conversations/{conversation}/snooze', [InboxToolsController::class, 'unsnooze'])->name('conversations.unsnooze');
        Route::post('canned-responses', [InboxToolsController::class, 'saveCannedResponse'])->name('canned-responses.store');
        Route::put('canned-responses/{cannedResponse}', [InboxToolsController::class, 'saveCannedResponse'])->name('canned-responses.update');
        Route::delete('canned-responses/{cannedResponse}', [InboxToolsController::class, 'deleteCannedResponse'])->name('canned-responses.destroy');
        Route::post('messages', [MessageController::class, 'start'])->name('messages.start');
        Route::get('contacts/search', [StartConversationController::class, 'search'])->middleware('throttle:120,1')->name('contacts.search');
        Route::post('media', [MediaController::class, 'store'])->name('media.store');
    });
});
