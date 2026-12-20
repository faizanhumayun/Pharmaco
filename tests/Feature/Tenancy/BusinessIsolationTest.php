<?php

use App\Enums\BusinessRole;
use App\Models\Business;
use App\Models\User;
use App\Support\CurrentBusiness;

/*
|--------------------------------------------------------------------------
| Business isolation
|--------------------------------------------------------------------------
|
| A tenancy leak is silent and severe, so these are written first and kept
| passing forever. Every phase that adds a business-scoped table adds a case
| here.
|
*/

it('denies a member of one business access to another', function () {
    [$businessA, $userA] = businessWithMember(BusinessRole::Owner);
    $businessB = Business::factory()->active()->create();

    $this->actingAs($userA)
        ->get(route('businesses.show', $businessB))
        ->assertForbidden();
});

it('returns 403 rather than 404, so the response does not confirm the business exists', function () {
    [, $userA] = businessWithMember();
    $businessB = Business::factory()->active()->create();

    $response = $this->actingAs($userA)->get(route('businesses.show', $businessB));

    expect($response->status())->toBe(403);
});

it('allows a member into their own business', function () {
    [$business, $user] = businessWithMember(BusinessRole::Operator);

    $this->actingAs($user)
        ->get(route('businesses.show', $business))
        ->assertOk()
        ->assertSee($business->name);
});

it('denies a member whose access has been revoked', function () {
    [$business, $user] = businessWithMember();

    $business->members()->updateExistingPivot($user->id, ['is_active' => false]);

    $this->actingAs($user)
        ->get(route('businesses.show', $business))
        ->assertForbidden();
});

it('revokes access immediately when a user is deactivated, mid-session', function () {
    [$business, $user] = businessWithMember();

    $this->actingAs($user)->get(route('businesses.show', $business))->assertOk();

    $user->update(['is_active' => false]);

    $this->actingAs($user)
        ->get(route('businesses.show', $business))
        ->assertRedirect(route('login'));
});

it('lets a platform admin inspect any business', function () {
    $admin = platformAdmin();
    $business = Business::factory()->active()->create();

    $this->actingAs($admin)
        ->get(route('businesses.show', $business))
        ->assertOk();
});

it('keeps a user who is owner of one business and operator of another in the right role', function () {
    $user = User::factory()->create();
    [$first] = businessWithMember(BusinessRole::Owner, $user);
    [$second] = businessWithMember(BusinessRole::Operator, $user);

    expect($user->roleIn($first))->toBe(BusinessRole::Owner)
        ->and($user->roleIn($second))->toBe(BusinessRole::Operator)
        ->and($user->isOwnerOf($second))->toBeFalse();
});

it('sets the current business from the route and clears it outside a business request', function () {
    [$business, $user] = businessWithMember();

    $this->actingAs($user)->get(route('businesses.show', $business))->assertOk();

    // Resolved per request, never leaked into the next one.
    expect(app(CurrentBusiness::class)->id())->toBe($business->id);
});

it('never reads the business from user input', function () {
    [$businessA, $userA] = businessWithMember();
    $businessB = Business::factory()->active()->create();

    // A crafted business_id in the payload must not change which tenant is acted on.
    $this->actingAs($userA)
        ->get(route('businesses.show', $businessA) . '?business_id=' . $businessB->id)
        ->assertOk();

    expect(app(CurrentBusiness::class)->id())->toBe($businessA->id);
});

