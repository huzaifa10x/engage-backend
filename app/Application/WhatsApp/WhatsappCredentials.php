<?php

declare(strict_types=1);

namespace App\Application\WhatsApp;

use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Exceptions\WhatsappException;
use App\Domain\WhatsApp\Models\MetaAccessToken;
use App\Domain\WhatsApp\Models\PlatformMetaToken;
use App\Domain\WhatsApp\Models\WabaAccount;
use App\Infrastructure\Secrets\SecretStore;
use App\Support\Api\ErrorCode;

/**
 * Resolves the token for a WABA: the customer's own business token for numbers from the signup
 * popup, the portfolio's system-user token for our own numbers (Super Admin › Own numbers).
 * The only reader of token secrets.
 */
final class WhatsappCredentials
{
    public function __construct(
        private readonly SecretStore $secrets,
        private readonly TenantContext $context,
    ) {}

    public function tokenFor(WabaAccount $waba): string
    {
        if ($waba->isOwn()) {
            /** @var PlatformMetaToken|null $own */
            $own = $this->context->bypass(fn () => PlatformMetaToken::query()->find($waba->platform_token_id));
            if ($own === null) {
                throw new WhatsappException('This number is managed by 10X Digital and its token is missing. Contact support.', ErrorCode::MetaApiError, 409);
            }

            return $this->ownToken($own);
        }

        /** @var MetaAccessToken|null $token */
        $token = $this->context->bypass(fn () => MetaAccessToken::query()->find($waba->access_token_id));

        if ($token === null || ! $token->isUsable()) {
            throw new WhatsappException('The connection to this WhatsApp account has expired. Reconnect it from Channels.', ErrorCode::MetaApiError, 409);
        }

        return $this->secrets->get($token->secret_id);
    }

    /** A portfolio's system-user token (Super Admin › Own numbers only). */
    public function ownToken(PlatformMetaToken $token): string
    {
        return $this->secrets->get($token->secret_id);
    }
}
