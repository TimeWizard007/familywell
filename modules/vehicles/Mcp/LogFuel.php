<?php

namespace Modules\Vehicles\Mcp;

use App\Mcp\Tool;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Vehicles\FuelFillIdempotency;
use Modules\Vehicles\VehicleExpenseLink;

class LogFuel extends Tool
{
    protected string $module = 'vehicles';

    protected string $access = 'write';

    protected string $name = 'vehicles_log_fuel';

    protected string $description = 'Use this when the user filled up a car. The odometer moves forward to the given reading. With add_expense=true and a cost it is also recorded in Spending, linked to the car.';

    protected string $title = 'Log fuel fill-up';

    public function schema(JsonSchema $schema): array
    {
        return [
            'vehicle_id' => $schema->integer()->description('Car id, from vehicles_list.')->required(),
            'liters' => $schema->number()->description('Litres filled, e.g. 42.5.')->required(),
            'mileage_km' => $schema->integer()->description('Odometer at the fill, in km.')->required(),
            'cost' => $schema->number()->description('Total paid, in the family\'s currency.'),
            'filled_on' => $schema->string()->format('date')->description('YYYY-MM-DD (default: today).'),
            'full_tank' => $schema->boolean()->description('Filled to full (default true); needed for consumption figures.'),
            'station' => $schema->string()->description('Fuel station name.'),
            'note' => $schema->string()->description('Free-text note.'),
            'add_expense' => $schema->boolean()->description('Also record the cost in Spending (default false, like the app). Personal fuel cards default to true.'),
            'fuel_card_id' => $schema->integer()->description('Optional fuel card id.'),
            'volume_quantity' => $schema->number()->description('Original quantity in volume_unit. Defaults to liters.'),
            'volume_unit' => $schema->string()->description('l, us_gal or imp_gal.'),
            'currency' => $schema->string()->description('ISO currency of cost. Defaults to the card or family currency.'),
            'settled_amount' => $schema->number()->description('Settled amount in the card currency when FX is unavailable.'),
            'confirm_historical' => $schema->boolean()->description('Confirm opening a period before the earliest known card period.'),
            'idempotency_key' => $schema->string()->description('Optional retry key so a repeated call does not log the same fill twice.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'vehicle_id' => ['required', 'integer'],
            'liters' => ['required', 'numeric', 'gt:0'],
            'mileage_km' => ['required', 'integer', 'min:0'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'filled_on' => ['nullable', 'date'],
            'full_tank' => ['sometimes', 'boolean'],
            'station' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:255'],
            'add_expense' => ['sometimes', 'boolean'],
            'fuel_card_id' => ['nullable', 'integer'],
            'volume_quantity' => ['nullable', 'numeric', 'gt:0'],
            'volume_unit' => ['nullable', 'in:l,us_gal,imp_gal'],
            'currency' => ['nullable', 'string', 'size:3'],
            'settled_amount' => ['nullable', 'numeric', 'min:0'],
            'confirm_historical' => ['sometimes', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ]);
        $v = VehicleData::vehicle($data['vehicle_id']);
        if (! $v) {
            return $this->notFound('Vehicle');
        }
        if (($data['add_expense'] ?? false) && ! VehicleData::spendingEnabled()) {
            return Response::error('Spending is not turned on for this family, so the fill cannot be recorded as an expense. Log it without add_expense.');
        }

        try {
            $payload = [
                'filled_on' => $data['filled_on'] ?? FamilyClock::today(),
                'liters' => $data['liters'],
                'mileage' => (int) $data['mileage_km'],
                'cost' => $data['cost'] ?? null,
                'is_full_tank' => $data['full_tank'] ?? true,
                'station' => $data['station'] ?? null,
                'note' => $data['note'] ?? null,
                'fuel_card_id' => $data['fuel_card_id'] ?? null,
                'volume_quantity' => $data['volume_quantity'] ?? null,
                'volume_unit' => $data['volume_unit'] ?? null,
                'currency' => $data['currency'] ?? null,
                'settled_amount' => $data['settled_amount'] ?? null,
                'confirm_historical' => $data['confirm_historical'] ?? false,
            ];
            if (array_key_exists('add_expense', $data)) {
                $payload['create_expense'] = (bool) $data['add_expense'];
            }
            $entry = FuelFillIdempotency::run($data['idempotency_key'] ?? null, ['vehicle_id' => $v->id] + $payload, $this->user(), $v, function () use ($v, $payload) {
                return $v->logFuel($payload, $this->user());
            });
        } catch (ValidationException $e) {
            return Response::error(collect($e->errors())->flatten()->first() ?: 'Invalid fuel fill.');
        }

        $expenseRecorded = VehicleExpenseLink::where('fuel_entry_id', $entry->id)->exists();

        return Response::structured([
            'fuel_entry_id' => $entry->id,
            'expense_recorded' => $expenseRecorded,
            'vehicle' => VehicleData::summary($v->fresh(['maintenanceSchedules', 'documents'])),
        ]);
    }
}
