<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/*
    The web server in front of KAYA refuses any request over 1 MB. The app
    sends a larger file in pieces; the server puts it back together before the
    endpoint reads it, so the endpoint is unchanged.
*/
class ChunkedUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $reporter;
    private User $reported;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.documents'));
        $this->reporter = User::factory()->create();
        $this->reported = User::factory()->create();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/chunks'));
        parent::tearDown();
    }

    /** Sends $bytes in pieces as the app does; returns the token for the form. */
    private function send(string $bytes, string $name, string $type, ?User $as = null, int $size = 700_000, ?int $skip = null): string
    {
        $id = bin2hex(random_bytes(16));
        $parts = str_split($bytes, $size);
        foreach ($parts as $i => $part) {
            if ($i === $skip) {
                continue;
            }
            $path = tempnam(sys_get_temp_dir(), 'part');
            file_put_contents($path, $part);
            $this->actingAs($as ?? $this->reporter, 'sanctum')->post('/api/v1/uploads/chunk', [
                'id' => $id, 'index' => $i, 'total' => count($parts), 'name' => $name, 'type' => $type,
                'chunk' => new UploadedFile($path, 'part', 'application/octet-stream', null, true),
            ], ['Accept' => 'application/json'])->assertOk();
        }

        return 'chunked:' . $id;
    }

    private function mp4(int $bytes): string
    {
        // An MP4's opening box, then filler, so the type is read from the content.
        $head = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom";

        return $head . str_repeat("\x00", $bytes - strlen($head));
    }

    private function report(array $extra)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->reporter, 'sanctum')->postJson('/api/v1/reports', array_merge([
            'reported_id' => $this->reported->id,
            'reason_code' => 'scam',
            'description' => 'Asked for a 2000 peso deposit before starting.',
        ], $extra));
    }

    #[Test]
    public function a_video_sent_in_pieces_arrives_whole(): void
    {
        $video = $this->mp4(3_000_000);
        $token = $this->send($video, 'clip.mp4', 'video/mp4');

        $this->report(['video' => $token])->assertCreated();

        $path = Report::sole()->evidence[0];
        $this->assertTrue(Report::isVideo($path));
        $this->assertSame($video, Storage::disk(config('filesystems.documents'))->get($path));
        $this->assertDirectoryDoesNotExist(storage_path("app/chunks/{$this->reporter->id}/" . substr($token, 8)), 'the pieces are cleared');
    }

    #[Test]
    public function photos_in_a_list_arrive_too(): void
    {
        $jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00" . str_repeat("\x00", 900_000) . "\xFF\xD9";
        $tokens = [$this->send($jpeg, 'a.jpg', 'image/jpeg'), $this->send($jpeg, 'b.jpg', 'image/jpeg')];

        $this->report(['photos' => $tokens])->assertCreated();
        $this->assertCount(2, Report::sole()->evidence);
    }

    #[Test]
    public function the_size_limit_still_holds_on_the_whole_file(): void
    {
        config(['kaya.reports.video_max_mb' => 2]);
        $this->report(['video' => $this->send($this->mp4(3_000_000), 'clip.mp4', 'video/mp4')])
            ->assertStatus(422)->assertJsonPath('errors.video.0', 'The video is over 2 MB. Choose a shorter one.');
    }

    #[Test]
    public function a_missing_piece_or_someone_elses_pieces_are_refused(): void
    {
        $this->report(['video' => $this->send($this->mp4(2_000_000), 'clip.mp4', 'video/mp4', skip: 1)])
            ->assertStatus(422)->assertJsonPath('message', 'The upload did not finish. Please try again.');

        $theirs = $this->send($this->mp4(1_000_000), 'clip.mp4', 'video/mp4', as: $this->reported);
        $this->report(['video' => $theirs])->assertStatus(422);
        $this->assertSame(0, Report::count());
    }

    #[Test]
    public function only_a_signed_in_account_sends_pieces(): void
    {
        $this->postJson('/api/v1/uploads/chunk', [])->assertUnauthorized();
        $this->actingAs($this->reporter, 'sanctum')->postJson('/api/v1/uploads/chunk', ['id' => '../../etc', 'index' => 0, 'total' => 1, 'name' => 'x'])
            ->assertStatus(422);
    }
}
