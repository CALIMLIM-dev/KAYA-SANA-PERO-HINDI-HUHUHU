<?php

namespace Tests\Feature;

use App\Models\CreditPackage;
use App\Models\CreditPayment;
use App\Models\SystemSetting;
use App\Models\TopUpPass;
use App\Models\User;
use App\Services\GcashTopUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/*
    The panel: "Clearly differentiate the features and benefits of each
    package to justify the price differences." And the hole it exposed: one
    small top-up opened every Top-up feature for good.

    Each package opens its own level of features for its own days.
*/
class PackagePassTest extends TestCase
{
    use RefreshDatabase;

    private function package(string $name, int $level, int $days, int $peso, int $discount = 0): CreditPackage
    {
        return CreditPackage::create([
            'name' => $name, 'credits' => $peso / 2, 'level' => $level, 'pass_days' => $days,
            'amount_centavos' => $peso * 100, 'discount_percent' => $discount, 'is_active' => true, 'sort_order' => $level,
        ]);
    }

    private function buy(User $user, CreditPackage $package)
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/credits/checkout', ['package_id' => $package->id])->assertCreated();
    }

    private function user(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_verified' => true])->save();

        return $user;
    }

    #[Test]
    public function each_package_opens_its_own_features_for_its_own_days(): void
    {
        $load = $this->package('Load', 1, 7, 50);
        $user = $this->user();
        $this->assertFalse($user->hasToppedUp());

        $this->buy($user, $load);
        $this->assertTrue($user->canUse('boost'));
        $this->assertTrue($user->canUse('matches'));
        $this->assertFalse($user->canUse('resume'), 'the cheapest package does not open everything');
        $this->assertFalse($user->canUse('views'));

        // And it ends.
        $this->travel(8)->days();
        $this->assertFalse($user->hasToppedUp());
        $this->assertFalse($user->canUse('boost'));
    }

    #[Test]
    public function a_bigger_package_opens_more(): void
    {
        $user = $this->user();
        $this->buy($user, $this->package('Sulit', 3, 30, 250));

        foreach (['boost', 'post_days', 'matches', 'resume', 'board_posts', 'views'] as $feature) {
            $this->assertTrue($user->canUse($feature), $feature);
        }
        $this->assertSame(3, $user->passLevel());
    }

    #[Test]
    public function buying_again_adds_days_and_a_lower_one_runs_alongside(): void
    {
        $user = $this->user();
        $regular = $this->package('Regular', 2, 30, 100);
        $this->buy($user, $regular);
        $this->buy($user, $regular);
        $this->assertSame(now()->addDays(60)->toDateString(), TopUpPass::until($user->id)->toDateString());

        // Load bought meanwhile does not shorten or lower anything.
        $this->buy($user, $this->package('Load', 1, 7, 50));
        $this->assertSame(2, $user->passLevel());

        // A higher one bought while a lower one runs opens its features now.
        $other = $this->user();
        $this->buy($other, $this->package('Load2', 1, 7, 50));
        $this->buy($other, $this->package('Negosyo', 4, 60, 500));
        $this->assertSame(4, $other->passLevel());
        $this->travel(61)->days();
        $this->assertSame(0, $other->passLevel());
    }

    /*
        Reported: with Negosyo running, a Load bought after it showed one date,
        the end of the Load, as if everything ran until then. It waits for
        Negosyo and runs at its own level, and the wallet says so in two steps.
    */
    #[Test]
    public function a_cheap_package_during_a_better_one_waits_and_the_wallet_says_both_dates(): void
    {
        $user = $this->user();
        $this->buy($user, $this->package('Negosyo', 4, 60, 500));
        $this->travel(10)->days();
        $this->buy($user, $this->package('Load', 1, 7, 50));

        $this->assertSame(4, $user->passLevel(), 'still everything Negosyo opens');
        $steps = $this->actingAs($user, 'sanctum')->getJson('/api/v1/credits/wallet')->assertOk()->json('data.pass.steps');
        $this->assertSame(['Negosyo', 'Load'], array_column($steps, 'name'));
        $this->assertSame([4, 1], array_column($steps, 'level'));
        $this->assertSame(now()->addDays(50)->toDateString(), substr($steps[0]['until'], 0, 10));
        $this->assertSame(now()->addDays(57)->toDateString(), substr($steps[1]['until'], 0, 10));

        // After Negosyo: Load's level only.
        $this->travel(51)->days();
        $this->assertSame(1, $user->passLevel());
        $this->assertFalse($user->canUse('views'));
        $this->assertTrue($user->canUse('boost'));
    }

    #[Test]
    public function the_wallet_shows_what_each_package_gives_and_any_sale(): void
    {
        $user = $this->user();
        $this->package('Load', 1, 7, 50);
        $this->package('Sulit', 3, 30, 250, discount: 10);

        $packages = $this->actingAs($user, 'sanctum')->getJson('/api/v1/credits/wallet')->assertOk()->json('data.packages');
        [$load, $sulit] = $packages;

        $this->assertSame([7, null, null], [$load['pass_days'], $load['full_php'], $load['badge']]);
        $this->assertCount(3, $load['perks']);
        $this->assertSame([225, 250, '10% OFF'], [(int) $sulit['amount_php'], (int) $sulit['full_php'], $sulit['badge']]);
        $this->assertGreaterThan(count($load['perks']), count($sulit['perks']));
    }

    #[Test]
    public function a_qr_payment_charges_the_sale_price_and_any_payment_app_reference_works(): void
    {
        Storage::fake(config('filesystems.documents'));
        config(['kaya.credits.billing' => 'gcash']);
        SystemSetting::updateOrCreate(['key' => GcashTopUp::QR_SETTING], ['value' => 'payments/qr.png', 'label' => 'Payment QR', 'group' => 'payments']);
        $sale = $this->package('Regular', 2, 30, 100, discount: 20);
        $user = $this->user();

        // A bank app's reference, with letters, typed with spaces.
        $this->actingAs($user, 'sanctum')->post('/api/v1/credits/gcash', [
            'package_id' => $sale->id,
            'gcash_ref' => 'mb 2026 1130 ab12',
            'proof' => UploadedFile::fake()->create('receipt.png', 50, 'image/png'),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.gcash_ref', 'MB20261130AB12')
            ->assertJsonPath('data.amount_php', 80);

        $payment = CreditPayment::sole();
        $this->assertSame(8000, $payment->amount_centavos);
        $this->assertSame(2, $user->passLevel());

        // Not received: the features go with the Barya.
        $admin = User::factory()->create();
        $admin->forceFill(['user_type' => 'admin'])->save();
        app(GcashTopUp::class)->check($payment, $admin, received: false, note: null, violation: false);
        $this->assertFalse($user->fresh()->hasToppedUp());
    }

    #[Test]
    public function an_administrator_adds_and_changes_packages(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['user_type' => 'admin'])->save();

        $this->actingAs($admin)->get('/admin/packages')->assertOk()->assertSee('Add a Package');
        $this->actingAs($admin)->post('/admin/packages', [
            'name' => 'Pasko Promo', 'credits' => 120, 'price' => 200, 'discount_percent' => 50, 'badge' => '',
            'level' => 2, 'pass_days' => 30, 'audience' => 'all', 'is_active' => 1,
        ])->assertRedirect();

        $promo = CreditPackage::where('name', 'Pasko Promo')->sole();
        $this->assertSame([20000, 50, 10000], [$promo->amount_centavos, $promo->discount_percent, $promo->priceCentavos()]);
        $this->actingAs($admin)->get('/admin/packages')->assertSee('50% OFF');

        $this->actingAs($admin)->post("/admin/packages/{$promo->id}", [
            'name' => 'Pasko Promo', 'credits' => 120, 'price' => 200, 'discount_percent' => 0, 'badge' => 'Best Value',
            'level' => 3, 'pass_days' => 45, 'audience' => 'all', 'is_active' => 0,
        ])->assertRedirect();
        $promo->refresh();
        $this->assertSame([3, 45, false, 'Best Value'], [$promo->level, $promo->pass_days, $promo->is_active, $promo->badge]);

        // Only an administrator who may change pricing.
        $verifier = User::factory()->create();
        $verifier->forceFill(['user_type' => 'admin', 'admin_role' => 'verifier'])->save();
        $this->actingAs($verifier)->get('/admin/packages')->assertRedirect();
        $this->actingAs($verifier)->post("/admin/packages/{$promo->id}", ['name' => 'X'])->assertRedirect();
        $this->assertSame('Pasko Promo', $promo->fresh()->name);
    }
}
