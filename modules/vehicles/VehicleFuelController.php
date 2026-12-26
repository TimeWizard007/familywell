<?php

namespace Modules\Vehicles;

use App\Http\Controllers\Controller;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Spending\Currencies;
use Modules\Spending\SpendSetting;

/**
 * V1.1 Phase 1: FUEL — a lightweight per-vehicle fill-up log (NOT a full fuel-management system). The tab
 * lists fills and shows computed metrics (consumption L/100km between full-tank fills, cost per km, monthly
 * + annual fuel cost — all from FuelStats), and Add fuel records a fill.
 *
 * A fill reuses the module's mileage flow: recording it at a higher odometer moves current_mileage forward
 * and writes ONE mileage_log row (the exact guard MaintenanceCompletion uses), so it never double-counts the
 * odometer. A costed fill mirrors into Spending, linked to the car AND tagged with the fuel entry, via the
 * P3 VehicleExpenseLink bridge.
 *
 * Same tenancy shape as the other vehicle controllers: route-model binding resolves {vehicle}/{entry} before
 * the `family` middleware sets the tenant, so every action guards the family explicitly.
 */
class VehicleFuelController extends Controller
{
    /** Fuel tab: the fill history (newest first), the computed metrics, and whether Spending is on. */
    public function index(Request $request, Vehicle $vehicle): Response
    {
        $this->authorizeVehicle($vehicle);

        $entries = $vehicle->fuelEntries()->get();

        return Inertia::render('vehicles/fuel/index', [
            'vehicle' => $this->vehiclePayload($vehicle),
            'unitSystem' => VehicleSetting::current()->unit_system,
            'entries' => $entries->map(fn (VehicleFuelEntry $e) => FuelCardAccess::redactEntryPayload($e->toPayload(), $request->user()))->values(),
            // Metrics are computed from every entry regardless of the display order above.
            'stats' => FuelStats::forEntries($entries),
            // Offer "also add to Spending" only when the family actually has Spending on.
            'canExpense' => app(ModuleRegistry::class)->isEnabled('spending', (int) CurrentFamily::id()),
            'fuelCards' => FuelCardAccess::visibleQuery($request->user())->whereNull('archived_at')->orderBy('name')->get()
                ->map(fn (FuelCard $card) => $card->toPayload(FuelCardPeriods::ensureCurrent($card)))->values(),
            'currencies' => Currencies::ALL,
            'defaultCurrency' => SpendSetting::defaultCurrency() ?? VehicleExpenses::currency((int) CurrentFamily::id()),
            'prefillCardId' => $this->visiblePrefillCardId($request),
        ]);
    }

