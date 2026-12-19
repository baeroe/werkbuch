<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

it('renders the history for people, leads the inbox there and guests to the sign-in (WEBU-250)', function () {
    $user = User::factory()->create();

    // the filters stay in the address: the page reads them itself, the server renders the same page
    $this->actingAs($user)->get('/history')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Inbox/Index'));
    $this->actingAs($user)->get('/history?unread=1&mentions=1')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Inbox/Index'));
    expect(route('history'))->toBe(url('/history'));
    $this->actingAs($user)->get('/inbox')->assertRedirect('/history');
    $this->actingAs($user)->get('/inbox?unread=1&mentions=1')->assertRedirect('/history?mentions=1&unread=1');
    // a guest signs in first
    auth()->logout();
    $this->get('/history')->assertRedirect('/login');
});
