<?php

namespace Tests\Feature\Security;

use App\Livewire\Profile\DeleteUserForm;
use App\Models\User;
use App\Sso\AuctionProvisioner;
use Dot\SsoClient\Tests\Support\FakeIdp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-3: H-03 (erasure kept the InfoDot link) and H-04 (InfoDot people could not delete their account). */
class InfoDotAccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private FakeIdp $idp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->idp = (new FakeIdp)->install();
        config(['dotsso.provisioner' => AuctionProvisioner::class, 'dotsso.enabled' => true]);
        Mail::fake();
    }

    private function signInVia(array $claims)
    {
        $response = $this->get('/sso/login')->assertRedirect();
        $authorize = FakeIdp::authorizeParams($response->headers->get('Location'));
        $code = $this->idp->approve($authorize, $claims);

        return $this->get('/sso/callback?'.http_build_query(['code' => $code, 'state' => $authorize['state']]));
    }

    public function test_a_deleted_infodot_account_is_never_signed_back_into(): void
    {
        $this->signInVia(['sub' => 'uuid-erase-1', 'email' => 'erase@example.test', 'name' => 'Erin Erase'])->assertRedirect('/dashboard');
        $original = User::where('infodot_user_uuid', 'uuid-erase-1')->firstOrFail();
        DB::table('dotsso_claims')->insert([
            'claim_id' => 'c1', 'user_key' => (string) $original->id, 'email' => 'erase@example.test', 'sub' => 'uuid-erase-1',
            'code_hash' => str_repeat('a', 64), 'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        Livewire::test(DeleteUserForm::class)->set('confirmEmail', 'erase@example.test')->call('deleteUser')->assertHasNoErrors();

        $erased = $original->fresh();
        $this->assertTrue($erased->isAnonymised());
        $this->assertNull($erased->infodot_user_uuid, 'the InfoDot link is personal data and goes with the rest');
        $this->assertSame(0, DB::table('dotsso_claims')->count());
        $this->assertGuest();

        $this->signInVia(['sub' => 'uuid-erase-1', 'email' => 'erase@example.test', 'name' => 'Erin Erase'])->assertRedirect('/dashboard');

        $again = User::where('infodot_user_uuid', 'uuid-erase-1')->firstOrFail();
        $this->assertNotSame($original->id, $again->id, 'a later sign-in makes a new, empty account');
        $this->assertSame('Former member', $original->fresh()->name);
    }

    public function test_an_infodot_person_without_a_recent_sign_in_is_asked_to_sign_in_again(): void
    {
        $user = User::factory()->create(['infodot_user_uuid' => 'uuid-2', 'email' => 'ina@example.test']);
        $this->actingAs($user)->withSession([DeleteUserForm::SIGNED_IN_AT => now()->subMinutes(DeleteUserForm::RECENT_MINUTES + 1)->getTimestamp()]);

        Livewire::test(DeleteUserForm::class)
            ->call('confirmUserDeletion')
            ->assertSee('Sign in again through InfoDot')
            ->assertDontSee('placeholder="Password"', false)
            ->set('confirmEmail', 'ina@example.test')
            ->call('deleteUser')
            ->assertHasErrors('password');

        $this->assertFalse($user->fresh()->isAnonymised());
    }

    public function test_a_recent_infodot_sign_in_and_the_wrong_email_does_not_delete(): void
    {
        $user = User::factory()->create(['infodot_user_uuid' => 'uuid-3', 'email' => 'ina@example.test']);
        $this->actingAs($user)->withSession([DeleteUserForm::SIGNED_IN_AT => now()->getTimestamp()]);

        Livewire::test(DeleteUserForm::class)->set('confirmEmail', 'someone@example.test')->call('deleteUser')->assertHasErrors('password');

        $this->assertFalse($user->fresh()->isAnonymised());
    }

    public function test_a_password_person_still_confirms_with_their_password(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession([DeleteUserForm::SIGNED_IN_AT => now()->getTimestamp()]);

        Livewire::test(DeleteUserForm::class)->set('confirmEmail', $user->email)->set('password', 'wrong')->call('deleteUser')->assertHasErrors('password');
        $this->assertFalse($user->fresh()->isAnonymised());
    }

    public function test_sign_in_again_returns_to_the_profile_through_infodot(): void
    {
        $user = User::factory()->create(['infodot_user_uuid' => 'uuid-4']);

        $this->actingAs($user)->get(route('account.reauthenticate'))->assertRedirect(route('dotsso.login'));
        $this->assertSame(route('profile.show', [], false), session('url.intended'));
    }

    public function test_every_sign_in_stamps_the_session(): void
    {
        $this->signInVia(['sub' => 'uuid-stamp', 'email' => 'stamp@example.test', 'name' => 'Stan Stamp'])->assertRedirect('/dashboard');

        $this->assertGreaterThanOrEqual(now()->subMinute()->getTimestamp(), (int) session(DeleteUserForm::SIGNED_IN_AT));
    }
}
