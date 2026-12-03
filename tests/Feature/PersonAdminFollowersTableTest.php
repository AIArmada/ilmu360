<?php

use App\Features\Persons\EntryPoints\Filament\Resources\Persons\Pages\ListPersons;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Livewire\Livewire;

it('shows follower count on admin persons list', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $person = Person::factory()->create();

    User::factory()->count(2)->create()->each(fn (User $user) => $user->follow($person));
    $formerFollower = User::factory()->create();
    $formerFollower->follow($person);
    $formerFollower->unfollow($person);

    $other = Person::factory()->create();
    User::factory()->create()->follow($other);

    $this->actingAs($administrator);

    Livewire::test(ListPersons::class)
        ->assertSee($person->name)
        ->assertTableColumnStateSet('followers_count', 2, $person)
        ->assertTableColumnStateSet('followers_count', 1, $other)
        ->sortTable('followers_count', 'desc')
        ->assertCanSeeTableRecords([$person, $other], inOrder: true);
});
