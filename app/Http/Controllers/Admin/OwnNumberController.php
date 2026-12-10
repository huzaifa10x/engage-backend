<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Application\WhatsApp\OwnNumberError;
use App\Application\WhatsApp\OwnNumberHealthCheck;
use App\Application\WhatsApp\OwnNumbers;
use App\Domain\Identity\Models\PlatformAdmin;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Enums\WabaStatus;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Domain\WhatsApp\Models\PlatformMetaToken;
use App\Domain\WhatsApp\Models\WabaAccount;
use App\Http\Controllers\Controller;
use App\Infrastructure\Meta\GraphClient;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Super Admin › Own numbers (Connect own number): numbers in the engageX app's own business
 * portfolio, connected with a system-user token instead of the signup popup. Platform admins
 * with numbers.connect only; workspace owners never see it. Tokens never reach the browser.
 */
final class OwnNumberController extends Controller
{
    public function __construct(
        private readonly OwnNumbers $own,
        private readonly TenantContext $context,
    ) {}

    public function index(Request $request): Response
    {
        $tokenId = $request->query('token');

        return Inertia::render('own-numbers/Index', [
            'tokens' => $this->context->bypass(fn () => PlatformMetaToken::query()->orderBy('created_at')->get()->map(fn (PlatformMetaToken $t) => [
                'id' => $t->id, 'label' => $t->label, 'masked' => $t->masked, 'status' => $t->status, 'last_error' => $t->last_error,
                'last_checked_at' => $t->last_checked_at?->toIso8601String(), 'whatsapp_accounts' => count((array) $t->waba_ids),
                'numbers' => WabaAccount::query()->where('platform_token_id', $t->id)->where('status', WabaStatus::Connected)
                    ->withCount(['phoneNumbers' => fn ($q) => $q->where('status', '!=', 'disconnected')])->get()->sum('phone_numbers_count'),
            ])->values()),
            'numbers' => fn () => $this->numbers(),
            'workspaces' => fn () => $this->context->bypass(fn () => Tenant::query()->orderBy('name')->limit(1000)->get(['id', 'name'])
                ->map(fn (Tenant $t) => ['id' => $t->id, 'name' => $t->name])->values()),
            // Step 2: the numbers the chosen token can reach (asked for only when a token is picked).
            'available' => Inertia::optional(fn () => $this->available(is_string($tokenId) ? $tokenId : null)),
            'links' => ['manager' => 'https://business.facebook.com/wa/manage/phone-numbers/', 'billing' => 'https://business.facebook.com/billing_hub/payment_settings/'],
        ]);
    }

    public function storeToken(Request $request): RedirectResponse
    {
        $data = $request->validate(['label' => ['required', 'string', 'max:120'], 'token' => ['required', 'string', 'max:1024'], 'waba_ids' => ['nullable', 'string', 'max:500']]);

        return $this->attempt(fn () => $this->own->addToken($data['label'], $data['token'], $this->admin($request), self::ids($data['waba_ids'] ?? null)), 'Token saved. Pick a number to connect.');
    }

    public function replaceToken(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:1024'], 'waba_ids' => ['nullable', 'string', 'max:500']]);
        $row = $this->token($token);

        return $this->attempt(fn () => $this->own->replaceToken($row, $data['token'], $this->admin($request), self::ids($data['waba_ids'] ?? null)), 'Token replaced. Every number that uses it was checked first.');
    }

    /**
     * WhatsApp account IDs typed in: digits only, separated by commas, spaces or new lines.
     *
     * @return list<string>
     */
    private static function ids(?string $raw): array
    {
        preg_match_all('/\d{6,20}/', (string) $raw, $m);

        return array_values(array_unique($m[0]));
    }

