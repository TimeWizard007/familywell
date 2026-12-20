<?php

namespace Modules\Vehicles;

use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Spending\Currencies;
use Modules\Spending\IconLibrary;
use Modules\Spending\SpendCategory;
use Modules\Spending\SpendSetting;

/**
 * FW-007: fuel-card CRUD, archive/restore, period reads, current-period allowance
 * adjustments, and the Inertia dashboard. Members may view; admins configure.
 */
class FuelCardsController extends Controller
{
    public function index(Request $request): JsonResponse|Response
    {
        $includeArchived = $request->boolean('archived');
        $cards = FuelCard::query()
            ->when(! $includeArchived, fn ($q) => $q->whereNull('archived_at'))
            ->orderBy('name')
            ->get()
            ->map(function (FuelCard $card) {
                $period = $card->isArchived() ? null : FuelCardPeriods::ensureCurrent($card);

                return $card->toPayload($period);
            })
            ->values();

        $payload = [
            'cards' => $cards,
            'canManage' => $this->canManage($request),
        ];

        if ($request->wantsJson()) {
            return response()->json($payload);
        }

        return Inertia::render('vehicles/fuel-cards/index', $payload + $this->formMeta());
    }

    public function create(Request $request): Response
    {
        $this->authorizeManage($request);

        return Inertia::render('vehicles/fuel-cards/form', [
            'card' => null,
            'canManage' => true,
            ...$this->formMeta(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $this->validated($request);
        $card = FuelCard::create([
            ...$data,
            'created_by' => $request->user()->id,
        ]);
        FuelCardPeriods::ensureCurrent($card);

        return redirect()->route('vehicles.fuel-cards.show', $card);
    }

    public function show(Request $request, FuelCard $card): JsonResponse|Response
    {
        $this->authorizeCard($card);
        $period = $card->isArchived()
            ? $card->periods()->orderByDesc('starts_on')->first()
            : FuelCardPeriods::ensureCurrent($card);

        $payload = [
            'card' => $card->toPayload($period),
            'periods' => $card->periods()->orderByDesc('starts_on')->get()->map->toPayload($card)->values(),
            'adjustments' => $card->adjustments()->limit(50)->get()->map->toPayload()->values(),
            'fills' => $card->fills()->with('vehicle')->orderByDesc('filled_on')->orderByDesc('id')->limit(80)->get()
                ->map(fn (VehicleFuelEntry $e) => $e->toPayload() + [
                    'vehicleName' => trim(($e->vehicle?->make ?? '').' '.($e->vehicle?->model ?? '')),
                ])->values(),
            'canManage' => $this->canManage($request),
            'configEffectiveOn' => $period ? $period->ends_on->copy()->addDay()->toDateString() : null,
        ];

        if ($request->wantsJson()) {
            return response()->json($payload);
        }

        return Inertia::render('vehicles/fuel-cards/show', $payload + $this->formMeta());
    }

    public function edit(Request $request, FuelCard $card): Response
    {
        $this->authorizeManage($request);
        $this->authorizeCard($card);
        abort_if($card->isArchived(), 422, 'Archived cards cannot be edited.');
        $period = FuelCardPeriods::ensureCurrent($card);

        return Inertia::render('vehicles/fuel-cards/form', [
            'card' => $card->toPayload($period),
            'canManage' => true,
            'configEffectiveOn' => $period->ends_on->copy()->addDay()->toDateString(),
            ...$this->formMeta(),
        ]);
    }

    public function update(Request $request, FuelCard $card): RedirectResponse
    {
        $this->authorizeManage($request);
        $this->authorizeCard($card);
        abort_if($card->isArchived(), 422, 'Archived cards cannot be edited.');

        $card->update($this->validated($request, $card));
        FuelCardPeriods::ensureCurrent($card->fresh());

        return back();
    }

    public function archive(Request $request, FuelCard $card): RedirectResponse
    {
        $this->authorizeManage($request);
        $this->authorizeCard($card);
        if (! $card->isArchived()) {
            $card->update(['archived_at' => now()]);
        }

        return back();
    }

    public function restore(Request $request, FuelCard $card): RedirectResponse
    {
        $this->authorizeManage($request);
        $this->authorizeCard($card);
        if ($card->isArchived()) {
            $card->update(['archived_at' => null]);
            FuelCardPeriods::ensureCurrent($card->fresh());
        }

        return back();
    }

    public function periods(Request $request, FuelCard $card): JsonResponse
    {
        $this->authorizeCard($card);
        if (! $card->isArchived()) {
            FuelCardPeriods::ensureCurrent($card);
        }

        return response()->json([
            'periods' => $card->periods()->orderByDesc('starts_on')->get()->map->toPayload($card)->values(),
        ]);
    }

    public function adjust(Request $request, FuelCard $card): RedirectResponse
    {
        $this->authorizeManage($request);
        $this->authorizeCard($card);

        $data = $request->validate([
            'confirm' => ['accepted'],
            'money_limit' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/'],
            'volume_limit' => ['nullable', 'regex:/^\d+(\.\d+)?$/'],
            'clear_money_limit' => ['sometimes', 'boolean'],
            'clear_volume_limit' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $payload = ['reason' => $data['reason'] ?? null];
        if ($request->boolean('clear_money_limit')) {
            $payload['money_limit_minor'] = null;
        } elseif (array_key_exists('money_limit', $data) && $data['money_limit'] !== null) {
            $payload['money_limit_minor'] = FuelMoney::toMinor((string) $data['money_limit']);
        }
        if ($request->boolean('clear_volume_limit')) {
            $payload['volume_limit_nl'] = null;
        } elseif (array_key_exists('volume_limit', $data) && $data['volume_limit'] !== null) {
            $payload['volume_limit_nl'] = FuelVolume::toNanolitres((string) $data['volume_limit'], $card->volume_unit);
        }

        FuelCardPeriods::adjustCurrent($card, $payload, (int) $request->user()->id);

        return back();
    }

    public function periodPreview(Request $request): JsonResponse
    {
        $day = (int) $request->validate(['billing_start_day' => ['required', 'integer', 'min:1', 'max:31']])['billing_start_day'];
        [$start, $end] = FuelCardCalendar::containing(FamilyClock::today(), $day);

        return response()->json([
            'startsOn' => $start,
            'endsOn' => $end,
            'renewsOn' => Carbon::parse($end)->addDay()->toDateString(),
        ]);
    }

    /** @return array<string, mixed> */
    private function formMeta(): array
    {
        $family = Family::findOrFail((int) CurrentFamily::id());

        return [
            'members' => $family->members()->orderBy('name')->get(['users.id', 'users.name'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'vehicles' => Vehicle::query()->orderBy('make')->orderBy('model')->get()
                ->map(fn (Vehicle $v) => ['id' => $v->id, 'name' => trim("{$v->make} {$v->model}")])->values(),
            'currencies' => Currencies::ALL,
            'defaultCurrency' => SpendSetting::defaultCurrency() ?? Currencies::FALLBACK,
            'today' => FamilyClock::today(),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?FuelCard $card = null): array
    {
        $familyId = (int) CurrentFamily::id();
        $family = Family::findOrFail($familyId);

        $data = $request->validate([
            'name' => [$card ? 'sometimes' : 'required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'icon' => ['nullable', 'string', 'max:40'],
            'color' => ['nullable', 'string', Rule::in(SpendCategory::COLORS)],
            'assigned_user_id' => ['nullable', 'integer'],
            'vehicle_id' => ['nullable', 'integer'],
            'currency' => [$card ? 'sometimes' : 'required', 'string', Rule::in(Currencies::ALL)],
            'volume_unit' => [$card ? 'sometimes' : 'required', 'string', Rule::in(FuelVolume::UNITS)],
            'funding_source' => [$card ? 'sometimes' : 'required', 'string', Rule::in(FuelCard::FUNDING)],
            'billing_start_day' => ['sometimes', 'integer', 'min:1', 'max:31'],
            'money_limit' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/'],
            'volume_limit' => ['nullable', 'regex:/^\d+(\.\d+)?$/'],
            'rollover_money' => ['sometimes', 'boolean'],
            'rollover_volume' => ['sometimes', 'boolean'],
            'notify_enabled' => ['sometimes', 'boolean'],
            'notify_80' => ['sometimes', 'boolean'],
            'notify_90' => ['sometimes', 'boolean'],
            'notify_100' => ['sometimes', 'boolean'],
            'notify_exceeded' => ['sometimes', 'boolean'],
            'notify_renewed' => ['sometimes', 'boolean'],
            'notify_pre_renewal' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('icon', $data) && $data['icon'] && ! IconLibrary::has($data['icon'])) {
            throw ValidationException::withMessages(['icon' => 'Unknown icon.']);
        }
        if (! empty($data['assigned_user_id']) && ! $family->members()->where('users.id', $data['assigned_user_id'])->exists()) {
            throw ValidationException::withMessages(['assigned_user_id' => 'Assignee must belong to this family.']);
        }
        if (! empty($data['vehicle_id'])) {
            $vehicle = Vehicle::query()->find($data['vehicle_id']);
            if (! $vehicle) {
                throw ValidationException::withMessages(['vehicle_id' => 'Vehicle must belong to this family.']);
            }
        }

        $unit = $data['volume_unit'] ?? $card?->volume_unit ?? 'l';
        $out = [];
        foreach (['name', 'description', 'assigned_user_id', 'vehicle_id', 'currency', 'volume_unit', 'funding_source', 'billing_start_day'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key];
            }
        }
        if (array_key_exists('icon', $data)) {
            $out['icon'] = $data['icon'] ?: 'fuel';
        } elseif (! $card) {
            $out['icon'] = 'fuel';
        }
        if (array_key_exists('color', $data)) {
            $out['color'] = $data['color'] ?: SpendCategory::COLORS[0];
        } elseif (! $card) {
            $out['color'] = SpendCategory::COLORS[0];
        }
        foreach (['rollover_money', 'rollover_volume', 'notify_enabled', 'notify_80', 'notify_90', 'notify_100', 'notify_exceeded', 'notify_renewed', 'notify_pre_renewal'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $out[$flag] = $request->boolean($flag);
            } elseif (! $card) {
                $out[$flag] = $flag !== 'rollover_money' && $flag !== 'rollover_volume';
            }
        }
        if (! $card) {
            $out['billing_start_day'] = (int) ($data['billing_start_day'] ?? 1);
            $out['rollover_money'] = $request->boolean('rollover_money');
            $out['rollover_volume'] = $request->boolean('rollover_volume');
        }
        if (array_key_exists('money_limit', $data)) {
            $out['money_limit_minor'] = $data['money_limit'] === null || $data['money_limit'] === ''
                ? null
                : FuelMoney::toMinor((string) $data['money_limit']);
        }
        if (array_key_exists('volume_limit', $data)) {
            $out['volume_limit_nl'] = $data['volume_limit'] === null || $data['volume_limit'] === ''
                ? null
                : FuelVolume::toNanolitres((string) $data['volume_limit'], $unit);
        }

        return $out;
    }

    private function authorizeCard(FuelCard $card): void
    {
        abort_unless((int) $card->family_id === (int) CurrentFamily::id(), 404);
    }

    private function authorizeManage(Request $request): void
    {
        $this->authorize('manageMembers', Family::findOrFail(CurrentFamily::id()));
    }

    private function canManage(Request $request): bool
    {
        return $request->user()->can('manageMembers', Family::findOrFail(CurrentFamily::id()));
    }
}
