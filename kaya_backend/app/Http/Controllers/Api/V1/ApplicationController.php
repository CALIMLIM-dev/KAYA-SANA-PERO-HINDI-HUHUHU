<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ApplicationAccepted;
use App\Events\ApplicationRejected;
use App\Events\ApplicationSubmitted;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Conversation;
use App\Models\JobPost;
use App\Services\JobCompletionService;
use App\Services\NotificationService;
use App\Models\CreditTransaction;
use App\Services\CreditLedger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ApplicationController extends Controller
{
    private function ok($data, string $msg = 'Success', int $status = 200)
    {
        return response()->json(['success' => true, 'data' => $data, 'message' => $msg], $status);
    }

    private function fail(string $msg, int $status = 422)
    {
        return response()->json(['success' => false, 'data' => null, 'message' => $msg], $status);
    }

    public function apply(Request $request, JobPost $job)
    {
        $user = $request->user();
        if (!$user->isWorker()) return $this->fail('Forbidden', 403);
        if (\App\Support\Blocks::between($user, $job->employer_id)) return $this->fail('You cannot apply to this job.', 403);

        /*
            An applicant an employer can actually read.

            A profile row exists from the moment setup starts, so an abandoned
            attempt is a profile with no trade and no skills. Applying with one
            puts a card in front of an employer that says nothing about the
            person behind it, and the employer has no way to ask - they are
            choosing between named trades.

            isSetupCompleted is the same three facts browse() filters on, so
            this refuses exactly the profiles that are already absent from the
            worker directory. Nothing that can be found is blocked here.

            Refused on the server because the app can be out of date, and this
            is what an employer is shown.
        */
        $workerProfile = $user->workerProfile;

        if ($workerProfile === null || ! $workerProfile->isSetupCompleted()) {
            return $this->fail(
                $workerProfile?->incompleteMessage('apply for jobs')
                    ?? 'Set up your worker profile first.',
                422
            );
        }
        // Both questions, not just the status: the sweep is daily and the
        // date is exact, so a post can be past due and still marked open.
        // Charging somebody two barya to apply to it would be the worst
        // version of that gap.
        if (! $job->isOpenForApplications()) return $this->fail('Job is not accepting applications', 422);

        // Hybrid accounts hold both profiles, so a user can reach their own posting.
        if ($job->employer_id === $user->id) {
            return $this->fail('You cannot apply to your own job', 422);
        }

        /*
            One row per worker per job (a unique index), so applying again
            after withdrawing reuses it.

            A withdrawn application blocked the job for good, with "You have
            already applied" - to somebody who had just taken theirs back.
            Found on the live test of 19 Oct 2026. Withdrawn can apply again
            and pays again; every other status says what actually happened.
        */
        $previous = Application::where('job_id', $job->id)->where('worker_id', $user->id)->first();
        if ($previous && $previous->status !== 'withdrawn') {
            return $this->fail($previous->status === 'rejected'
                ? 'You were not picked for this job.'
                : 'You have already applied to this job', 422);
        }

        // Too far to be worth the fare. See WorkingDistance.
        if ($why = app(\App\Services\WorkingDistance::class)->refusalFor($job, $user, 'worker')) {
            return $this->fail($why, 422);
        }

        /*
            An invited worker does not pay to apply.

            The employer already paid to invite them, and accepting that
            invitation costs the worker nothing - so a worker who was invited,
            then found the job in the feed and pressed Apply, was charged two
            barya for a connection that was already made and already paid for.
            Four barya left two wallets for one introduction, and the worker's
            two bought them nothing they did not already have.

            Handled here rather than only in the app, because the app can be
            out of date and this is money. The invitation is accepted exactly
            as the accept endpoint would, which also moves the job to
            in_progress - the outcome the worker was reaching for.
        */
        $invitation = \App\Models\Invitation::where('job_id', $job->id)
            ->where('worker_id', $user->id)
            ->where('status', 'pending')
            ->first();

        if ($invitation !== null) {
            if ($job->isFull()) {
                return $this->fail('All the spots on this job are already filled.', 422);
            }

            $invitation->update(['status' => 'accepted']);

            $application = Application::create([
                'job_id'    => $job->id,
                'worker_id' => $user->id,
                'status'    => 'accepted',
            ]);

            if ($job->status === 'open' && $job->fresh()->isFull()) {
                $job->update(['status' => 'in_progress']);
            }

            /*
                And the thread, which this route forgot.

                Accepting through the invitation endpoint unlocks a
                conversation; this path created the accepted application and
                stopped there, so a worker who took the job from the job screen
                was hired with nowhere to talk about it. The Message button
                reads conversation_id, so it simply was not drawn for the
                worker and had nothing to open for the employer.

                One thread per pair, matching both other places that build one.
            */
            $conversation = \App\Models\Conversation::firstOrCreate(
                [
                    'pair_low'  => min($job->employer_id, $user->id),
                    'pair_high' => max($job->employer_id, $user->id),
                ],
                [
                    'job_id'      => $job->id,
                    'employer_id' => $job->employer_id,
                    'worker_id'   => $user->id,
                    'status'      => 'unlocked',
                ]
            );

            $conversation->update([
                'status'      => 'unlocked',
                'job_id'      => $job->id,
                'employer_id' => $job->employer_id,
                'worker_id'   => $user->id,
                'archived_at' => null,
            ]);

            app(\App\Services\ChatEvents::class)->hired($conversation, $job, $job->employer, $user);

            \App\Events\InvitationAccepted::dispatch(
                $invitation->load(['job', 'worker'])
            );

            // Asking for a job is taking work. See WorkerProfile::isTakingWork.
            $user->workerProfile?->takeWorkAgain();

            return $this->ok([
                'application'     => $application,
                'application_id'  => $application->id,
                'conversation_id' => $conversation->id,
            ], 'You were invited to this job, so applying was free.', 201);
        }

        /*
            Charged, and the application written inside the same transaction.

            The check above gives the friendly answer for the common case, but
            it and the insert are two statements, so two taps can both pass it.
            The unique index refuses the second, and because that insert lives
            inside the charge, the credits go back with it — the caller cannot
            be billed for an application that does not exist.

            Insufficient balance raises InsufficientCreditsException, which
            renders itself as a 402 carrying the price and the balance, so the
            app can offer to top up rather than showing a bare failure.
        */
        try {
            $application = app(CreditLedger::class)->charge(
                user: $user,
                amount: (int) config('kaya.credits.apply'),
                reason: CreditTransaction::REASON_APPLICATION,
                referenceType: 'job',
                referenceId: $job->id,
                using: function (CreditTransaction $charge) use ($job, $user, $previous) {
                    $fields = [
                        'job_id'    => $job->id,
                        'worker_id' => $user->id,
                        'status'    => 'pending',
                        // Which charge paid for this, so a refund knows what to
                        // reverse without searching the ledger by shape.
                        'credit_transaction_id' => $charge->id,
                    ];
                    if ($previous) {
                        // A fresh start: the refund window runs from now.
                        $previous->forceFill($fields + ['created_at' => now()])->save();
                        $application = $previous;
                    } else {
                        $application = Application::create($fields);
                    }

                    $job->increment('application_count');

                    return $application;
                },
            );
        } catch (UniqueConstraintViolationException) {
            return $this->fail('You have already applied to this job', 422);
        }

        // After the charge commits. An event announcing an application that
        // then rolled back would be worse than one arriving a moment late.
        ApplicationSubmitted::dispatch($application->load(['job', 'worker']));

        // Asking for a job is taking work. See WorkerProfile::isTakingWork.
        $user->workerProfile?->takeWorkAgain();

        return $this->ok($application->load('job'), 'Application submitted', 201);
    }

    public function myApplications(Request $request)
    {
        $user = $request->user();
        if (!$user->isWorker()) return $this->fail('Forbidden', 403);

        $applications = $user->applications()
            ->with(['job.employer:id,name,avatar,is_verified', 'job.category'])
            ->latest()
            ->limit((int) config('kaya.feed.list_limit', 200))
            ->get();

        /*
            The worker's side of the same fix made to jobApplicants.

            Without a thread id here the worker's only route to an employer was
            the Messages tab — while the employer could reach them in one tap
            from the applicant list. One direction of a two-way conversation
            being harder than the other is not a defensible asymmetry.

            Keyed by employer, not by job.

            This was keyed by job, on the stated reasoning that "a worker has
            at most one conversation per job". The opposite is true: threads
            are one per *pair* — see the 2026_08_24 one_conversation_per_pair
            migration — and `conversations.job_id` merely records the most
            recent hire the pair worked on. So looking a thread up by job_id
            found it for exactly one job and returned null for every other one
            the same two people had ever done together.

            The visible symptom was on the worker's History tab: a finished job
            showed a lone "Review employer" button where the accepted job on
            Active showed Message beside it, so the Message button appeared to
            come and go at random. It was not random — it was every job but the
            latest, losing a thread that exists and is reachable from the
            employer's side of the same conversation.
        */
        $conversations = Conversation::where('worker_id', $user->id)
            ->whereIn('employer_id', $applications->pluck('job.employer_id')->filter()->unique())
            ->pluck('id', 'employer_id');

        /*
            Where the mutual review stands, for the whole page in one query.

            The card previously offered "Review employer" on every completed job
            regardless of whether one had already been left, so the second tap
            produced a 422 the user could do nothing about. It also never showed
            that the employer had reviewed them — which is the half that makes
            people finish theirs.

            Fetched here rather than per card: a review-status request per row
            would be a dozen round trips to render one screen, which is the
            mistake that made messages feel slow.
        */
        $reviews = \App\Models\Review::whereIn('job_id', $applications->pluck('job_id')->unique())
            ->where(fn ($q) => $q->where('reviewer_id', $user->id)->orWhere('reviewee_id', $user->id))
            ->get(['job_id', 'reviewer_id', 'reviewee_id']);

        /*
            The agreed day for every job on the page, in one query.

            The deadline a card gates Mark as complete on is the day the two
            of them settled in the chat where there is one, and the post's own
            date otherwise - see JobPost::deadline. Asked per row that would
            be a query a card, which is the mistake that made messages slow.
        */
        $agreed = \App\Models\ScheduleProposal::whereIn('job_id', $applications->pluck('job_id')->filter()->unique())
            ->where('status', 'accepted')
            ->orderBy('id')
            ->pluck('scheduled_date', 'job_id');

        /*
            Whether each past employer has anything open right now.

            "Ask for work again" used to open their profile whatever the
            answer was, so a worker acting on it often landed on a page with
            nothing to apply to and no explanation. One count for the page,
            and the card can say so before it sends anybody anywhere.
        */
        $openJobs = \App\Models\JobPost::query()
            ->whereIn('employer_id', $applications->pluck('job.employer_id')->filter()->unique())
            ->where('status', \App\Models\JobPost::STATUS_OPEN)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->selectRaw('employer_id, count(*) as total')
            ->groupBy('employer_id')
            ->pluck('total', 'employer_id');

        /*
            When each hirer opened this worker's profile, for "the hirer
            opened your profile" - a top-up benefit. Read from the views KAYA
            already records when a profile is opened; one query for the list.
        */
        $openedBy = $user->canUse('views')
            ? \App\Models\ProfileView::where('viewed_id', $user->id)
                ->where('viewed_as', \App\Models\ProfileView::AS_WORKER)
                ->whereIn('viewer_id', $applications->pluck('job.employer_id')->filter()->unique())
                ->orderBy('viewed_on')
                ->get(['viewer_id', 'viewed_on'])
                ->groupBy('viewer_id')
            : null;

        $applications->each(function ($application) use ($conversations, $reviews, $user, $agreed, $openJobs, $openedBy) {
            // The first time this hirer opened the profile on or after the
            // day of the application. Null when they have not, or when this
            // account has not topped up.
            $application->seen_by_hirer_on = $openedBy === null ? null
                : ($openedBy[$application->job?->employer_id] ?? collect())
                    ->first(fn ($v) => \Illuminate\Support\Carbon::parse($v->viewed_on)->gte($application->created_at->copy()->startOfDay()))
                    ?->viewed_on?->toDateString();
            $application->employer_open_jobs =
                (int) ($openJobs[$application->job->employer_id ?? null] ?? 0);

            if ($application->job) {
                $day = $agreed[$application->job_id] ?? null;

                $application->job->setAgreedDate(
                    $day ? \Illuminate\Support\Carbon::parse($day) : null,
                );

                // The one date the app gates on, so it never has to work out
                // which of the two wins for itself.
                $application->job->deadline = $application->job->deadline()?->toDateString();
                $application->job->agreed_day = $day ? \Illuminate\Support\Carbon::parse($day)->toDateString() : null;
            }

            // Cancel hire, "it didn't happen", and when it settles. See HireCancellation::actions.
            $application->hire_actions = app(\App\Services\HireCancellation::class)->actions($application, 'worker');

            /*
                Only where this application actually unlocked messaging.

                There is one thread per pair, so this lookup by employer found
                a conversation for every application that worker had ever sent
                that employer - including the ones that were rejected or
                withdrawn. A worker hired for one job and turned down for
                another got a Message button on the rejection too, and the
                rule the app states in its own comment, that messaging unlocks
                on hire, quietly stopped being true.

                Accepted and completed keep it: a finished job is exactly when
                somebody needs to ask about payment or the next one.
            */
            $application->conversation_id =
                in_array($application->status, ['accepted', 'completed'], true)
                    ? ($conversations[$application->job->employer_id ?? null] ?? null)
                    : null;

            $forJob = $reviews->where('job_id', $application->job_id);

            $application->i_reviewed_them   = $forJob->contains('reviewer_id', $user->id);
            $application->they_reviewed_me  = $forJob->contains('reviewee_id', $user->id);
            // The Review button goes when the window does. See Application::reviewClosesAt.
            $application->review_closes_at  = $application->reviewClosesAt()?->toIso8601String();
        });

        return $this->ok($applications);
    }

    public function withdraw(Request $request, Application $application)
    {
        $user = $request->user();

        if ($application->worker_id !== $user->id) return $this->fail('Forbidden', 403);

        if ($application->status !== 'pending') {
            return $this->fail('Can only withdraw pending applications', 422);
        }

        /*
            Refunded, but only inside a grace window.

            Beyond it, "apply, get seen, withdraw" would be a free application
            and the fee would stop meaning anything. Inside it, an honest
            misclick is not punished, which is the only reason the window
            exists at all.
        */
        $refunded = $this->refundIfWithinGrace($application);

        $application->update(['status' => 'withdrawn']);

        /*
            And the thread, if this was the last thing they had together.

            Withdrawing ends the working relationship as surely as
            finishing does, and only finishing used to close the thread -
            so a worker could take a job, open a channel, withdraw, and
            keep talking to that employer for good.
        */
        app(\App\Services\ConversationArchivist::class)
            ->settlePair((int) $application->job->employer_id, (int) $application->worker_id);

        // Kept in step with the increment in apply(); without this the counter
        // only ever grows and permanently overstates interest in the job.
        JobPost::where('id', $application->job_id)
            ->where('application_count', '>', 0)
            ->decrement('application_count');

        // The employer's shortlist just changed without them doing anything,
        // and a candidate vanishing with no explanation reads as a bug.
        app(NotificationService::class)->applicationWithdrawn($application);

        return $this->ok(
            $application,
            $refunded
                ? 'Application withdrawn and your credits returned'
                : 'Application withdrawn',
        );
    }

    /**
     * Gives the credits back when a worker withdraws quickly.
     *
     * Returns whether anything was actually refunded, so the message can say
     * so rather than promising a refund that did not happen.
     */
    private function refundIfWithinGrace(Application $application): bool
    {
        if ($application->credit_transaction_id === null) {
            return false;
        }

        $minutes = (int) config('kaya.credits.withdraw_refund_minutes');

        if ($application->created_at === null
            || $application->created_at->lt(now()->subMinutes($minutes))) {
            return false;
        }

        $charge = CreditTransaction::find($application->credit_transaction_id);

        return $charge !== null
            && app(CreditLedger::class)->refund($charge, 'withdrawn within the grace window') !== null;
    }

    public function jobApplicants(Request $request, JobPost $job)
    {
        $user = $request->user();
        if ($job->employer_id !== $user->id) return $this->fail('Forbidden', 403);

        /*
            The thread for each applicant, looked up once for the whole list.

            Without this the app's "Message" button had nowhere specific to go,
            so it opened the whole inbox and left the employer to find the
            person again by name — a second full round trip and a search, to
            reach a conversation the server could have named outright. That is
            what "messages take forever to load" actually was.

            Keyed by worker_id: one conversation per job per pair is now
            guaranteed by a unique index, so this cannot collapse two threads.
        */
        /*
            Keyed by worker alone now that a pair has one thread rather than one
            per job. Filtering by job_id here would return nothing for an
            applicant this employer has messaged about a different job, and the
            Message button on their card would vanish for exactly the people
            they have the longest history with.
        */
        $conversations = Conversation::where('employer_id', $user->id)
            ->pluck('id', 'worker_id');

        // Both halves of the review pair for this job, in one query — see the
        // matching block in myApplications for why this is not fetched per row.
        $reviews = \App\Models\Review::where('job_id', $job->id)
            ->get(['reviewer_id', 'reviewee_id']);

        $reviewedByMe = $reviews->where('reviewer_id', $user->id)->pluck('reviewee_id');
        $reviewedMe   = $reviews->where('reviewee_id', $user->id)->pluck('reviewer_id');

        /*
            "You hired this worker before."

            Rehire needs no new table: a completed application already records
            that a worker did this employer's job. This is the high-value half —
            an employer choosing between five applicants wants to know which one
            they already trust, and that fact is sitting in the database
            unused.

            Counted per worker across all of this employer's OTHER jobs, in one
            query for the whole list.
        */
        $previousHires = Application::query()
            ->where('applications.status', 'completed')
            ->where('applications.job_id', '!=', $job->id)
            ->whereIn('applications.worker_id', $job->applications()->pluck('worker_id'))
            ->join('jobs_posts', 'jobs_posts.id', '=', 'applications.job_id')
            ->where('jobs_posts.employer_id', $user->id)
            ->selectRaw('applications.worker_id, COUNT(*) as total')
            ->groupBy('applications.worker_id')
            ->pluck('total', 'applications.worker_id');

        /*
            Ranked against the job, best fit first.

            This came back latest() and was never scored, so an employer with
            twelve applicants had no ordering but arrival - while the same
            employer's Matches list, of people who had not even applied, was
            sorted by fit. The people who raised their hand deserve at least
            the treatment strangers get.

            The job loads what JobMatchService reads, and each profile loads
            what the resume card shows, in one go rather than per row.
        */
        $job->load(['skills', 'psgcLocation.parent', 'category']);

        $applications = $job->applications()
            // Nobody blocked, either way round.
            ->whereNotIn('worker_id', \App\Support\Blocks::hiddenFor($user))
            ->with(array_map(
                fn ($relation) => 'worker.workerProfile.' . $relation,
                \App\Support\ResumeBlock::RELATIONS,
            ))
            ->latest()
            ->get();

        /*
            Who has ever topped up, for the whole list in one query.

            Ranking is free and presentation is premium: a worker who bought
            barya shows to the employer as the open resume card, a free one as
            the compact card - in the same place, in the same order, one tap
            from the same profile. This flag never touches the sort.
        */
        $premium = collect(\App\Models\TopUpPass::levelsAmong($applications->pluck('worker_id')))
            ->filter(fn (int $level) => $level >= (int) config('kaya.passes.features.resume'));

        // Jobs done, success rate and reviews for the whole list at once.
        $records = app(\App\Services\WorkRecord::class)->forWorkers($applications->pluck('worker_id')->unique()->values()->all());
        // Already booked on the job's Estimated Start: marked, and listed after the free ones.
        $busy = \App\Models\ScheduleProposal::busyOn($job->work_starts_on, $applications->pluck('worker_id'));

        $experience = app(\App\Services\ExperienceTotal::class);

        $applicants = $applications
            ->map(function ($app) use ($conversations, $reviewedByMe, $reviewedMe, $previousHires, $job, $premium, $experience, $records, $busy) {
                $worker  = $app->worker;
                $profile = $worker->workerProfile;

                /*
                    resolvedAvatarUrl() falls back to the user's avatar through
                    $profile->user. That is the same row as $worker, but it is a
                    different relation path, and the eager load above only
                    reaches workerProfile.skills — so Eloquent fetched the user
                    again, once per applicant.

                    Measured on a job with 120 applicants: 137 queries, 121 of
                    them the identical `select * from users where id = ?`.
                    Handing the relation the model already in hand removes all
                    of them without a second trip to the database.
                */
                $profile?->setRelation('user', $worker);
                // Read by the score and "New on KAYA"; nothing set it before.
                $profile?->setAttribute('jobs_completed', $records[$worker->id]['jobs_completed'] ?? 0);

                $match = $profile
                    ? \App\Services\JobMatchService::score($job, $profile)
                    : ['score' => 0];

                return [
                    'application_id'        => $app->id,
                    'application_status'    => $app->status,
                    'applied_at'            => $app->created_at,
                    /*
                        The employer's half of the same rule.

                        Threads are per pair, so this found one for anybody
                        this employer had ever hired - which put a Message
                        button beside an applicant they had just rejected on
                        a different job. Messaging unlocks on hire, on both
                        sides or on neither.
                    */
                    'conversation_id'       => in_array(
                        $app->status,
                        ['accepted', 'completed'],
                        true
                    ) ? ($conversations[$worker->id] ?? null) : null,
                    'i_reviewed_them'       => $reviewedByMe->contains($worker->id),
                    'they_reviewed_me'      => $reviewedMe->contains($worker->id),
                    // Two-sided completion, so the card can offer "Mark as
                    // complete" and then say who is still to confirm.
                    'employer_completed_at' => $app->employer_completed_at,
                    'worker_completed_at'   => $app->worker_completed_at,
                    // How many of this employer's other jobs this worker has
                    // already finished. 0 for a stranger.
                    'times_hired_before'    => (int) ($previousHires[$worker->id] ?? 0),
                    'hire_actions'          => app(\App\Services\HireCancellation::class)
                        ->actions($app->setRelation('job', $job), 'employer'),
                    // Who they are, and the resume block. Shared with the
                    // worker's own preview of this card - see ResumeBlock.
                    ...\App\Support\ResumeBlock::fields($worker, $profile, $experience, $records[$worker->id] ?? null),

                    // For the order only. The card shows no percentage.
                    'match_score'           => (int) $match['score'],
                    'is_premium'            => isset($premium[$worker->id]),

                    // Tier, then fit, then profile strength. See JobMatchService::rank.
                    'rank_score'            => $profile
                        ? \App\Services\JobMatchService::rank(
                            (int) ($match['tier'] ?? 0),
                            (int) $match['score'],
                            \App\Services\JobMatchService::strength($profile, $experience->years($profile->experiences)),
                        )
                        : 0.0,

                    /*
                        The facts the card states instead of a score:
                        "Required skills: 1 of 2 (LCD Replacement) · Same
                        trade · About 3 km away". Checkable by the employer,
                        and they cannot contradict the order.
                    */
                    'match_tier'            => (int) ($match['tier'] ?? 0),
                    'required_count'        => (int) ($match['required_count'] ?? 0),
                    'matched_count'         => (int) ($match['matched_count'] ?? 0),
                    'matched_skills'        => $match['matched_skills'] ?? [],
                    'matched_pairs'         => $match['matched_pairs'] ?? [],
                    'same_trade'            => (bool) ($match['same_trade'] ?? false),
                    'distance_label'        => \App\Support\DistanceBand::label($match['distance_km'] ?? null),
                    // Banded like the label, for the Nearest sort.
                    'distance_km'           => \App\Support\DistanceBand::bucket($match['distance_km'] ?? null),
                    'busy_that_day'         => isset($busy[$worker->id]),
                ];
            })
            /*
                Best fit first, then the stronger profile. A stable sort, so
                applicants equal on both keep the newest-first order they
                arrived in.
            */
            ->sortBy([['busy_that_day', 'asc'], ['rank_score', 'desc']])
            ->values();

        return $this->ok($applicants);
    }

    /**
     * One side confirms the work is done.
     *
     * Called by both parties, and which side the caller is on is derived from
     * the job rather than taken from the request — otherwise a worker could
     * confirm on the employer's behalf and review them unilaterally, which is
     * the exact thing two-sided completion exists to prevent.
     */
    /*
        Where completion stands, from the caller's side.

        For the chat's "Marked done" row, which used to open the job post
        and nothing else. With this it can offer the confirmation itself
        when the other side has marked the work done and this one has not.
    */
    public function completion(Request $request, Application $application)
    {
        $service = app(JobCompletionService::class);

        $application->loadMissing('job');
        $side = $service->sideFor($application, $request->user());

        if ($side === null) {
            return $this->fail('You were not part of this job', 403);
        }

        return $this->ok([
            ...$service->state($application, $side),
            'status'       => $application->status,
            'job_status'   => $application->job?->status,
            'hire_actions' => app(\App\Services\HireCancellation::class)->actions($application, $side),
        ]);
    }

    /*
        Cancel hire. See HireCancellation for when it ends at once and when
        it waits for the other side.
    */
    public function cancelHire(Request $request, Application $application, \App\Services\HireCancellation $cancellations)
    {
        $application->loadMissing('job.employer', 'worker');
        $user = $request->user();

        if (app(JobCompletionService::class)->sideFor($application, $user) === null) {
            return $this->fail('You were not part of this job', 403);
        }
        if ($why = $cancellations->refusal($application, $user)) {
            return $this->fail($why, 422);
        }
        if ($application->cancel_requested_at !== null) {
            return $this->fail((int) $application->cancel_requested_by === $user->id
                ? 'You already asked to cancel this job.'
                : 'The other side has already asked to cancel. You can agree to it.', 422);
        }

        $data = $request->validate([
            'reason' => ['required', \Illuminate\Validation\Rule::in(array_keys(\App\Services\HireCancellation::REASONS))],
            'note'   => ['nullable', 'string', 'max:280'],
        ]);

        $outcome = $cancellations->request($application, $user, $data['reason'], $data['note'] ?? null);

        return $this->ok(['outcome' => $outcome], $outcome === 'cancelled'
            ? 'Job cancelled.'
            : 'Request sent. It will be cancelled on '
                . $cancellations->cancelsAt($application)->timezone('Asia/Manila')->format('M j, g:i A') . ' if they do not answer.');
    }

    /** Take back your own request to cancel. */
    public function keepHire(Request $request, Application $application, \App\Services\HireCancellation $cancellations)
    {
        if ($application->status !== 'accepted' || (int) $application->cancel_requested_by !== $request->user()->id) {
            return $this->fail('There is no request of yours to take back.', 422);
        }

        $cancellations->withdraw($application);

        return $this->ok(null, 'Cancel request removed.');
    }

    /** The other side agrees: cancelled now, with no mark on either. */
    public function agreeToCancel(Request $request, Application $application, \App\Services\HireCancellation $cancellations)
    {
        $application->loadMissing('job.employer', 'worker');
        $user = $request->user();

        if (app(JobCompletionService::class)->sideFor($application, $user) === null) {
            return $this->fail('You were not part of this job', 403);
        }
        if ($application->status !== 'accepted' || $application->cancel_requested_at === null
            || (int) $application->cancel_requested_by === $user->id) {
            return $this->fail('There is no request from the other side to agree to.', 422);
        }

        $cancellations->agree($application);

        return $this->ok(null, 'Job cancelled.');
    }

    public function complete(Request $request, Application $application)
    {
        $user = $request->user();
        $service = app(JobCompletionService::class);

        $application->loadMissing('job');
        $side = $service->sideFor($application, $user);

        if ($side === null) {
            return $this->fail('You were not part of this job', 403);
        }

        if (! in_array($application->status, ['accepted', 'completed'], true)) {
            return $this->fail('Only an accepted hire can be marked complete', 422);
        }

        /*
            Not on a post that has already been closed or has expired.

            A job settled without both confirmations is closed rather than
            completed - nobody claimed the work happened - and reopening that
            by confirming afterwards would produce a completion, a review and
            a badge for a job the platform has already written off. The pair
            can be rehired, which starts a new application.
        */
        if (in_array($application->job?->status, ['closed', 'expired'], true)) {
            return $this->fail('This job was closed, so it can no longer be marked complete.', 422);
        }

        /*
            The deadline no longer refuses this, and it never needed to.

            Completion takes both sides: confirm() stamps one and the job
            finishes only when both stamps are in. So a completion before the
            deadline already required the other person to agree - and the
            refusal here stopped them agreeing. A pair who finished on Tuesday
            with a Friday deadline sat looking at a button that was not there,
            with nothing to do but propose a new schedule to move a date that
            was never the point.

            What the deadline gates now is the *lone* confirmation, which is
            the thing it was really protecting against: an employer leaning on
            somebody to confirm, or a worker collecting a review early. Before
            the deadline a single confirmation is a request and waits. A hire
            still short of both confirmations a week past the deadline is
            closed as unsuccessful by kaya:close-unconfirmed-hires. Neither
            side can finish a job alone, which was the whole intent.
        */

        $request->validate([
            'photos'   => ['nullable', 'array', 'max:3'],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $application = $service->confirm($application, $side);
        $recorded = $service->lastConfirmationWasNew;

        // Optional proof: the other side sees it when confirming, an admin
        // when a problem is reported on the job.
        if ($request->hasFile('photos')) {
            $disk = config('filesystems.documents');
            $application->forceFill(['completion_photos' => [
                ...($application->completion_photos ?? []),
                $side => collect($request->file('photos'))
                    ->map(fn ($photo) => $photo->store("completion_proof/{$application->id}/{$side}", $disk))
                    ->values()->all(),
            ]])->save();
        }

        /*
            Say which of the three things happened.

            This returned the same "Marked complete" whether it had recorded
            anything or not, so tapping a button that should not have been
            there reported success over a job it left untouched. `recorded`
            lets the app tell the difference; the message says it in words.
        */
        $message = $application->status === 'completed'
            ? ($recorded
                ? 'Both sides confirmed — this job is complete'
                : 'This job is already complete')
            : ($recorded
                ? 'Marked complete. Waiting for the other side to confirm.'
                : 'You already marked this done. Waiting for the other side.');

        return $this->ok([
            'application' => $application,
            'completion'  => $service->state($application, $side),
            'job_status'  => $application->job?->fresh()?->status,
            'recorded'    => $recorded,
        ], $message);
    }

    /** One proof photo the other side added when they marked the job complete. */
    public function proof(Request $request, Application $application, int $index)
    {
        $application->loadMissing('job');
        $side = app(JobCompletionService::class)->sideFor($application, $request->user());

        if ($side === null) {
            return $this->fail('You were not part of this job', 403);
        }

        $theirs = $side === JobCompletionService::SIDE_EMPLOYER ? JobCompletionService::SIDE_WORKER : JobCompletionService::SIDE_EMPLOYER;
        $path = $application->completion_photos[$theirs][$index] ?? null;
        $disk = Storage::disk(config('filesystems.documents'));

        abort_if(blank($path) || ! $disk->exists($path), 404);

        return $disk->response($path);
    }

    public function accept(Request $request, Application $application)
    {
        $user = $request->user();
        $job  = $application->job;

        if ($job->employer_id !== $user->id) return $this->fail('Forbidden', 403);
        if ($application->status !== 'pending') return $this->fail('Application status must be pending to accept', 422);

        // Too far to be worth the fare. See WorkingDistance.
        if ($why = app(\App\Services\WorkingDistance::class)
            ->refusalFor($job, $application->worker, 'employer')) {
            return $this->fail($why, 422);
        }

        // A job for three people takes three. The fourth is told the spots
        // are full rather than quietly becoming a fourth hire.
        if ($job->isFull()) {
            $needed = max(1, (int) $job->workers_needed);
            return $this->fail(
                $needed === 1
                    ? 'Somebody has already been hired for this job.'
                    : "All {$needed} spots on this job are filled.",
                422,
            );
        }

        /*
            Somebody with other work is still hireable.

            This refused the hire outright when the worker already had a
            job on the same dates. That is not KAYA's decision to make:
            the worker applied for both, they know what they can carry,
            and half this work is half a day. The employer is told what
            the worker already holds and decides for themselves.
        */

        $application->update(['status' => 'accepted']);

        // Off the feed once every spot is taken. A job for five with one
        // hired is still hiring, and stays open to applications.
        if ($job->fresh()->isFull()) {
            $job->update(['status' => 'in_progress']);
        }

        // Unlock or create conversation
        /*
            One thread per pair, reused on every rehire.

            Keyed on the two people rather than the job, so hiring someone a
            second time continues the conversation you already have with them
            instead of opening an empty one beside it. job_id follows the newest
            hire so the chat's job card still says what the work is.
        */
        $conversation = Conversation::firstOrCreate(
            [
                'pair_low' => min($user->id, $application->worker_id),
                'pair_high' => max($user->id, $application->worker_id),
            ],
            [
                'job_id' => $job->id,
                'employer_id' => $user->id,
                'worker_id' => $application->worker_id,
                'status' => 'unlocked',
            ]
        );

        /*
            Roles follow the newest hire.

            The pair identifies the thread; employer_id/worker_id describe who
            is hiring whom *now*. They have to be rewritten because the two can
            swap — the person who hired you last month may be applying to your
            job today — and the chat's job card, the location-sharing offer and
            the review prompt all read from them.
        */
        $conversation->update([
            'status' => 'unlocked',
            'job_id' => $job->id,
            'employer_id' => $user->id,
            'worker_id' => $application->worker_id,
            // A thread hidden when their last job finished comes back here,
            // with its history. This is the rehire half of that rule.
            'archived_at' => null,
        ]);

        ApplicationAccepted::dispatch($application->load(['job', 'worker']));

        // Into the thread, so the chat carries the hire.
        app(\App\Services\ChatEvents::class)->hired($conversation, $job, $user, $application->worker);

        /*
            Nothing is cancelled on the worker's behalf.

            Being hired used to sweep away their other pending
            applications whose dates overlapped, refunding each one. It
            was written to protect them from being double-booked and it
            took the choice away instead: applications they had paid for,
            on work they might well have been able to do, gone the moment
            somebody else hired them.

            They keep them. The key stays in the response because the
            app reads it; it is simply always empty now.
        */
        $cancelled = collect();

        return $this->ok([
            'application'     => $application,
            'conversation_id' => $conversation->id,
            'cancelled_applications' => $cancelled->map(fn ($a) => [
                'id'        => $a->id,
                'job_id'    => $a->job_id,
                'job_title' => $a->job?->title,
            ])->values(),
        ], 'Application accepted successfully');
    }

    public function reject(Request $request, Application $application)
    {
        $user = $request->user();
        $job  = $application->job;

        if ($job->employer_id !== $user->id) return $this->fail('Forbidden', 403);
        if ($application->status !== 'pending') return $this->fail('Application status must be pending to reject', 422);

        $application->update(['status' => 'rejected']);

        // Same rule as withdrawing, from the other side.
        app(\App\Services\ConversationArchivist::class)
            ->settlePair((int) $application->job->employer_id, (int) $application->worker_id);

        ApplicationRejected::dispatch($application->load(['job', 'worker']));

        return $this->ok($application, 'Application rejected successfully');
    }
}
