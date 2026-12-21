<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAssetCare;
use Modules\Inventory\InventoryAssets;

class ListUpcomingMaintenance extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'read';

    protected string $name = 'inventory_list_upcoming_maintenance';

    protected string $description = 'Use this when the user asks which household assets have upcoming, due or overdue maintenance. Sold, disposed and lost assets are omitted. Read-only.';

    protected string $title = 'List upcoming maintenance';

    public function schema(JsonSchema $schema): array
    {
        return [
            'bucket' => $schema->string()->description('upcoming, today, overdue or all.'),
            'q' => $schema->string()->description('Optional search.'),
            'recent_cursor' => $schema->string()->description('Cursor for recently completed maintenance.'),
            'repair_cursor' => $schema->string()->description('Cursor for assets currently under repair.'),
        ] + $this->pageSchema($schema);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'bucket' => ['nullable', 'string'],
            'q' => ['nullable', 'string'],
        ]);

        $page = $this->page(InventoryAssetCare::planQuery($data['bucket'] ?? null, $data['q'] ?? null), $request);
        $recent = $this->page(InventoryAssetCare::recentMaintenanceQuery(), $request, $request->get('recent_cursor', 0));
        $repair = $this->page(InventoryAssetCare::repairQuery(), $request, $request->get('repair_cursor', 0));

        return Response::structured([
            'plans' => $page['items']->map(fn ($plan) => InventoryAssetCare::planRow($plan))->values()->all(),
            'recent' => $recent['items']->map(fn ($row) => InventoryAssetCare::maintenancePayload($row) + [
                'asset' => $row->asset ? InventoryAssets::payload($row->asset) : null,
            ])->values()->all(),
            'repair' => $repair['items']->map(fn ($asset) => InventoryAssets::payload($asset))->values()->all(),
            'next_cursor' => $page['next_cursor'],
            'recent_next_cursor' => $recent['next_cursor'],
            'repair_next_cursor' => $repair['next_cursor'],
        ]);
    }
}
