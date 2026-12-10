<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Category;
use App\Models\CreditTransaction;
use App\Models\JobPost;
use App\Models\Report;
use App\Models\Review;
use App\Models\User;
use App\Models\WorkerProfile;
use App\Services\CreditLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/*
    Removing the sample accounts before launch. They and what they did go;
    a real person keeps everything, gets back what was waiting on a sample,
    and nothing is removed until --run and a yes.
*/
class RemoveSamplesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $real;
    private User $sample;
    private JobPost $sampleJob;
    private JobPost $realJob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['email' => 'owner@gmail.com']);
        $this->admin->forceFill(['user_type' => 'admin'])->save();
        $this->real = User::factory()->create(['email' => 'real@gmail.com', 'is_verified' => true]);
        WorkerProfile::create(['user_id' => $this->real->id, 'rating_avg' => 5, 'rating_count' => 1]);
        $this->sample = User::factory()->create(['email' => 'maria@sample.kaya.test', 'is_verified' => true]);

        $category = Category::create(['name' => 'Plumbing', 'is_active' => true]);
        $job = fn (User $u, string $status) => JobPost::create([
            'employer_id' => $u->id, 'title' => 'Fix sink', 'description' => 'Leaking',
            'category_id' => $category->id, 'city' => 'Urdaneta', 'salary_min' => 500, 'salary_type' => 'daily',
            'status' => $status,
        ]);
        $this->sampleJob = $job($this->sample, 'open');
        $this->realJob = $job($this->real, 'in_progress');
    }

    private function remove(string $options = '', bool $yes = true)
    {
        return $this->artisan("kaya:remove-samples --run {$options}")
            ->expectsConfirmation('Remove these ' . (1 + ($options ? 1 : 0)) . ' accounts for good?', $yes ? 'yes' : 'no');
    }

    #[Test]
    public function without_run_it_only_reports(): void
    {
        $this->artisan('kaya:remove-samples')
            ->expectsOutputToContain('real@gmail.com')
            ->expectsOutputToContain('Nothing changed')
            ->assertSuccessful();
        $this->assertSame(3, User::count());

        $this->remove(yes: false)->assertSuccessful();
        $this->assertSame(3, User::count());
    }

    #[Test]
    public function samples_go_and_real_people_stay(): void
    {
        Application::create(['job_id' => $this->realJob->id, 'worker_id' => $this->sample->id, 'status' => 'accepted']);
        Review::create(['reviewer_id' => $this->sample->id, 'reviewee_id' => $this->real->id,
            'job_id' => $this->sampleJob->id, 'reviewee_role' => 'worker', 'rating' => 5]);
        $report = Report::create(['reporter_id' => $this->real->id, 'reported_id' => $this->admin->id, 'reason' => 'Spam']);
        $report->forceFill(['reviewed_by' => $this->sample->id])->save();
        $own = Category::create(['name' => 'Odd jobs', 'is_active' => true, 'is_custom' => true, 'created_by' => $this->sample->id]);
        $this->sample->createToken('phone');

        $this->remove()->assertSuccessful();

        $this->assertSame(['owner@gmail.com', 'real@gmail.com'], User::orderBy('id')->pluck('email')->all());
        $this->assertNull(JobPost::find($this->sampleJob->id));
        $this->assertSame('closed', $this->realJob->fresh()->status, 'nobody is on it any more');
        $this->assertSame(0, (int) $this->realJob->fresh()->application_count);
        $this->assertSame(0, (int) $this->real->workerProfile()->first()->rating_count);
        $this->assertNull($report->fresh()->reviewed_by);
        $this->assertNull(Category::find($own->id));
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    #[Test]
    public function barya_waiting_on_a_sample_comes_back(): void
    {
        $ledger = app(CreditLedger::class);
        $ledger->credit($this->real, 20, CreditTransaction::REASON_TOPUP);
        $charge = $ledger->charge($this->real, 4, 'apply', fn ($t) => $t, 'job', $this->sampleJob->id);
        Application::create(['job_id' => $this->sampleJob->id, 'worker_id' => $this->real->id,
            'status' => 'pending', 'credit_transaction_id' => $charge->id]);

        $this->remove()->expectsOutputToContain('1 real person was refunded')->assertSuccessful();

        $this->assertSame(20, $ledger->balance($this->real));
    }

    #[Test]
    public function other_accounts_go_only_when_named_and_never_an_admin(): void
    {
        $this->artisan("kaya:remove-samples --run --also={$this->admin->id}")->assertFailed();
        $this->artisan('kaya:remove-samples --run --also=999999')->assertFailed();
        $this->assertSame(3, User::count());

        $this->remove("--also={$this->real->id}")->assertSuccessful();
        $this->assertSame(['owner@gmail.com'], User::pluck('email')->all());
    }
}
