<?php

namespace Modules\Vehicles;

use App\Http\Controllers\Controller;
use App\Support\Sharing\ShareAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Spending\Spend;
use Modules\Spending\SpendEvent;

/**
 * FW-007: preview / convert / reverse of an existing Spend into a fuel-card fill.
 * No category-based automatic conversion. JSON stays for tests and MCP-style clients;
 * Inertia pages cover the household UI.
 */
class FuelExpenseConversionController extends Controller
{
    public function index(Request $request): Response
    {
        $access = app(ShareAccess::class);
        $rows = FuelConversion::query()->orderByDesc('id')->limit(80)->get()->map(function (FuelConversion $row) use ($request, $access) {
            $spend = $row->spend;
            $event = $spend?->event;
            if ($spend && (! $event || ! $access->canView($request->user(), $event))) {
                return null;
            }

            return [
                'id' => $row->id,
                'status' => $row->status,
                'spendId' => $row->spend_id,
                'fuelEntryId' => $row->fuel_entry_id,
                'fuelCardId' => self::visibleCardId($request, $row->fuel_card_id),
                'vehicleId' => $row->vehicle_id,
                'createdFill' => $row->created_fill,
                'reversedAt' => optional($row->reversed_at)?->toIso8601String(),
                'spend' => $spend ? [
                    'id' => $spend->id,
                    'amount' => $spend->amount,
                    'currency' => $spend->currency,
                    'date' => optional($spend->spent_at)->toDateString(),
                    'note' => $spend->note,
                    'store' => $spend->store,
                    'householdExcluded' => (bool) $spend->household_excluded,
                ] : null,
            ];
        })->filter()->values();

        return Inertia::render('vehicles/fuel-conversions/index', [
            'conversions' => $rows,
        ]);
    }

    public function create(Request $request): Response
    {
        $visible = SpendEvent::query()->visibleTo($request->user()->id)->pluck('id');
        $expenses = Spend::query()
            ->whereIn('spend_event_id', $visible)
            ->orderByDesc('spent_at')
            ->orderByDesc('id')
            ->limit(80)
            ->get()
            ->map(fn (Spend $s) => [
                'id' => $s->id,
                'amount' => $s->amount,
                'currency' => $s->currency,
                'date' => $s->spent_at->toDateString(),
                'note' => $s->note,
                'store' => $s->store,
                'category' => $s->category,
            ])->values();

        $cards = FuelCardAccess::visibleQuery($request->user())->whereNull('archived_at')->orderBy('name')->get()
            ->map(fn (FuelCard $c) => $c->toPayload(FuelCardPeriods::ensureCurrent($c)))->values();
        $vehicles = Vehicle::query()->orderBy('make')->orderBy('model')->get()
            ->map(fn (Vehicle $v) => [
                'id' => $v->id,
                'name' => trim("{$v->make} {$v->model}"),
                'currentMileage' => (int) $v->current_mileage,
            ])->values();

        return Inertia::render('vehicles/fuel-conversions/create', [
            'expenses' => $expenses,
            'cards' => $cards,
            'vehicles' => $vehicles,
            'prefillSpendId' => $request->integer('spend_id') ?: null,
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        return response()->json(FuelExpenseConversion::preview($data, $request->user()));
    }

    public function convert(Request $request): JsonResponse|RedirectResponse
    {
        $data = $this->validated($request);
        $row = FuelExpenseConversion::convert($data, $request->user());

        if ($request->wantsJson()) {
            return response()->json([
                'id' => $row->id,
                'status' => $row->status,
                'spendId' => $row->spend_id,
                'fuelEntryId' => $row->fuel_entry_id,
                'createdFill' => $row->created_fill,
            ]);
        }

        return redirect()->route('vehicles.fuel-conversions.index');
    }

    public function reverse(Request $request, FuelConversion $conversion): JsonResponse|RedirectResponse
    {
        $row = FuelExpenseConversion::reverse($conversion, $request->user());

        if ($request->wantsJson()) {
            return response()->json([
                'id' => $row->id,
                'status' => $row->status,
                'spendId' => $row->spend_id,
                'fuelEntryId' => $row->fuel_entry_id,
            ]);
        }

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'spend_id' => ['required', 'integer'],
            'vehicle_id' => ['required', 'integer'],
            'fuel_card_id' => ['required', 'integer'],
            'filled_on' => ['nullable', 'date'],
            'liters' => ['nullable', 'numeric', 'gt:0'],
            'volume_quantity' => ['nullable', 'numeric', 'gt:0'],
            'volume_unit' => ['nullable', 'in:l,us_gal,imp_gal'],
            'mileage' => ['nullable', 'integer', 'min:0'],
            'is_full_tank' => ['sometimes', 'boolean'],
            'station' => ['nullable', 'string', 'max:120'],
            'settled_amount' => ['nullable', 'numeric', 'min:0'],
            'confirm_historical' => ['sometimes', 'boolean'],
        ]);
    }

    private static function visibleCardId(Request $request, ?int $cardId): ?int
    {
        if (! $cardId) {
            return null;
        }
        $card = FuelCard::query()->find($cardId);

        return $card && FuelCardAccess::canView($request->user(), $card) ? $card->id : null;
    }
}
