<?php

namespace Tests\Feature\Security;

use App\Models\Auction;
use App\Models\Bid;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSettlements;
use Tests\TestCase;

/** EA-3 (M-04): POPIA s23 self-service copy of a person's data. */
class DataExportTest extends TestCase
{
    use BuildsSettlements;
    use RefreshDatabase;

    public function test_a_person_downloads_their_own_data_and_nobody_elses(): void
    {
        [$settlement, $winner, $seller] = $this->settlement();
        $other = User::factory()->create(['email' => 'other-bidder@example.test', 'name' => 'Otto Other']);
        $lot = Auction::factory()->create(['seller_id' => $seller->id, 'status' => 'active', 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay()]);
        Bid::forceCreate(['auction_id' => $lot->id, 'bidder_id' => $other->id, 'amount' => '150.00', 'is_winning' => true]);

        $response = $this->actingAs($winner)->get(route('account.export'));

        $response->assertOk();
        $this->assertStringContainsString('attachment; filename=dot-auction-my-data-', (string) $response->headers->get('content-disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('cache-control'));
        $json = json_decode($response->streamedContent(), true);

        $this->assertSame($winner->email, $json['account']['email']);
        $this->assertSame('buyer', $json['sales_and_purchases'][0]['your_role']);
        $this->assertStringNotContainsString($seller->email, $response->streamedContent(), 'the other side of a sale appears by role only');
        $this->assertStringNotContainsString('other-bidder@example.test', $response->streamedContent());
        $this->assertStringNotContainsString('Otto', $response->streamedContent());
    }

    public function test_guests_cannot_export(): void
    {
        $this->get(route('account.export'))->assertRedirect();
    }

    public function test_the_profile_page_offers_the_download(): void
    {
        $this->actingAs(User::factory()->withPersonalTeam()->create())->get(route('profile.show'))
            ->assertOk()->assertSee('Download my data (JSON)')->assertSee(route('account.export'), false);
    }
}
