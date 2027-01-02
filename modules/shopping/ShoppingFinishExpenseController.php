<?php

namespace Modules\Shopping;

use App\Events\SpendingChanged;
use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Support\Modules\ModuleRegistry;
use App\Support\Realtime;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Notifications\Notify;
use Modules\Spending\Currencies;
use Modules\Spending\MonthToDate;
use Modules\Spending\Spend;
use Modules\Spending\SpendCategory;
use Modules\Spending\SpendEvent;
use Modules\Spending\SpendingController;
use Modules\Spending\SpendingUi;
use Modules\Spending\SpendSetting;
use Modules\Spending\SpendShopping;

class ShoppingFinishExpenseController extends Controller
{
    public function defaults(Request $request): JsonResponse
    {
        $this->authorizeFinish($request);
        $user = $request->user();
        $remembered = SpendShopping::rememberedEventId($user);
        $others = SpendEvent::others($user);

        return response()->json([
            'today' => FamilyClock::today(),
            'currency' => SpendSetting::defaultCurrency() ?? Currencies::FALLBACK,
            'payerKey' => 'u'.$user->id,
            'eventId' => $remembered ?? (int) $others->id,
            'rememberedEventId' => $remembered,
            'spendingLists' => SpendShopping::spendingListsForForm($user),
            'shoppingLists' => SpendShopping::listsForForm($user),
            'shops' => SpendShopping::shopsForForm(),
            'categories' => SpendCategory::payloadFor(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeFinish($request);
        $user = $request->user();
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:80'],
            'event_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['required', 'in:'.implode(',', SpendingController::CURRENCIES)],
            'category' => ['required', 'string'],
            'store' => ['nullable', 'string', 'max:120'],
            'spent_at' => ['required', 'date'],
            'shopping_list_id' => ['nullable', 'integer'],
            'shopping_shop_id' => ['nullable', 'integer'],
            'remember_list' => ['sometimes', 'boolean'],
            'add_anyway' => ['sometimes', 'boolean'],
        ]);

        $existing = Spend::includingExcluded()->where('idempotency_key', $data['idempotency_key'])->first();
        if ($existing) {
            return response()->json(['ok' => true, 'id' => $existing->id, 'duplicate' => true]);
        }

        $event = ! empty($data['event_id']) ? SpendEvent::findOrFail($data['event_id']) : SpendEvent::others($user);
        abort_unless(app(ShareAccess::class)->canEdit($user, $event), 403);
        abort_unless(in_array($data['category'], $event->categoryKeys(), true), 422);
        if (! SpendShopping::listIsValid($data['shopping_list_id'] ?? null, $user)) {
            throw ValidationException::withMessages(['shopping_list_id' => 'shopping_list_id']);
        }
        if (! SpendShopping::shopIsValid($data['shopping_shop_id'] ?? null)) {
            throw ValidationException::withMessages(['shopping_shop_id' => 'shopping_shop_id']);
        }

        $payload = [
            'amount' => $data['amount'],
            'currency' => $data['currency'],
            'category' => $data['category'],
            'payer_key' => 'u'.$user->id,
            'store' => $data['store'] ?? null,
            'spent_at' => $data['spent_at'],
            'shopping_list_id' => $data['shopping_list_id'] ?? null,
            'shopping_shop_id' => $data['shopping_shop_id'] ?? null,
        ];

        if (! $request->boolean('add_anyway')) {
            $visible = MonthToDate::visibleEventCurrencies((int) $user->id)->keys();
            if (Spend::looksDuplicate($payload, $visible)) {
                throw ValidationException::withMessages(['add_anyway' => Translations::get('spending.duplicate_warning')]);
            }
        }

        try {
            $spend = DB::transaction(function () use ($event, $payload, $data, $user) {
                Family::query()->whereKey(CurrentFamily::id())->lockForUpdate()->first();
                $again = Spend::includingExcluded()->where('idempotency_key', $data['idempotency_key'])->first();
                if ($again) {
                    return $again;
                }
                if (! in_array($payload['category'], $event->fresh()->categoryKeys(), true)) {
                    throw ValidationException::withMessages(['category' => $payload['category']]);
                }

                return $event->spends()->create([
                    ...$event->spendColumns($payload),
                    'created_by' => $user->id,
                    'idempotency_key' => $data['idempotency_key'],
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            $spend = Spend::includingExcluded()->where('idempotency_key', $data['idempotency_key'])->firstOrFail();

            return response()->json(['ok' => true, 'id' => $spend->id, 'duplicate' => true]);
        }

        if ($request->boolean('remember_list')) {
            SpendingUi::rememberShoppingEvent($user, (int) $event->id);
        }
        $amount = $data['currency'].' '.number_format((float) $data['amount'], 2);
        Notify::toAccessOf($event, 'spending', $user->id, $event->name, "{$user->name} added {$amount}", route('spending.show', $event, false));
        Realtime::broadcast(new SpendingChanged((int) CurrentFamily::id()));

        return response()->json(['ok' => true, 'id' => $spend->id, 'duplicate' => false]);
    }

    private function authorizeFinish(Request $request): void
    {
        $familyId = (int) CurrentFamily::id();
        abort_unless(app(ModuleRegistry::class)->isEnabled('spending', $familyId), 404);
        abort_unless(SpendShopping::shoppingEnabled($familyId), 404);
        abort_unless($request->user() !== null, 403);
    }
}
