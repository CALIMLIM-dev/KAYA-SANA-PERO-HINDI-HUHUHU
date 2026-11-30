<?php

namespace App\Services;

use App\Events\Realtime\NotificationPushed;
use App\Models\Application;
use App\Models\Invitation;
use App\Models\JobPost;
use App\Models\Message;
use App\Models\Review;
use App\Models\UserNotification;

/**
 * The one place notifications are written.
 *
 * Listeners call these intent-named methods rather than assembling rows
 * themselves, so the audience, wording and reference of a given event are
 * decided once. Getting `audience` wrong is the easy mistake here — a hybrid
 * account is both a worker and an employer, so "who is this for" must be
 * answered from the role the person is playing *in this event*, not from what
 * profiles they happen to own.
 */
class NotificationService
{
    public function __construct(private RealtimeBroadcaster $realtime) {}

    /** Never notify someone about their own action. */
    private function push(
        int $userId,
        string $audience,
        string $type,
        string $title,
        ?string $body = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $actorId = null,
    ): ?UserNotification {
        if ($actorId !== null && $actorId === $userId) {
            return null;
        }

        /*
            Respect the switches in settings.

            Checked here rather than in each caller, so a category cannot be
            muted in one place and still arrive from another. Suppression skips
            the row entirely: an unwanted notification should not sit unread in
            the list waiting to be dismissed.
        */
        $recipient = \App\Models\User::find($userId);
        // A statement of reasons cannot be switched off: it is how somebody
        // learns what was decided about them and how to appeal it.
        if ($recipient && ! str_starts_with($type, 'moderation.') && !$recipient->wantsNotification(UserNotification::categoryFor($type))) {
            return null;
        }

        $notification = UserNotification::create([
            'user_id'        => $userId,
            'audience'       => $audience,
            'type'           => $type,
            'title'          => $title,
            'body'           => $body,
            'reference_type' => $referenceType,
            'reference_id'   => $referenceId,
        ]);

        // Written first, pushed second. The row is the source of truth; the
        // socket is delivery, and RealtimeBroadcaster keeps a Reverb outage
        // from turning a successful hire into a 500.
        $this->broadcast($notification);

        /*
            Delivery to a phone that is not running the app is handled by the
            foreground service, not from here.

            There is no push provider in this project by choice. While a job is
            active the app runs a foreground service that polls for anything
            new and raises it on the notification shade, which covers the window
            where coordination actually matters without depending on a third
            party. Outside that window a notification waits in the list until
            the app is next opened.
        */

        return $notification;
    }

    /**
     * Pushes the new row along with both unread totals.
     *
     * Sending the counts rather than letting the client increment matters for a
     * hybrid account: the badge is per-mode, so a client that only knows "one
     * more notification arrived" cannot tell which badge to move without
     * re-deriving audience rules it shouldn't own.
     */
    private function broadcast(UserNotification $notification): void
    {
        $counts = UserNotification::where('user_id', $notification->user_id)
            ->unread()
            ->selectRaw('audience, COUNT(*) as total')
            ->groupBy('audience')
            ->pluck('total', 'audience');

        // Shared rows count towards BOTH badges, matching scopeForAudience.
        // Without this the bell disagrees with the list it opens.
        $shared = (int) $counts->get(UserNotification::AUDIENCE_BOTH, 0);

        $this->realtime->push(new NotificationPushed(
            notification: $notification,
            unreadWorker: (int) $counts->get(UserNotification::AUDIENCE_WORKER, 0) + $shared,
            unreadEmployer: (int) $counts->get(UserNotification::AUDIENCE_EMPLOYER, 0) + $shared,
            // Every unread row counted once, which the two badges above cannot
            // give you by addition now that shared rows sit in both.
            unreadTotal: (int) $counts->sum(),
        ));
    }

    /**
     * A hire cancelled other applications that clashed with its dates.
     *
     * Both sides are told, and the employer's half is not a courtesy: their
     * applicant list just got shorter without them touching it, and an
     * unexplained disappearance reads as a bug in the app.
     *
     * @param  \Illuminate\Support\Collection<int, Application>  $clashing
     */
    public function applicationsCancelledByClash(
        Application $accepted,
        \Illuminate\Support\Collection $clashing,
    ): void {
        if ($clashing->isEmpty()) {
            return;
        }

        $hiredTitle = $accepted->job?->title ?? 'another job';
        $count = $clashing->count();

        $this->push(
            userId: $accepted->worker_id,
            audience: UserNotification::AUDIENCE_WORKER,
            type: 'application.cancelled',
            title: $count === 1
                ? '1 application was cancelled'
                : "{$count} applications were cancelled",
            // Says which job caused it and that the rest survived. A worker who
            // is only told "cancelled" has to open every application to find out
            // what they still have.
            body: 'They clashed with the dates for "'.$hiredTitle.'". '
                .'Your other applications are unaffected.',
            referenceType: 'job',
            referenceId: $accepted->job_id,
        );

        foreach ($clashing as $application) {
            $employerId = $application->job?->employer_id;
            if ($employerId === null) {
                continue;
            }

            $this->push(
                userId: $employerId,
                audience: UserNotification::AUDIENCE_EMPLOYER,
                type: 'application.cancelled',
                title: 'An applicant is no longer available',
                body: 'They were hired for work on the same dates as "'
                    .($application->job?->title ?? 'your job').'".',
                referenceType: 'job',
                referenceId: $application->job_id,
            );
        }
    }