    /** Dry-run FX / allowance projection for the refuel form. Does not persist a fill. */
    public function preview(Request $request, Vehicle $vehicle): JsonResponse
    {
        $this->authorizeVehicle($vehicle);
        $data = $this->validateEntry($request);
        try {
            $normalized = FuelRefuel::normalize($vehicle, $data, null, $request->user());
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'errors' => $e->errors()], 422);
        }

        $card = ! empty($normalized['row']['fuel_card_id'])
            ? FuelCard::query()->find($normalized['row']['fuel_card_id'])
            : null;
        if ($card && ! FuelCardAccess::canUse($request->user(), $card)) {
            return response()->json(['ok' => false, 'errors' => ['fuel_card_id' => ['Fuel card not found.']]], 422);
        }
        $period = $card ? FuelCardPeriods::ensureContaining($card, $data['filled_on'], (bool) ($data['confirm_historical'] ?? false)) : null;
        $usage = $period?->toPayload($card);
        $addMoney = (int) ($normalized['row']['settled_money_minor'] ?? 0);
        $addVolume = (int) ($normalized['row']['volume_nl'] ?? 0);

        return response()->json([
            'ok' => true,
            'fxStatus' => $normalized['row']['fx_status'],
            'fxRate' => $normalized['row']['fx_rate'],
            'settledMoneyMinor' => $normalized['row']['settled_money_minor'],
            'createExpense' => $normalized['create_expense'],
            'fundingSource' => $normalized['row']['funding_source'],
            'allowance' => $usage ? [
                'moneyUsedMinor' => $usage['moneyUsedMinor'],
                'volumeUsedNl' => $usage['volumeUsedNl'],
                'moneyAvailableMinor' => $usage['moneyAvailableMinor'],
                'volumeAvailableNl' => $usage['volumeAvailableNl'],
                'projectedMoneyUsedMinor' => $usage['moneyUsedMinor'] + $addMoney,
                'projectedVolumeUsedNl' => $usage['volumeUsedNl'] + $addVolume,
                'moneyRemainingMinor' => $usage['moneyAvailableMinor'] === null ? null : $usage['moneyAvailableMinor'] - ($usage['moneyUsedMinor'] + $addMoney),
                'volumeRemainingNl' => $usage['volumeAvailableNl'] === null ? null : $usage['volumeAvailableNl'] - ($usage['volumeUsedNl'] + $addVolume),
            ] : null,
        ]);
    }

    /** Record a fill-up: move the odometer forward if it advanced, and mirror a cost into Spending on opt-in. */
    public function store(Request $request, Vehicle $vehicle): RedirectResponse
    {
        $this->authorizeVehicle($vehicle);
        $data = $this->validateEntry($request);

        // Entry + forward-only odometer bump + opt-in Spending record (store-time only, so an edit never
        // duplicates it). Shared with the MCP tool: see Vehicle::logFuel.
        $key = $data['idempotency_key'] ?? null;
        unset($data['idempotency_key']);
        FuelFillIdempotency::run($key, ['vehicle_id' => $vehicle->id] + $data, $request->user(), $vehicle, function () use ($vehicle, $data, $request) {
            return $vehicle->logFuel($data, $request->user());
        });

        return back();
    }

    /** Edit a fill. Card-backed fills also refresh allowance usage and any linked household expense. */
    public function update(Request $request, Vehicle $vehicle, VehicleFuelEntry $entry): RedirectResponse
    {
        $this->authorizeEntry($vehicle, $entry);
        $data = $this->validateEntry($request, editing: true);
        FuelRefuel::update($vehicle, $entry, $data, $request->user());

        return back();
    }

    /**
     * Delete a fill. Any Spend it mirrored stays (the money was still spent); the expense link's
     * fuel_entry_id nulls out (FK nullOnDelete), so that cost simply reverts to an ad-hoc car expense.
     */
    public function destroy(Request $request, Vehicle $vehicle, VehicleFuelEntry $entry): RedirectResponse
    {
        $this->authorizeEntry($vehicle, $entry);
        if ($entry->fuel_card_id) {
            FuelRefuel::delete($entry);
        } else {
            $entry->delete();
        }

        return back();
    }

    // ---- helpers ---------------------------------------------------------------------------------------

    /**
     * Shared validation for add/edit. is_full_tank defaults true (the common case, and what makes
     * consumption computable). create_expense is add-only (the frontend hides it on edit).
     *
     * @return array<string, mixed>
     */
    private function validateEntry(Request $request, bool $editing = false): array
    {
        return $request->validate([
            'filled_on' => ['required', 'date'],
            'liters' => ['required_without:volume_quantity', 'nullable', 'numeric', 'gt:0'],
            'volume_quantity' => ['nullable', 'numeric', 'gt:0'],
            'volume_unit' => ['nullable', 'in:l,us_gal,imp_gal'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'settled_amount' => ['nullable', 'numeric', 'min:0'],
            'fuel_card_id' => ['nullable', 'integer'],
            'funding_source' => ['nullable', 'in:personal_cash,personal_card,personal_fuel_card,employer_fuel_card'],
            'confirm_historical' => ['sometimes', 'boolean'],
            'mileage' => ['required', 'integer', 'min:0'],
            'is_full_tank' => ['sometimes', 'boolean'],
            'station' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:255'],
            'create_expense' => ['sometimes', 'boolean'],
            'idempotency_key' => [$editing ? 'prohibited' : 'nullable', 'string', 'max:80'],
        ]);
    }

    /** The compact vehicle header shape every per-car screen needs (title + odometer + state dot). */
    private function vehiclePayload(Vehicle $vehicle): array
    {
        return [
            'id' => $vehicle->id,
            'make' => $vehicle->make,
            'model' => $vehicle->model,
            'year' => $vehicle->year,
            'version' => $vehicle->version,
            'currentMileage' => (int) $vehicle->current_mileage,
            ...$vehicle->maintenanceSummary(),
        ];
    }

    private function authorizeVehicle(Vehicle $vehicle): void
    {
        abort_unless((int) $vehicle->family_id === (int) CurrentFamily::id(), 404);
    }

    /** Guard the vehicle's family AND that the entry belongs to this vehicle. */
    private function authorizeEntry(Vehicle $vehicle, VehicleFuelEntry $entry): void
    {
        $this->authorizeVehicle($vehicle);
        abort_unless((int) $entry->vehicle_id === (int) $vehicle->id, 404);
    }

    private function visiblePrefillCardId(Request $request): ?int
    {
        $cardId = $request->integer('card') ?: null;
        if (! $cardId) {
            return null;
        }
        $card = FuelCard::query()->find($cardId);

        return $card && FuelCardAccess::canView($request->user(), $card) ? $card->id : null;
    }
}
