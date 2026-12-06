<?php

namespace Tests\Feature;

use App\Models\Note;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class NoteDatesTest extends TestCase
{
    use RefreshDatabase;

    private function note(User $user, string $createdAt, ?string $updatedAt = null): Note
    {
        $note = new Note(['title' => 'Groceries', 'emojis' => ['🛒']]);
        $note->user_id = $user->id;
        $note->created_at = Carbon::parse($createdAt);
        $note->updated_at = Carbon::parse($updatedAt ?? $createdAt);
        $note->save();

        return $note;
    }

    public function test_a_note_shows_when_it_was_created_and_last_edited(): void
    {
        Carbon::setTestNow('2026-12-06 12:00:00');
        $user = User::factory()->create();
        $note = $this->note($user, '2024-03-14 09:12:00', '2026-12-03 21:40:00');

        $this->actingAs($user)->get(route('note.show', $note->uuid))
            ->assertSeeInOrder(['Created', '14 Mar 2024', 'edited', '3 days ago'])
            ->assertSee('Thursday 14 March 2024, 09:12')
            ->assertSee('Thursday 3 December 2026, 21:40');
    }

    public function test_a_note_that_was_not_edited_on_a_later_day_only_shows_when_it_was_created(): void
    {
        Carbon::setTestNow('2026-12-06 12:00:00');
        $user = User::factory()->create();
        $note = $this->note($user, '2026-03-14 09:12:00', '2026-03-14 17:30:00');

        $this->actingAs($user)->get(route('note.show', $note->uuid))
            ->assertViewHas('dates', fn (array $dates): bool => $dates['created']['label'] === '14 Mar' && $dates['edited'] === null);
    }

    public function test_recent_days_are_named(): void
    {
        Carbon::setTestNow('2026-12-06 12:00:00');
        $user = User::factory()->create();

        $today = $this->note($user, '2026-12-06 08:00:00');
        $yesterday = $this->note($user, '2026-12-01 08:00:00', '2026-12-05 23:00:00');

        $this->actingAs($user)->get(route('note.show', $today->uuid))
            ->assertViewHas('dates', fn (array $dates): bool => $dates['created']['label'] === 'today');

        $this->actingAs($user)->get(route('note.show', $yesterday->uuid))
            ->assertViewHas('dates', fn (array $dates): bool => $dates['edited']['label'] === 'yesterday');
    }

    public function test_dates_follow_the_timezone_of_the_browser(): void
    {
        Carbon::setTestNow('2026-07-02 12:00:00');
        $user = User::factory()->create();
        $note = $this->note($user, '2026-06-30 22:30:00', '2026-06-30 23:30:00');

        $this->actingAs($user)->get(route('note.show', $note->uuid))
            ->assertViewHas('dates', fn (array $dates): bool => $dates['created']['label'] === '30 Jun' && $dates['edited'] === null);

        $this->actingAs($user)->withUnencryptedCookie('tz', 'Europe/Amsterdam')->get(route('note.show', $note->uuid))
            ->assertViewHas('dates', fn (array $dates): bool => $dates['created']['label'] === 'yesterday'
                && $dates['created']['full'] === 'Wednesday 1 July 2026, 00:30'
                && $dates['edited'] === null);

        $this->actingAs($user)->withUnencryptedCookie('tz', 'America/New_York')->get(route('note.show', $note->uuid))
            ->assertViewHas('dates', fn (array $dates): bool => $dates['created']['full'] === 'Tuesday 30 June 2026, 18:30');
    }

    public function test_an_invalid_timezone_falls_back_to_the_app_timezone(): void
    {
        Carbon::setTestNow('2026-12-06 12:00:00');
        $user = User::factory()->create();
        $note = $this->note($user, '2024-03-14 09:12:00');

        $this->actingAs($user)->withUnencryptedCookie('tz', 'Not/AZone')->get(route('note.show', $note->uuid))
            ->assertOk()
            ->assertSee('Thursday 14 March 2024, 09:12');
    }

    public function test_saving_the_body_reports_the_new_edited_time(): void
    {
        Carbon::setTestNow('2026-12-06 12:00:00');
        $user = User::factory()->create();
        $old = $this->note($user, '2024-03-14 09:12:00');
        $new = $this->note($user, '2026-12-06 09:00:00');
        $body = ['body' => ['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Milk']]]]];

        $this->actingAs($user)->postJson(route('note.body.store', $old->uuid), $body)
            ->assertOk()
            ->assertJsonPath('edited.label', 'just now')
            ->assertJsonPath('edited.full', 'Sunday 6 December 2026, 12:00');

        $this->actingAs($user)->postJson(route('note.body.store', $new->uuid), $body)
            ->assertOk()
            ->assertJsonPath('edited', null);
    }
}
