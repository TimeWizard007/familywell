<?php

namespace Modules\Vehicles\Mcp;

use App\Mcp\Tool;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Vehicles\FuelCard;
use Modules\Vehicles\FuelCardAccess;
use Modules\Vehicles\FuelCardPeriods;

#[IsReadOnly]
class ListFuelCards extends Tool
{
    protected string $module = 'vehicles';

    protected string $name = 'vehicles_list_fuel_cards';

    protected string $description = 'Use this when the user asks about family fuel cards, remaining allowance or renewal dates. Returns each active card with current-period money and volume usage. Read-only.';

    protected string $title = 'List fuel cards';

    public function handle(Request $request): Response|ResponseFactory
    {
        $cards = FuelCardAccess::visibleQuery($this->user())->whereNull('archived_at')->orderBy('name')->get()
            ->map(fn (FuelCard $card) => $card->toPayload(FuelCardPeriods::ensureCurrent($card)))
            ->values();

        return Response::structured(['cards' => $cards]);
    }
}
