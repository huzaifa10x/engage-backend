<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Exceptions;

use App\Support\Api\ErrorCode;
use App\Support\Exceptions\DomainException;
use Illuminate\Support\Carbon;

/** Business-rule refusals when sending (window closed, opted out, number unavailable, ...). */
final class MessagingException extends DomainException
{
    /** @param array<string, mixed> $extra */
    public function __construct(string $message, private readonly ErrorCode $error, private readonly int $httpStatus = 422, private readonly array $extra = [])
    {
        parent::__construct($message);
    }

    /** Batch 6: a member beyond the plan's seats can read but not reply until the seats are paid. */
    public static function seatNotPaid(?int $seats): self
    {
        $plan = $seats === 1 ? 'Your plan includes 1 team seat' : "Your plan includes {$seats} team seats";

        return new self("{$plan}, so only the workspace owner".($seats === 1 ? '' : ' and the first members').' can reply. Ask the owner to upgrade (or pay the open invoice) to reply.', ErrorCode::PlanLimitReached, 402);
    }

    public static function windowClosed(): self
    {
        return new self('The 24-hour customer service window has closed. Send an approved template to restart the conversation.', ErrorCode::WindowClosed, 422);
    }

    public static function optedOut(): self
    {
        return new self('This contact has opted out (STOP). Only utility and authentication templates can be sent until they send START.', ErrorCode::ContactOptedOut, 422);
    }

    public static function marketingStopped(): self
    {
        return new self('This contact stopped marketing messages in WhatsApp. Send a utility template, or wait until they turn marketing back on.', ErrorCode::ContactOptedOut, 422);
    }

    public static function numberUnavailable(): self
    {
        return new self('This WhatsApp number is not connected. Reconnect it from Channels.', ErrorCode::NumberUnavailable, 409);
    }

    public static function mediaNotReady(): self
    {
        return new self('The attachment is not available.', ErrorCode::ValidationFailed, 422);
    }

    /** The template is missing, not approved, or its variables / header do not match. */
    public static function templateUnavailable(string $message): self
    {
        return new self($message, ErrorCode::TemplateUnavailable, 422);
    }

    public static function mediaMismatch(string $expected): self
    {
        return new self("This attachment cannot be sent as {$expected}. Choose a supported {$expected} file.", ErrorCode::ValidationFailed, 422);
    }

    public static function crossPortfolio(): self
    {
        return new self('This customer can only be reached by their WhatsApp user ID, which belongs to another business portfolio. Send from a number in the same portfolio as the chat they started.', ErrorCode::ValidationFailed, 422, ['reason' => 'cross_portfolio']);
    }

    public static function retiredBsuid(): self
    {
        return new self('This WhatsApp user ID is no longer in use: the customer changed their WhatsApp number. Messages go to their new ID.', ErrorCode::ValidationFailed, 422, ['reason' => 'retired_user_id']);
    }

    public static function noRecipient(): self
    {
        return new self('This contact has no WhatsApp phone number or user ID to message.', ErrorCode::ValidationFailed, 422);
    }

    /** Meta's 24-hour limit of people the business may start a conversation with is used up. */
    public static function dailyLimitReached(int $limit, \DateTimeInterface $until): self
    {
        $at = Carbon::instance($until);

        return new self(
            "Your WhatsApp business has reached Meta's limit of ".number_format($limit).' new conversations per 24 hours. '
            .'This contact can be messaged with a template again '.$at->diffForHumans(['parts' => 2]).', or as soon as they write to you.',
            ErrorCode::DailyLimitReached,
            429,
            ['limit' => $limit, 'available_at' => $at->toIso8601String()],
        );
    }

    public function errorCode(): ErrorCode
    {
        return $this->error;
    }

    public function status(): int
    {
        return $this->httpStatus;
    }

    /** @return array<string, mixed> */
    public function details(): array
    {
        return $this->extra;
    }
}
