<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\UserPermission;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SdmDraftsSidebarTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['administrator'])]
    #[TestWith(['station_manager'])]
    #[TestWith(['cmc_staff'])]
    #[TestWith(['aft'])]
    public function test_draft_creators_have_a_drafts_submenu_and_can_open_their_own_drafts(string $role): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole($role);
        $ownDraft = ServiceDeficiencyMemo::factory()->create([
            'created_by' => $user->id, 'status' => MemoStatus::Draft, 'submitted_at' => null,
        ]);
        ServiceDeficiencyMemo::factory()->create([
            'created_by' => $user->id, 'status' => MemoStatus::Submitted,
        ]);
        ServiceDeficiencyMemo::factory()->create(['status' => MemoStatus::Draft, 'submitted_at' => null]);
        ServiceDeficiencyMemo::factory()->create([
            'created_by' => $user->id, 'status' => MemoStatus::Draft, 'submitted_at' => null,
        ])->delete();

        $profile = $this->actingAs($user)->get(route('profile.edit'))->assertOk();
        $links = $this->draftLinks($profile->getContent());
        $this->assertCount(1, $links);
        $this->assertSame(route('sdm-memos.drafts'), $links->item(0)->getAttribute('href'));
        $this->assertSame('', $links->item(0)->getAttribute('aria-current'));
        $this->assertDraftCount($profile->getContent(), 1);

        $response = $this->get($links->item(0)->getAttribute('href'))->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$ownDraft->id]);
        $this->assertCount(1, $this->draftLinks($response->getContent(), current: true));
        $this->assertDraftCount($response->getContent(), 1);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_drafts_submenu_and_page_follow_the_creation_permission(bool $canCreate): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole('assistant_manager');
        if ($canCreate) {
            $user->givePermissionTo(UserPermission::CreateMemos);
        }

        $response = $this->actingAs($user)->get(route('profile.edit'))->assertOk();

        $this->assertCount($canCreate ? 1 : 0, $this->draftLinks($response->getContent()));
        if ($canCreate) {
            $this->assertDraftCount($response->getContent(), 0);
        } else {
            $response->assertDontSee('data-sdm-draft-count', false);
        }
        $drafts = $this->get(route('sdm-memos.drafts'));
        if ($canCreate) {
            $drafts->assertOk();
        } else {
            $drafts->assertForbidden();
        }
    }

    public function test_draft_count_reflects_saved_submitted_and_deleted_drafts_on_the_next_page_load(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole('station_manager');
        $drafts = ServiceDeficiencyMemo::factory()->count(2)->create([
            'created_by' => $user->id, 'status' => MemoStatus::Draft, 'submitted_at' => null,
        ]);

        $response = $this->actingAs($user)->get(route('profile.edit'))->assertOk();
        $this->assertDraftCount($response->getContent(), 2);

        $drafts[0]->update(['status' => MemoStatus::Submitted, 'submitted_at' => now()]);
        $response = $this->get(route('profile.edit'))->assertOk();
        $this->assertDraftCount($response->getContent(), 1);

        $drafts[1]->delete();
        $response = $this->get(route('profile.edit'))->assertOk();
        $this->assertDraftCount($response->getContent(), 0);

        ServiceDeficiencyMemo::factory()->create([
            'created_by' => $user->id, 'status' => MemoStatus::Draft, 'submitted_at' => null,
        ]);
        $response = $this->get(route('profile.edit'))->assertOk();
        $this->assertDraftCount($response->getContent(), 1);
    }

    private function assertDraftCount(string $html, int $expected): void
    {
        $link = $this->draftLinks($html)->item(0);
        $badges = (new \DOMXPath($link->ownerDocument))->query('.//*[@data-sdm-draft-count]', $link);

        $this->assertCount(1, $badges);
        $this->assertSame((string) $expected, $badges->item(0)->getAttribute('data-sdm-draft-count'));
        $this->assertSame((string) $expected, trim($badges->item(0)->textContent));
    }

    private function draftLinks(string $html, bool $current = false): \DOMNodeList
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);

        return (new \DOMXPath($document))->query(
            '//ul[@aria-label="SDM submenus"]//a[@title="Drafts"]'.($current ? '[@aria-current="page"]' : ''),
        );
    }
}