    /*
        A post is a week from expiring.

        Both sides, deliberately. The employer needs to know they are about to
        lose the post; the workers with an application on it need it more -
        theirs is about to be declined by a date they cannot see, in the middle
        of a conversation they may be having about it. The barya comes back
        either way, which makes it fair; the notice is what stops it being a
        shock.
    */
    public function jobExpiringSoon(JobPost $job, int $days, \Illuminate\Support\Collection $applicantIds): void
    {
        $when = $days === 1 ? 'tomorrow' : "in {$days} days";

        $this->push(
            userId: $job->employer_id,
            audience: UserNotification::AUDIENCE_EMPLOYER,
            type: 'job.expiring',
            title: 'Your job post ends ' . $when,
            body: '"' . $job->title . '" comes down ' . $when
                . '. Move the end date if you are still hiring.',
            referenceType: 'job',
            referenceId: $job->id,
        );

        foreach ($applicantIds as $workerId) {
            $this->push(
                userId: $workerId,
                audience: UserNotification::AUDIENCE_WORKER,
                type: 'job.expiring',
                title: 'A job you applied for expires ' . $when,
                body: 'If "' . $job->title . '" is not extended, your '
                    . 'application is withdrawn and the Barya is returned.',
                referenceType: 'job',
                referenceId: $job->id,
            );
        }
    }

    /*
        A post has expired and its applications went with it.

        The refund is named in the body because it is the first thing a worker
        will want to know, and being told after the fact that money came back
        is very different from noticing a balance changed.
    */
    /** @param  bool  $hired  Somebody is already working on it: only the hiring ended. */
    public function jobExpired(JobPost $job, \Illuminate\Support\Collection $applicantIds, bool $hired = false): void
    {
        $this->push(
            userId: $job->employer_id,
            audience: UserNotification::AUDIENCE_EMPLOYER,
            type: 'job.expired',
            title: $hired ? 'Your job post stopped taking applicants' : 'Your job post has ended',
            body: $hired
                ? '"' . $job->title . '" reached its end date and is off the feed. '
                    . 'The workers you hired carry on as before. '
                    . 'Post it again if you need more people.'
                : '"' . $job->title . '" reached its end date and is off '
                    . 'the feed. Post it again if you are still hiring.',
            referenceType: 'job',
            referenceId: $job->id,
        );

        foreach ($applicantIds as $workerId) {
            $this->push(
                userId: $workerId,
                audience: UserNotification::AUDIENCE_WORKER,
                type: 'job.expired',
                title: 'A job you applied for has ended',
                body: '"' . $job->title . '" reached its end date before you '
                    . 'were hired. Your Barya has been returned.',
                referenceType: 'job',
                referenceId: $job->id,
            );
        }
    }
    /** A worker applied — tell the employer, in their employer capacity. */
    public function applicationReceived(Application $application): void
    {
        $job = $application->job;
        if (!$job) return;

        $this->push(
            userId: $job->employer_id,
            audience: UserNotification::AUDIENCE_EMPLOYER,
            type: UserNotification::APPLICATION_RECEIVED,
            title: 'New applicant',
            body: ($application->worker?->name ?? 'Someone')
                . ' applied to "' . $job->title . '".',
            referenceType: 'job',
            referenceId: $job->id,
            actorId: $application->worker_id,
        );
    }

    public function applicationAccepted(Application $application): void
    {
        $job = $application->job;
        if (!$job) return;

        $this->push(
            userId: $application->worker_id,
            audience: UserNotification::AUDIENCE_WORKER,
            type: UserNotification::APPLICATION_ACCEPTED,
            title: "You're hired",
            body: 'Your application for "' . $job->title . '" was accepted.',
            referenceType: 'application',
            referenceId: $application->id,
            actorId: $job->employer_id,
        );
    }

    public function applicationRejected(Application $application): void
    {
        $job = $application->job;
        if (!$job) return;

        $this->push(
            userId: $application->worker_id,
            audience: UserNotification::AUDIENCE_WORKER,
            type: UserNotification::APPLICATION_REJECTED,
            title: 'Application rejected',
            body: 'Your application for "' . $job->title . '" was rejected.',
            referenceType: 'job',
            referenceId: $job->id,
            actorId: $job->employer_id,
        );
    }

    public function invitationReceived(Invitation $invitation): void
    {
        $job = $invitation->job;
        if (!$job) return;

        $this->push(
            userId: $invitation->worker_id,
            audience: UserNotification::AUDIENCE_WORKER,
            type: UserNotification::INVITATION_RECEIVED,
            title: 'Job invitation',
            body: ($invitation->employer?->name ?? 'An employer')
                . ' invited you to "' . $job->title . '".',
            referenceType: 'invitation',
            referenceId: $invitation->id,
            actorId: $invitation->employer_id,
        );
    }

    public function invitationAccepted(Invitation $invitation): void
    {
        $job = $invitation->job;
        if (!$job) return;

        $this->push(
            userId: $invitation->employer_id,
            audience: UserNotification::AUDIENCE_EMPLOYER,
            type: UserNotification::INVITATION_ACCEPTED,
            title: 'Invitation accepted',
            body: ($invitation->worker?->name ?? 'A worker')
                . ' accepted your invitation to "' . $job->title . '".',
            referenceType: 'job',
            referenceId: $job->id,
            actorId: $invitation->worker_id,
        );
    }

    public function invitationDeclined(Invitation $invitation): void
    {
        $job = $invitation->job;
        if (!$job) return;

        $this->push(
            userId: $invitation->employer_id,
            audience: UserNotification::AUDIENCE_EMPLOYER,
            type: UserNotification::INVITATION_DECLINED,
            title: 'Invitation declined',
            body: ($invitation->worker?->name ?? 'A worker')
                . ' declined your invitation to "' . $job->title . '".',
            referenceType: 'job',
            referenceId: $job->id,
            actorId: $invitation->worker_id,
        );
    }

