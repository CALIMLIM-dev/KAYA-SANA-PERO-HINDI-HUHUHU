<?php

namespace App\Console\Commands;

use App\Models\Application;
use App\Models\CreditTransaction;
use App\Models\Invitation;
use App\Models\JobPost;
use App\Services\CreditLedger;
use App\Services\RatingService;
use App\Services\WaitingApplicants;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/*
    Removes the sample accounts and everything they did, for launch.

    A sample account is known by its email domain, all of which end in .test
    or .local, where no real address can exist. Nothing else about an account
    is guessed from: an account that only looks like a test is listed for the
    owner to name with --also, never taken.

        php artisan kaya:remove-samples              what would go
        php artisan kaya:remove-samples --run        remove it
        php artisan kaya:remove-samples --also=12,15 these accounts too

    A real person who met a sample keeps their account. Barya they have
    waiting on a sample's job or invitation is returned, and their rating is
    worked out again without the sample's reviews.
*/
class RemoveSamples extends Command
{
    protected $signature = 'kaya:remove-samples
        {--run : Remove them. Without it, nothing changes}
        {--also= : Ids of other accounts to remove, separated by commas}';

    protected $description = 'Remove the sample accounts and everything they did';

    private const DOMAINS = [
        'sample.kaya.test', 'kaya-demo.test', 'load.kaya.test', 'e2e.kaya.test',
        'demo.kaya.local', 'scenario.kaya.local',
    ];

    public function handle(WaitingApplicants $waiting, CreditLedger $ledger): int
    {
        $ids = $this->accounts();
        if ($ids === null) {
            return self::FAILURE;
        }
        if ($ids->isEmpty()) {
            $this->info('No sample accounts found.');
            $this->listKept($ids);

            return self::SUCCESS;
        }

        $jobs = DB::table('jobs_posts')->whereIn('employer_id', $ids)->pluck('id');
        $this->report($ids, $jobs);
        $this->listKept($ids);

        if (! $this->option('run')) {
            $this->info('Nothing changed. Back up first, then run it again with --run.');

            return self::SUCCESS;
        }
        if (! $this->confirm("Remove these {$ids->count()} accounts for good?")) {
            $this->info('Nothing changed.');

            return self::SUCCESS;
        }

        $start = now();

        // First, so only real people are told and refunded.
        Application::whereIn('job_id', $jobs)->whereIn('worker_id', $ids)->delete();
        $refunded = 0;
        foreach (JobPost::whereIn('id', $jobs)
            ->whereHas('applications', fn ($q) => $q->where('status', 'pending')->whereNotIn('worker_id', $ids))
            ->get() as $job) {
            $refunded += $waiting->letGo($job, 'the job was removed', 'was removed');
        }

        DB::transaction(function () use ($ids, $jobs, $ledger, $start, &$refunded) {
            $kept = DB::table('users')->whereNotIn('id', $ids)->count();

            $refunded += $this->refundInvitations($ids, $ledger);

            $rated = DB::table('reviews')->whereIn('reviewer_id', $ids)->whereNotIn('reviewee_id', $ids)
                ->distinct()->get(['reviewee_id', 'reviewee_role']);
            $theirCategories = DB::table('categories')->where('is_custom', true)->whereIn('created_by', $ids)->pluck('id');
            $appliedTo = DB::table('applications')
                ->whereIn('worker_id', $ids)->whereNotIn('job_id', $jobs)->pluck('job_id');

            $this->removeNotices($ids, $jobs, $start);

            // Not tied to the account by the database, so nothing else takes them.
            DB::table('personal_access_tokens')->where('tokenable_type', \App\Models\User::class)->whereIn('tokenable_id', $ids)->delete();
            DB::table('sessions')->whereIn('user_id', $ids)->delete();
            foreach (['bug_reports', 'assistant_feedback', 'server_errors', 'banned_identities'] as $table) {
                DB::table($table)->whereIn('user_id', $ids)->delete();
            }
            DB::table('system_settings')->where('key', 'like', 'demo.%')->delete();

            // The one link that would refuse the deletion.
            DB::table('reports')->whereIn('reviewed_by', $ids)->update(['reviewed_by' => null]);

            // Posts, hires, chats, reviews, wallets and the rest go with the account.
            foreach ($ids->chunk(50) as $some) {
                DB::table('users')->whereIn('id', $some)->delete();
            }

            // Their own typed categories, unless somebody real uses one.
            foreach ($theirCategories as $id) {
                $used = collect(['worker_profiles', 'jobs_posts', 'worker_skills_new', 'skills'])
                    ->contains(fn ($t) => DB::table($t)->where('category_id', $id)->exists());
                if (! $used) {
                    DB::table('categories')->where('id', $id)->delete();
                }
            }

            // A real job whose only worker was a sample is not in progress any more.
            JobPost::whereIn('id', $appliedTo)->where('status', 'in_progress')
                ->whereDoesntHave('applications', fn ($q) => $q->where('status', 'accepted'))
                ->update(['status' => 'closed']);

            // The applicant tally each of those posts keeps.
            foreach ($appliedTo->unique() as $id) {
                DB::table('jobs_posts')->where('id', $id)->update(['application_count' => DB::table('applications')
                    ->where('job_id', $id)->where('status', '!=', 'withdrawn')->count()]);
            }

            foreach ($rated as $r) {
                RatingService::recompute((int) $r->reviewee_id, (string) ($r->reviewee_role ?: 'worker'));
            }

            if (DB::table('users')->count() !== $kept) {
                throw new \RuntimeException('The number of real accounts changed. Nothing was removed.');
            }
        });

        $this->info("Removed {$ids->count()} sample accounts and everything they did. {$refunded} real "
            . ($refunded === 1 ? 'person was' : 'people were') . ' refunded.');

        return self::SUCCESS;
    }