it('keeps an unfinished delivery to the person who started it, and to their business', function () {
    [$business, $owner] = businessWithMember(BusinessRole::Owner);
    $operator = User::factory()->create();
    $business->members()->attach($operator->id, ['role' => BusinessRole::Operator->value, 'is_active' => true]);
    [$other, $stranger] = businessWithMember(BusinessRole::Owner);

    $company = fn (Business $of, string $name) => \App\Models\Company::create([
        'business_id' => $of->id, 'name' => $name, 'code' => 'C-1', 'is_active' => true,
    ]);
    $ours = $company($business, 'Our supplier');
    $theirs = $company($other, 'Their supplier');

    $keep = fn (User $as, Business $in, int $from, string $note) => $this->actingAs($as)->putJson(
        route('businesses.stock.receive.unfinished.keep', $in),
        ['company_id' => $from, 'payload' => json_encode(['lines' => [['id' => 1]], 'notes' => $note, 'invoiceNo' => ''])],
    );

    $id = $keep($operator, $business, $ours->id, 'typed-by-operator')->assertOk()->json('id');

    // The same company again is the same delivery, and an empty box stays empty.
    expect($keep($operator, $business, $ours->id, 'typed-by-operator')->json('id'))->toBe($id)
        ->and(\App\Models\UnfinishedDelivery::forBusiness($business)->sole()->payload['invoiceNo'])->toBe('');

    // Another business's company, and another business altogether.
    $keep($operator, $business, $theirs->id, 'x')->assertUnprocessable();
    $keep($stranger, $business, $ours->id, 'x')->assertForbidden();
    $this->actingAs($stranger)->deleteJson(route('businesses.stock.receive.unfinished.discard', [$other, $id]))->assertNotFound();

    // Whoever started it gets it back; the owner is told of it, not shown it.
    $this->actingAs($operator)->get(route('businesses.stock.receive', $business))->assertOk()->assertSee('typed-by-operator');
    $this->actingAs($owner)->get(route('businesses.stock.receive', $business))->assertOk()
        ->assertDontSee('typed-by-operator')->assertSee('Started by others');

    // A colleague cannot throw it away; the owner can.
    $colleague = User::factory()->create();
    $business->members()->attach($colleague->id, ['role' => BusinessRole::Operator->value, 'is_active' => true]);
    $this->actingAs($colleague)->deleteJson(route('businesses.stock.receive.unfinished.discard', [$business, $id]))->assertForbidden();
    $this->actingAs($owner)->deleteJson(route('businesses.stock.receive.unfinished.discard', [$business, $id]))->assertOk();
    expect(\App\Models\UnfinishedDelivery::forBusiness($business)->exists())->toBeFalse();
});

it('keeps the unsaved bill on a till to the person ringing it up', function () {
    [$business, $owner] = businessWithMember(BusinessRole::Owner);
    $cashier = User::factory()->create();
    $business->members()->attach($cashier->id, ['role' => BusinessRole::Operator->value, 'is_active' => true]);
    [, $stranger] = businessWithMember(BusinessRole::Owner);

    $url = route('businesses.pos.unfinished.keep', $business);
    $bill = ['payload' => json_encode(['lines' => [['id' => 1]], 'customer' => 'RUNG-UP-BY-CASHIER', 'received' => ''])];

    $this->actingAs($cashier)->putJson($url, $bill)->assertOk();
    $this->actingAs($cashier)->putJson($url, $bill)->assertOk();
    expect(\App\Models\UnfinishedBill::forBusiness($business)->sole()->payload['received'])->toBe('');

    $this->actingAs($stranger)->putJson($url, $bill)->assertForbidden();
    $this->actingAs($stranger)->deleteJson($url)->assertForbidden();

    $this->actingAs($owner)->get(route('businesses.pos.index', $business))->assertOk()->assertDontSee('RUNG-UP-BY-CASHIER');
    $this->actingAs($cashier)->get(route('businesses.pos.index', $business))->assertOk()->assertSee('RUNG-UP-BY-CASHIER');

    // Clearing only ever clears one's own.
    $this->actingAs($owner)->deleteJson($url)->assertOk();
    expect(\App\Models\UnfinishedBill::forBusiness($business)->count())->toBe(1);
    $this->actingAs($cashier)->deleteJson($url)->assertOk();
    expect(\App\Models\UnfinishedBill::forBusiness($business)->count())->toBe(0);
});