    /**
     * The recipient is whichever side of the conversation didn't send it —
     * which is also the capacity they read it in.
     */
    public function messageReceived(Message $message): void
    {
        $conversation = $message->conversation;
        if (!$conversation) return;

        $senderIsWorker = $message->sender_id === $conversation->worker_id;

        $recipientId = $senderIsWorker
            ? $conversation->employer_id
            : $conversation->worker_id;

        /*
            Not scoped to the role on the latest job.

            The inbox shows one thread per person and does not filter by mode,
            so scoping this would hide the alert for a conversation the
            recipient can plainly see -- and since the roles swap when two
            people hire each other, which mode hid it would change over time.
        */
        /*
            One notification per conversation, not one per message.

            Every message made its own row, so a short back-and-forth filled
            the list with "New message", "New message", "New message" from the
            same person - which read as the list repeating itself. The unread
            ones for this thread are folded into the newest, which says how
            many are waiting. A new row rather than an edited one, so the poll
            still sees something new and the pop-up still shows.
        */
        $waiting = UserNotification::query()
            ->where('user_id', $recipientId)
            ->where('type', UserNotification::MESSAGE_RECEIVED)
            ->where('reference_type', 'conversation')
            ->where('reference_id', $conversation->id)
            ->unread();
        $waiting->delete();

        // Messages, not rows: the thread says how many are still unread.
        $unread = $conversation->messages()
            ->where('sender_id', '!=', $recipientId)
            ->where('is_read', false)
            ->count();

        $this->push(
            userId: $recipientId,
            audience: UserNotification::AUDIENCE_BOTH,
            type: UserNotification::MESSAGE_RECEIVED,
            title: $unread > 1 ? $unread . ' new messages' : 'New message',
            body: ($message->sender?->name ?? 'Someone') . ': '
                . \Illuminate\Support\Str::limit($message->message_text, 80),
            referenceType: 'conversation',
            referenceId: $conversation->id,
            actorId: $message->sender_id,
        );
    }

    /** Job finished — the worker is the one who needs to know. */
    public function jobCompleted(JobPost $job): void
    {
        // 'completed' as well: a job completes only once every hire on it is
        // completed, so asking for 'accepted' found nobody and no worker was
        // ever told the job was done or that they could review.
        $workerIds = $job->applications()
            ->whereIn('status', ['accepted', 'completed'])
            ->pluck('worker_id')
            ->unique();

        foreach ($workerIds as $workerId) {
            $this->push(
                userId: $workerId,
                audience: UserNotification::AUDIENCE_WORKER,
                type: UserNotification::JOB_COMPLETED,
                title: 'Job completed',
                body: '"' . $job->title . '" was marked complete. You can now leave a review.',
                referenceType: 'job',
                referenceId: $job->id,
                actorId: $job->employer_id,
            );
        }
    }

    /*
        A new job that suits you.

        The same judgement the employer's lists make, pointed the other way:
        JobMatchService decides, and only its top tier is told - a worker who
        holds a skill the job asks for, or, for a job naming no skills, works
        in its trade. A trade alone is enough to appear in a list, never
        enough to make a phone buzz.

        It used to narrow the field in SQL first, to workers whose setup
        category was the job's exact category or who held one of its exact
        skill ids. Anyone who had typed their skill, or whose setup trade was
        filed somewhere else, was never even scored - so the matcher's
        understanding of abbreviations, shared words and confirmed synonyms
        never reached a notification. Every finished profile is scored now.

        Limits, because a notification is far more intrusive than a row:
        nobody further than the distance they could apply from, nobody told
        about the same job twice, at most DAILY_CAP a day per worker, and at
        most MAX_RECIPIENTS per job.
    */
    public const DAILY_CAP = 3;
    public const MAX_RECIPIENTS = 25;

    /*
        One side pressed "mark as complete"; the other has not.

        The single most important missing notification. Completion needs both
        parties, so until the second one confirms the job sits in a half-state
        — and the person being waited on had no way to know they were being
        waited on. They would open the app days later and find a job still
        showing as active, with no reason given.

        Sent to whichever side has *not* confirmed.
    */
    public function completionPending(Application $application, string $confirmedSide): void
    {
        $application->loadMissing('job');
        $job = $application->job;

        if (! $job) {
            return;
        }

        $employerConfirmed = $confirmedSide === 'employer';

        $recipientId = $employerConfirmed ? $application->worker_id : $job->employer_id;
        $actorId = $employerConfirmed ? $job->employer_id : $application->worker_id;
        $who = $employerConfirmed ? 'The employer' : 'The worker';

        $this->push(
            userId: $recipientId,
            audience: $employerConfirmed
                ? UserNotification::AUDIENCE_WORKER
                : UserNotification::AUDIENCE_EMPLOYER,
            type: UserNotification::APPLICATION_COMPLETION_PENDING,
            title: 'Confirm the job is complete',
            body: $who.' marked "'.$job->title.'" as complete. Confirm to finish it and leave a review.'
                . (($on = \App\Services\JobCompletionService::settlesOn($application))
                    ? ' If you do not answer, it completes by itself on '.$on->format('M j').'. If the work was not done, tap Report a Problem on the job card.'
                    : ''),
            referenceType: 'application',
            referenceId: $application->id,
            actorId: $actorId,
        );
    }

