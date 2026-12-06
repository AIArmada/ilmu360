<?php

use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use AIArmada\Events\Contracts\EventSearchRelationProvider;
use AIArmada\Events\Data\EventFormat;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Models\User;
use Database\Factories\SavedSearchFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

describe('Saved Search API Endpoints', function () {
    it('requires authentication', function () {
        $this->getJson('/api/v1/saved-searches')
            ->assertUnauthorized();
    });

    describe('Authenticated endpoints', function () {
        beforeEach(function () {
            $this->user = User::factory()->create();
            Sanctum::actingAs($this->user);
        });

        describe('GET /api/v1/saved-searches', function () {
            it('returns user saved searches', function () {
                SavedSearchFactory::new()->count(3)->create(['user_id' => $this->user->id]);
                SavedSearchFactory::new()->count(2)->create(); // Other user's searches

                $response = $this->getJson('/api/v1/saved-searches');

                $response->assertOk()
                    ->assertJsonCount(3, 'data');
            });
        });

        describe('POST /api/v1/saved-searches', function () {
            it('creates a saved search', function () {
                $imamPerson = Person::factory()->create();
                $personInChargePerson = Person::factory()->create();

                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Kuliah Maghrib',
                    'query' => 'maghrib',
                    'filters' => [
                        'language_codes' => ['ms'],
                        'key_person_roles' => [EventKeyPersonRole::Imam->value],
                        'person_in_charge_ids' => [$personInChargePerson->id],
                        'person_in_charge_search' => 'Penyelaras Saf',
                        'imam_ids' => [$imamPerson->id],
                        'starts_on_local_date' => '2026-04-12',
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertCreated()
                    ->assertJsonPath('data.name', 'Kuliah Maghrib')
                    ->assertJsonPath('data.filters.key_person_roles.0', EventKeyPersonRole::Imam->value)
                    ->assertJsonPath('data.filters.person_in_charge_ids.0', $personInChargePerson->id)
                    ->assertJsonPath('data.filters.person_in_charge_search', 'Penyelaras Saf')
                    ->assertJsonPath('data.filters.imam_ids.0', $imamPerson->id)
                    ->assertJsonPath('data.filters.starts_on_local_date', '2026-04-12');

                $this->assertDatabaseHas('saved_searches', [
                    'user_id' => $this->user->id,
                    'name' => 'Kuliah Maghrib',
                ]);
            });

            it('stores saved search enum filters as backing values', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Enum Filter Search',
                    'filters' => [
                        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
                        'event_format' => [EventFormat::Online->value],
                        'gender' => EventGenderRestriction::All->value,
                        'age_group' => [EventAgeGroup::AllAges->value],
                        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
                        'timing_mode' => TimingMode::PrayerRelative->value,
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertCreated()
                    ->assertJsonPath('data.filters.event_category_ids.0', eventCategoryId('kuliah_ceramah'))
                    ->assertJsonPath('data.filters.event_format.0', EventFormat::Online->value)
                    ->assertJsonPath('data.filters.gender', EventGenderRestriction::All->value)
                    ->assertJsonPath('data.filters.age_group.0', EventAgeGroup::AllAges->value)
                    ->assertJsonPath('data.filters.prayer_time', EventPrayerTime::SelepasMaghrib->value)
                    ->assertJsonPath('data.filters.timing_mode', TimingMode::PrayerRelative->value);
            });

            it('stores saved search scalar filters in canonical forms', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Scalar Filter Search',
                    'filters' => [
                        'starts_after' => '2026-04-23',
                        'starts_time_from' => '8:05',
                        'children_allowed' => 'yes',
                        'has_live_url' => '0',
                        'person_in_charge_search' => '  Penyelaras Saf  ',
                        'time_scope' => 'all',
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertCreated()
                    ->assertJsonPath('data.filters.starts_after', '2026-04-23')
                    ->assertJsonPath('data.filters.starts_time_from', '08:05')
                    ->assertJsonPath('data.filters.children_allowed', true)
                    ->assertJsonPath('data.filters.has_live_url', false)
                    ->assertJsonPath('data.filters.person_in_charge_search', 'Penyelaras Saf')
                    ->assertJsonPath('data.filters.time_scope', 'all');
            });

            it('rejects saved search enum filter display labels', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Label Filter Search',
                    'filters' => [
                        'event_category_ids' => ['Kuliah / Ceramah'],
                        'event_format' => ['Physical'],
                        'gender' => 'Lelaki Sahaja',
                        'age_group' => ['Semua Peringkat Umur'],
                        'prayer_time' => 'Selepas Maghrib',
                        'timing_mode' => 'Prayer Time',
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertUnprocessable()
                    ->assertJsonValidationErrors([
                        'filters.event_category_ids.0',
                        'filters.event_format.0',
                        'filters.gender',
                        'filters.age_group.0',
                        'filters.prayer_time',
                        'filters.timing_mode',
                    ]);
            });

            it('rejects unknown saved search filter keys', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Unknown Filter Search',
                    'filters' => [
                        'not_a_filter' => 'malay',
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertUnprocessable()
                    ->assertJsonValidationErrors(['filters']);
            });

            it('rejects a non-array filters payload without coercing it', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Malformed Filter Search',
                    'filters' => 'language_codes=ms',
                    'notify' => 'daily',
                ]);

                $response->assertUnprocessable()
                    ->assertJsonValidationErrors(['filters']);

                expect(SavedSearch::query()->where('user_id', $this->user->id)->count())->toBe(0);
            });

            it('accepts blank optional time and boolean filters as absent', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Blank Filter Search',
                    'filters' => [
                        'starts_time_from' => '',
                        'starts_time_until' => '   ',
                        'children_allowed' => '',
                        'has_live_url' => null,
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertCreated()
                    ->assertJsonPath('data.filters', null);
            });

            it('validates required fields', function () {
                $response = $this->postJson('/api/v1/saved-searches', []);

                $response->assertUnprocessable()
                    ->assertJsonValidationErrors(['name', 'notify'])
                    ->assertJsonPath('error.code', 'validation_error')
                    ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));
            });

            it('validates notify options', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Test Search',
                    'notify' => 'invalid',
                ]);

                $response->assertUnprocessable()
                    ->assertJsonValidationErrors(['notify']);
            });

            it('validates key person role options', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Role Search',
                    'filters' => [
                        'key_person_roles' => ['invalid-role', EventKeyPersonRole::Speaker->value],
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertUnprocessable()
                    ->assertJsonValidationErrors(['filters.key_person_roles.0', 'filters.key_person_roles.1']);
            });

            it('validates saved search scalar filters that the endpoint advertises', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Strict Filter Search',
                    'filters' => [
                        'institution_id' => 'not-a-uuid',
                        'venue_id' => 'not-a-uuid',
                        'starts_after' => '12-04-2026',
                        'starts_before' => '2026/04/12',
                        'starts_time_from' => 'tomorrow',
                        'starts_time_until' => '25:99',
                        'children_allowed' => 'maybe',
                        'is_muslim_only' => 'sometimes',
                        'has_event_url' => 'later',
                        'has_live_url' => 'later',
                        'has_end_time' => 'later',
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertUnprocessable()
                    ->assertJsonValidationErrors([
                        'filters.institution_id',
                        'filters.venue_id',
                        'filters.starts_after',
                        'filters.starts_before',
                        'filters.starts_time_from',
                        'filters.starts_time_until',
                        'filters.children_allowed',
                        'filters.is_muslim_only',
                        'filters.has_event_url',
                        'filters.has_live_url',
                        'filters.has_end_time',
                    ]);
            });

            it('accepts reference author search as a string or a list of strings', function () {
                $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Author String Search',
                    'filters' => [
                        'reference_author_search' => 'Muhammad Abduh',
                    ],
                    'notify' => 'daily',
                ])->assertCreated()
                    ->assertJsonPath('data.filters.reference_author_search', 'Muhammad Abduh');

                $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Author List Search',
                    'filters' => [
                        'reference_author_search' => ['Muhammad Abduh', 'Hamka'],
                    ],
                    'notify' => 'daily',
                ])->assertCreated()
                    ->assertJsonPath('data.filters.reference_author_search.0', 'Muhammad Abduh')
                    ->assertJsonPath('data.filters.reference_author_search.1', 'Hamka');
            });

            it('rejects invalid reference author search payloads', function () {
                $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Author Scalar Search',
                    'filters' => [
                        'reference_author_search' => 123,
                    ],
                    'notify' => 'daily',
                ])->assertUnprocessable()
                    ->assertJsonValidationErrors(['filters.reference_author_search']);

                $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Author Long Search',
                    'filters' => [
                        'reference_author_search' => [str_repeat('a', 256)],
                    ],
                    'notify' => 'daily',
                ])->assertUnprocessable()
                    ->assertJsonValidationErrors(['filters.reference_author_search']);

                $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Author Assoc Search',
                    'filters' => [
                        'reference_author_search' => ['author' => 'Muhammad Abduh'],
                    ],
                    'notify' => 'daily',
                ])->assertUnprocessable()
                    ->assertJsonValidationErrors(['filters.reference_author_search']);
            });

            it('accepts prayer time lists as saved search filters', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Prayer Time List Search',
                    'filters' => [
                        'prayer_time' => [
                            EventPrayerTime::SelepasMaghrib->value,
                            EventPrayerTime::SelepasIsyak->value,
                        ],
                        'timing_mode' => TimingMode::PrayerRelative->value,
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertCreated()
                    ->assertJsonPath('data.filters.prayer_time.0', EventPrayerTime::SelepasMaghrib->value)
                    ->assertJsonPath('data.filters.prayer_time.1', EventPrayerTime::SelepasIsyak->value)
                    ->assertJsonPath('data.filters.timing_mode', TimingMode::PrayerRelative->value);
            });

            it('rejects invalid prayer time lists without creating a search', function () {
                $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Invalid Prayer Time Search',
                    'filters' => [
                        'prayer_time' => [EventPrayerTime::SelepasMaghrib->value, 'Selepas Maghrib'],
                    ],
                    'notify' => 'daily',
                ])->assertUnprocessable()
                    ->assertJsonValidationErrors(['filters.prayer_time']);

                expect(SavedSearch::query()->where('user_id', $this->user->id)->count())->toBe(0);
            });

            it('validates local event date filters', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Local Date Search',
                    'filters' => [
                        'starts_on_local_date' => '12-04-2026',
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertUnprocessable()
                    ->assertJsonValidationErrors(['filters.starts_on_local_date']);
            });

            it('accepts empty filters when creating saved searches', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Empty Filter Search',
                    'filters' => [
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertCreated();
            });

            it('enforces max 10 saved searches per user', function () {
                SavedSearchFactory::new()->count(10)->create(['user_id' => $this->user->id]);

                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Eleventh Search',
                    'notify' => 'off',
                ]);

                $response->assertStatus(422)
                    ->assertJsonPath('error.code', 'validation_error')
                    ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));
            });

            it('requires lat/lng when radius_km is provided', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Nearby Search',
                    'radius_km' => 50,
                    'notify' => 'weekly',
                ]);

                $response->assertUnprocessable()
                    ->assertJsonValidationErrors(['lat', 'lng']);
            });

            it('accepts radius up to 1000 km when coordinates are provided', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Wide Nearby Search',
                    'radius_km' => 1000,
                    'lat' => 3.1390,
                    'lng' => 101.6869,
                    'notify' => 'daily',
                ]);

                $response->assertCreated()
                    ->assertJsonPath('data.radius_km', 1000);
            });

            it('rejects non-numeric geography filter ids', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Geography Filter Test',
                    'filters' => [
                        'state_id' => (string) Str::uuid(),
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertUnprocessable()
                    ->assertJsonValidationErrors(['filters.state_id']);
            });

            it('rejects unknown geography filter keys', function () {
                $response = $this->postJson('/api/v1/saved-searches', [
                    'name' => 'Unknown Filter Key Test',
                    'filters' => [
                        'obsolete_area_filter_id' => (string) Str::uuid(),
                    ],
                    'notify' => 'daily',
                ]);

                $response->assertUnprocessable()
                    ->assertJsonValidationErrors(['filters']);
            });
        });

        describe('GET /api/v1/saved-searches/{id}', function () {
            it('returns a specific saved search', function () {
                $search = SavedSearchFactory::new()->create(['user_id' => $this->user->id]);

                $response = $this->getJson("/api/v1/saved-searches/{$search->id}");

                $response->assertOk()
                    ->assertJsonPath('data.id', $search->id);
            });

            it('denies access to other users searches', function () {
                $otherSearch = SavedSearchFactory::new()->create();

                $response = $this->getJson("/api/v1/saved-searches/{$otherSearch->id}");

                $response->assertForbidden();
            });
        });

        describe('PUT /api/v1/saved-searches/{id}', function () {
            it('updates a saved search', function () {
                $search = SavedSearchFactory::new()->create([
                    'user_id' => $this->user->id,
                    'name' => 'Old Name',
                ]);

                $response = $this->putJson("/api/v1/saved-searches/{$search->id}", [
                    'name' => 'New Name',
                    'notify' => 'weekly',
                ]);

                $response->assertOk()
                    ->assertJsonPath('data.name', 'New Name');
            });

            it('updates only supplied filters and preserves the rest of the saved search', function () {
                $search = SavedSearchFactory::new()->create([
                    'user_id' => $this->user->id,
                    'name' => 'Preserved Name',
                    'query' => 'preserved query',
                    'filters' => ['language_codes' => ['ms']],
                    'radius_km' => 25,
                    'lat' => 3.139,
                    'lng' => 101.6869,
                    'notify' => 'weekly',
                ]);

                $this->patchJson("/api/v1/saved-searches/{$search->id}", [
                    'filters' => ['age_group' => [EventAgeGroup::Youth->value]],
                ])->assertOk()
                    ->assertJsonPath('data.filters.age_group.0', EventAgeGroup::Youth->value);

                $fresh = $search->fresh();

                expect($fresh->name)->toBe('Preserved Name')
                    ->and($fresh->query)->toBe('preserved query')
                    ->and($fresh->filters)->toBe(['age_group' => [EventAgeGroup::Youth->value]])
                    ->and($fresh->radius_km)->toBe(25)
                    ->and($fresh->lat)->toBe(3.139)
                    ->and($fresh->lng)->toBe(101.6869)
                    ->and($fresh->notify)->toBe('weekly');
            });

            it('rejects unsupported or malformed filters on partial updates without changing the saved search', function (mixed $filters) {
                $search = SavedSearchFactory::new()->create([
                    'user_id' => $this->user->id,
                    'name' => 'Guarded Name',
                    'filters' => ['language_codes' => ['ms']],
                ]);

                $this->patchJson("/api/v1/saved-searches/{$search->id}", [
                    'name' => 'Must Not Persist',
                    'filters' => $filters,
                ])->assertUnprocessable()
                    ->assertJsonValidationErrors(['filters']);

                $fresh = $search->fresh();

                expect($fresh->name)->toBe('Guarded Name')
                    ->and($fresh->filters)->toBe(['language_codes' => ['ms']]);
            })->with([
                'unknown key' => [['not_a_filter' => 'malay']],
                'scalar payload' => ['language_codes=ms'],
            ]);

            it('prevents updating other users searches', function () {
                $otherSearch = SavedSearchFactory::new()->create();

                $response = $this->putJson("/api/v1/saved-searches/{$otherSearch->id}", [
                    'name' => 'Hacked',
                ]);

                $response->assertForbidden();
            });
        });

        describe('DELETE /api/v1/saved-searches/{id}', function () {
            it('deletes a saved search', function () {
                $search = SavedSearchFactory::new()->create(['user_id' => $this->user->id]);

                $response = $this->deleteJson("/api/v1/saved-searches/{$search->id}");

                $response->assertNoContent();
                $this->assertDatabaseMissing('saved_searches', ['id' => $search->id]);
            });

            it('prevents deleting other users searches', function () {
                $otherSearch = SavedSearchFactory::new()->create();

                $response = $this->deleteJson("/api/v1/saved-searches/{$otherSearch->id}");

                $response->assertForbidden();
                $this->assertDatabaseHas('saved_searches', ['id' => $otherSearch->id]);
            });
        });

        describe('POST /api/v1/saved-searches/{id}/execute', function () {
            it('executes a saved search and returns results', function () {
                $search = SavedSearchFactory::new()->create([
                    'user_id' => $this->user->id,
                    'query' => 'test',
                    'filters' => ['language_codes' => ['ms']],
                ]);

                $response = $this->postJson("/api/v1/saved-searches/{$search->id}/execute");

                $response->assertOk()
                    ->assertJsonStructure(['data', 'meta'])
                    ->assertJsonPath('meta.pagination.page', 1)
                    ->assertJsonPath('meta.pagination.has_more', false)
                    ->assertJsonPath('meta.pagination.next_page', null)
                    ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));
            });

            it('executes saved searches with a local event date filter', function () {
                config()->set('scout.driver', 'database');

                Event::factory()->create([
                    'title' => 'Saved Search Local Date Match',
                    'starts_at' => Carbon::parse('2026-04-23 02:00:00', 'UTC'),
                    'status' => 'approved',
                    'visibility' => 'public',
                ]);

                Event::factory()->create([
                    'title' => 'Saved Search Local Date Non Match',
                    'starts_at' => Carbon::parse('2026-04-24 02:00:00', 'UTC'),
                    'status' => 'approved',
                    'visibility' => 'public',
                ]);

                $search = SavedSearchFactory::new()->create([
                    'user_id' => $this->user->id,
                    'query' => null,
                    'filters' => [
                        'starts_on_local_date' => '2026-04-23',
                        'time_scope' => 'all',
                    ],
                    'radius_km' => null,
                    'lat' => null,
                    'lng' => null,
                ]);

                $response = $this
                    ->withHeader('X-Timezone', 'Asia/Kuala_Lumpur')
                    ->postJson("/api/v1/saved-searches/{$search->id}/execute");

                $response->assertOk();

                expect(collect($response->json('data'))->pluck('title')->all())
                    ->toContain('Saved Search Local Date Match')
                    ->not->toContain('Saved Search Local Date Non Match');
            });

            it('returns the complete native event payload unchanged', function () {
                config()->set('scout.driver', 'database');

                $institution = Institution::factory()->create();
                $event = Event::factory()->for($institution)->create([
                    'title' => 'Saved Search Rich Payload Match',
                    'status' => 'approved',
                    'visibility' => 'public',
                    'published_at' => now(),
                    'starts_at' => now()->addDays(2),
                ])->refresh();

                $search = SavedSearchFactory::new()->create([
                    'user_id' => $this->user->id,
                    'query' => 'Saved Search Rich Payload Match',
                    'filters' => null,
                    'radius_km' => null,
                    'lat' => null,
                    'lng' => null,
                ]);

                $response = $this->postJson("/api/v1/saved-searches/{$search->id}/execute");

                $response->assertOk();

                $expected = Event::query()
                    ->with(app(EventSearchRelationProvider::class)->relations())
                    ->findOrFail($event->id)
                    ->toArray();

                expect($response->json('data'))->toEqual([$expected])
                    ->and($response->json('data.0.primary_occurrence'))->not->toBeNull()
                    ->and($response->json('data.0.classifications'))->toBeArray()
                    ->and($response->json('data.0.language_records'))->toBeArray();
            });

            it('preserves first, last and empty execution pagination metadata', function () {
                config()->set('scout.driver', 'database');

                Event::factory()->count(21)->create([
                    'status' => 'approved',
                    'visibility' => 'public',
                    'published_at' => now(),
                    'starts_at' => now()->addDays(2),
                ]);

                $search = SavedSearchFactory::new()->create([
                    'user_id' => $this->user->id,
                    'query' => null,
                    'filters' => null,
                    'radius_km' => null,
                    'lat' => null,
                    'lng' => null,
                ]);

                $first = $this->postJson("/api/v1/saved-searches/{$search->id}/execute");

                $first->assertOk()
                    ->assertJsonCount(20, 'data')
                    ->assertJsonPath('meta.pagination.page', 1)
                    ->assertJsonPath('meta.pagination.per_page', 20)
                    ->assertJsonPath('meta.pagination.total', 21)
                    ->assertJsonPath('meta.pagination.has_more', true)
                    ->assertJsonPath('meta.pagination.next_page', 2);

                $last = $this->postJson("/api/v1/saved-searches/{$search->id}/execute?page=2");

                $last->assertOk()
                    ->assertJsonCount(1, 'data')
                    ->assertJsonPath('meta.pagination.page', 2)
                    ->assertJsonPath('meta.pagination.per_page', 20)
                    ->assertJsonPath('meta.pagination.total', 21)
                    ->assertJsonPath('meta.pagination.has_more', false)
                    ->assertJsonPath('meta.pagination.next_page', null);

                $emptySearch = SavedSearchFactory::new()->create([
                    'user_id' => $this->user->id,
                    'query' => 'Saved Search Without Any Match',
                    'filters' => null,
                    'radius_km' => null,
                    'lat' => null,
                    'lng' => null,
                ]);

                $empty = $this->postJson("/api/v1/saved-searches/{$emptySearch->id}/execute");

                $empty->assertOk()
                    ->assertJsonCount(0, 'data')
                    ->assertJsonPath('meta.pagination.page', 1)
                    ->assertJsonPath('meta.pagination.per_page', 20)
                    ->assertJsonPath('meta.pagination.total', 0)
                    ->assertJsonPath('meta.pagination.has_more', false)
                    ->assertJsonPath('meta.pagination.next_page', null);
            });

            it('executes the nearby branch when coordinates and radius are complete', function () {
                config()->set('scout.driver', 'database');

                $institution = Institution::factory()->create();
                syncPrimaryAddressForTest($institution, [
                    'latitude' => 3.1390,
                    'longitude' => 101.6869,
                ]);

                Event::factory()->for($institution)->create([
                    'title' => 'Saved Search Nearby Match',
                    'status' => 'approved',
                    'visibility' => 'public',
                    'published_at' => now(),
                    'starts_at' => now()->addDays(2),
                ]);

                $search = SavedSearchFactory::new()->create([
                    'user_id' => $this->user->id,
                    'query' => 'free text is ignored by the nearby branch',
                    'filters' => null,
                    'radius_km' => 12,
                    'lat' => 3.1390,
                    'lng' => 101.6869,
                ]);

                $response = $this->postJson("/api/v1/saved-searches/{$search->id}/execute");

                $response->assertOk();

                expect(collect($response->json('data'))->pluck('title')->all())
                    ->toContain('Saved Search Nearby Match');
            });

            it('prevents executing other users saved searches', function () {
                $otherSearch = SavedSearchFactory::new()->create();

                $this->postJson("/api/v1/saved-searches/{$otherSearch->id}/execute")
                    ->assertForbidden();
            });
        });
    });
});
