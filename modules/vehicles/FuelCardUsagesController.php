<?php

namespace Modules\Vehicles;

use App\Http\Controllers\Controller;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * FW-016 P2/P3: create, preview, edit and delete standalone fuel-card usage.
 * Vehicle selection is optional. Linked fills are created only when vehicle, volume and mileage
 * are all present.
 */
class FuelCardUsagesController extends Controller
{
    public function preview(Request $request, FuelCard $card): JsonResponse
    {
        $this->authorizeUse($request, $card);
        $data = $this->validated($request);
        try {
            $normalized = FuelCardUsageService::normalize($card, $data, null, $request->user());
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'errors' => $e->errors()], 422);
        }

        $period = FuelCardPeriods::ensureContaining($card, $data['used_on'], (bool) ($data['confirm_historical'] ?? false));
        $usage = $period->toPayload($card);
        $addMoney = (int) ($normalized['row']['settled_money_minor'] ?? $normalized['row']['cost_minor'] ?? 0);
        $addVolume = (int) ($normalized['row']['volume_nl'] ?? 0);

        return response()->json([
            'ok' => true,
            'fxStatus' => $normalized['row']['fx_status'],
            'fxRate' => $normalized['row']['fx_rate'],
            'settledMoneyMinor' => $normalized['row']['settled_money_minor'],
            'createExpense' => $normalized['create_expense'],
            'willLink' => FuelCardUsageService::canLink(
                $normalized['row']['vehicle_id'] ?? null,
                $normalized['row']['volume_nl'] ?? null,
                $normalized['row']['mileage'] ?? null,
            ),
            'allowance' => [
                'moneyUsedMinor' => $usage['moneyUsedMinor'],
                'volumeUsedNl' => $usage['volumeUsedNl'],
                'moneyAvailableMinor' => $usage['moneyAvailableMinor'],
                'volumeAvailableNl' => $usage['volumeAvailableNl'],
                'projectedMoneyUsedMinor' => $usage['moneyUsedMinor'] + $addMoney,
                'projectedVolumeUsedNl' => $usage['volumeUsedNl'] + $addVolume,
                'moneyRemainingMinor' => $usage['moneyAvailableMinor'] === null ? null : $usage['moneyAvailableMinor'] - ($usage['moneyUsedMinor'] + $addMoney),
                'volumeRemainingNl' => $usage['volumeAvailableNl'] === null ? null : $usage['volumeAvailableNl'] - ($usage['volumeUsedNl'] + $addVolume),
            ],
        ]);
    }

    public function store(Request $request, FuelCard $card): RedirectResponse
    {
        $this->authorizeUse($request, $card);
        $data = $this->validated($request);
        $key = $data['idempotency_key'] ?? null;
        unset($data['idempotency_key']);
        FuelCardUsageIdempotency::run($key, ['fuel_card_id' => $card->id] + $data, $request->user(), $card, function () use ($card, $data, $request) {
            return FuelCardUsageService::create($card, $data, $request->user());
        });

        return back();
    }

    public function update(Request $request, FuelCard $card, FuelCardUsageEntry $usage): RedirectResponse
    {
        $this->authorizeUsage($request, $card, $usage);
        $data = $this->validated($request, editing: true);
        FuelCardUsageService::update($usage, $data, $request->user());

        return back();
    }

    public function destroy(Request $request, FuelCard $card, FuelCardUsageEntry $usage): RedirectResponse
    {
        $this->authorizeUsage($request, $card, $usage);
        FuelCardUsageService::delete($usage);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $editing = false): array
    {
        $data = $request->validate([
            'used_on' => ['required', 'date'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'volume_quantity' => ['nullable', 'numeric', 'gt:0'],
            'volume' => ['nullable', 'numeric', 'gt:0'],
            'volume_unit' => ['nullable', 'in:l,us_gal,imp_gal'],
            'currency' => ['nullable', 'string', 'size:3'],
            'settled_amount' => ['nullable', 'numeric', 'min:0'],
            'vehicle_id' => ['nullable', 'integer'],
            'mileage' => ['nullable', 'integer', 'min:0'],
            'is_full_tank' => ['sometimes', 'boolean'],
            'station' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:255'],
            'create_expense' => ['sometimes', 'boolean'],
            'confirm_historical' => ['sometimes', 'boolean'],
            'idempotency_key' => [$editing ? 'prohibited' : 'nullable', 'string', 'max:80'],
        ]);
        $data['used_on'] = $data['used_on'] ?? FamilyClock::today();

        return $data;
    }

    private function authorizeUse(Request $request, FuelCard $card): void
    {
        abort_unless((int) $card->family_id === (int) CurrentFamily::id(), 404);
        abort_unless(FuelCardAccess::canUse($request->user(), $card), 404);
        abort_if($card->isArchived(), 422, 'Archived cards cannot record usage.');
    }

    private function authorizeUsage(Request $request, FuelCard $card, FuelCardUsageEntry $usage): void
    {
        $this->authorizeUse($request, $card);
        abort_unless((int) $usage->family_id === (int) CurrentFamily::id(), 404);
        abort_unless((int) $usage->fuel_card_id === (int) $card->id, 404);
    }
}