    // ── Cancelling a hire, and settling one nobody finished ─────────────────

    /** Which side of a hire a user is on, for the audience of a notice. */
    private function hireAudience(Application $hire, int $userId): string
    {
        return $userId === $hire->worker_id ? UserNotification::AUDIENCE_WORKER : UserNotification::AUDIENCE_EMPLOYER;
    }

    public function hireCancelRequested(Application $hire, \App\Models\User $to, \App\Models\User $by): void
    {
        $at = app(\App\Services\HireCancellation::class)->cancelsAt($hire);

        $this->push(
            userId: $to->id,
            audience: $this->hireAudience($hire, $to->id),
            type: 'application.cancel_requested',
            // The name stays in the body: titles are Title Cased on the way
            // out, and that would change a name like "dela Cruz".
            title: 'Request to cancel the job',
            body: $by->name . ' asked to cancel "' . $hire->job?->title . '". Reason: '
                . \App\Services\HireCancellation::reasonLabel($hire->cancel_reason) . '.'
                . ($hire->cancel_note ? ' "' . $hire->cancel_note . '"' : '')
                . ' Agree to cancel now, or it will be cancelled on '
                . $at?->timezone('Asia/Manila')->format('M j, g:i A') . ' if there is no answer.',
            referenceType: 'application',
            referenceId: $hire->id,
            actorId: $by->id,
        );
    }

    public function hireCancelled(Application $hire, ?\App\Models\User $by): void
    {
        $job = $hire->job;
        if (! $job) {
            return;
        }

        $reason = \App\Services\HireCancellation::reasonLabel($hire->cancel_reason);
        $reopened = $job->fresh()->status === 'open';

        foreach ([$job->employer_id, $hire->worker_id] as $userId) {
            if ($by && $userId === $by->id && $hire->cancel_outcome !== 'one_sided') {
                continue; // They did it; their screen already said so.
            }

            $this->push(
                userId: $userId,
                audience: $this->hireAudience($hire, $userId),
                type: 'application.cancelled',
                title: 'The job was cancelled',
                body: '"' . $job->title . '"' . ($reason ? ': ' . $reason : '') . '.'
                    . ($userId === $job->employer_id && $reopened ? ' The spot is open again on your post.' : ''),
                referenceType: 'application',
                referenceId: $hire->id,
            );
        }
    }

    public function hireCompletedBySilence(Application $hire): void
    {
        $job = $hire->job;
        if (! $job) {
            return;
        }

        $silent = $hire->employer_completed_at === null ? $job->employer_id : $hire->worker_id;

        foreach ([$job->employer_id, $hire->worker_id] as $userId) {
            $this->push(
                userId: $userId,
                audience: $this->hireAudience($hire, $userId),
                type: 'application.completed',
                title: 'The job is complete',
                body: '"' . $job->title . '" ' . ($userId === $silent
                    ? 'was marked done by the other side and you did not answer in time, so it now counts as complete.'
                    : 'counts as complete: you marked it done and the other side did not answer in time.')
                    . ' You can leave a review.',
                referenceType: 'application',
                referenceId: $hire->id,
            );
        }
    }

    /**
     * @param  string  $when  'deadline' (today is the last day) or 'closing' (the window ends soon)
     */
    public function hireReminder(Application $hire, int $userId, string $when): void
    {
        $job = $hire->job;
        $on = \App\Services\JobCompletionService::settlesOn($hire)?->format('M j');
        $theyConfirmed = $userId === $hire->worker_id ? $hire->employer_completed_at : $hire->worker_completed_at;

        $body = match (true) {
            $when === 'deadline' => 'Today is the last day of "' . $job?->title . '". Tap Mark as Complete when the work is done.',
            (bool) $theyConfirmed => 'The other side marked "' . $job?->title . '" done. It completes by itself on ' . $on
                . ' unless you confirm sooner or tap Report a Problem.',
            default => '"' . $job?->title . '" closes as unsuccessful on ' . $on . ' unless both of you confirm it was done.',
        };

        $this->push(
            userId: $userId,
            audience: $this->hireAudience($hire, $userId),
            type: 'application.reminder',
            title: $when === 'deadline' ? 'Last day of the job' : 'Confirm the job',
            body: $body,
            referenceType: 'application',
            referenceId: $hire->id,
        );
    }

    /** The side that confirmed hears the other says it did not happen. */
    public function hireDisputed(Application $hire, int $confirmerId): void
    {
        $this->push(
            userId: $confirmerId,
            audience: $this->hireAudience($hire, $confirmerId),
            type: 'application.disputed',
            title: 'The other side says the work was not done',
            body: '"' . $hire->job?->title . '" will not complete by itself. KAYA will review it.',
            referenceType: 'application',
            referenceId: $hire->id,
        );
    }

    /**
     * An applicant withdrew.
     *
     * The employer's shortlist just got shorter without them touching it, and
     * an unexplained disappearance reads as a bug in the app.
     */
    /*
        A past worker is available again.

        Reference is the worker, not a job: there is no job yet, and the
        point of the notification is the person. Tapping it opens their
        profile, where the employer can invite them.
    */
    public function workAgainRequested(\App\Models\User $worker, int $employerId): void
    {
        $this->push(
            userId: $employerId,
            audience: UserNotification::AUDIENCE_EMPLOYER,
            type: UserNotification::WORK_AGAIN_REQUESTED,
            title: 'Available for work again',
            body: ($worker->name ?? 'A worker')
                . ' worked with you before and is looking for work again.',
            referenceType: 'user',
            referenceId: $worker->id,
            actorId: $worker->id,
        );
    }