    public function connect(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token_id' => ['required', 'uuid'], 'waba_id' => ['required', 'string', 'max:32'], 'phone_number_id' => ['required', 'string', 'max:32'],
            'tenant_id' => ['required', 'uuid'], 'pin' => ['required', 'string'],
        ]);
        $row = $this->token($data['token_id']);
        $tenant = $this->context->bypass(fn () => Tenant::query()->findOrFail($data['tenant_id']));

        return $this->attempt(
            fn () => $this->own->connect($row, $data['waba_id'], $data['phone_number_id'], $tenant, $data['pin'], $this->admin($request)),
            'Registered and subscribed. Send the test message to finish.',
        );
    }

    public function register(Request $request, string $number): RedirectResponse
    {
        $data = $request->validate(['pin' => ['nullable', 'string']]);

        return $this->attempt(fn () => $this->own->registerAgain($this->number($number), $data['pin'] ?? null), 'Registered again.');
    }

    public function subscribe(string $number): RedirectResponse
    {
        return $this->attempt(fn () => $this->own->subscribeAgain($this->number($number)), 'Subscribed again. engageX is in the account\'s subscribed apps.');
    }

    public function test(Request $request, string $number): RedirectResponse
    {
        $data = $request->validate(['to' => ['required', 'string', 'max:32']]);

        return $this->attempt(fn () => $this->own->sendTest($this->number($number), $data['to']), 'Test message sent. Waiting for Meta to report it delivered.');
    }

    public function billing(Request $request, string $number): RedirectResponse
    {
        $data = $request->validate(['confirmed' => ['required', 'boolean']]);

        return $this->attempt(fn () => $this->own->confirmBilling($this->number($number), (bool) $data['confirmed'], $this->admin($request)), $data['confirmed'] ? 'Billing confirmed.' : 'Billing tick removed.');
    }

    public function disconnect(Request $request, string $number): RedirectResponse
    {
        $data = $request->validate(['confirm' => ['required', 'string', 'max:32']]);

        return $this->attempt(fn () => $this->own->disconnect($this->number($number), $data['confirm']), 'Disconnected. Its chats stay in the workspace.');
    }

    public function check(OwnNumberHealthCheck $check): RedirectResponse
    {
        $problems = $check->run(false);

        return back()->with($problems === [] ? 'success' : 'error', $problems === [] ? 'Every check passed.' : count($problems).' problem'.(count($problems) === 1 ? '' : 's').' found. See the cards below.');
    }

    /** @return list<array<string, mixed>> */
    private function numbers(): array
    {
        $appId = app(GraphClient::class)->appId();

        return $this->context->bypass(fn () => PhoneNumber::query()
            ->whereIn('waba_account_id', WabaAccount::query()->where('connection_type', 'own')->select('id'))
            ->orderByRaw("CASE status WHEN 'disconnected' THEN 1 ELSE 0 END")->orderBy('created_at')->get()
            ->map(function (PhoneNumber $n) use ($appId) {
                $waba = WabaAccount::query()->find($n->waba_account_id);
                $tenant = Tenant::query()->find($n->tenant_id);

                return [
                    'id' => $n->id, 'display_phone_number' => $n->display_phone_number, 'verified_name' => $n->verified_name,
                    'status' => $n->status->value, 'verification' => OwnNumbers::verification($n),
                    'workspace' => $tenant !== null ? ['id' => $tenant->id, 'name' => $tenant->name] : null,
                    'waba_id' => $waba?->waba_id, 'token_id' => $waba?->platform_token_id,
                    'registered_at' => $n->registered_at?->toIso8601String(), 'test_sent_at' => $n->test_sent_at?->toIso8601String(),
                    'register_locked_until' => $n->register_locked_until?->isFuture() ? $n->register_locked_until->toIso8601String() : null,
                    'billing_confirmed_at' => $n->billing_confirmed_at?->toIso8601String(),
                    'health' => $n->status->value === 'disconnected' ? [] : $this->own->health($n),
                    'problems' => $n->health_problems ?? [], 'checked_at' => $n->health_checked_at?->toIso8601String(),
                    'manager_url' => 'https://business.facebook.com/wa/manage/phone-numbers/?waba_id='.$waba?->waba_id.($waba?->meta_business_id ? '&business_id='.$waba->meta_business_id : ''),
                    'app_id' => $appId,
                ];
            })->values()->all());
    }

    /** @return array{token_id: ?string, accounts: list<array<string, mixed>>, error: ?string} */
    private function available(?string $tokenId): array
    {
        $row = $tokenId !== null ? $this->context->bypass(fn () => PlatformMetaToken::query()->find($tokenId)) : null;
        if (! $row instanceof PlatformMetaToken) {
            return ['token_id' => null, 'accounts' => [], 'error' => null];
        }
        try {
            return ['token_id' => $row->id, 'accounts' => $this->own->available($row), 'error' => null];
        } catch (OwnNumberError $e) {
            return ['token_id' => $row->id, 'accounts' => [], 'error' => $e->getMessage()];
        }
    }

    /** Runs one step; a plain-language error (with Meta's details) comes back as the flash message. */
    private function attempt(Closure $step, string $done): RedirectResponse
    {
        try {
            $step();
        } catch (OwnNumberError $e) {
            return back()->with('error', $e->getMessage())->with('details', $e->details);
        }

        return back()->with('success', $done);
    }

    private function token(string $id): PlatformMetaToken
    {
        return $this->context->bypass(fn () => PlatformMetaToken::query()->findOrFail($id));
    }

    private function number(string $id): PhoneNumber
    {
        $number = $this->context->bypass(fn () => PhoneNumber::query()->findOrFail($id));
        $own = $this->context->bypass(fn () => WabaAccount::query()->whereKey($number->waba_account_id)->where('connection_type', 'own')->exists());
        abort_unless($own, 404);

        return $number;
    }

    private function admin(Request $request): PlatformAdmin
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof PlatformAdmin, 403);

        return $admin;
    }
}
