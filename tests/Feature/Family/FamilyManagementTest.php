<?php

use App\Mail\FamilyInvitationMail;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/../Admin/helpers.php';

// A family with an admin (owner) and a plain member; the family is active in session.
function managedFamily(): array
{
    $admin = User::factory()->create();
    $member = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $admin->id]);
    $family->members()->attach($admin, ['role' => 'admin']);
    $family->members()->attach($member, ['role' => 'member']);
    session(['active_family_id' => $family->id]);

    return [$family, $admin, $member];
}

it('lets an admin edit the family details', function () {
    [$family, $admin] = managedFamily();

    actingAs($admin)->patch('/family', [
        'name' => 'The Riveras', 'description' => 'Home base', 'color' => '#D4943A', 'emoji' => '🏡',
    ])->assertRedirect();

    expect($family->fresh())->name->toBe('The Riveras')->emoji->toBe('🏡')->color->toBe('#D4943A');
});

it('accepts any hex color and any emoji, not just the presets', function () {
    [$family, $admin] = managedFamily();

    actingAs($admin)->patch('/family', [
        'name' => 'Wolfpack', 'color' => '#7B2D8E', 'emoji' => '🐺',
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect($family->fresh())->color->toBe('#7B2D8E')->emoji->toBe('🐺');

    // ...but plain text is not an emoji, and a non-hex color is rejected.
    actingAs($admin)->patch('/family', ['name' => 'X', 'color' => '#7B2D8E', 'emoji' => 'hi'])->assertSessionHasErrors('emoji');
    actingAs($admin)->patch('/family', ['name' => 'X', 'color' => 'blue', 'emoji' => '🐺'])->assertSessionHasErrors('color');
});

it('forbids a non-admin from editing the family', function () {
    [$family, , $member] = managedFamily();

    actingAs($member)->patch('/family', ['name' => 'Hacked', 'color' => '#2D5E3A', 'emoji' => '🌿'])->assertForbidden();
});

it('sends an invitation email and lists it as pending', function () {
    Mail::fake();
    [$family, $admin] = managedFamily();

    actingAs($admin)->post('/family/invitations', ['email' => 'sam@example.com', 'role' => 'member'])->assertRedirect();

    $invite = FamilyInvitation::first();
    expect($invite->email)->toBe('sam@example.com')->and($invite->family_id)->toBe($family->id);
    Mail::assertSent(FamilyInvitationMail::class, fn ($m) => $m->hasTo('sam@example.com'));
});

it('rejects inviting an existing member', function () {
    Mail::fake();
    [$family, $admin, $member] = managedFamily();

    actingAs($admin)->post('/family/invitations', ['email' => $member->email, 'role' => 'member'])
        ->assertSessionHasErrors('email');
    Mail::assertNothingSent();
});

it('lets an authenticated user accept an invite and join', function () {
    [$family, $admin] = managedFamily();
    $invite = $family->invitations()->create(['email' => 'newbie@example.com', 'role' => 'admin', 'invited_by' => $admin->id]);
    $newbie = User::factory()->create(['email' => 'newbie@example.com']);

    actingAs($newbie)->get("/invite/{$invite->token}")->assertOk();
    actingAs($newbie)->post("/invite/{$invite->token}")->assertRedirect(route('dashboard'));

    expect($newbie->fresh()->families)->toHaveCount(1)
        ->and($newbie->families->first()->pivot->role)->toBe('admin');
    expect(FamilyInvitation::count())->toBe(0); // consumed
});

it('sends a guest to login and remembers the invite', function () {
    [$family, $admin] = managedFamily();
    $invite = $family->invitations()->create(['email' => 'guest@example.com', 'role' => 'member', 'invited_by' => $admin->id]);

    $this->get("/invite/{$invite->token}")
        ->assertRedirect(route('login'))
        ->assertSessionHas('invite_token', $invite->token);
});

it('joins the family after registering from an invite', function () {
    [$family, $admin] = managedFamily();
    $invite = $family->invitations()->create(['email' => 'grace@example.com', 'role' => 'member', 'invited_by' => $admin->id]);

    // Follow the guest flow: hitting the link sets the session token, sign-up asks About you, which then
    // goes on to the invitation.
    $this->get("/invite/{$invite->token}");
    signInWithCode('grace@example.com')->assertRedirect(route('onboarding.about'));
    $this->post('/onboarding/about', ['name' => 'Grace'])->assertRedirect(route('invite.show', $invite->token));

    // The accept page now joins.
    $grace = User::where('email', 'grace@example.com')->first();
    actingAs($grace)->post("/invite/{$invite->token}")->assertRedirect(route('dashboard'));
    expect($grace->fresh()->families)->toHaveCount(1);
});

it('does not let an admin revoke another family invite', function () {
    [$familyA, $adminA] = managedFamily();
    [$familyB, $adminB] = managedFamily();
    $inviteA = $familyA->invitations()->create(['email' => 'x@example.com', 'role' => 'member', 'invited_by' => $adminA->id]);

    session(['active_family_id' => $familyB->id]);
    actingAs($adminB)->delete("/family/invitations/{$inviteA->id}")->assertNotFound();
});

// 2026-11-06 incident: an emailed invite opened while signed in as the public demo joined the DEMO account to a real
// family. The demo never joins another family, and an emailed invite is only for its own address.
it('never lets the demo account accept an invite, not even the family link', function () {
    [$family, $admin] = managedFamily();
    $demoFamily = Family::factory()->create(['is_demo' => true]);
    $demo = User::factory()->create(['email' => 'demo@familywell.co']);
    $demoFamily->members()->attach($demo, ['role' => 'admin']);
    $emailed = $family->invitations()->create(['email' => 'demo@familywell.co', 'role' => 'admin', 'invited_by' => $admin->id]);
    $link = $family->invitations()->create(['email' => null, 'role' => 'member', 'invited_by' => $admin->id]);

    foreach ([$emailed, $link] as $invite) {
        actingAs($demo)->get("/invite/{$invite->token}")->assertInertia(fn ($page) => $page->where('blocked', 'demo'));
        actingAs($demo)->post("/invite/{$invite->token}")->assertRedirect(route('invite.show', $invite->token));
    }
    expect($family->members()->where('users.id', $demo->id)->exists())->toBeFalse()
        ->and(FamilyInvitation::count())->toBe(2); // nothing consumed
});

it('keeps an emailed invite for its own address, and signs the wrong account out to continue', function () {
    [$family, $admin] = managedFamily();
    $invite = $family->invitations()->create(['email' => 'Partner@Example.com', 'role' => 'admin', 'invited_by' => $admin->id]);
    $someoneElse = User::factory()->create(['email' => 'someone@example.com']);

    actingAs($someoneElse)->get("/invite/{$invite->token}")
        ->assertInertia(fn ($page) => $page->where('blocked', 'other_email')->where('invitedEmail', 'Partner@Example.com'));
    actingAs($someoneElse)->post("/invite/{$invite->token}")->assertRedirect(route('invite.show', $invite->token));
    expect($someoneElse->fresh()->families)->toHaveCount(0);

    // Sign out and continue: a guest again, with the invite remembered for sign-up / sign-in.
    actingAs($someoneElse)->post("/invite/{$invite->token}/switch")->assertRedirect(route('invite.show', $invite->token));
    $this->assertGuest();

    // The invited address (any case) can accept.
    $partner = User::factory()->create(['email' => 'partner@example.com']);
    actingAs($partner)->post("/invite/{$invite->token}")->assertRedirect(route('dashboard'));
    expect($partner->fresh()->families)->toHaveCount(1);
});

it('lets anyone but the demo use the family link', function () {
    [$family, $admin] = managedFamily();
    $link = $family->invitations()->create(['email' => null, 'role' => 'member', 'invited_by' => $admin->id]);
    $friend = User::factory()->create();

    actingAs($friend)->post("/invite/{$link->token}")->assertRedirect(route('dashboard'));
    expect($friend->fresh()->families)->toHaveCount(1);
});