    public function applicationWithdrawn(Application $application): void
    {
        $application->loadMissing(['job', 'worker']);
        $job = $application->job;

        if (! $job) {
            return;
        }

        $this->push(
            userId: $job->employer_id,
            audience: UserNotification::AUDIENCE_EMPLOYER,
            type: UserNotification::APPLICATION_WITHDRAWN,
            title: 'An applicant withdrew',
            body: ($application->worker?->name ?? 'Someone')
                .' withdrew their application for "'.$job->title.'".',
            referenceType: 'job',
            referenceId: $job->id,
            actorId: $application->worker_id,
        );
    }

    /*
        Somebody reviewed you.

        The body deliberately does not quote the review. Reviews are withheld
        until both sides have written one, and a notification that leaked the
        text would walk straight around that rule — the whole point of which is
        that neither party can tailor their review to the one they already
        received.
    */
    public function reviewReceived(Review $review): void
    {
        $this->push(
            userId: $review->reviewee_id,
            audience: $review->reviewee_role === 'worker'
                ? UserNotification::AUDIENCE_WORKER
                : UserNotification::AUDIENCE_EMPLOYER,
            type: UserNotification::REVIEW_RECEIVED,
            title: 'You have a new review',
            body: 'Someone you worked with left you a review. Write yours to see it.',
            referenceType: 'job',
            referenceId: $review->job_id,
            actorId: $review->reviewer_id,
        );
    }

    /*
        An admin decided on an identity submission.

        The one notification a person genuinely cannot work out for themselves.
        Verification is reviewed by hand, on no fixed schedule, and until now
        the only way to learn the outcome was to reopen the verification screen
        and look — so someone who uploaded an ID and heard nothing could not
        tell whether they had been rejected or simply not reached yet.

        A rejection carries the admin's reason. Without it the notification says
        the submission failed and leaves the person to guess what to change,
        which usually means they submit the same thing again.
    */
    public function verificationApproved(int $userId, string $audience): void
    {
        $this->push(
            userId: $userId,
            audience: $audience,
            type: UserNotification::VERIFICATION_APPROVED,
            title: 'You are verified',
            body: 'Your identity check passed. The verified badge now shows on your profile.',
            referenceType: 'verification',
            referenceId: null,
        );
    }

    public function verificationRejected(int $userId, string $audience, ?string $reason, bool $takenBack = false): void
    {
        $this->push(
            userId: $userId,
            audience: $audience,
            type: UserNotification::VERIFICATION_REJECTED,
            title: $takenBack ? 'Your verification was removed' : 'Verification was not approved',
            body: $reason === null || $reason === ''
                ? ($takenBack ? 'Your verification was removed.' : 'Your identity check was not approved.') . ' You can submit again from your profile.'
                : $reason.' You can submit again from your profile.',
            referenceType: 'verification',
            referenceId: null,
        );
    }

    /** KAYA took a post down. The employer hears why; applicants hear their Barya is back. */
    public function jobClosedByAdmin(JobPost $job, string $reason, \Illuminate\Support\Collection $applicantIds): void
    {
        $this->push(
            userId: $job->employer_id,
            audience: UserNotification::AUDIENCE_EMPLOYER,
            type: 'job.closed',
            title: 'Your job post was closed by KAYA',
            body: '"' . $job->title . '" was taken down. Reason: ' . $reason,
            referenceType: 'job',
            referenceId: $job->id,
        );

        foreach ($applicantIds as $workerId) {
            $this->push(
                userId: $workerId,
                audience: UserNotification::AUDIENCE_WORKER,
                type: 'job.closed',
                title: 'A job you applied for was closed',
                body: '"' . $job->title . '" was taken down by KAYA. Your Barya has been returned.',
                referenceType: 'job',
                referenceId: $job->id,
            );
        }
    }

    /**
     * A post ended with people still waiting on it. See WaitingApplicants.
     *
     * @param  \Illuminate\Support\Collection<int, bool>  $waiting  worker id => Barya returned
     */
    public function applicantsLetGo(JobPost $job, \Illuminate\Support\Collection $waiting, string $ended): void
    {
        foreach ($waiting as $workerId => $refunded) {
            $this->push(
                userId: $workerId,
                audience: UserNotification::AUDIENCE_WORKER,
                type: 'job.closed',
                title: 'A job you applied for was closed',
                body: '"' . $job->title . '" ' . $ended . '.' . ($refunded ? ' Your Barya has been returned.' : ''),
                // A deleted post has nothing to point at.
                referenceType: $job->exists ? 'job' : null,
                referenceId: $job->exists ? $job->id : null,
            );
        }
    }

    /** The board read the post and let it up. */
    public function communityPostApproved(\App\Models\CommunityPost $post): void
    {
        $this->push(
            userId: $post->user_id,
            audience: $this->communityAudience($post),
            type: 'community.approved',
            title: 'Your community post is up',
            body: '"' . $post->title . '" is on the board now.',
            referenceType: 'community_post',
            referenceId: $post->id,
        );
    }

    /** Read and refused, before it ever went up. The barya went back. */
    public function communityPostRejected(\App\Models\CommunityPost $post, string $reason): void
    {
        $this->push(
            userId: $post->user_id,
            audience: $this->communityAudience($post),
            type: 'community.rejected',
            title: 'Your community post was not approved',
            body: '"' . $post->title . '" did not go up. Reason: ' . $reason
                . '. Your Barya has been returned.',
            // Its author can still open it, and the reason is shown there.
            referenceType: 'community_post',
            referenceId: $post->id,
        );
    }

