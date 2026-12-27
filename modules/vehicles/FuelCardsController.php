<?php

namespace Modules\Vehicles;

use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Spending\Currencies;
use Modules\Spending\IconLibrary;
use Modules\Spending\SpendCategory;
use Modules\Spending\SpendSetting;

/**
 * FW-007 / FW-012 P4: fuel-card CRUD, archive/restore, period reads, current-period
 * allowance adjustments, and the Inertia dashboard. Adult members may create cards.
 * Visibility and ownership decide view and manage; family admin is not a private-card bypass.
 */
class FuelCardsController extends Controller
{
    public function index(Request $request): JsonResponse|Response
    {
        $includeArchived = $request->boolean('archived');
        $cards = FuelCardAccess::visibleQuery($request->user())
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
            'canCreate' => FuelCardAccess::canCreate($request->user()),
            'canManage' => FuelCardAccess::canCreate($request->user()),
        ];

        if ($request->wantsJson()) {
            return response()->json($payload);
        }

        return Inertia::render('vehicles/fuel-cards/index', $payload + $this->formMeta());
    }

    public function create(Request $request): Response
    {
        $this->authorizeCreate($request);

        return Inertia::render('vehicles/fuel-cards/form', [
            'card' => null,
            'canManage' => true,
            'canChangeVisibility' => true,
            ...$this->formMeta(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeCreate($request);
        $data = $this->validated($request);
        $card = FuelCard::create([
            ...$data,
            'created_by' => $request->user()->id,
            'visibility' => $data['visibility'] ?? FuelCardAccess::PRIVATE,
        ]);
        FuelCardPeriods::ensureCurrent($card);

        return redirect()->route('vehicles.fuel-cards.show', $card);
    }

    public function show(Request $request, FuelCard $card): JsonResponse|Response
    {
        $this->authorizeView($request, $card);
        $period = $card->isArchived()
            ? $card->periods()->orderByDesc('starts_on')->first()
            : FuelCardPeriods::ensureCurrent($card);

        $payload = [
            'card' => $card->toPayload($period),
            'periods' => $card->periods()->orderByDesc('starts_on')->get()->map->toPayload($card)->values(),
            'adjustments' => $card->adjustments()->limit(50)->get()->map->toPayload()->values(),
            'fills' => $card->fills()->with('vehicle')->orderByDesc('filled_on')->orderByDesc('id')->limit(80)->get()
                ->map(fn (VehicleFuelEntry $e) => $e->toPayload() + [
                    'vehicleName' => trim(($e->vehicle?->make ?? '').' '.($e->vehicle?->model ?? '')) ?: null,
                    'kind' => 'fill',
                ])->values(),
            'history' => self::history($card),
            'canManage' => FuelCardAccess::canManage($request->user(), $card),
            'canChangeVisibility' => FuelCardAccess::canChangeVisibility($request->user(), $card),
            'configEffectiveOn' => $period ? $period->ends_on->copy()->addDay()->toDateString() : null,
        ];

        if ($request->wantsJson()) {
            return response()->json($payload);
        }

        return Inertia::render('vehicles/fuel-cards/show', $payload + $this->formMeta());
    }

    public function edit(Request $request, FuelCard $card): Response
    {
        $this->authorizeManageCard($request, $card);
        abort_if($card->isArchived(), 422, 'Archived cards cannot be edited.');
        $period = FuelCardPeriods::ensureCurrent($card);

        return Inertia::render('vehicles/fuel-cards/form', [
            'card' => $card->toPayload($period),
            'canManage' => true,
            'canChangeVisibility' => FuelCardAccess::canChangeVisibility($request->user(), $card),
            'configEffectiveOn' => $period->ends_on->copy()->addDay()->toDateString(),
            ...$this->formMeta(),
        ]);
    }

    public function update(Request $request, FuelCard $card): RedirectResponse
    {
        $this->authorizeManageCard($request, $card);
        abort_if($card->isArchived(), 422, 'Archived cards cannot be edited.');

        $data = $this->validated($request, $card);
        if (array_key_exists('visibility', $data) && $data['visibility'] !== $card->visibility) {
            abort_unless(FuelCardAccess::canChangeVisibility($request->user(), $card), 403);
            abort_if($data['visibility'] === FuelCardAccess::PRIVATE && ! $card->created_by, 422, 'A private card needs an owner.');
        }
        $card->update($data);
        FuelCardPeriods::ensureCurrent($card->fresh());

        return back();
    }

    public function archive(Request $request, FuelCard $card): RedirectResponse
    {
        $this->authorizeManageCard($request, $card);
        if (! $card->isArchived()) {
            $card->update(['archived_at' => now()]);
        }

        return back();
    }

    public function restore(Request $request, FuelCard $card): RedirectResponse
    {
        $this->authorizeManageCard($request, $card);
        if ($card->isArchived()) {
            $card->update(['archived_at' => null]);
            FuelCardPeriods::ensureCurrent($card->fresh());
        }

        return back();
    }

    public function periods(Request $request, FuelCard $card): JsonResponse
    {
        $this->authorizeView($request, $card);
        if (! $card->isArchived()) {
            FuelCardPeriods::ensureCurrent($card);
        }

        return response()->json([
            'periods' => $card->periods()->orderByDesc('starts_on')->get()->map->toPayload($card)->values(),
        ]);
    }

    public function adjust(Request $request, FuelCard $card): RedirectResponse
    {
        $this->authorizeManageCard($request, $card);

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
            'currentUserId' => (int) request()->user()->id,
            'today' => FamilyClock::today(),
            'canExpense' => app(ModuleRegistry::class)->isEnabled('spending', (int) CurrentFamily::id()),
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    private static function history(FuelCard $card)
    {
        $usages = $card->usages()->with(['vehicle', 'fuelEntry'])->orderByDesc('used_on')->orderByDesc('id')->limit(80)->get()
            ->map(fn (FuelCardUsageEntry $usage) => $usage->toPayload());
        $linkedFillIds = $usages->pluck('fuelEntryId')->filter()->all();
        $fills = $card->fills()->with('vehicle')->orderByDesc('filled_on')->orderByDesc('id')->limit(80)->get()
            ->reject(fn (VehicleFuelEntry $e) => in_array($e->id, $linkedFillIds, true))
            ->map(fn (VehicleFuelEntry $e) => $e->toPayload() + [
                'kind' => 'fill',
                'usedOn' => optional($e->filled_on)->toDateString(),
                'vehicleName' => trim(($e->vehicle?->make ?? '').' '.($e->vehicle?->model ?? '')) ?: null,
            ]);

        return $usages->concat($fills)
            ->sortByDesc(fn (array $row) => ($row['usedOn'] ?? $row['filledOn'] ?? '').'-'.str_pad((string) $row['id'], 10, '0', STR_PAD_LEFT))
            ->values()
            ->take(80);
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
            'visibility' => [$card ? 'sometimes' : 'nullable', 'string', Rule::in(FuelCardAccess::VISIBILITIES)],
            'family_id' => ['prohibited'],
            'created_by' => ['prohibited'],
            'owner_id' => ['prohibited'],
        ]);

        if (array_key_exists('icon', $data) && $data['icon'] && ! IconLibrary::has($data['icon'])) {
            throw ValidationException::withMessages(['icon' => 'Unknown icon.']);
        }
        if (! empty($data['assigned_user_id']) && ! $family->members()->where('users.id', $data['assigned_user_id'])->exists()) {
            throw ValidationException::withMessages(['assigned_user_id' => 'Assignee must belong to this family.']);
        }
        $visibility = $data['visibility'] ?? $card?->visibility ?? FuelCardAccess::PRIVATE;
        $ownerId = (int) ($card?->created_by ?? $request->user()->id);
        if ($visibility === FuelCardAccess::PRIVATE && ! empty($data['assigned_user_id']) && (int) $data['assigned_user_id'] !== $ownerId) {
            throw ValidationException::withMessages(['assigned_user_id' => 'Only the owner can receive notifications for a private card.']);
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
        if (array_key_exists('visibility', $data) && $data['visibility'] !== null && $data['visibility'] !== '') {
            $out['visibility'] = $data['visibility'];
        } elseif (! $card) {
            $out['visibility'] = FuelCardAccess::PRIVATE;
        }
        $visibility = $out['visibility'] ?? $card?->visibility ?? FuelCardAccess::PRIVATE;
        if ($visibility === FuelCardAccess::PRIVATE) {
            $out['assigned_user_id'] = (int) ($card?->created_by ?? $request->user()->id);
        }

        return $out;
    }

    private function authorizeView(Request $request, FuelCard $card): void
    {
        abort_unless((int) $card->family_id === (int) CurrentFamily::id(), 404);
        abort_unless(FuelCardAccess::canView($request->user(), $card), 404);
    }

    private function authorizeCreate(Request $request): void
    {
        abort_unless(FuelCardAccess::canCreate($request->user()), 403);
    }

    private function authorizeManageCard(Request $request, FuelCard $card): void
    {
        abort_unless((int) $card->family_id === (int) CurrentFamily::id(), 404);
        abort_unless(FuelCardAccess::canView($request->user(), $card) || (
            FuelCardAccess::isAdmin($request->user(), (int) $card->family_id) && $card->visibility === FuelCardAccess::FAMILY
        ), 404);
        abort_unless(FuelCardAccess::canManage($request->user(), $card), 403);
    }
}
