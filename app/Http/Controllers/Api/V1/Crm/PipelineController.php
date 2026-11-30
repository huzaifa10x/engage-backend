<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Crm;

use App\Domain\Crm\Models\CrmStage;
use App\Domain\Crm\Services\PipelineSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Settings › Contacts & CRM › Pipeline stages (handoff IV): stages and lost reasons, read by everyone
 * who sees contacts (the Lost sheet needs the reasons) and saved as one draft by Owners and Admins.
 */
final class PipelineController extends Controller
{
    public function show(PipelineSettings $pipeline): JsonResponse
    {
        return response()->json(['data' => $pipeline->show()]);
    }

    public function update(Request $request, PipelineSettings $pipeline): JsonResponse
    {
        $stage = ['required', 'array'];
        $data = $request->validate([
            'stages' => ['required', 'array', 'min:1', 'max:'.PipelineSettings::MAX_STAGES],
            'stages.*.id' => ['nullable', 'uuid'],
            'stages.*.name' => ['required', 'string', 'max:40'],
            'stages.*.color' => ['nullable', Rule::in(CrmStage::COLORS)],
            'won' => $stage, 'won.name' => ['required', 'string', 'max:40'], 'won.color' => ['nullable', Rule::in(CrmStage::COLORS)],
            'lost' => $stage, 'lost.name' => ['required', 'string', 'max:40'], 'lost.color' => ['nullable', Rule::in(CrmStage::COLORS)],
            'moves' => ['sometimes', 'array'],
            'moves.*' => ['string', 'max:60'],
            'lost_reasons' => ['sometimes', 'array', 'max:'.PipelineSettings::MAX_REASONS],
            'lost_reasons.*.id' => ['nullable', 'uuid'],
            'lost_reasons.*.name' => ['required', 'string', 'max:80'],
            'other' => ['sometimes', 'boolean'],
            'reason_moves' => ['sometimes', 'array'],
            'reason_moves.*' => ['nullable', 'string', 'max:80'],
            'promote' => ['sometimes', 'array', 'max:50'],
            'promote.*' => ['string', 'max:190'],
        ]);
        /** @var array{stages: list<array{id?: ?string, name: string, color?: ?string}>, won: array{name: string, color?: ?string}, lost: array{name: string, color?: ?string}, moves?: array<string, string>, lost_reasons?: list<array{id?: ?string, name: string}>, other?: bool, reason_moves?: array<string, ?string>, promote?: list<string>} $data */
        $pipeline->save($data);

        return response()->json(['data' => $pipeline->show()]);
    }
}
