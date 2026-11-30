<?php

namespace Modules\Calendar\Mcp;

use App\Mcp\Tool;
use App\Support\Sharing\ShareAccess;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Calendar\CalendarEvent;
use Modules\Tasks\Mcp\TaskData;

// The tasks tools can't reach event to-dos (they resolve tasks through a list), so the calendar owns them:
// this creates one; calendar_update_todo / calendar_delete_todo edit, tick and delete it afterwards.
class AddTodo extends Tool
{
    protected string $module = 'calendar';

    protected string $access = 'write';

    protected string $name = 'calendar_add_todo';

    protected string $description = 'Use this when the user wants a to-do attached to a calendar event, e.g. "book hotel" for a trip. Optionally a sub-task of one of the event\'s to-dos, with a due date and an assignee. For one day of a multi-day event (e.g. "buy fish on day 3"), set due_date to that day: that makes it the day\'s to-do. Do not use for a stand-alone to-do (that is tasks_create_task).';

    protected string $title = 'Add to-do to event';

    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->description('Calendar event id, from calendar_list_entries or calendar_get_event.')->required(),
            'title' => $schema->string()->description('What needs doing, e.g. "Book hotel".')->required(),
            'due_date' => $schema->string()->description('Y-m-d; a date inside the event makes it that day\'s to-do.'),
            'due_time' => $schema->string()->description('Optional H:i local time with due_date.')->nullable(),
            'assigned_to' => $schema->integer()->description('Family member user id.'),
            'parent_id' => $schema->integer()->description('Make it a sub-task of one of the event\'s to-dos.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'event_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'due_time' => ['nullable', 'date_format:H:i'],
            // Same assignee rule as the tasks/projects tools: a user id from another family must not be
            // assigned (or pushed a notification across families).
            'assigned_to' => ['nullable', 'integer', Rule::in(TaskData::memberIds())],
            'parent_id' => ['nullable', 'integer'],
        ]);
        if (empty($data['due_date'])) {
            $data['due_time'] = null;
        }
        $e = CalendarEvent::find($data['event_id']);
        if (! $e || ! app(ShareAccess::class)->canEdit($this->user(), $e)) {
            return $this->notFound('Event');
        }
        $t = $e->addTask($this->user(), $data);

        // To-dos have no page of their own: link back to the event's page, same as CalendarData::payload.
        return Response::structured(['id' => $t->id, 'title' => $t->title, 'done' => false, 'event_id' => $e->id, 'url' => $this->url("/m/calendar/events/{$e->id}")]);
    }
}
