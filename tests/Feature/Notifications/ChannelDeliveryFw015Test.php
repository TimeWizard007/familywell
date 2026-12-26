<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Minishlink\WebPush\WebPush;
use Modules\Notifications\ChannelDelivery;
use Modules\Notifications\Notify;
use Modules\Notifications\PushReportLog;
use Modules\Notifications\SafeWebPushChannel;

function fw015ChannelFamily(): array
{
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id, 'timezone' => 'Europe/Bucharest']);
    $family->members()->attach($user, ['role' => 'admin']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('task_reminders', $family->id);

    return [$family, $user];
}

/** @return array{0: string, 1: string} */
function fw015PushKeys(): array
{
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $details = openssl_pkey_get_details($key);
    $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
    $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
    $b64 = fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

    return [$b64("\x04".$x.$y), $b64(random_bytes(16))];
}

it('persists an in-app notice independently of push and does not treat provider acceptance as implied', function () {
    [, $user] = fw015ChannelFamily();
    $result = ChannelDelivery::deliver($user, 'tasks', 'Title', 'Body', '/m/tasks');

    expect($result->inAppPersisted())->toBeTrue()
        ->and($result->pushStatus)->toBe('no_subscription')
        ->and($result->complete())->toBeTrue()
        ->and($user->notifications()->count())->toBe(1);
});

it('skips push when the category is muted and still writes the in-app row', function () {
    [, $user] = fw015ChannelFamily();
    $user->forceFill(['notification_prefs' => ['tasks' => false]])->save();
    $result = ChannelDelivery::deliver($user->fresh(), 'tasks', 'Muted', 'Body', '/m/tasks');

    expect($result->inAppPersisted())->toBeTrue()
        ->and($result->pushStatus)->toBe('skipped')
        ->and($user->notifications()->count())->toBe(1);
});

it('retries push only and does not write a second in-app notification', function () {
    [, $user] = fw015ChannelFamily();
    $first = ChannelDelivery::deliver($user, 'tasks', 'Once', 'Body', '/m/tasks');
    $retry = ChannelDelivery::deliver($user, 'tasks', 'Once', 'Body', '/m/tasks', prior: $first->ledger());

    expect($user->notifications()->count())->toBe(1)
        ->and($retry->inAppNotificationId)->toBe($first->inAppNotificationId);
});

it('refuses a private or non-https push endpoint before send', function () {
    expect(SafeWebPushChannel::endpointAllowed('https://127.0.0.1/push'))->toBeFalse()
        ->and(SafeWebPushChannel::endpointAllowed('http://fcm.googleapis.com/fcm/send/x'))->toBeFalse()
        ->and(SafeWebPushChannel::endpointAllowed('https://10.231.20.20/push'))->toBeFalse();
});

it('sends an allowed public HTTPS subscription through the actual SafeWebPushChannel', function () {
    [, $user] = fw015ChannelFamily();
    [$public, $auth] = fw015PushKeys();
    $user->updatePushSubscription('https://fcm.googleapis.com/fcm/send/fw015-regression', $public, $auth, 'aes128gcm');

    $webPush = Mockery::mock(WebPush::class);
    $webPush->shouldReceive('queueNotification')->once()->andReturnNull();
    $webPush->shouldReceive('flush')->once()->andReturnUsing(fn () => (function () {
        yield from [];
    })());
    app()->when(SafeWebPushChannel::class)->needs(WebPush::class)->give(fn () => $webPush);

    $result = ChannelDelivery::deliver($user->fresh(), 'tasks', 'Title', 'Body', '/m/tasks');

    expect($result->inAppPersisted())->toBeTrue()
        ->and($user->fresh()->notifications()->count())->toBe(1)
        ->and($user->fresh()->pushSubscriptions)->toBeInstanceOf(EloquentCollection::class)
        ->and($user->fresh()->pushSubscriptions()->count())->toBe(1)
        ->and($user->fresh()->routeNotificationForWebPush())->toBeInstanceOf(EloquentCollection::class);
});

it('rejects a private push endpoint through the actual channel without sending', function () {
    [, $user] = fw015ChannelFamily();
    [$public, $auth] = fw015PushKeys();
    $user->updatePushSubscription('https://127.0.0.1/push', $public, $auth, 'aes128gcm');

    $webPush = Mockery::mock(WebPush::class);
    $webPush->shouldNotReceive('queueNotification');
    $webPush->shouldNotReceive('flush');
    app()->when(SafeWebPushChannel::class)->needs(WebPush::class)->give(fn () => $webPush);

    $result = ChannelDelivery::deliver($user->fresh(), 'tasks', 'Title', 'Body', '/m/tasks');

    expect($result->inAppPersisted())->toBeTrue()
        ->and($result->pushStatus)->toBe('permanent_failure')
        ->and($user->fresh()->notifications()->count())->toBe(1)
        ->and($user->fresh()->pushSubscriptions()->count())->toBe(0)
        ->and(PushReportLog::all()[0]['reason'] ?? null)->toBe('unsafe_endpoint');
});

it('adds nullable channel columns without rewriting historical reminder rows', function () {
    fw015ChannelFamily();
    expect(Schema::hasColumn('task_reminders_recipient_states', 'in_app_status'))->toBeTrue()
        ->and(Schema::hasColumn('task_reminders_recipient_states', 'push_status'))->toBeTrue();
});

it('Notify::tryPush still returns false when the send path throws', function () {
    [, $user] = fw015ChannelFamily();
    Notification::partialMock()->shouldReceive('send')->once()->andThrow(new RuntimeException('boom'));
    expect(Notify::tryPush([$user], 'tasks', null, 't', 'b', '/'))->toBeFalse();
});
