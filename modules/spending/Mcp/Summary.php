<?php

namespace Modules\Spending\Mcp;

use App\Mcp\Tool;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Spending\Fx;
use Modules\Spending\MonthToDate;
use Modules\Spending\Spend;

#[IsReadOnly]
class Summary extends Tool
{
    protected string $module = 'spending';

    protected string $name = 'spending_get_summary';

    protected ?string $app = 'spending';

    protected string $description = 'Use this when the user asks how much was spent over a period (default: this month so far). Returns the total across the lists this person can see in one display currency, broken down by category and by shop. Expenses kept out of monthly spending (e.g. a project budget) are not counted. Read-only.';

    protected string $title = 'Get spending summary';

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->format('date')->description('Start date, YYYY-MM-DD (default: first of this month).'),
            'to' => $schema->string()->format('date')->description('End date, YYYY-MM-DD (default: today).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $f = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        // Defaults: this month to today on the family's calendar (FamilyClock).
        $from = $f['from'] ?? FamilyClock::date()->startOfMonth()->toDateString();
        $to = $f['to'] ?? FamilyClock::today();

        // Same conventions as the app's "this month" figure (MonthToDate): visible, non-archived lists, only
        // expenses that count in monthly spending, each list's frozen base amounts, rolled into the
        // family's display currency at today's rate.
        $eventCcy = MonthToDate::visibleEventCurrencies($this->user()->id);
        $currency = MonthToDate::displayCurrencyFor($eventCcy);

        $rows = $eventCcy->isEmpty() ? collect() : Spend::query()
            ->whereIn('spend_event_id', $eventCcy->keys())
            ->countsInMonthly() // same exclusion as the app's monthly figures and analytics
            ->whereDate('spent_at', '>=', $from)->whereDate('spent_at', '<=', $to)
            ->get(['spend_event_id', 'category', 'store', 'base_amount']);

        $total = 0;
        $byCategory = [];
        $byShop = [];
        $count = 0;
        foreach ($rows as $r) {
            // Per expense, same as the monthly page, so a grouped sum cannot drift by a cent.
            $cents = Fx::convert((int) $r->base_amount, (string) $eventCcy[$r->spend_event_id], $currency);
            $total += $cents;
            $count++;
            $byCategory[$r->category] = ($byCategory[$r->category] ?? 0) + $cents;
            $shop = $r->store ?? '(no shop)';
            $byShop[$shop] = ($byShop[$shop] ?? 0) + $cents;
        }
        arsort($byCategory);
        arsort($byShop);
        $fmt = fn (array $m) => collect($m)->map(fn ($c, $k) => ['name' => (string) $k, 'amount' => SpendData::money($c)])->values();

        return Response::structured([
            'from' => $from,
            'to' => $to,
            'currency' => $currency,
            'total' => SpendData::money($total),
            'expense_count' => $count,
            'by_category' => $fmt($byCategory),
            'by_shop' => $fmt($byShop),
        ]);
    }
}
