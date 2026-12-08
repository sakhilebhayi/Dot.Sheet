<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The "Belongs to" choice on the new spreadsheet page starts on the company the person is working in, so company
 * figures are not saved privately by default. Someone working in their own space, or who may only read in the
 * company, still starts on "You".
 */
class NewSpreadsheetBelongsToTest extends TestCase
{
    use RefreshDatabase;

    private function company(User $owner, string $name): Team
    {
        return Team::forceCreate(['user_id' => $owner->id, 'name' => $name, 'personal_team' => false]);
    }

    private function chosen(User $user): string
    {
        $html = $this->actingAs($user->fresh())->get(route('spreadsheets.create'))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<select id="team_id".*?<\/select>/s', $html, $select));
        $this->assertLessThanOrEqual(1, preg_match_all('/<option value="([^"]*)"[^>]*\bselected\b/', $select[0], $selected), 'more than one choice is selected');

        return $selected[1][0] ?? '';
    }

    public function test_it_starts_on_the_company_the_person_is_working_in(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $acme = $this->company($user, 'Acme');
        $user->switchTeam($acme);

        $this->assertSame((string) $acme->id, $this->chosen($user));
    }

    public function test_it_starts_on_you_for_someone_working_in_their_own_space(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $this->company($user, 'Acme');

        $this->assertSame('', $this->chosen($user));
    }

    public function test_it_starts_on_you_for_someone_who_may_only_read_in_the_company(): void
    {
        $acme = $this->company(User::factory()->withPersonalTeam()->create(), 'Acme');
        $viewer = User::factory()->withPersonalTeam()->create();
        $acme->users()->attach($viewer->id, ['role' => 'viewer']);
        $viewer->switchTeam($acme);

        $this->assertSame('', $this->chosen($viewer));
    }

    public function test_a_choice_already_made_is_kept_after_a_form_error(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $acme = $this->company($user, 'Acme');
        $other = $this->company($user, 'Globex');
        $user->switchTeam($acme);

        $html = $this->actingAs($user->fresh())->withSession(['_old_input' => ['team_id' => (string) $other->id]])->get(route('spreadsheets.create'))->getContent();
        $this->assertMatchesRegularExpression('/<option value="'.$other->id.'"[^>]*\bselected\b/', $html);
        $this->assertDoesNotMatchRegularExpression('/<option value="'.$acme->id.'"[^>]*\bselected\b/', $html);

        $html = $this->actingAs($user->fresh())->withSession(['_old_input' => ['name' => 'x', 'team_id' => null]])->get(route('spreadsheets.create'))->getContent();
        $this->assertDoesNotMatchRegularExpression('/<option value="'.$acme->id.'"[^>]*\bselected\b/', $html);
    }
}