    /** The accounts to remove, or null when --also names one that must stay. */
    private function accounts(): ?Collection
    {
        $ids = DB::table('users')
            ->where(function ($q) {
                foreach (self::DOMAINS as $domain) {
                    $q->orWhere('email', 'like', "%@{$domain}");
                }
            })
            ->pluck('id');

        $also = collect(explode(',', (string) $this->option('also')))
            ->map(fn ($id) => (int) trim($id))->filter()->unique();

        $found = DB::table('users')->whereIn('id', $also)->get(['id', 'user_type']);
        if ($found->count() !== $also->count()) {
            $this->error('No account with id ' . $also->diff($found->pluck('id'))->implode(', ') . '.');

            return null;
        }

        $all = $ids->merge($also)->unique()->values();
        if ($found->contains('user_type', 'admin')
            || ! DB::table('users')->where('user_type', 'admin')->whereNotIn('id', $all)->exists()) {
            $this->error('A real admin account cannot be removed here.');

            return null;
        }

        return $all;
    }

    private function report(Collection $ids, Collection $jobs): void
    {
        $n = fn (string $table, string ...$columns) => DB::table($table)
            ->where(function ($q) use ($columns, $ids) {
                foreach ($columns as $column) {
                    $q->orWhereIn($column, $ids);
                }
            })->count();

        $this->table(['Will be removed', 'How many'], [
            ['Accounts', $ids->count()],
            ['Job posts', $jobs->count()],
            ['Applications', DB::table('applications')->whereIn('worker_id', $ids)->orWhereIn('job_id', $jobs)->count()],
            ['Chats', $n('conversations', 'employer_id', 'worker_id')],
            ['Reviews', $n('reviews', 'reviewer_id', 'reviewee_id')],
            ['Community posts', $n('community_posts', 'user_id')],
            ['Comments', $n('community_comments', 'user_id')],
            ['Reports', $n('reports', 'reporter_id', 'reported_id')],
            ['Top-ups', $n('credit_payments', 'user_id')],
        ]);

        $met = DB::table('applications')->whereIn('job_id', $jobs)->whereNotIn('worker_id', $ids)->count()
            + DB::table('applications')->whereIn('worker_id', $ids)->whereNotIn('job_id', $jobs)->count();
        if ($met > 0) {
            $this->line("{$met} of those applications are between a real person and a sample account.");
        }
    }

    /** Everybody who stays, so a test account nobody marked can be seen and named. */
    private function listKept(Collection $ids): void
    {
        $this->line('Staying:');
        $this->table(['Id', 'Name', 'Email', 'Type'], DB::table('users')
            ->whereNotIn('id', $ids)->whereNull('deleted_at')->orderBy('id')
            ->get(['id', 'name', 'email', 'user_type'])
            ->map(fn ($u) => [$u->id, $u->name, $u->email, $u->user_type === 'admin' ? 'admin' : ''])->all());
    }

    /** Barya a real employer paid to invite a sample worker who never answered. */
    private function refundInvitations(Collection $ids, CreditLedger $ledger): int
    {
        $charges = CreditTransaction::whereIn('id', Invitation::whereIn('worker_id', $ids)
            ->whereNotIn('employer_id', $ids)->where('status', 'pending')
            ->whereNotNull('credit_transaction_id')->pluck('credit_transaction_id'))->get();

        return $charges->filter(fn ($c) => $c->delta < 0
            && $ledger->refund($c, 'the worker\'s account was removed') !== null)->count();
    }

    /** Old notices on real accounts that would open something now gone. */
    private function removeNotices(Collection $ids, Collection $jobs, \DateTimeInterface $before): void
    {
        $gone = [
            'user' => $ids,
            'job' => $jobs,
            'application' => Application::whereIn('worker_id', $ids)->orWhereIn('job_id', $jobs)->pluck('id'),
            'invitation' => Invitation::whereIn('worker_id', $ids)->orWhereIn('job_id', $jobs)->pluck('id'),
            'conversation' => DB::table('conversations')->whereIn('worker_id', $ids)->orWhereIn('employer_id', $ids)
                ->orWhereIn('job_id', $jobs)->pluck('id'),
            'community_post' => DB::table('community_posts')->whereIn('user_id', $ids)->pluck('id'),
        ];

        foreach ($gone as $type => $refs) {
            foreach ($refs->chunk(500) as $some) {
                DB::table('user_notifications')->where('reference_type', $type)
                    ->whereIn('reference_id', $some)->where('created_at', '<', $before)->delete();
            }
        }
    }
}
