<?php

namespace Modules\Vehicles\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Vehicles\FuelCard;
use Modules\Vehicles\FuelCardAccess;
use Modules\Vehicles\FuelCardPeriods;

#[IsReadOnly]
class GetFuelCard extends Tool
{
    protected string $module = 'vehicles';

    protected string $name = 'vehicles_get_fuel_card';

    protected string $description = 'Use this when the user asks about one fuel card: current allowance, remaining amounts, and previous billing periods. Read-only.';

    protected string $title = 'Get fuel card';

    public function schema(JsonSchema $schema): array
    {
        return [
            'fuel_card_id' => $schema->integer()->description('Fuel card id, from vehicles_list_fuel_cards.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate(['fuel_card_id' => ['required', 'integer']]);
        $card = FuelCard::query()->find($data['fuel_card_id']);
        if (! $card || ! FuelCardAccess::canView($this->user(), $card)) {
            return $this->notFound('Fuel card');
        }
        $period = $card->isArchived()
            ? $card->periods()->orderByDesc('starts_on')->first()
            : FuelCardPeriods::ensureCurrent($card);

        return Response::structured([
            'card' => $card->toPayload($period),
            'periods' => $card->periods()->orderByDesc('starts_on')->get()->map->toPayload($card)->values(),
        ]);
    }
}