    /** Somebody answered under a notice. Only the poster is told. */
    public function communityPostAnswered(\App\Models\CommunityPost $post, \App\Models\User $who): void
    {
        $this->push(
            userId: $post->user_id,
            audience: $this->communityAudience($post),
            type: 'community.comment',
            title: 'New comment on your post',
            body: $who->name . ' commented on "' . $post->title . '".',
            referenceType: 'community_post',
            referenceId: $post->id,
            actorId: $who->id,
        );
    }

    /*
        Which half of a hybrid account a community notification belongs to.

        A business advert is employer business and a worker advert is worker
        business, so the badge lands on the side of the account that wrote it
        rather than on whichever one happens to be open.
    */
    private function communityAudience(\App\Models\CommunityPost $post): string
    {
        // Employer adverts too: an employer looking for help is employer
        // business, and it was landing on the worker side.
        return in_array($post->type, [\App\Models\CommunityPost::TYPE_BUSINESS, \App\Models\CommunityPost::TYPE_EMPLOYER], true)
            ? UserNotification::AUDIENCE_EMPLOYER
            : UserNotification::AUDIENCE_WORKER;
    }

    /** KAYA answered somebody who wrote to support. */
    /** A problem they reported with Something's Broken is fixed. */
    /*
        Something that could lock the owner out changed: the password, the
        recovery number. Said in the app and, when the account has an email,
        by email too - sent after the response, so nobody waits on Gmail. A
        mail failure is logged and never fails the change itself.
    */
    /*
        An admin changed somebody's Barya. Their money moved, so they hear
        it: how much, why (the admin's note) and what is left. Shown as an
        account notice, which the app displays where it is.
    */
    public function walletAdjusted(\App\Models\User $user, int $amount, string $note, int $balance): void
    {
        $this->push(
            userId: $user->id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: 'account.changed',
            title: $amount > 0 ? 'KAYA added ' . $amount . ' Barya to your wallet' : 'KAYA took ' . abs($amount) . ' Barya from your wallet',
            body: 'Reason: ' . $note . '. Your balance is now ' . $balance . ' Barya.',
        );
    }

    /** A GCash top-up the admin could not find in the GCash history. */
    public function topUpNotReceived(\App\Models\User $user, \App\Models\CreditPayment $payment, int $balance): void
    {
        $this->push(
            userId: $user->id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: 'account.changed',
            title: 'Your top-up was not received',
            body: 'We could not find the payment with reference number ' . $payment->gcash_ref . ', so the '
                . $payment->credits . ' Barya and the Top-up features were taken back. Your balance is now ' . $balance . ' Barya.',
        );
    }

    public function accountChanged(\App\Models\User $user, string $title, string $body): void
    {
        $this->push(
            userId: $user->id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: 'account.changed',
            title: $title,
            body: $body . ' Not you? Reset your password and contact KAYA.',
        );

        if (blank($user->email)) {
            return;
        }

        $mail = new \App\Mail\AccountNoticeMail(
            $user->name ?: 'there',
            $title,
            $body,
            now('Asia/Manila')->format('M j, Y g:i A'),
        );
        $to = $user->email;

        dispatch(function () use ($to, $mail) {
            try {
                \Illuminate\Support\Facades\Mail::to($to)->send($mail);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Account notice email failed', ['error' => $e->getMessage()]);
            }
        })->afterResponse();
    }

    public function bugFixed(\App\Models\User $user, string $version): void
    {
        $this->push(
            userId: $user->id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: 'bug.fixed',
            title: 'The problem you reported is fixed',
            body: $version !== '' ? "It is fixed in version {$version}. Update KAYA if you have not yet." : 'Thank you for telling us.',
        );
    }

    /** An agent took the chat: the person can come back to it. */
    public function supportAgentJoined(\App\Models\User $user, string $agent): void
    {
        $this->push(
            userId: $user->id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: 'support.replied',
            title: "{$agent} from KAYA is ready for you",
            body: 'Open Help and support to continue.',
        );
    }

    public function supportReplied(\App\Models\User $user): void
    {
        $this->push(
            userId: $user->id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: 'support.replied',
            title: 'KAYA replied',
            body: 'There is an answer waiting in Help and support.',
        );
    }

    /*
        A badge was earned, and it paid.

        Worth telling somebody about for the same reason it is worth paying
        for: a badge that appears silently on a profile nobody has opened is
        indistinguishable from nothing happening.
    */
    public function badgeEarned(\App\Models\User $user, string $label, int $amount, string $side): void
    {
        $this->push(
            userId: $user->id,
            audience: $side === 'employer'
                ? UserNotification::AUDIENCE_EMPLOYER
                : UserNotification::AUDIENCE_WORKER,
            type: 'badge.earned',
            title: 'You earned the ' . $label . ' badge',
            // Which profile: a hybrid earns a badge on each and saw two identical lines.
            body: 'It is on your ' . $side . ' profile now, and ' . $amount . ' Barya has been added to your wallet.',
        );
    }

