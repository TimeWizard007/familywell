<?php

namespace Modules\Spending;

use App\Http\Middleware\TrackLastSeen;
use App\Models\EntityVisit;
use App\Models\Family;
use App\Models\User;
use App\Support\Add\AddContext;
use App\Support\Add\AddKinds;
use App\Support\Dashboard\DashboardItems;
use App\Support\Dashboard\DashboardSummaries;
use App\Support\Dashboard\DashboardWidgets;
use App\Support\Engagement;
use App\Support\Guests\GuestableRegistry;
use App\Support\Mcp\McpTools;
use App\Support\Modules\Hooks;
use App\Support\Modules\ModuleRegistry;
use App\Support\Search\SearchSources;
use App\Support\Sharing\ShareableRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use App\Support\Trash\Trash;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Modules\Notifications\NotificationCategories;
use Modules\Shopping\ShoppingFinishExpenseController;
use Modules\Spending\Mcp\SpendData;

class SpendingServiceProvider extends ServiceProvider
{
    private const CURRENCY_SYMBOL = ['EUR' => '€', 'USD' => '$', 'GBP' => '£', 'RON' => 'lei '];

    public function boot(): void
    {
        // "Just say it" in the Add sheet: an expense (AddKinds), paid by the person adding it, into the list on screen
        // or the family's "Others" list like the quick-add. Category 'other' => the auto-categorizer guesses it.
        AddKinds::register('expense', 'spending', [
            'fields' => [
                'note' => ['type' => 'text'],
                'amount' => ['type' => 'number', 'decimals' => 2, 'required' => true],
                'currency' => ['type' => 'text'],
                'shop' => ['type' => 'text'],
                'date' => ['type' => 'date'],
                // Add details (the Classic expense sheet's category and list). Paid by stays the person adding it, as on
                // the quick-add: who else can pay depends on the list's participants.
                // '' first: nothing picked = the auto-categorizer guesses, as on the quick-add.
                'category' => ['type' => 'choice', 'details' => true, 'choices' => fn () => [['value' => '', 'label' => Translations::get('add_details.category_auto')], ...SpendCategory::forFamily()
                    ->map(fn (SpendCategory $c) => ['value' => $c->key, 'label' => $c->is_default ? Translations::get("spending.category_{$c->key}") : $c->name])->values()->all()]],
                'list_id' => ['type' => 'choice', 'details' => true, 'choices' => fn (User $user) => SpendData::visibleEvents($user)->whereNull('archived_at')->orderBy('name')->get()
                    ->filter(fn (SpendEvent $e) => SpendData::event($user, $e->id, edit: true))
                    ->map(fn (SpendEvent $e) => ['value' => (string) $e->id, 'label' => $e->name])->values()->all()],
            ],
            // Named only, never created here (others() makes the list when it's missing): reading has no side effects.
            'target' => fn (User $user, AddContext $ctx, array $v) => ($ctx->module === 'spending' && $ctx->entityId ? SpendData::event($user, $ctx->entityId, edit: true)?->name : null)
                ?? Translations::get('spending.others_list'),
            'save' => function (User $user, array $v, AddContext $ctx) {
                // A list picked in Add details wins; one this person can't add to is an error, never a silent fallback.
                $picked = filled($v['list_id'] ?? null) ? (SpendData::event($user, $v['list_id'], edit: true)
                    ?? throw ValidationException::withMessages(['list_id' => Translations::get('add_details.list_gone')])) : null;
                $event = $picked ?? ($ctx->module === 'spending' && $ctx->entityId ? SpendData::event($user, $ctx->entityId, edit: true) : null) ?? SpendEvent::others($user);
                $currency = strtoupper((string) ($v['currency'] ?? ''));
                [$spend] = SpendData::addExpense($user, $event, [
                    'amount' => $v['amount'] ?? null,
                    'currency' => in_array($currency, Currencies::ALL, true) ? $currency : $event->currency,
                    // Unpicked = 'other', which the auto-categorizer then guesses; a picked one is checked by spendRules.
                    'category' => filled($v['category'] ?? null) ? $v['category'] : 'other',
                    'payer_key' => 'u'.$user->id,
                    'note' => $v['note'] ?? null,
                    'store' => $v['shop'] ?? null,
                    'spent_at' => $v['date'] ?? now()->toDateString(),
                ]);

                return ['title' => $spend->note ?: ($spend->store ?: SpendData::money((int) $spend->amount).' '.$spend->currency), 'url' => "/m/spending/events/{$event->id}"];
            },
        ]);
        AddKinds::screen('spending', fn (?int $id, User $user) => $id && ($e = SpendData::event($user, $id)) ? "the spending list {$e->name}" : null);

        // "Your modules" tile: this month's total, the same number as the dashboard's Spending card.
        DashboardSummaries::register('spending', function (int $userId) {
            [$eventCcy, $currency, $total] = self::homeMonthToDate($userId);
            $amount = (new \NumberFormatter(app()->getLocale(), \NumberFormatter::CURRENCY))->formatCurrency($total / 100, $currency);

            return ['key' => 'dashboard.sum_spending', 'params' => ['amount' => $amount]];
        });
        // Adding a Spend counts as using this module (paywall timing + the admin's progress bar).
        Engagement::track('spending', Spend::class);
        // Classic add's sub line ("last: bananas"): this person's newest expense with a note they can still see, through its list's sharing (the note is what it was for).
        AddKinds::last('spending', fn (User $u) => Spend::where('created_by', $u->id)->whereNotNull('note')->whereIn('spend_event_id', SpendData::visibleEvents($u)->select('id'))->latest('id')->value('note'));

        // A new family's default currency is where its creator signs up from: Cloudflare's country on the
        // onboarding request -> that country's currency (RO -> RON). Unknown country (local, Tor, no
        // Cloudflare) leaves it unset, which falls back to Currencies::FALLBACK. Changeable in Settings.
        // The "Region & units" sheet (onboarding step 1 and Settings, see App\Support\Region) shows that guess
        // (onboarding.region) or the family's current one (family.region) and can change it: family.region.save
        // (fired after family.created in onboarding, so a pick there wins over the country guess).
        app(Hooks::class)->listen('onboarding.region', fn (array $region, ?string $country) => [
            ...$region, 'currency' => Currencies::forCountry($country) ?? Currencies::FALLBACK, 'currencies' => Currencies::ALL,
        ]);
        app(Hooks::class)->listen('family.created', function (Family $family, Request $request) {
            if ($currency = Currencies::forCountry(TrackLastSeen::country($request))) {
                SpendSetting::current($family->id)->update(['default_currency' => $currency]);
            }
        });
        app(Hooks::class)->listen('family.region', function (array $region, int $familyId, ?int $userId) {
            // Unset falls back to Currencies::FALLBACK everywhere money is shown, so that's what "current" is.
            $region['currency'] = SpendSetting::defaultCurrency($familyId) ?? Currencies::FALLBACK;
            $region['currencies'] = Currencies::ALL;
            // The preview's amount: the latest expense this person can see (lists can be private).
            if ($userId) {
                $cents = Spend::where('family_id', $familyId)
                    ->whereHas('event', fn ($q) => $q->visibleTo($userId))
                    ->latest('spent_at')->value('amount');
                if ($cents) {
                    $region['samples']['cents'] = (int) $cents;
                }
            }

            return $region;
        });
        app(Hooks::class)->listen('family.region.save', function (Family $family, array $input) {
            if (in_array($input['currency'] ?? null, Currencies::ALL, true)) {
                SpendSetting::current($family->id)->update(['default_currency' => $input['currency']]);
            }
        });

        // MCP: tools an AI assistant can use on this module, gated by the `spending:read` / `spending:write`
        // scopes the person grants on the consent screen (see docs/mcp.md). No split/balance editing,
        // receipt upload or list management in v1.
        McpTools::register('spending', 'Spending', [
            Mcp\ListExpenses::class, Mcp\GetExpense::class, Mcp\Summary::class, Mcp\ListCategories::class,
            Mcp\AddExpense::class, Mcp\UpdateExpense::class, Mcp\DeleteExpense::class, Mcp\CreateList::class, Mcp\MoveExpense::class, Mcp\AddGuest::class,
            Mcp\ListDeleted::class, Mcp\Restore::class,
        ]);

        // Reversible delete: trashed rows are purged after the retention window (trash:purge).
        // What this module shows in Settings > Recently deleted and its MCP trash tools.
        SpendShopping::listen();
        Trash::source('spending', SpendingTrash::class);
        Trash::register(Spend::class);
        Trash::register(SpendSettlement::class); // deleted transfers, purged with the expenses
        // Opt spend events into the core sharing system (addressable as `spend_event` in share URLs).
        ShareableRegistry::register('spend_event', SpendEvent::class);

        NotificationCategories::register('spending', 'Spending', 'wallet');
        // Opt them into the core guest-sharing system too (named participants + unguessable link).
        GuestableRegistry::register('spend_event', SpendEvent::class);

        // Surface the family's spend events on the dashboard (the entities themselves, deep-linked),
        // not just a link to the module. Respects sharing: only events the viewer can see.
        DashboardItems::register('spending', function () {
            $userId = auth()->id();
            $familyId = CurrentFamily::id();
            if (! $userId || ! $familyId || ! app(ModuleRegistry::class)->isEnabled('spending', $familyId)) {
                return [];
            }

            // "Pick up where you left off": events opened in the last few days, tagged with when.
            $visits = EntityVisit::recentMap('spend_event');
            if ($visits->isEmpty()) {
                return [];
            }

            return SpendEvent::query()
                ->withSum('spends', 'base_amount')
                ->with(['shareSetting', 'shares'])
                ->whereIn('id', $visits->keys())
                ->whereNull('archived_at') // archived events drop off the dashboard
                ->get()
                ->filter(fn (SpendEvent $e) => $e->visibility() === 'family' || $e->shares->contains('user_id', $userId))
                ->map(function (SpendEvent $e) use ($visits) {
                    // Show the card in the list's chosen display currency (converted from the frozen
                    // base sum), matching the overview and detail views. Falls back to base.
                    $display = $e->display_currency ?: $e->currency;
                    $total = Fx::convert((int) $e->spends_sum_base_amount, $e->currency, $display);

                    return [
                        'title' => $e->name,
                        'subtitle' => (self::CURRENCY_SYMBOL[$display] ?? $display.' ').number_format($total / 100, 2),
                        'href' => "/m/spending/events/{$e->id}",
                        'category' => 'spending',
                        // The event's own lucide icon key (null keeps the module default on the dashboard).
                        'icon' => $e->icon ?: 'wallet',
                        'visitedAt' => $visits[$e->id]->toIso8601String(),
                    ];
                })->values()->all();
        });

        // Dashboard headline card: this month's total across the lists the viewer can see, in the same
        // display currency as the Spending overview widget (shared MonthToDate math). null = off the page.
        DashboardWidgets::register('spending', function () {
            $userId = auth()->id();
            $familyId = CurrentFamily::id();
            if (! $userId || ! $familyId || ! app(ModuleRegistry::class)->isEnabled('spending', $familyId)) {
                return null;
            }
            [$eventCcy, $currency, $total] = self::homeMonthToDate($userId);

            return ['total' => $total, 'currency' => $currency, ...MonthToDate::weeks($eventCcy, $currency)];
        });

        // H5 search: expense note/store/category match, only events this user can see. Meta is
        // "amount · date · snippet" — the snippet comes from whichever of note/store matched.
        SearchSources::register('spending', function (string $q, int $userId) {
            $spends = SearchSources::ilike(
                Spend::query()->with('event')->whereHas('event', fn ($e) => $e->visibleTo($userId)),
                ['note', 'store', 'category'], $q
            )->orderByDesc('spent_at')->orderByDesc('id')->limit(20)->get();

            return $spends->map(function (Spend $s) use ($q) {
                $amount = (new \NumberFormatter(app()->getLocale(), \NumberFormatter::CURRENCY))->formatCurrency($s->amount / 100, $s->currency);
                $snippet = SearchSources::snippet(trim(($s->note ?? '').' '.($s->store ?? '')), $q);

                return [
                    'module' => 'spending', 'title' => $s->store ?: ($s->event?->name ?? Translations::get('nav.spending')),
                    'meta' => "{$amount} · ".SearchSources::formatDate($s->spent_at)." · {$snippet}",
                    'href' => "/m/spending/events/{$s->spend_event_id}", 'icon' => 'wallet',
                ];
            })->values()->all();
        });

        // Full Inertia pages (not a dashboard widget): Spending is a whole app section. Gated by
        // `module:spending` so it is only reachable when the family has enabled it.
        Route::middleware(['web', 'auth', 'family', 'module:spending'])
            ->prefix('m/spending')
            ->name('spending.')
            ->group(function () {
                Route::get('/', [SpendingController::class, 'index'])->name('index');
                Route::get('/analytics', [SpendingController::class, 'analytics'])->name('analytics');
                Route::get('/month-expenses', [SpendingController::class, 'monthExpenses'])->name('month.expenses');
                // Module settings: default currency + definable categories. Reads are open to members;
                // the write endpoints authorize admin-only inside the controller.
                Route::get('/settings', [SpendingController::class, 'settings'])->name('settings');
                Route::patch('/settings', [SpendingController::class, 'updateSettings'])->name('settings.update');
                Route::patch('/appearance', [SpendingController::class, 'updateAppearance'])->name('appearance.update');
                Route::post('/settings/recategorize', [SpendingController::class, 'recategorize'])->name('settings.recategorize');
                Route::post('/categories', [SpendingController::class, 'storeCategory'])->name('categories.store');
                Route::patch('/categories/{category}', [SpendingController::class, 'updateCategory'])->name('categories.update');
                Route::delete('/categories/{category}', [SpendingController::class, 'destroyCategory'])->name('categories.destroy');
                Route::post('/categories/{category}/restore', [SpendingController::class, 'restoreCategory'])->name('categories.restore');
                Route::post('/events', [SpendingController::class, 'storeEvent'])->name('events.store');
                Route::post('/sources', [SpendingController::class, 'storeSource'])->name('sources.store');
                // Throttled: each scan is a paid model call, so cap per-user bursts.
                Route::post('/scan-receipt', [SpendingController::class, 'scanReceipt'])->middleware('throttle:20,1')->name('scan');
                Route::get('/events/{event}', [SpendingController::class, 'show'])->name('show');
                Route::patch('/events/{event}', [SpendingController::class, 'updateEvent'])->name('events.update');
                Route::patch('/events/{event}/participants/{key}', [SpendingController::class, 'updateParticipant'])->name('participants.update');
                Route::get('/events/{event}/stats', [SpendingController::class, 'stats'])->name('stats');
                Route::post('/events/{event}/spends', [SpendingController::class, 'storeSpend'])->name('spends.store');
                // Expense-first add from the overview: optional event_id, else the family's "Others" list.
                Route::post('/spends', [SpendingController::class, 'storeQuickSpend'])->name('spends.quick');
                Route::get('/finish-expense', [ShoppingFinishExpenseController::class, 'defaults'])->name('finish-expense');
                Route::post('/finish-expense', [ShoppingFinishExpenseController::class, 'store'])->name('finish-expense.store');
                // Type-ahead AI category suggestion (paid model call per request => throttled).
                Route::post('/spends/suggest-category', [SpendingController::class, 'suggestCategory'])->middleware('throttle:60,1')->name('spends.suggest');
                Route::post('/events/{event}/settle', [SpendingController::class, 'settle'])->name('settle');
                Route::patch('/transfers/{settlement}', [SpendingController::class, 'updateTransfer'])->whereNumber('settlement')->name('transfers.update');
                Route::delete('/transfers/{settlement}', [SpendingController::class, 'destroyTransfer'])->whereNumber('settlement')->name('transfers.destroy');
                Route::patch('/spends/{spend}', [SpendingController::class, 'updateSpend'])->name('spends.update');
                Route::post('/spends/{spend}/duplicate', [SpendingController::class, 'duplicateSpend'])->name('spends.duplicate');
                Route::post('/spends/{spend}/move', [SpendingController::class, 'moveSpend'])->name('spends.move');
                Route::get('/spends/receipts/{receipt}', [SpendingController::class, 'receiptFile'])->name('receipts.show');
                Route::delete('/spends/{spend}', [SpendingController::class, 'destroySpend'])->name('spends.destroy');
            });

        // Public guest writes: editor guests add/edit/delete their own spends through the guest link.
        // No auth or family middleware; each request is authorized by the link token + the acting
        // guest's role (GuestAccess). Throttled since it's unauthenticated. 'web' gives it a session.
        Route::middleware(['web', 'throttle:60,1'])
            ->prefix('m/spending/guest/{token}')
            ->name('spending.guest.')
            ->group(function () {
                Route::post('/spends', [GuestSpendController::class, 'store'])->name('spends.store');
                Route::patch('/spends/{spend}', [GuestSpendController::class, 'update'])->name('spends.update');
                Route::delete('/spends/{spend}', [GuestSpendController::class, 'destroy'])->name('spends.destroy');
                Route::post('/settle', [GuestSpendController::class, 'settle'])->name('settle');
            });
    }

    /**
     * [lists => currency, display currency, month-to-date cents] for Home: its Spending card and its status line both
     * worked this out (6 queries twice per Home visit). Once per request here, on the request attribute bag so it
     * dies with the request; MonthToDate itself stays uncached for the pages that write and then read.
     *
     * @return array{0: Collection<int, string>, 1: string, 2: int}
     */
    private static function homeMonthToDate(int $userId): array
    {
        $bag = app('request')->attributes;
        $key = 'spending.mtd.'.CurrentFamily::id().".{$userId}";
        if (! $bag->has($key)) {
            $eventCcy = MonthToDate::visibleEventCurrencies($userId);
            $currency = MonthToDate::displayCurrencyFor($eventCcy);
            $bag->set($key, [$eventCcy, $currency, MonthToDate::total($eventCcy, $currency)]);
        }

        return $bag->get($key);
    }
}
