<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\JobCompleted;
use App\Events\Realtime\JobPublished;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\JobPost;
use App\Services\NotificationService;
use App\Services\RealtimeBroadcaster;
use App\Support\DistanceBand;
use Illuminate\Http\Request;

class JobController extends Controller
{
    private function ok($data, string $msg = 'Success', int $status = 200)
    {
        return response()->json(['success' => true, 'data' => $data, 'message' => $msg], $status);
    }

    private function fail(string $msg, int $status = 422)
    {
        return response()->json(['success' => false, 'data' => null, 'message' => $msg], $status);
    }

    public function index(Request $request)
    {
        // `location` is loaded for JobMatchService's proximity scoring — it
        // falls back to the town centroid when a row has no precise pin, and
        // deliberately won't lazy-load (that would be a query per job).
        $query = JobPost::with(['employer:id,name,avatar,is_verified', 'employer.employerProfile:id,user_id,employer_type,image_path', 'employer.workerProfile:id,user_id,profile_photo_path', 'category', 'skills', 'psgcLocation.parent'])
            // live(), not status alone: the sweep runs daily and the
            // date is exact, so a post can be a day past due and still
            // marked open. The feed answers to the date.
            ->live();

        /*
            Your own jobs are not work you can take.

            Only a hybrid account ever hits this -- someone who posts jobs and
            also works. Applying to your own job is refused at
            ApplicationController@apply, so leaving it in the feed meant showing
            an Apply button that could only ever fail. The employer already has
            their own posts on /jobs/my, so nothing is lost by keeping this list
            to jobs the viewer could actually do.

            Matches the exclusion the matches endpoint already applies in the
            other direction, where a hybrid is not offered as a match for their
            own job.
        */
        if ($viewer = $request->user()) {
            $query->where('employer_id', '!=', $viewer->id);
        }

        if ($search = $request->get('search')) {
            // Word by word, across the title, description, category and
            // skills, and forgiving of a misspelling. See TextSearch.
            app(\App\Services\TextSearch::class)->jobs($query, (string) $search);
        }

        if ($categoryId = $request->get('category_id')) {
            $query->whereIn('category_id', \App\Models\Category::sameTrade((int) $categoryId));
        }

        if ($location = $request->get('location')) {
            $query->where('location', 'like', "%{$location}%");
        }

        /*
            A place, matched properly.

            The filter above is a LIKE on a display string, which is what the
            app had to send because there was nothing else - so "Urdaneta"
            missed "Nancayasan, Urdaneta City" whenever the label was written
            differently, and there was no way to ask for a whole city at once.
            The id matches the place and everything inside it, the same rule
            the worker directory uses.
        */
        $locationId = $request->get('location_id');
        if (is_numeric($locationId)) {
            $locationId = (int) $locationId;
            $place = \App\Models\Location::find($locationId);

            $query->whereIn(
                'location_id',
                $place ? $place->subtreeIds() : [$locationId]
            );
        }

        if ($skillIds = $request->get('skill_ids')) {
            $query->whereHas('skills', fn ($q) => $q->whereIn('skills.id', (array)$skillIds));
        }

        /*
            Boosted posts first, then the usual order.

            is_urgent has been on this model since July and appeared in no
            orderBy anywhere - every feed was ordered by recency alone, while
            the post-job screen told employers that urgent jobs "appear at
            the top of search results". This is the query that finally makes
            that sentence true, and it reads from a paid boost rather than a
            flag anyone could set for nothing.

            A correlated subquery rather than a join: a job can have several
            boosts over its life and a join would return it once per row,
            quietly duplicating posts in the feed. This asks a yes or no
            question and the index on boosts answers it directly.

            Selected as well as ordered on, so the card can show a badge
            without a second request.
        */
        $query->addSelect(['is_boosted' => \App\Models\Boost::selectRaw('1')
            ->whereColumn('boosts.boostable_id', 'jobs_posts.id')
            ->where('boosts.boostable_type', \App\Models\Boost::TYPE_JOB)
            ->where('boosts.starts_at', '<=', now())
            ->where('boosts.ends_at', '>', now())
            ->limit(1),
        ]);

        $radius = $request->get('radius_km');
        $nearestFirst = $request->get('sort') === 'nearest';

        /*
            Boosted posts only, when the filter asks for them.

            The app filtered its own already-fetched pages for this, so "Urgent
            only" hid rows from the page in front of you rather than asking for
            the boosted ones - twenty results in with one of them urgent, and
            the list showed a single item and stopped. Paging cannot work when
            the filter runs after the page has been cut.

            Asked of the boosts table rather than the is_urgent column, so it
            agrees with the ordering and with the badge: is_urgent records what
            was bought and is never cleared, while placement is a live window
            that closes after three days.
        */
        if ($request->boolean('urgent_only')) {
            $query->whereExists(function ($q) {
                $q->selectRaw('1')
                    ->from('boosts')
                    ->whereColumn('boosts.boostable_id', 'jobs_posts.id')
                    ->where('boosts.boostable_type', \App\Models\Boost::TYPE_JOB)
                    ->where('boosts.starts_at', '<=', now())
                    ->where('boosts.ends_at', '>', now());
            });
        }

        /*
            Pay, a verified employer, and when the work starts.

            The app filtered pay and "verified" out of a page it had already
            fetched - the same mistake urgent_only above was fixed for - and
            its verified filter read the wrong field entirely: whether the job
            asks for a verified worker, not whether the employer is one. Here
            they narrow the whole search before it is paged.

            Pay is what the post offers at most. A post with no figure
            ("discuss") cannot be said to pay that much, so it drops out when
            a minimum is asked for, the rule the worker directory applies to
            rates. A post with no dates predates scheduling and is kept by
            the start filter rather than hidden for a field it never had.
        */
        if (is_numeric($payMin = $request->get('pay_min')) && (float) $payMin > 0) {
            // Column against value, not COALESCE(...) against value: an
            // expression has no column type in SQLite, so the bound number
            // compared as text and nothing ever matched.
            $pay = (float) $payMin;
            $query->where(fn ($q) => $q->where('budget_max', '>=', $pay)
                ->orWhere(fn ($q2) => $q2->whereNull('budget_max')->where('budget_min', '>=', $pay)));
        }

        if ($request->boolean('verified_only')) {
            $query->whereHas('employer', fn ($q) => $q->where('is_verified', true));
        }

        if (is_numeric($days = $request->get('starts_within_days'))) {
            $by = now()->addDays(max(0, (int) $days))->toDateString();
            $query->where(fn ($q) => $q->whereNull('start_date')->orWhereDate('start_date', '<=', $by));
        }

        // Nobody blocked, either way round: their jobs are not shown.
        $query->whereNotIn('employer_id', \App\Support\Blocks::hiddenFor($request->user()));

        // Highest pay first, inside the boosted-first rule every order keeps.
        $payFirst = $request->get('sort') === 'pay';
        $ordered = fn ($q) => $payFirst
            ? $q->orderByDesc('is_boosted')
                ->orderByRaw('COALESCE(budget_max, budget_min) IS NULL')
                ->orderByRaw('COALESCE(budget_max, budget_min) DESC')
                ->latest()
            : $q->orderByDesc('is_boosted')->latest();

        /*
            "Jobs near you" was not near you.

            The home screen headed this list with "Open jobs in {city}" while
            the endpoint returned every open job in the country — distance_km
            was computed per job and then never used to filter or order
            anything. Passing radius_km, or sort=nearest, now does what the
            heading claims.

            When either is asked for, the whole result set is scored before
            paging, because a radius applied after paginate(20) would filter
            one arbitrary page rather than the search. Without them the
            original cheap paginate is kept.
        */
        $profile = $request->user()?->workerProfile;
        // category too: JobMatchService compares trade names when the ids
        // differ, and only reads a loaded relation.
        $profile?->load(['skills', 'psgcLocation.parent', 'category']);

        /*
            Near you, unless you asked otherwise.

            The radius was only applied when a caller passed one and the
            app never did, so this returned every open job in the country.
            A worker in Pangasinan was shown posts in Negros Occidental -
            under a heading naming their own city, and with an Apply
            button that WorkingDistance refuses at ten kilometres. The
            feed was advertising work nobody could be hired for.

            The default is that same ten kilometres, so what is listed is
            what can actually be taken. An explicit radius_km still wins,
            including a larger one, so this narrows the default rather
            than capping the endpoint.

            Only when the viewer has somewhere to measure from: a pin of
            their own, or a town with a centroid. Filtering on a distance
            nothing can compute would empty the feed instead of narrowing
            it.
        */
        /*
            Not when a place was asked for. A worker in Urdaneta choosing
            "Where: Dagupan" was still held to ten kilometres around
            Urdaneta, so every job in the town they asked for was too far and
            the list came back empty.
        */
        if ($radius === null && ! $request->filled('location_id')
            && $profile !== null && $this->hasPlace($profile)) {
            $radius = \App\Services\WorkingDistance::LIMIT_KM;
        }

        $needsDistancePass = $radius !== null || $nearestFirst;

        $decorate = function (JobPost $job) use ($profile) {
            /*
                The employer's picture, on every card in the feed.

                Set before the profile check below, deliberately: a signed-in
                worker with no profile yet still sees this list, and the face
                on a job card has nothing to do with how well it matches them.
                Putting it after the early return meant the whole feed was
                faceless for exactly the people seeing it for the first time.
            */
            $job->employer_avatar = $this->employerAvatarUrl($job->employer);

            if (!$profile) return $job;

            $match = \App\Services\JobMatchService::score($job, $profile);
            $job->match_score = $match['score'];
            // For "You have 1 of 2 required skills", and the feed's order.
            $job->match_tier = $match['tier'];
            $job->required_count = $match['required_count'];
            $job->matched_count = $match['matched_count'];
            $job->matched_skills = $match['matched_skills'];
            $job->matched_pairs = $match['matched_pairs'];
            $job->match_reasons = $match['reasons'];
            // Exact here, because the radius filter and the nearest sort
            // below need it. Coarsened by $redact before anything is sent.
            $job->distance_km = $match['distance_km'];
            return $job;
        };

        /*
            What leaves the server, per job.

            The feed is open posts, and nobody browsing one is a party to it
            - own posts are excluded above and a hired worker's job is no
            longer open - so the exact place is hidden on every row, and the
            distance goes out as a band. See JobPost::forViewer.
        */
        $redact = function (JobPost $job) {
            $job->makeHidden(JobPost::PRECISE_LOCATION);

            /*
                When the work is due, on the card.

                deadline() has been the one answer to this since
                scheduling landed and it was only ever sent on the
                employer's own job list - so a worker reading a card in
                the feed saw the day it starts and nothing about the day
                it is due.

                The agreed day is set to null rather than looked up,
                which is not a shortcut: an accepted ScheduleProposal
                means somebody was hired, and a job with a hire is no
                longer open, so nothing in this feed can have one. Saying
                so explicitly keeps deadline() from firing a query per
                row to learn the same thing.
            */
            $job->setAgreedDate(null);
            $job->deadline = $job->deadline()?->toDateString();
            if ($job->distance_km !== null) {
                /*
                    The words as well as the number.

                    A band of 5 is not a measurement of 5 km, but that
                    is all the app could read, so it drew "5.0 km away"
                    for everything between one and five - false to the
                    tenth in both directions. The worker feed has sent a
                    label beside the band from the start; this is the
                    same thing for jobs.
                */
                $job->distance_label = DistanceBand::label((float) $job->distance_km);
                $job->distance_km = DistanceBand::bucket((float) $job->distance_km);
            }
            return $job;
        };

        if (!$needsDistancePass) {
            $jobs = $ordered($query)->paginate(20);
            $jobs->getCollection()->transform($decorate)->transform($redact);
            return $this->ok($jobs);
        }

        /*
            No location yet is not an error.

            Somebody who signed up thirty seconds ago has no worker profile,
            and the home feed asks for nearest-first on every load. That used
            to refuse the whole request, so the first thing a new account saw
            was an error telling them to set up something they were on their
            way to set up - with no jobs behind it.

            A sort is a preference. Without somewhere to measure from there is
            nothing to sort by, so the feed comes back in its normal order and
            the app carries on.

            A radius is different and still refuses: "within 10 km" of nowhere
            has no honest answer, and quietly returning the whole country
            would be a worse lie than saying so.
        */
        if (!$profile) {
            if ($radius !== null) {
                return $this->fail(
                    'Set up your worker profile location before filtering jobs by distance.',
                    422
                );
            }

            $jobs = $ordered($query)->paginate(20);
            $jobs->getCollection()->transform($decorate)->transform($redact);
            return $this->ok($jobs);
        }

        // Bounded: the boosted and newest first, at most this many scored.
        $live = $ordered($query)->limit((int) config('kaya.feed.max_candidates', 500))->get();

        if ($radius !== null) {
            /*
                A job with no position is kept, not dropped.

                Dropping it hid the job from every worker who has a place,
                while applying to it was allowed all along - WorkingDistance
                lets an unknown distance through. So a job could exist and
                take applications and still never be seen. Now the feed
                follows the same rule as applying, and the nearest-first sort
                below puts these after everything that could be measured.

                Measured before it is scored. The distance is arithmetic and
                the score is the whole skill matcher, which this used to run
                on every open job in the country and then throw away all but
                the ones within reach.
            */
            $live = $live->filter(function (JobPost $j) use ($profile, $radius) {
                $km = \App\Services\JobMatchService::distanceKm($j, $profile);

                return $km === null || $km <= (float) $radius;
            });
        }

        $scored = $live->map($decorate);

        /*
            Paid boosts first, then the jobs this worker fits.

            Boosts were sold as "to the top", so they stay there. Below
            them, the same tier order the employer's lists use - a job
            asking for a skill this worker holds before one they only share
            a trade with - then fit, then nearest when that was asked for.
            The query's newest-first order survives underneath, because the
            sort is stable.

            This sorted on boost and distance alone, so a job the worker
            was the perfect fit for sat wherever its distance put it.
        */
        $scored = $scored->sortBy(fn (JobPost $j) => [
            $j->is_boosted ? 0 : 1,
            // Asked for by pay, the pay decides before the fit does.
            $payFirst ? -((float) ($j->budget_max ?? $j->budget_min ?? -1)) : 0,
            -((int) ($j->match_tier ?? 0)),
            -((int) ($j->match_score ?? 0)),
            $nearestFirst ? ($j->distance_km ?? PHP_FLOAT_MAX) : 0,
        ]);

        $scored = $scored->values();
        $perPage = 20;
        $page = max(1, (int) $request->input('page', 1));

        return $this->ok([
            'data'         => $scored->forPage($page, $perPage)->values()->map($redact),
            'current_page' => $page,
            'per_page'     => $perPage,
            'total'        => $scored->count(),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        if (!$user->isEmployer()) return $this->fail('Forbidden', 403);

        $data = $request->validate([
            'title'              => ['required', 'string', 'max:255'],
            'description'        => ['required', 'string'],
            'category_id'        => ['required', 'exists:categories,id'],
            // What the job is matched to workers by.
            'required_skill_ids' => ['required', 'array', 'min:1'],
            'required_skill_ids.*' => ['exists:skills,id'],
            'budget_min'         => ['nullable', 'numeric', 'min:0'],
            // gte:budget_min rejects an inverted range, which would otherwise be
            // stored happily and then break every salary filter.
            'budget_max'         => ['nullable', 'numeric', 'min:0', 'gte:budget_min'],
            'budget_period'      => ['required', 'in:daily,hourly,project'],
            // Years of experience asked for; matching holds workers to it.
            'min_experience_years' => ['nullable', 'integer', 'in:0,1,2,3,5'],
            'location'           => ['required', 'string', 'max:255'],
            'city'               => ['nullable', 'string', 'max:255'],
            // Required, not nullable: a job without it has no coordinates, so
            // it never appears in "jobs near you", shows no distance, and
            // scores zero for location. It used to save silently that way.
            'location_id'        => ['required', 'exists:locations,id'],
            'latitude'           => ['nullable', 'numeric', 'between:-90,90'],
            'longitude'          => ['nullable', 'numeric', 'between:-180,180'],
            'is_urgent'          => ['nullable', 'boolean'],
            // One of their own ended posts, posted again. Its photos are used
            // unless new ones come with it.
            'repost_of'          => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('jobs_posts', 'id')->where('employer_id', $user->id)],
            // At least one job photo, up to 4 — matches the picker's own cap.
            'photos'             => ['required_without:repost_of', 'array', 'min:1', 'max:4'],
            'photos.*'           => ['image', 'mimes:jpg,jpeg,png', 'max:5120'],
            /*
                The day the work starts and the day it ends. Both of them.

                Required on new posts, though the columns are nullable for the
                jobs that predate them: a job with no dates cannot be checked
                against a worker's other commitments, so an optional date would
                mean that check silently does nothing on exactly the jobs that
                skipped it.

                An end date, not a length. The form briefly offered "one day /
                a week / a month" and computed the end from it, which is the
                app deciding how long somebody's job runs - a month is not a
                choice anybody hiring a plumber recognises. They know the two
                dates; the form asks for the two dates.

                Not to be confused with how long the POST stays up, which is
                paid for separately and is a different question entirely.

                start_time is gone. The hour is settled between the two people
                once somebody is hired, and it has its own place now.
            */
            /*
                No start date: the post goes up when it is posted, and the day
                the work happens is agreed in the chat's schedule. An app still
                sending one is not refused; it is ignored.
            */
            'start_date'         => ['nullable', 'date'],
            'end_date'           => ['required', 'date', 'after_or_equal:today'],
            // Optional: when the work should start, so a worker busy that day can
            // skip it. Not the post's life (end_date) and not the agreed work day.
            'work_starts_on'     => ['nullable', 'date', 'after_or_equal:today', 'before_or_equal:+180 days'],
            // One by default. Ten at most: past that it is a crew with a
            // payroll, which KAYA does not run.
            'workers_needed'     => ['nullable', 'integer', 'min:1', 'max:20'],
        ], [
            'budget_max.gte' => 'The maximum budget must be greater than or equal to the minimum budget.',
            'photos.required_without' => 'Please add at least one photo of the job.',
            'required_skill_ids.required' => 'Please add at least one required skill.',
            'required_skill_ids.min'      => 'Please add at least one required skill.',
            'location_id.required' => 'Please pick the job location from the suggestions.',
            'end_date.after_or_equal' => 'The Open Until date cannot be in the past.',
            'end_date.required' => 'Please choose the day the post closes.',
        ]);

        /*
            The same post arriving twice.

            Reported as jobs appearing in duplicate. The cause is not a double
            tap - the button disables itself - it is the upload taking longer
            than the client waits. Photos are megabytes and mobile data here is
            slow, so the app hits its receive timeout, reports a failure, and
            the employer taps Post again. The first request was never
            cancelled: it finished on the server and wrote a job nobody was
            told about.

            No amount of client-side care fixes that, because from the app's
            side a slow success and a real failure look identical. The server
            is the only side that knows, so the check belongs here.

            Matched on the employer, the title and the start date within five
            minutes. Two genuinely different jobs sharing all three that close
            together does not happen; the same job posted twice by a retry
            always does. The existing job is returned rather than an error, so
            the app shows success and the employer sees exactly one post -
            which is what they intended both times.
        */
        unset($data['start_date']);

        $duplicate = $user->postedJobs()
            ->where('title', $data['title'])
            ->whereDate('end_date', $data['end_date'])
            ->where('created_at', '>=', now()->subMinutes(5))
            ->latest('id')
            ->first();

        if ($duplicate) {
            return $this->ok($duplicate->load(['category', 'skills']), 'Job created', 201);
        }

        $source = empty($data['repost_of']) ? null : JobPost::find($data['repost_of']);
        unset($data['repost_of']);
        if ($source && $why = $source->postAgainRefusal()) {
            return $this->fail($why, 422);
        }

        $skillIds = $data['required_skill_ids'] ?? [];
        unset($data['required_skill_ids']);

        $photoPaths = array_map(
            fn ($photo) => $photo->store('job_photos', config('filesystems.media')),
            $request->file('photos') ?? []
        );
        if ($photoPaths === [] && $source) {
            $photoPaths = $this->copyPhotos($source);
        }
        if ($photoPaths === []) {
            return $this->fail('Please add at least one photo of the job.', 422);
        }
        $data['photos'] = $photoPaths;

        /*
            The post's span is what is paid for, and the charge and the post
            are one transaction: no post without the barya, no barya without
            the post. The close date is the end date - the post comes down
            when the employer said it would, not thirty days after posting.
        */
        $durations = app(\App\Services\JobDurationService::class);
        // From today: the post is up from the moment it is posted.
        $start = \Carbon\CarbonImmutable::today();
        $end = \Carbon\CarbonImmutable::parse($data['end_date']);
        /*
            Read before it is posted, the same as chat and the board.

            A job description was the last place somebody could leave a phone
            number in the open, and the most public: a post is read by
            everybody browsing, not by one person in a thread. Masked rather
            than refused, so a post is never lost over it.
        */
        $filter = app(\App\Services\MessageFilter::class);

        $data['title'] = $filter->inspect($data['title'])['text'];
        $data['description'] = $filter->inspect($data['description'])['text'];

        $cost = $durations->costFor($start, $end);

        try {
            $job = $durations->charge($user, $cost, function (?\App\Models\CreditTransaction $line) use ($user, $data, $end, $skillIds) {
                $created = $user->postedJobs()->create(array_merge($data, [
                    'status'     => 'open',
                    'expires_at' => $end->endOfDay(),
                ]));

                if ($skillIds) {
                    $created->skills()->sync($skillIds);
                }

                // The ledger line was written before the post had an id.
                $line?->update(['reference_id' => $created->id]);

                return $created;
            });
        } catch (\App\Exceptions\InsufficientCreditsException $e) {
            return $this->fail($e->getMessage(), 422);
        }

        /*
            Urgent is a boost, or it is nothing.

            The form charged for placement, set is_urgent, and the server
            stored the flag and bought nothing - while the feed has always
            ordered on boosts. So an employer paid attention to a promise
            that changed no ordering anywhere, which is worse than not
            offering it: the badge said urgent and the post sat where it
            would have sat anyway.

            Buying it here rather than trusting the flag means the thing the
            badge claims is the thing that was purchased. A wallet too thin
            for it loses the boost, not the job - the post is already made
            and paid for, and taking it back over an extra would be a worse
            answer than posting it unboosted and saying so.
        */
        if (($data['is_urgent'] ?? false) && ! app(\App\Services\BoostService::class)
            ->isBoosted(\App\Models\Boost::TYPE_JOB, $job->id)) {
            try {
                app(\App\Services\BoostService::class)
                    ->purchase($user, \App\Models\Boost::TYPE_JOB, $job->id);
            } catch (\App\Exceptions\AlreadyBoostedException) {
                /*
                    Already boosted, so the flag stands and nothing is charged.

                    Reachable when the duplicate guard above returned an
                    existing post: the boost was bought by the first attempt
                    and the retry must not buy a second.
                */
            } catch (\App\Exceptions\InsufficientCreditsException) {
                // Posted, not boosted. The badge follows the boost, so the
                // card simply will not claim it.
                $job->forceFill(['is_urgent' => false])->save();
            }
        }

        app(RealtimeBroadcaster::class)->push(new JobPublished($job));

        /*
            Tell the workers this job actually suits.

            JobPublished is a broadcast to a general channel that refreshes any
            open feed — useful, but it reaches only people already looking at
            the app, and it says nothing about whether the job is relevant to
            them. This is the per-worker half: a real notification, to the
            people it fits, which is what makes a posted job find someone.

            Run inline rather than queued. The events here are all
            ShouldBroadcastNow for the same reason — QUEUE_CONNECTION is
            `database` and no queue worker runs in this deployment, so anything
            pushed onto a queue would simply never be delivered. The cost is
            bounded by the candidate pre-filter and the recipient cap inside
            jobMatched().
        */
        app(NotificationService::class)->jobMatched($job);

        if (\App\Services\SafetyCheck::enabled()) {
            $checkId = $job->id;
            dispatch(fn () => app(\App\Services\SafetyReview::class)->jobPost($checkId))->afterResponse();
        }

        return $this->ok($job->load(['category', 'skills']), 'Job created', 201);
    }

    /**
     * GET /jobs/{job}/matches
     *
     * Workers suited to this job, ranked. Shown to the employer right after
     * posting so they can invite people instead of waiting for applications.
     *
     * Scored by JobMatchService — the same weighting a worker sees when
     * browsing jobs, so the percentage never disagrees between the two views.
     * A worker in the same category is always included even with no exact skill
     * overlap, because they can still do the work.
     */
    public function matches(Request $request, JobPost $job)
    {
        $user = $request->user();
        if ($job->employer_id !== $user->id) return $this->fail('Forbidden', 403);

        // category as well: JobMatchService compares the two category
        // names when the ids differ, and will not fire a query per row
        // to do it.
        $job->load(['skills', 'psgcLocation.parent', 'category']);

        /*
            Licences, certificates and work history come down with the
            list.

            Eager-loaded rather than counted per row: this scores every
            candidate on the platform, so a lazy relation here is one
            query per worker per relation.
        */
        $candidates = \App\Models\WorkerProfile::query()
            ->with([
                'user:id,name,avatar,is_verified,city',
                'skills',
                'category:id,name,maps_to_id',
                'psgcLocation.parent',
                'licenses:id,user_id,license_name',
                'certifications:id,user_id,certification_name',
                'experiences',
            ])
            // Never suggest the employer their own worker profile.
            ->where('user_id', '!=', $user->id)
            // Nor anyone blocked, either way round.
            ->whereNotIn('user_id', \App\Support\Blocks::hiddenFor($user))
            /*
                Only workers an invite can reach.

                Each card ends in Invite, and the server refuses an invite to
                a suspended account, to a worker who switched Work Status off,
                and to anyone past WorkingDistance. All three were listed, so
                the button failed for them every time - a worker 83 km away
                ranked third on a live test.
            */
            ->where('availability_status', '!=', \App\Models\WorkerProfile::NOT_TAKING_WORK)
            ->whereHas('user', fn ($q) => $q->where('is_suspended', false))
            ->get()
            // Listed workers; matching says what each one has not filled in.
            ->filter(fn ($p) => $p->isListable())
            // Measured before scoring: arithmetic, where a score is the
            // whole matcher.
            ->filter(function ($p) use ($job) {
                $km = \App\Services\JobMatchService::distanceKm($job, $p);

                return $km === null || $km <= \App\Services\WorkingDistance::LIMIT_KM;
            });

        /*
            Who this employer has finished a job with before.

            One query for every candidate rather than one each. "Hired
            before" is the strongest signal on the card and the applicant
            list already shows it; a shortlist that left it out would be
            worse than the screen it replaces.
        */
        $hiredBefore = \App\Models\Application::query()
            ->join('jobs_posts', 'jobs_posts.id', '=', 'applications.job_id')
            ->where('jobs_posts.employer_id', $user->id)
            ->where('applications.status', 'completed')
            ->groupBy('applications.worker_id')
            ->selectRaw('applications.worker_id, COUNT(*) as total')
            ->pluck('total', 'applications.worker_id');

        $experience = app(\App\Services\ExperienceTotal::class);

        // Real jobs done, success rate and reviews, in one go; and who is
        // already booked on the job's Estimated Start.
        $records = app(\App\Services\WorkRecord::class)->forWorkers($candidates->pluck('user_id')->all());
        $busy = \App\Models\ScheduleProposal::busyOn($job->work_starts_on, $candidates->pluck('user_id'));

        $scored = $candidates->map(function ($profile) use ($job, $hiredBefore, $experience, $records, $busy) {
            $record = $records[$profile->user_id];
            // Read by the score and "New on KAYA"; nothing set it before.
            $profile->setAttribute('jobs_completed', $record['jobs_completed']);
            $match = \App\Services\JobMatchService::score($job, $profile);

            return [
                'user_id'        => $profile->user_id,
                'name'           => $profile->user?->name,
                'avatar'         => $profile->user?->resolvedAvatarUrl(),
                'is_verified'    => (bool) $profile->user?->is_verified,
                'verification_state' => $profile->user?->verification_state ?? 'unverified',
                'location'       => $profile->location,
                'category'       => $profile->category?->name,
                'rating_avg'     => $profile->rating_avg,
                'rating_count'   => $profile->rating_count,
                'skills'         => $profile->skills->pluck('skill_name')->values(),
                'matched_skills' => $match['matched_skills'],
                'matched_pairs'  => $match['matched_pairs'],
                'match_reasons'  => $match['reasons'],
                'match_score'    => $match['score'],
                'match_tier'     => $match['tier'],
                'required_count' => $match['required_count'],
                'matched_count'  => $match['matched_count'],
                'same_trade'     => $match['same_trade'],
                'is_new'         => \App\Services\JobMatchService::isNew($profile),
                'rank_score'     => \App\Services\JobMatchService::rank(
                    $match['tier'],
                    (int) $match['score'],
                    \App\Services\JobMatchService::strength($profile, $experience->years($profile->experiences)),
                ),

                /*
                    What the employer is really deciding on.

                    Licence names, not scans. A scan carries a date of
                    birth, a signature and a home address, and is released
                    only to the owner and an employer with a live
                    application - see WorkerProfileController. A shortlist
                    is not a live application and does not loosen that.
                */
                'licenses'       => $profile->licenses->pluck('license_name')->filter()->values(),
                'certifications' => $profile->certifications->pluck('certification_name')->filter()->values(),

                // Overlapping jobs counted once - two concurrent years is
                // two years, not four. See ExperienceTotal.
                'experience_label' => $experience->label($profile->experiences),

                'jobs_completed' => $record['jobs_completed'],
                'success_rate'   => $record['success_rate'],
                'reviews_total'  => $record['reviews_total'],
                // Their barangay and town, as the Applicants list shows it.
                'location'       => $profile->location,
                'busy_that_day'  => isset($busy[$profile->user_id]),
                'times_hired_before' => (int) ($hiredBefore[$profile->user_id] ?? 0),
                /*
                    Banded, the same as browsing workers.

                    These are workers this employer has not hired, and
                    the exact figure is their home to within a hundred
                    metres once it is read from a second position. The
                    browse endpoint has always banded it; this list of
                    the same people did not.
                */
                'distance_km'    => \App\Support\DistanceBand::bucket(
                    $match['distance_km'],
                ),
                'distance_label' => \App\Support\DistanceBand::label(
                    $match['distance_km'],
                ),
            ];
        })
        // A same-category worker always clears this, even with no exact skill
        // overlap — they can still do the job.
        ->filter(fn ($m) => $m['match_score'] >= \App\Services\JobMatchService::MIN_VISIBLE_SCORE)
        // Best match first; someone already booked on the start day goes after
        // everyone who is free, still in their own order.
        ->sortBy([['busy_that_day', 'asc'], ['rank_score', 'desc']])
        ->values();

        /*
            The list is for a hirer who has availed of points.

            The panel's requirement, as worded: "a hirer who avails of i-Kaya
            Points automatically receives a list of job seekers whose
            profiles match". Availing means topping up, the same rule as
            every other Top-up benefit (User::hasToppedUp). Everyone is told
            how many match, so nobody tops up blind; only a hirer who has
            topped up is told who.
        */
        $unlocked = $user->canUse('matches');

        return response()->json([
            'success'     => true,
            'data'        => $unlocked
                ? $scored->take((int) $request->input('limit', 20))->values()
                : [],
            'locked'      => ! $unlocked,
            'match_count' => $scored->count(),
            'message'     => $unlocked
                ? 'Matched job seekers'
                : 'Top up any amount to see the job seekers who match this job.',
        ]);
    }

    /*
        Whether this profile can be measured from at all.

        Its own pin first, the town centroid second - the same order
        JobMatchService resolves coordinates in, so the radius default
        and the distance it filters on agree about who has a place.
    */
    private function hasPlace(\App\Models\WorkerProfile $profile): bool
    {
        if ($profile->latitude !== null && $profile->longitude !== null) {
            return true;
        }

        $town = $profile->psgcLocation;

        return $town !== null && $town->centroid()[0] !== null;
    }

    /*
        The trade a title names, and its skills, for Post a Job to offer.

        Matching reads the title as well now, but the form is where the
        employer can see it and say yes: typing "tubero" offers Plumbing and
        its plumbing skills, and the post then says what it is in the
        catalogue's own terms. One suggestion, the first trade the title
        names. Nothing is chosen for them.
    */
    public function titleTrade(Request $request, \App\Services\TitleTrades $titles)
    {
        $data = $request->validate(['title' => ['nullable', 'string', 'max:150']]);

        $trade = $titles->of($data['title'] ?? '');
        $categoryId = $trade['category_ids'][0] ?? null;
        $category = $categoryId ? \App\Models\Category::find($categoryId, ['id', 'name']) : null;

        return $this->ok([
            'category' => $category ? ['id' => $category->id, 'name' => $category->name] : null,
            'skills'   => collect($trade['skills'])
                ->filter(fn ($s) => $category && $s['category_id'] === (int) $category->id)
                ->map(fn ($s) => ['id' => $s['id'], 'name' => $s['name']])
                ->values(),
        ]);
    }

    public function myJobs(Request $request)
    {
        $user = $request->user();
        if (!$user->isEmployer()) return $this->fail('Forbidden', 403);

        /*
            Count the applications, do not trust the counter.

            `jobs_posts.application_count` is a stored tally kept in step by
            hand — incremented on apply, decremented on withdraw, and
            decremented again when a hire cancels a clashing application. Every
            one of those is a chance to drift, and it did: a job whose applicant
            was cancelled by a clash showed "0 applicants" on the card while the
            applicants screen still listed that person, because the list is a
            real query and the card was reading the tally.

            withCount runs the same query the list does, so the two cannot
            disagree. The column stays for now — other screens still read it —
            but this response no longer depends on it being right.
        */
        /*
            Two counts, because the card and the shortcut ask different
            questions.

            `application_count` is everyone who ever applied, in any state, and
            that is the right number on a job card - "this post drew 12 people"
            is true whatever became of them.

            My Activity's Applicants shortcut means something narrower: people
            waiting on a decision from this employer. A job whose three
            applicants were all declined still has an application_count of 3,
            so using it there would badge the shortcut with a 3 and then open
            onto an empty list. Counted separately rather than derived on the
            client, which cannot see the statuses at all - myJobs returns the
            job, never its applications.
        */
        $jobs = $user->postedJobs()
            ->with(['category', 'skills'])
            ->withCount([
                'applications',
                'applications as pending_application_count' => fn ($q) => $q->where('status', 'pending'),
                // Spots taken, beside how many there are.
                'hires as workers_filled',
            ])
            ->latest()
            ->get()
            ->map(function ($job) {
                // Overwrite the stored tally with the true figure, under the
                // name the app already reads, so no client change is needed.
                $job->application_count = $job->applications_count;

                /*
                    Whether this post is still taking applicants.

                    Sent rather than left to the app, which was deciding it
                    from the status alone and so filed a post whose date had
                    passed under Active - for up to a day, until the sweep
                    ran. The feed has always answered to the date; this is
                    the same answer, from the same place.
                */
                $job->is_live = $job->isOpenForApplications();

                return $job;
            });

        // Whether the card offers Post Again: the same rule the post is held to.
        foreach ($jobs as $job) {
            $job->can_post_again = $job->postAgainRefusal() === null;
        }

        /*
            The hire attached to each job, so the card itself can act.

            Reviewing used to live three taps in — My Jobs, Manage, Applicants,
            and only then a Review button — which is why nobody found it. The
            card is where an employer looks when they think "that job is done",
            so the card is where the button belongs. It needs to know who was
            hired and where completion and review stand.

            One query for the whole list, not one per job.
        */
        $hires = Application::whereIn('job_id', $jobs->pluck('id'))
            ->whereIn('status', ['accepted', 'completed'])
            ->with(['worker:id,name,avatar', 'worker.workerProfile:id,user_id,profile_photo_path', 'worker.employerProfile:id,user_id,image_path'])
            ->get();

        /*
            Keyed by worker, not by job.

            There is one thread per pair - that is the whole point of the
            pair_low/pair_high key - and its job_id is only ever the most
            recent job the two of them touched. Looking it up by the jobs on
            this page therefore missed the thread whenever an employer had
            hired the same worker before: the conversation existed, its job_id
            pointed at the older job, this returned null, and the Message
            button on the card was drawn dead.

            Which made it look like messaging worked for new hires and broke
            for repeat ones - the opposite of what a rehire should feel like.
        */
        $threads = \App\Models\Conversation::where('employer_id', $user->id)
            ->pluck('id', 'worker_id');

        $reviewsGiven = \App\Models\Review::whereIn('job_id', $jobs->pluck('id'))
            ->where('reviewer_id', $user->id)
            ->pluck('reviewee_id', 'job_id');

        /*
            The reduced invite price, sent once for the page.

            Not asked of RehireService per hire: that counts finished jobs
            between the pair, which is a query each, and a hire that reached
            'completed' has finished one by definition. Sent rather than
            assumed so the app never hardcodes a number config owns.
        */
        $rehireCost = (int) config('kaya.credits.rehire_invite');

        // The agreed day for the whole page, one query - see the matching
        // block in ApplicationController::myApplications.
        $agreedDays = \App\Models\ScheduleProposal::whereIn('job_id', $jobs->pluck('id'))
            ->where('status', 'accepted')
            ->orderBy('id')
            ->pluck('scheduled_date', 'job_id');

        $jobs->each(function ($job) use ($agreedDays) {
            $day = $agreedDays[$job->id] ?? null;

            $job->setAgreedDate($day ? \Illuminate\Support\Carbon::parse($day) : null);

            $job->deadline = $job->deadline()?->toDateString();
            $job->agreed_day = $day ? \Illuminate\Support\Carbon::parse($day)->toDateString() : null;
        });

        $jobs->each(function ($job) use ($hires, $reviewsGiven, $threads, $rehireCost) {
            // Only the single-hire case gets a card button. With two people on
            // one job the card cannot say who you mean, so those keep going
            // through the applicants list.
            $forJob = $hires->where('job_id', $job->id);

            $job->hire = $forJob->count() === 1
                ? (function ($hire) use ($reviewsGiven, $job, $threads, $rehireCost) {
                    return [
                        'application_id'        => $hire->id,
                        'worker_id'             => $hire->worker_id,
                        'worker_name'           => $hire->worker?->name,
                        // So the chat header has a face when it is opened
                        // from a job card rather than from the inbox.
                        'worker_avatar'         => $hire->worker?->resolvedAvatarUrl(),
                        'conversation_id'       => $threads[$hire->worker_id] ?? null,
                        'status'                => $hire->status,
                        'employer_completed_at' => $hire->employer_completed_at,
                        'worker_completed_at'   => $hire->worker_completed_at,
                        'hire_actions'          => app(\App\Services\HireCancellation::class)
                            ->actions($hire->setRelation('job', $job), 'employer'),
                        'i_reviewed_them'       => isset($reviewsGiven[$job->id]),
                        // The Review button goes when the window does.
                        'review_closes_at'      => $hire->reviewClosesAt()?->toIso8601String(),
                        // History is where an employer decides to work with
                        // somebody again, so the price of doing it belongs on
                        // the card. Only meaningful once the hire finished.
                        'rehire_cost'           => $hire->status === 'completed'
                            ? $rehireCost
                            : null,
                    ];
                })($forJob->first())
                : null;

            $job->hire_count = $forJob->count();

            /*
                Running, not only open to applicants.

                is_live was isOpenForApplications() alone, so the moment an
                employer accepted the one person a job needed - the job
                turns in_progress - it stopped being live and left Active on
                the home screen, exactly when the work started. A job is
                still running while it is in progress, or while somebody
                hired on it has not been confirmed finished.
            */
            $job->is_live = $job->is_live
                || $job->status === 'in_progress'
                || (! in_array($job->status, ['completed', 'closed'], true)
                    && $forJob->contains('status', 'accepted'));
        });

        return $this->ok($jobs);
    }

    /*
        One employer picture, resolved the same way everywhere.

        Three places used to answer this differently - the job feed sent
        users.avatar, the job detail sent users.avatar under another key, and
        the public employer profile read image_path - so the same employer
        could have a face on one screen and a grey initial on the next.

        Logo first because a company that uploaded one means it; the account
        picture second so an individual householder who never touched the
        setting still has a face.
    */
    private function employerAvatarUrl(?\App\Models\User $employer): ?string
    {
        // One rule, on the model: the latest upload, whichever side it was
        // made from. This used to prefer the logo and chat preferred the
        // worker photo, so the same person had two faces.
        return $employer?->resolvedAvatarUrl();
    }

    public function show(Request $request, JobPost $job)
    {
        // Blocked either way round: the job is not there for them.
        if (\App\Support\Blocks::between($request->user(), $job->employer_id)) {
            return $this->fail('Job not found.', 404);
        }

        /*
            index() scopes to open jobs; this did not.

            Route-model binding on {job} meant walking /jobs/1..N returned every
            job ever created — closed, completed, flagged, anyone's — along with
            its address line and coordinates. The owner still needs to open
            their own closed jobs from Manage Jobs, and anyone party to the work
            needs the details after it is filled, so the rule is: open to all,
            otherwise only the employer, the applicants, and the hired worker.
        */
        if ($job->status !== 'open') {
            $user = $request->user();

            $isParty = $user && (
                $job->employer_id === $user->id
                || $job->applications()->where('worker_id', $user->id)->exists()
            );

            if (! $isParty) {
                return $this->fail('Job not found.', 404);
            }
        }

        $job->load([
            'employer:id,name,avatar,is_verified',
            'employer.employerProfile:id,user_id,employer_type,company_name,image_path',
            'employer.workerProfile:id,user_id,profile_photo_path',
            'category',
            'skills',
            'psgcLocation.parent',
        ]);
        $job->loadCount('hires as workers_filled');

        $job->employer_information = [
            'employer_id'         => $job->employer_id,
            'name'                => $job->employer->name,
            'verification_status' => $job->employer->is_verified,
            'verification_state'  => $job->employer->verification_state,
            /*
                The logo if there is one, otherwise the account picture.

                This sent users.avatar alone, which is only ever the Google or
                account photo - so an employer who uploaded a picture during
                setup, which is stored on the employer profile as image_path,
                showed nothing at all on their own job posts. The same
                fallback the public employer profile uses, so a job card and
                that profile can no longer disagree about somebody's face.
            */
            'profile_photo_path'  => $this->employerAvatarUrl($job->employer),
        ];

        $user = $request->user();

        // Everything the details screen needs to render its Apply/Save state
        // without a second round trip: has this worker already applied, have
        // they saved it, and how well does it match their profile.
        if ($user->workerProfile) {
            $profile = $user->workerProfile;
            $profile->load(['skills', 'psgcLocation.parent', 'category']);
            $match = \App\Services\JobMatchService::score($job, $profile);
            $job->match_score = $match['score'];
            // For "You have 1 of 2 required skills", and the feed's order.
            $job->match_tier = $match['tier'];
            $job->required_count = $match['required_count'];
            $job->matched_count = $match['matched_count'];
            $job->matched_skills = $match['matched_skills'];
            $job->matched_pairs = $match['matched_pairs'];
            $job->match_reasons = $match['reasons'];
            /*
                Exact only for somebody already on this job.

                forViewer below hides the address, the latitude and the
                longitude from anybody who is not a party to the post -
                and this sent the distance to a tenth of a kilometre
                regardless, which is the same information one step
                removed. It also disagreed with the feed, which bands:
                a job two kilometres away said "5 km" on the card and
                "2.3 km" when opened.

                A hired worker needs to get there, so they keep the
                real number along with the address.
            */
            if ($job->isPartyTo($user)) {
                $job->distance_km = $match['distance_km'] === null
                    ? null
                    : round($match['distance_km'], 1);
            } else {
                $job->distance_km = DistanceBand::bucket($match['distance_km']);
                $job->distance_label = DistanceBand::label($match['distance_km']);
            }
        }

        /*
            The deadline, resolved properly here.

            Unlike the feed, a party to the work can open this - and for
            them the agreed day in the chat is the deadline and beats the
            post's own dates. deadline() does that lookup itself.
        */
        $job->deadline = $job->deadline()?->toDateString();

        // Withdrawn is not applied: the worker may apply again (see apply).
        $job->has_applied = $job->applications()->where('worker_id', $user->id)
            ->where('status', '!=', 'withdrawn')->exists();
        $job->application_status = $job->applications()
            ->where('worker_id', $user->id)
            ->latest()
            ->value('status');
        /*
            Whether this worker was invited to this job.

            The employer already paid to invite them, so taking it costs the
            worker nothing - and without this the app had no way to know, drew
            the ordinary "Apply for 2 Barya" button, and charged for a
            connection that was already made and already paid for. The server
            refuses to take that money now; this is what stops the app asking
            for it in the first place.
        */
        $job->is_invited = \App\Models\Invitation::where('job_id', $job->id)
            ->where('worker_id', $user->id)
            ->where('status', 'pending')
            ->exists();

        $job->is_saved = $user->savedJobs()->where('job_id', $job->id)->exists();
        $job->is_own_job = $job->employer_id === $user->id;

        // The exact place only for the employer and a worker they hired.
        return $this->ok($job->forViewer($user));
    }

    public function update(Request $request, JobPost $job)
    {
        $user = $request->user();
        if ($job->employer_id !== $user->id) return $this->fail('Forbidden', 403);
        if ($job->status !== 'open') return $this->fail('Cannot edit job that is not open', 403);

        $data = $request->validate([
            'title'              => ['required', 'string', 'max:255'],
            'description'        => ['required', 'string'],
            'category_id'        => ['required', 'exists:categories,id'],
            'required_skill_ids' => ['sometimes', 'required', 'array', 'min:1'],
            'required_skill_ids.*' => ['exists:skills,id'],
            'budget_min'         => ['nullable', 'numeric', 'min:0'],
            // gte:budget_min rejects an inverted range, which would otherwise be
            // stored happily and then break every salary filter.
            'budget_max'         => ['nullable', 'numeric', 'min:0', 'gte:budget_min'],
            'budget_period'      => ['nullable', 'in:daily,hourly,project'],
            'min_experience_years' => ['nullable', 'integer', 'in:0,1,2,3,5'],
            'location'           => ['required', 'string', 'max:255'],
            'city'               => ['nullable', 'string', 'max:255'],
            'location_id'        => ['nullable', 'exists:locations,id'],
            'latitude'           => ['nullable', 'numeric', 'between:-90,90'],
            'longitude'          => ['nullable', 'numeric', 'between:-180,180'],
            'is_urgent'          => ['nullable', 'boolean'],
            // Optional here — editing a job doesn't force re-uploading photos.
            'photos'             => ['nullable', 'array', 'max:4'],
            'photos.*'           => ['image', 'mimes:jpg,jpeg,png', 'max:5120'],
            /*
                No after_or_equal:today on edit, unlike store.

                A job posted for today is still editable today, and a job posted
                last week for tomorrow must stay editable without its own start
                date being rejected as "in the past". Blocking that would leave
                the employer unable to fix a typo in the title.

                Nullable rather than required so a job created before this
                feature existed can still be edited without being forced to
                invent a date first.
            */
            'start_date'         => ['nullable', 'date'],
            'end_date'           => ['nullable', 'date'],
            // Optional: when the work should start, so a worker busy that day can
            // skip it. Not the post's life (end_date) and not the agreed work day.
            // Not after_or_equal:today here: the app sends the post's own
            // date back on every save, and once that day had passed no edit
            // at all could be saved, not even a typo. A changed date still
            // has to be today or later (below).
            'work_starts_on'     => ['nullable', 'date', 'before_or_equal:+180 days'],
            'workers_needed'     => ['nullable', 'integer', 'min:1', 'max:20'],
        ], [
            'budget_max.gte' => 'The maximum budget must be greater than or equal to the minimum budget.',
            'required_skill_ids.required' => 'Please add at least one required skill.',
            'required_skill_ids.min'      => 'Please add at least one required skill.',
        ]);

        if (! empty($data['work_starts_on'])
            && \Carbon\Carbon::parse($data['work_starts_on'])->toDateString() !== $job->work_starts_on?->toDateString()
            && \Carbon\Carbon::parse($data['work_starts_on'])->lt(today())) {
            return $this->fail('The Estimated Start Date cannot be in the past.', 422);
        }

        $skillIds = $data['required_skill_ids'] ?? null;
        unset($data['required_skill_ids']);

        /*
            The pay somebody was hired at does not move under them.

            A job for several workers stays open, and editable, after its
            first hire - so the pay a worker agreed to could be lowered the
            day after. Anything different is agreed in the chat with the
            people it affects.
        */
        if ($job->filledCount() > 0) {
            $changed = fn (string $f) => array_key_exists($f, $data) && (
                in_array($f, ['budget_min', 'budget_max'], true)
                    ? ($data[$f] === null) !== ($job->{$f} === null) || (float) $data[$f] !== (float) $job->{$f}
                    : (string) $data[$f] !== (string) $job->{$f}
            );

            if ($changed('budget_min') || $changed('budget_max') || $changed('budget_period')) {
                return $this->fail('Somebody is already hired at this pay, so it cannot change. Agree any change in the chat.', 422);
            }

            /*
                Nor does the day the work is due.

                Until the pair agree a day in the chat, a hire's deadline is
                the post's Open Until date, so moving it moved the hired
                worker's deadline without a word to them - and a week past
                the deadline an unconfirmed hire is closed as Not Completed.
                Neither side moves it alone: a new day is agreed in the chat.
            */
            if (! empty($data['end_date']) && $job->end_date
                && \Carbon\Carbon::parse($data['end_date'])->toDateString() !== $job->end_date->toDateString()) {
                return $this->fail('Somebody is already hired on this job, so Open Until cannot change. Agree a new day in the chat.', 422);
            }
        }

        // Fewer spots than people already hired would leave somebody hired
        // on a job that has no place for them.
        if (isset($data['workers_needed']) && (int) $data['workers_needed'] < $job->filledCount()) {
            $hired = $job->filledCount();
            return $this->fail("{$hired} " . ($hired === 1 ? 'person is' : 'people are')
                . " already hired on this job, so it needs at least {$hired} " . ($hired === 1 ? 'spot.' : 'spots.'), 422);
        }

        // Edited text is read the same way new text is, or the filter is a
        // door with a window beside it.
        $filter = app(\App\Services\MessageFilter::class);

        foreach (['title', 'description'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = $filter->inspect($data[$field])['text'];
            }
        }

        if ($request->hasFile('photos')) {
            $data['photos'] = array_map(
                fn ($photo) => $photo->store('job_photos', config('filesystems.media')),
                $request->file('photos')
            );
        } else {
            unset($data['photos']);
        }

        /*
            A later end date is more days, and more days are paid for - but
            only the days not already paid. Shortening refunds nothing; the
            post was up, and a refund on shortening would make "post for 90,
            trim to 7 the next morning" a free long listing. The close date
            follows the end date either way.
        */
        $durations = app(\App\Services\JobDurationService::class);
        // Counted from the day it was posted, both before and after: only
        // the days added are paid for. The start date is no longer asked.
        unset($data['start_date']);
        $posted = \Carbon\CarbonImmutable::parse($job->created_at)->startOfDay();
        $oldEnd = $job->end_date ? \Carbon\CarbonImmutable::parse($job->end_date) : $posted;
        $end = isset($data['end_date']) ? \Carbon\CarbonImmutable::parse($data['end_date']) : $oldEnd;
        if (isset($data['end_date']) && $end->lt(\Carbon\CarbonImmutable::today())) {
            return $this->fail('The Open Until date cannot be in the past.', 422);
        }
        if ($end->lt($posted)) {
            $end = $posted;
        }

        $paid = $durations->costFor($posted, $oldEnd->lt($posted) ? $posted : $oldEnd);
        $owed = max(0, $durations->costFor($posted, $end) - $paid);

        $skillsBefore = $job->skills()->pluck('skills.id')->all();

        try {
            $durations->charge($user, $owed, function ($line) use ($job, $data, $skillIds, $end) {
                // A post that never had an end date keeps its own expiry: the
                // posting day would be in the past and close it on save.
                $expires = ($job->end_date || isset($data['end_date'])) ? ['expires_at' => $end->endOfDay()] : [];
                $job->update(array_merge($data, $expires));
                if ($skillIds !== null) $job->skills()->sync($skillIds);
                $line?->update(['reference_id' => $job->id]);

                return $job;
            });
        } catch (\App\Exceptions\InsufficientCreditsException $e) {
            return $this->fail($e->getMessage(), 422);
        }

        /*
            Turning urgent on here buys the placement, the same as posting does.

            This endpoint validated is_urgent and stored it, and bought
            nothing - so an employer who forgot to tick it on the form could
            edit the post afterwards, get the badge, and be given a place in
            the feed identical to every unboosted post. The flag was inert on
            exactly the path where it looked most like a purchase.

            Refusals leave the flag off rather than failing the edit: the rest
            of the update has already been saved, and a whole edit lost over a
            thin wallet is the worse outcome.
        */
        if (($data['is_urgent'] ?? false)) {
            $boosts = app(\App\Services\BoostService::class);

            if (! $boosts->isBoosted(\App\Models\Boost::TYPE_JOB, $job->id)) {
                try {
                    $boosts->purchase($user, \App\Models\Boost::TYPE_JOB, $job->id);
                } catch (\App\Exceptions\AlreadyBoostedException) {
                    // Bought between the check and here. Nothing owed.
                } catch (\App\Exceptions\InsufficientCreditsException) {
                    $job->forceFill(['is_urgent' => false])->save();
                }
            }
        }

        /*
            A skill added to an open job finds the people who have it.

            Matching ran once, at posting, so a job given its skills
            afterwards - including every job whose typed skills were dropped
            before that was fixed - never reached anyone. Workers already
            told about this job are not told again.
        */
        if ($skillIds !== null && array_diff($skillIds, $skillsBefore) !== []) {
            app(NotificationService::class)->jobMatched($job->fresh());
        }

        // Cutting the spots to the people already hired fills the job, and a
        // full job leaves the feed, the same as on the last hire.
        if (array_key_exists('workers_needed', $data)) {
            $fresh = $job->fresh();

            if ($fresh->filledCount() > 0 && $fresh->isFull()) {
                $fresh->update(['status' => 'in_progress']);
            }
        }

        if (\App\Services\SafetyCheck::enabled()) {
            $checkId = $job->id;
            dispatch(fn () => app(\App\Services\SafetyReview::class)->jobPost($checkId))->afterResponse();
        }

        return $this->ok($job->fresh()->load(['category', 'skills']), 'Job updated');
    }

    public function changeStatus(Request $request, JobPost $job)
    {
        $user = $request->user();
        if ($job->employer_id !== $user->id) return $this->fail('Forbidden', 403);

        /*
            Only the two moves the app makes: confirming completion, and
            closing. This took open and in_progress as well and wrote them
            straight in, so a completed job could be set back to open and
            reappear in the feed, and an open one could be marked in
            progress with nobody hired. Hiring moves a job forward on its
            own; a finished job stays finished.
        */
        $request->validate(['status' => ['required', 'in:completed,closed']]);

        $wasCompleted = $job->status === 'completed';
        if ($wasCompleted) {
            return $this->fail('This job is finished and cannot be changed.', 422);
        }

        /*
            Completion is no longer the employer's alone.

            Marking a job complete used to flip every accepted application to
            'completed' underneath the workers, with no say from them. A review
            is a claim about how the work went, so one party declaring the work
            over and immediately rating the other is a one-sided account of a
            two-sided event.

            So this records the EMPLOYER'S confirmation on each hire and stops
            there. The job reaches 'completed' only once every worker has
            confirmed too — JobCompletionService::settleJob does that, and
            dispatches JobCompleted when it happens, so the notification still
            fires exactly once.
        */
        if (! $wasCompleted && $request->status === 'completed') {
            /*
                The deadline does not refuse this, for the same reason it no
                longer refuses the per-hire route.

                This confirms as the employer and nothing more - the job
                reaches 'completed' only once each worker has confirmed too -
                so it could never finish a job on its own whatever the date.
                Refusing it early only stopped an employer agreeing that work
                genuinely finished early was finished, and it left the two
                routes disagreeing: the worker's side allowed it and this one
                did not.
            */
            $service = app(\App\Services\JobCompletionService::class);

            $hires = Application::where('job_id', $job->id)
                ->where('status', 'accepted')
                ->with('job')
                ->get();

            if ($hires->isEmpty()) {
                return $this->fail('There is nobody hired on this job to complete', 422);
            }

            foreach ($hires as $hire) {
                $service->confirm($hire, \App\Services\JobCompletionService::SIDE_EMPLOYER);
            }

            $job->refresh();

            return $this->ok($job, $job->status === 'completed'
                ? 'Both sides confirmed — this job is complete'
                : 'Marked complete. Waiting for the worker to confirm.');
        }

        /*
            Not closed with somebody hired on it.

            Closing was the only way out of a hire, and it was a silent one:
            the worker was never told, could no longer mark the job complete,
            and a week past the deadline the hire was written off against
            both of them. Cancel hire is the way out now, and it tells them.
        */
        if ($request->status === 'closed'
            && Application::where('job_id', $job->id)->where('status', 'accepted')->exists()) {
            return $this->fail('Somebody is hired on this job. Cancel the hire first.', 422);
        }

        /*
            Closing tells the people still waiting, and gives their Barya back.

            Applicants paid to apply, and an employer closing the post takes
            that chance away just as deleting it does - delete already
            refunded them, close did not, and nobody was told: their
            application read Pending until they happened to open it again.
            The same as an admin close now: cancelled, refunded, notified.
        */
        \Illuminate\Support\Facades\DB::transaction(function () use ($job, $request) {
            $job->update(['status' => $request->status]);
            if ($request->status === 'closed') {
                app(\App\Services\WaitingApplicants::class)
                    ->letGo($job, 'the job was closed', 'was closed by the employer');
            }

            // Starting the work: the tracking view needs a real timestamp to
            // show a timeline rather than just a badge.
            if ($job->status === 'in_progress') {
                Application::where('job_id', $job->id)
                    ->where('status', 'accepted')
                    ->whereNull('started_at')
                    ->update(['started_at' => now()]);
            }
        });

        return $this->ok($job, 'Status updated');
    }

    /**
     * An ended post's photos, as files of the new one's own: deleting either
     * post takes its files with it.
     *
     * @return list<string>
     */
    private function copyPhotos(JobPost $source): array
    {
        $disk = \Illuminate\Support\Facades\Storage::disk(config('filesystems.media'));
        $copied = [];

        foreach ((array) $source->photos as $path) {
            $to = 'job_photos/' . \Illuminate\Support\Str::random(40) . '.' . (pathinfo((string) $path, PATHINFO_EXTENSION) ?: 'jpg');

            try {
                if ($disk->exists($path) && $disk->copy($path, $to)) {
                    $copied[] = $to;
                }
            } catch (\Throwable) {
                // A photo that cannot be read is left out, not the post.
            }
        }

        return $copied;
    }

    public function destroy(Request $request, JobPost $job)
    {
        $user = $request->user();
        if ($job->employer_id !== $user->id) return $this->fail('Forbidden', 403);

        // Somebody is hired and working. Deleting the post would take their
        // application, their chat and their tracking with it, by cascade.
        if ($job->status === 'in_progress') {
            return $this->fail('This job has a worker on it. Finish or cancel it first.', 422);
        }

        // Work happened on it. The cascade would take the hires, the chat
        // and the reviews the worker earned, so the record stays.
        if (Application::where('job_id', $job->id)->whereIn('status', ['accepted', 'completed'])->exists()) {
            return $this->fail('Somebody was hired on this job, so its record stays. Close it instead.', 422);
        }

        /*
            Give the applicants their credits back first.

            They paid to apply to a job that is now being taken away by the
            person who posted it. Nobody chose that on their side, and keeping
            the money would mean charging people for an opportunity that was
            withdrawn — the most obviously unfair non-refund available and the
            first support message anybody would send.

            Only pending ones. An accepted application has already produced
            what it was bought for.
        */
        $refunded = \Illuminate\Support\Facades\DB::transaction(function () use ($job) {
            $count = app(\App\Services\WaitingApplicants::class)
                ->letGo($job, 'the job was removed', 'was deleted by the employer');
            $job->delete();

            return $count;
        });

        return $this->ok(
            ['refunded_applications' => $refunded],
            $refunded > 0
                ? 'Job deleted and ' . $refunded . ' applicant'
                    . ($refunded === 1 ? '' : 's') . ' refunded'
                : 'Job deleted',
        );
    }

    /*
        Bookmarking a job.

        Open to any signed-in account. It used to require a worker profile,
        so an employer, or a hybrid who happened to be in employer mode,
        tapped the bookmark and was told Forbidden. Saving a job commits to
        nothing and costs nothing; it is a bookmark.
    */
    public function save(Request $request, JobPost $job)
    {
        $user = $request->user();

        if ($user->savedJobs()->where('job_id', $job->id)->exists()) {
            return $this->ok(null, 'Job already saved');
        }

        $user->savedJobs()->attach($job->id);
        return $this->ok(null, 'Job saved successfully', 201);
    }

    public function unsave(Request $request, JobPost $job)
    {
        $user = $request->user();

        $user->savedJobs()->detach($job->id);
        return $this->ok(null, 'Job unsaved successfully');
    }

    public function savedJobs(Request $request)
    {
        $user = $request->user();

        /*
            Still open, and still inside its date.

            This filtered on nothing, so a job saved months ago that has
            since completed, closed or run past its end date was still
            listed here - offering an Apply that the apply endpoint
            refuses. The same rule the feed uses, so a bookmark cannot
            show work the feed has already dropped.

            The saved_jobs row is left alone. Nothing is unsaved; the
            listing just stops advertising it.
        */
        $jobs = $user->savedJobs()
            ->live()
            ->with(['employer:id,name,avatar,is_verified', 'category', 'skills'])
            ->latest()
            ->limit((int) config('kaya.feed.list_limit', 200))
            ->get();
        return $this->ok($jobs);
    }
}