    /*
        A report was upheld and the account was warned rather than suspended.

        The point of a warning is that the person hears it. Closing a report
        as handled and telling nobody leaves an account that has no idea it
        was reported, which is how the same thing happens again.

        Lands in the account category rather than under worker or employer:
        it is about the account, whichever side of it was complained about.
    */
    /*
        A statement of reasons, with every strike.

        The rule, what was found, what it does and until when, where this
        strike leaves them, and how to appeal. The full record is on the
        Account status screen the notification opens.
    */
    public function strikeIssued(\App\Models\Strike $strike): void
    {
        $date = fn ($d) => $d?->timezone('Asia/Manila')->format('M j, Y g:i A');

        [$type, $title, $effect] = match ($strike->action) {
            'warning'     => ['moderation.warning', 'A warning from KAYA',
                'This is a warning. Your account is not limited.'],
            'suspension'  => ['moderation.strike', "Your account is suspended for {$strike->days} days",
                'Until ' . $date($strike->ends_at) . ' you can only open Account Status and Support.'],
            default       => ['moderation.strike', 'Your account is permanently banned',
                'You can no longer use this account. You can only open Account Status and Support.'],
        };

        // The violation's own line, what it does, and the way back.
        $this->push(
            userId: $strike->user_id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: $type,
            title: $title,
            body: $strike->ruleDescription() . ' ' . $effect . ' You can appeal within '
                . config('moderation.appeal_days') . ' days from Account Status.',
            referenceType: 'strike',
            referenceId: $strike->id,
        );
    }

    public function offenseRemoved(\App\Models\Strike $strike): void
    {
        $this->push(
            userId: $strike->user_id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: 'moderation.strike',
            title: 'A violation was removed',
            body: 'KAYA removed the violation for: ' . $strike->ruleLabel() . '. It no longer counts against your account.',
            referenceType: 'strike',
            referenceId: $strike->id,
        );
    }

    public function suspensionLifted(\App\Models\User $user): void
    {
        $this->push(
            userId: $user->id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: 'moderation.strike',
            title: 'Your account is active again',
            body: 'KAYA lifted the suspension on your account. You can use KAYA as usual.',
        );
    }

    public function appealDecided(\App\Models\Strike $strike): void
    {
        $won = $strike->appeal_status === 'overturned';

        $this->push(
            userId: $strike->user_id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: 'moderation.appeal',
            title: $won ? 'Your appeal was accepted' : 'Your appeal was refused',
            body: $won ? \App\Support\ModerationReasons::APPEAL_ACCEPTED : \App\Support\ModerationReasons::APPEAL_REFUSED,
            referenceType: 'strike',
            referenceId: $strike->id,
        );
    }

    public function falseReportWarning(\App\Models\User $user): void
    {
        $this->push(
            userId: $user->id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: 'moderation.false_report',
            title: 'About your reports',
            body: 'Some of your recent reports were false. Please report only what really happened. '
                . 'One more false report and you cannot report for ' . config('moderation.false_pause_days') . ' days.',
        );
    }

    public function reportsPaused(\App\Models\User $user, \Illuminate\Support\Carbon $until): void
    {
        $this->push(
            userId: $user->id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: 'moderation.false_report',
            title: 'Your reporting is paused',
            body: 'Too many of your reports were false. You can report again on '
                . $until->timezone('Asia/Manila')->format('M j, Y') . '.',
        );
    }


    /*
        What came of a report, to the person who filed it.

        The reporter heard nothing once they had filed, so a report that was
        acted on looked exactly like one that was ignored. Told the outcome
        in a sentence - never what was done to the other account in detail.
    */
    public function reportDecided(\App\Models\Report $report): void
    {
        // Filed by the safety check: nobody to tell.
        if (! $report->reporter_id) {
            return;
        }

        /*
            "Took action" only when something was done. A report confirmed
            with no strike used to tell the reporter action was taken while
            the reported person was told none was.
        */
        /*
            Only the reporter hears how it ended. The reported person was
            never told a report existed, so a report that came to nothing
            says nothing to them; a violation tells them itself.
        */
        $this->push(
            userId: $report->reporter_id,
            audience: UserNotification::AUDIENCE_BOTH,
            type: 'report.decided',
            title: 'Your report was reviewed',
            body: match (true) {
                $report->strike()->exists() => \App\Support\ModerationReasons::REPORTER_ACTION,
                (bool) $report->baseless    => \App\Support\ModerationReasons::REPORTER_FALSE,
                default                     => \App\Support\ModerationReasons::REPORTER_NO_VIOLATION,
            },
        );
    }
    /** An administrator took a community post down; the poster hears why. */
    public function communityPostRemoved(\App\Models\CommunityPost $post, string $reason): void
    {
        $this->push(
            userId: $post->user_id,
            audience: $this->communityAudience($post),
            type: 'community.removed',
            title: 'Your community post was removed',
            body: '"' . $post->title . '" was taken down by KAYA. Reason: ' . $reason,
            // Its author can still open it, with the reason on the page.
            referenceType: 'community_post',
            referenceId: $post->id,
        );
    }

    /*
        An announcement from KAYA to everyone, or to one side of it.

        Goes through push() one person at a time so the per-user switches
        still apply and each row broadcasts. An announcement is account
        business, not job business, so it lands in the account category and
        is not silenced by someone muting job alerts.

        @return int how many people it reached
    */
    public function announcement(string $audience, string $title, string $body): int
    {
        $recipients = \App\Models\User::query()
            ->where('user_type', '!=', 'admin')
            ->where('is_suspended', false)
            ->when($audience === UserNotification::AUDIENCE_WORKER, fn ($q) => $q->whereHas('workerProfile'))
            ->when($audience === UserNotification::AUDIENCE_EMPLOYER, fn ($q) => $q->whereHas('employerProfile'))
            ->pluck('id');

        $sent = 0;

        foreach ($recipients as $userId) {
            $sent += $this->push(
                userId: $userId,
                audience: $audience,
                type: 'announcement.sent',
                title: $title,
                body: $body,
            ) ? 1 : 0;
        }

        return $sent;
    }

