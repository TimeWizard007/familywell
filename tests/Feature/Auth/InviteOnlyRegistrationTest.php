<?php

use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\User;
use App\Support\Translations;

// New accounts exist only for a valid family invitation. Existing sign-in paths are unchanged.

it('redirects registration to login and keeps a pending invitation', function () {
    $token = inviteRegistration('guest@example.com');

    $this->get('/register')->assertStatus(302)->assertRedirect(route('login'));
    expect(session('invite_token'))->toBe($token);
});

it('does not create an account without an invitation', function () {
    signInWithCode('new@example.com')->assertSessionHasErrors(['code' => Translations::get('auth.invite_required')]);

    $this->assertGuest();
    expect(User::where('email', 'new@example.com')->exists())->toBeFalse()
        ->and(session('auth.code_email'))->toBe('new@example.com');
});

it('refuses an unknown, short, long, expired, deleted, or mismatched invitation', function (string $prepare) {
    $token = match ($prepare) {
        'unknown' => str_repeat('b', 48),
        'short', 'long', 'expired', 'deleted', 'mismatch' => (function () use ($prepare) {
            $owner = User::factory()->create();
            $family = Family::factory()->create(['owner_id' => $owner->id]);
            $invite = $family->invitations()->create([
                'email' => 'new@example.com',
                'role' => 'member',
                'invited_by' => $owner->id,
                'token' => match ($prepare) {
                    'short' => str_repeat('a', 47),
                    'long' => str_repeat('c', 49),
                    default => null,
                },
                'expires_at' => $prepare === 'expired' ? now()->subMinute() : now()->addDay(),
            ]);
            if ($prepare === 'deleted') {
                $invite->delete();
            }
            if ($prepare === 'mismatch') {
                $invite->update(['email' => 'other@example.com']);
            }

            return $invite->token;
        })(),
    };
    session(['invite_token' => $token]);

    signInWithCode('new@example.com')->assertSessionHasErrors('code');

    $this->assertGuest();
    expect(User::where('email', 'new@example.com')->exists())->toBeFalse()
        ->and(session('invite_token'))->toBe($token);
})->with(['unknown', 'short', 'long', 'expired', 'deleted', 'mismatch']);

it('creates an account when the invitation email matches, then joins with that role', function () {
    $owner = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $owner->id]);
    $family->members()->attach($owner, ['role' => 'admin']);
    $invite = $family->invitations()->create([
        'email' => 'Grace@Example.com',
        'role' => 'admin',
        'invited_by' => $owner->id,
    ]);
    session(['invite_token' => $invite->token]);
    expect(strlen($invite->token))->toBe(48);

    signInWithCode('grace@example.com')->assertRedirect(route('onboarding.about'));
    expect(FamilyInvitation::where('token', $invite->token)->exists())->toBeTrue();

    $this->post('/onboarding/about', ['name' => 'Grace'])->assertRedirect(route('invite.show', $invite->token));
    $this->post("/invite/{$invite->token}")->assertRedirect(route('dashboard'));

    $grace = User::where('email', 'grace@example.com')->first();
    expect($grace->families)->toHaveCount(1)
        ->and($grace->families->first()->id)->toBe($family->id)
        ->and($grace->families->first()->pivot->role)->toBe('admin')
        ->and(FamilyInvitation::where('token', $invite->token)->exists())->toBeFalse()
        ->and(session('invite_token'))->toBeNull();
});

it('lets a family share link create more than one account and stays usable', function () {
    $token = inviteRegistration(null);

    signInWithCode('one@example.com')->assertRedirect(route('onboarding.about'));
    $this->post('/onboarding/about', ['name' => 'One'])->assertRedirect(route('invite.show', $token));
    $this->post("/invite/{$token}")->assertRedirect(route('dashboard'));

    $one = User::where('email', 'one@example.com')->first();
    expect($one->families)->toHaveCount(1)
        ->and($one->families->first()->pivot->role)->toBe('member')
        ->and(FamilyInvitation::where('token', $token)->exists())->toBeTrue();

    $this->post('/logout');
    session(['invite_token' => $token]);
    signInWithCode('two@example.com')->assertRedirect(route('onboarding.about'));

    expect(User::where('email', 'two@example.com')->exists())->toBeTrue()
        ->and(FamilyInvitation::where('token', $token)->exists())->toBeTrue();
});

it('signs an existing person in with no invitation', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);

    signInWithCode('ana@example.com')->assertRedirect(route('dashboard', absolute: false));
    $this->assertAuthenticatedAs($user);
});

it('signs an existing person in even when the pending invitation is for someone else', function () {
    $token = inviteRegistration('other@example.com');
    $user = User::factory()->create(['email' => 'ana@example.com']);

    signInWithCode('ana@example.com')->assertRedirect(route('invite.show', $token));

    $this->assertAuthenticatedAs($user);
    expect(User::where('email', 'other@example.com')->exists())->toBeFalse()
        ->and($user->fresh()->families)->toHaveCount(0);
});
