<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/*
    The panel: "Allow users to attach video evidence when submitting reports,
    with a file size limit to ensure efficient storage and system performance."
*/
class ReportVideoTest extends TestCase
{
    use RefreshDatabase;

    private User $reporter;
    private User $reported;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.documents'));
        config(['kaya.reports.video_max_mb' => 25]);
        $this->reporter = User::factory()->create();
        $this->reported = User::factory()->create(['name' => 'Juan Dela Cruz']);
    }

    private function file(array $extra = [])
    {
        return $this->actingAs($this->reporter, 'sanctum')->post('/api/v1/reports', array_merge([
            'reported_id' => $this->reported->id,
            'reason_code' => 'scam',
            'description' => 'Asked for a 2000 peso deposit before starting.',
        ], $extra), ['Accept' => 'application/json']);
    }

    #[Test]
    public function a_report_takes_one_video_with_its_photos(): void
    {
        $this->file([
            'photos' => [UploadedFile::fake()->create('a.jpg', 100, 'image/jpeg')],
            'video' => UploadedFile::fake()->create('clip.mp4', 8 * 1024, 'video/mp4'),
        ])->assertCreated();

        $evidence = Report::sole()->evidence;
        $this->assertCount(2, $evidence);
        $this->assertTrue(Report::isVideo($evidence[1]));
        Storage::disk(config('filesystems.documents'))->assertExists($evidence[1]);

        // The admin plays it on the report.
        $admin = User::factory()->create();
        $admin->forceFill(['user_type' => 'admin'])->save();
        $report = Report::sole();
        $this->actingAs($admin)->get("/admin/reports/{$report->id}")->assertOk()->assertSee('<video', false);
        $this->actingAs($admin)->get(route('admin.reports.evidence', [$report, 1]))->assertOk();
        $this->actingAs($this->reporter)->get(route('admin.reports.evidence', [$report, 1]))->assertRedirect();
    }

    #[Test]
    public function a_video_over_the_limit_is_refused_in_words(): void
    {
        $this->file(['video' => UploadedFile::fake()->create('long.mp4', 26 * 1024, 'video/mp4')])
            ->assertStatus(422)
            ->assertJsonPath('errors.video.0', 'The video is over 25 MB. Choose a shorter one.');
        $this->assertSame(0, Report::count());
    }

    #[Test]
    public function only_a_video_is_a_video(): void
    {
        $this->file(['video' => UploadedFile::fake()->create('notes.pdf', 100, 'application/pdf')])->assertStatus(422);
    }

    #[Test]
    public function the_app_is_told_the_limit(): void
    {
        config(['kaya.reports.video_max_mb' => 10]);
        $this->actingAs($this->reporter, 'sanctum')->getJson('/api/v1/report-reasons')->assertOk()->assertJsonPath('data.video_max_mb', 10);
    }
}