    /** @return int how many workers were notified */
    public function jobMatched(JobPost $job): int
    {
        if (! $job->isOpenForApplications()) {
            return 0;
        }

        $job->loadMissing(['skills', 'psgcLocation.parent', 'category']);

        $candidates = \App\Models\WorkerProfile::query()
            ->with(['skills', 'psgcLocation.parent', 'category', 'user:id,is_verified', 'licenses:id,user_id', 'certifications:id,user_id'])
            ->where('user_id', '!=', $job->employer_id)
            /*
                Only people who could act on it.

                A worker who switched Work Status off, a suspended account and
                one limited by an offense cannot apply, so a "New job for you"
                was an alert to a door that would not open - and it spent one
                of the three a day the worker is allowed.
            */
            ->where('availability_status', '!=', \App\Models\WorkerProfile::NOT_TAKING_WORK)
            ->whereHas('user', fn ($q) => $q->where('is_suspended', false))
            ->whereNotIn('user_id', $this->heldBack())
            ->get()
            ->filter(fn ($profile) => $profile->isSetupCompleted());

        $ranked = $candidates
            ->map(fn ($profile) => $this->matchFor($job, $profile))
            ->filter()
            ->sortByDesc('rank')
            ->take(self::MAX_RECIPIENTS);

        $notified = 0;
        foreach ($ranked as $row) {
            $notified += $this->tellAboutJob($job, $row['profile']->user_id) ? 1 : 0;
        }

        return $notified;
    }

    /*
        The other direction: a worker whose skills changed.

        Fit was only ever judged when a job was posted, so a worker who added
        the skill an open job asks for heard nothing about it until some
        other job went up. Open jobs near them that they now meet, best fit
        first, within the same daily cap.
    */
    public function workerMatched(\App\Models\WorkerProfile $profile): int
    {
        if (! $profile->isSetupCompleted() || ! $profile->isTakingWork()) {
            return 0;
        }

        $profile->loadMissing(['skills', 'psgcLocation.parent', 'category', 'user:id,is_verified', 'licenses:id,user_id', 'certifications:id,user_id']);

        // The same people jobMatched leaves out.
        $suspended = (bool) \App\Models\User::whereKey($profile->user_id)->value('is_suspended');
        if ($suspended || in_array((int) $profile->user_id, $this->heldBack(), true)) {
            return 0;
        }

        $jobs = JobPost::query()
            ->with(['skills', 'psgcLocation.parent', 'category'])
            ->where('status', JobPost::STATUS_OPEN)
            ->where('employer_id', '!=', $profile->user_id)
            ->get()
            ->filter(fn (JobPost $job) => $job->isOpenForApplications());

        $ranked = $jobs
            ->map(fn (JobPost $job) => ($m = $this->matchFor($job, $profile)) ? $m + ['job' => $job] : null)
            ->filter()
            ->sortByDesc('rank');

        $notified = 0;
        foreach ($ranked as $row) {
            if ($this->tellAboutJob($row['job'], $profile->user_id)) {
                $notified++;
            }
        }

        return $notified;
    }

    /**
     * The match, when it is worth a notification: the top tier, within
     * reach. Null otherwise.
     *
     * @return array{profile: \App\Models\WorkerProfile, rank: float}|null
     */
    private function matchFor(JobPost $job, \App\Models\WorkerProfile $profile): ?array
    {
        // Unknown distance does not block, the same as applying. Measured
        // before scoring: it is arithmetic, and the score is the whole skill
        // matcher, run on every worker on the platform when a job goes up.
        $km = \App\Services\JobMatchService::distanceKm($job, $profile);
        if ($km !== null && $km > \App\Services\WorkingDistance::LIMIT_KM) {
            return null;
        }

        $match = \App\Services\JobMatchService::score($job, $profile);

        if ($match['tier'] !== \App\Services\JobMatchService::TIER_MEETS) {
            return null;
        }

        return [
            'profile' => $profile,
            'rank' => \App\Services\JobMatchService::rank(
                $match['tier'],
                $match['score'],
                \App\Services\JobMatchService::strength($profile),
            ),
        ];
    }

    /**
     * Who an offense currently holds back from applying. One query for a
     * whole list, where User::restrictedUntil is one per person.
     *
     * @return list<int>
     */
    private function heldBack(): array
    {
        return \App\Models\Strike::whereNull('removed_at')
            ->where('action', 'restriction')
            ->where('ends_at', '>', now())
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** Sends one job-match notification, unless it was sent before or today's cap is reached. */
    private function tellAboutJob(JobPost $job, int $userId): bool
    {
        $already = UserNotification::query()
            ->where('user_id', $userId)
            ->where('type', UserNotification::JOB_MATCH)
            ->where('reference_type', 'job')
            ->where('reference_id', $job->id)
            ->exists();

        if ($already) {
            return false;
        }

        $today = UserNotification::query()
            ->where('user_id', $userId)
            ->where('type', UserNotification::JOB_MATCH)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        if ($today >= self::DAILY_CAP) {
            return false;
        }

        $asksForSkills = $job->relationLoaded('skills') && $job->skills->isNotEmpty();

        return $this->push(
            userId: $userId,
            audience: UserNotification::AUDIENCE_WORKER,
            type: UserNotification::JOB_MATCH,
            title: 'New job for you',
            body: '"' . $job->title . '" in ' . ($job->location ?: 'your area')
                . ($asksForSkills ? ' asks for skills you have.' : ' is in your line of work.'),
            referenceType: 'job',
            referenceId: $job->id,
            actorId: $job->employer_id,
        ) !== null;
    }
}
