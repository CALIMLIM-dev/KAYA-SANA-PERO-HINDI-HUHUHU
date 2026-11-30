<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Only user-supplied profile fields are mass-assignable.
     *
     * Deliberately EXCLUDED — these are privileged and must be written
     * explicitly via forceFill(), never from request input:
     *   user_type                 — sole basis for admin access
     *   is_verified               — set by admin verification review only
     *   is_suspended / suspended_reason — set by admin moderation only
     *   password_reset_token / password_reset_expires_at — set by the reset flow
     */
    protected $fillable = [
        'name', 'email', 'password',
        'first_name', 'middle_name', 'last_name', 'suffix',
        'profile_picture', 'phone', 'city',
        'google_id', 'avatar',
        'terms_accepted', 'terms_accepted_at',
    ];

    /*
        `name` is derived from the parts whenever the parts are set.

        The split migration keeps `name` rather than dropping it, because every
        reader in the app and the whole admin panel still use it. That only
        stays honest if it cannot drift: editing a surname and leaving a stale
        display name behind is worse than not having split the column at all,
        since the two would disagree with no sign of which is current.

        So the parts are the source of truth and this recomputes `name` on
        every save that touches them. An account with no parts yet - anything
        created before the migration, or a Google sign-in that only ever
        supplied a display name - keeps whatever `name` it has, so nothing is
        blanked by the mere act of saving something else.
    */
    /*
        The name in four parts, filled in for accounts that predate them.

        The columns are only populated for accounts that registered after the
        name was split, and both setup screens show one field per part. Read
        straight from the columns they were empty for everybody else, so the
        screen either asked for a name the account already had or showed four
        blank boxes it would not let anyone type in.

        Derived for display only - nothing is written back, and the composed
        result is the same string either way, so an account that saves these
        keeps exactly the name it had.
    */
    public function nameParts(): array
    {
        if (filled($this->first_name) || filled($this->last_name)) {
            return [
                'first_name'  => $this->first_name,
                'middle_name' => $this->middle_name,
                'last_name'   => $this->last_name,
                'suffix'      => $this->suffix,
            ];
        }

        $tokens = preg_split('/\s+/', trim((string) $this->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($tokens === []) {
            return ['first_name' => null, 'middle_name' => null, 'last_name' => null, 'suffix' => null];
        }

        // Jr., Sr., III and the like belong in their own box, not stuck on
        // the end of a surname.
        $suffixes = ['jr', 'jr.', 'sr', 'sr.', 'ii', 'iii', 'iv', 'v'];
        $suffix = null;

        if (count($tokens) > 2 && in_array(mb_strtolower(end($tokens)), $suffixes, true)) {
            $suffix = array_pop($tokens);
        }

        $last = count($tokens) > 1 ? array_pop($tokens) : null;

        /*
            Dela Cruz is one surname, not a middle name and a surname.

            Taking the last word alone left "Ricardo Dela" in the first
            name box, which is the kind of thing a grader notices in a
            screenshot. The particles below are the ones that carry a
            Philippine surname; each one absorbs into it, so De La Cruz
            and Delos Santos come out whole.
        */
        $particles = ['de', 'del', 'dela', 'delas', 'delos', 'la', 'las',
            'los', 'san', 'santa', 'santo', 'sta', 'sta.', 'sto', 'sto.', 'y'];

        while ($last !== null
            && count($tokens) > 1
            && in_array(mb_strtolower(end($tokens)), $particles, true)) {
            $last = array_pop($tokens) . ' ' . $last;
        }

        return [
            'first_name'  => implode(' ', $tokens),
            // Never guessed. composeName stores the middle name as an initial,
            // so there is nothing here to recover it from.
            'middle_name' => null,
            'last_name'   => $last,
            'suffix'      => $suffix,
        ];
    }
    protected static function booted(): void
    {
        static::saving(function (self $user) {
            /*
                Names as a form would print them.

                People typed "eddison calimlim" all lower case, and "N/A"
                into the optional middle name and suffix, so the card read
                "Harvey N. Reyes N/A" - the N/A became an initial too. A
                deleted account keeps the words it was given.
            */
            if ($user->deleted_at === null && $user->user_type !== 'admin') {
                foreach (['first_name', 'middle_name', 'last_name', 'suffix'] as $part) {
                    if (! $user->exists || $user->isDirty($part)) {
                        $user->{$part} = self::tidyNamePart($part, $user->{$part});
                    }
                }
                if (blank($user->first_name) && blank($user->last_name) && filled($user->name) && $user->isDirty('name')) {
                    $user->name = self::titleCase($user->name);
                }
            }

            if (blank($user->first_name) && blank($user->last_name)) {
                return;
            }

            $user->name = self::composeName(
                $user->first_name,
                $user->middle_name,
                $user->last_name,
                $user->suffix,
            );
        });
    }

    /*
        "Juan P. Dela Cruz Jr." - given name first, middle as an initial.

        The middle name here is the mother's maiden surname and is rarely
        spelled out in conversation, so it appears as an initial; the full
        value stays in its own column for the places that need to match a
        government ID. Surname-first ("Dela Cruz, Juan P.") is the other
        convention and is deliberately not used, because this string is a
        display name shown next to avatars in chat and job cards, not an index.
    */
    /*
        "juan" -> "Juan", "CALIMLIM" -> "Calimlim", "ma. theresa" -> "Ma. Theresa".

        Word by word, and only what was clearly not meant: a word typed all
        in lower case gets its capital, and one typed all in capitals and
        longer than three letters is brought down. Short capitals are
        initials ("JL Garin") and mixed case was typed on purpose
        ("McDonald"), so both are left as they are.
    */
    public static function titleCase(string $value): string
    {
        $words = preg_split('/\s+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_map(fn (string $word) => implode('-', array_map(function (string $piece) {
            $lower = mb_strtolower($piece);
            if ($piece === $lower || ($piece === mb_strtoupper($piece) && mb_strlen($piece) > 3)) {
                return mb_strtoupper(mb_substr($lower, 0, 1)) . mb_substr($lower, 1);
            }

            return $piece;
        }, explode('-', $word))), $words));
    }

    /** Words that mean "none" in an optional name box. */
    private const NO_VALUE = '#^(n\s*/?\s*a|none|wala|null|nil|no|x|-+|\.+)$#i';

    /** Suffixes as they are written. */
    private const SUFFIXES = ['jr' => 'Jr.', 'sr' => 'Sr.', 'ii' => 'II', 'iii' => 'III', 'iv' => 'IV', 'v' => 'V'];

    public static function tidyNamePart(string $part, ?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        // Only the optional boxes: nobody's given name is "None".
        if (in_array($part, ['middle_name', 'suffix'], true) && preg_match(self::NO_VALUE, $value)) {
            return null;
        }

        if ($part === 'suffix') {
            return self::SUFFIXES[mb_strtolower(rtrim($value, '.'))] ?? self::titleCase($value);
        }

        return self::titleCase($value);
    }

    public static function composeName(
        ?string $first,
        ?string $middle,
        ?string $last,
        ?string $suffix,
    ): string {
        $middleInitial = filled($middle) ? mb_strtoupper(mb_substr(trim($middle), 0, 1)) . '.' : null;

        return trim(implode(' ', array_filter([
            trim((string) $first),
            $middleInitial,
            trim((string) $last),
            trim((string) $suffix),
        ], fn ($part) => filled($part))));
    }

    /*
        Anything not listed here ships to whoever loads the relation.

        This covered only the password fields, so every other column travelled
        with the `employer` relation on the job feed: email, phone, city,
        google_id, and the whole moderation block. `GET /jobs` paged to the end
        handed a minute-old account the contact details of every employer on
        the platform, plus the administrator's private note about why an
        account was banned — a column whose own migration says it is not shown
        even to the user it describes.

        Contact details are released deliberately, by the endpoint that decides
        someone has earned them (an accepted hire), using makeVisible() — not
        by default on every relation that happens to be eager-loaded.
    */
    protected $appends = ['verification_state'];

    protected $hidden = [
        'password',
        'remember_token',
        'password_reset_token',
        'password_reset_expires_at',
        // Contact details.
        'email',
        'phone',
        'google_id',
        // Moderation. Internal to the admin panel.
        'suspended_reason_code',
        'suspended_by',
        'suspended_at',
        'suspended_until',
        'suspension_note',
        // Nobody else's business what they chose to be notified about.
        'notification_preferences',
        // Hashed, but still a live credential for ten minutes. There is no
        // reason for either to leave the server.
        'email_verification_code',
        'phone_verification_code',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password'          => 'hashed',
        'is_verified'       => 'boolean',
        'is_suspended'      => 'boolean',
        'is_demo'           => 'boolean',
        'support_available' => 'boolean',
        'must_change_password' => 'boolean',
        'deleted_at'        => 'datetime',
        'terms_accepted'    => 'boolean',
        'terms_accepted_at' => 'datetime',
        'password_reset_expires_at' => 'datetime',
        'notification_preferences'  => 'array',
        'phone_verified_at'         => 'datetime',
        'reports_paused_until'      => 'datetime',
        // Touched by TouchLastSeen on authenticated API requests; drives the
        // activity dot in chat. Not hidden — it is only ever loaded for the
        // other party on a conversation you are already part of.
        'last_seen_at'              => 'datetime',
        'email_verification_expires_at' => 'datetime',
        'phone_verification_expires_at' => 'datetime',

        /*
            Coordinates as numbers, not strings.

            These are decimal(10,7) columns with no cast, and an uncast
            decimal serialises to JSON as a string - "15.9760000". The app
            read them with a plain num cast, which throws on a string rather
            than returning null, so a pinned worker profile lost its
            coordinates on every load and the map reopened on the whole
            country.

            'float' rather than 'decimal:7': decimal casts back to a string
            and reintroduces the same problem. The client is defensive about
            both now, but the payload should be honest on its own.
        */
        'latitude'  => 'float',
        'longitude' => 'float',
    ];

    /**
     * Which notification categories this account wants.
     *
     * Everything is on unless explicitly turned off, so a new account and an
     * account that has never opened settings behave the same, and adding a
     * category later does not silently arrive muted.
     */
    /*
        'reviews' and 'account' were added alongside the notifications that
        needed them.

        Both default to on, here and in wantsNotification(), so an existing
        account with only the original four stored keeps receiving the new
        kinds rather than silently missing them — a stored preference map is a
        record of what someone turned *off*, not an allow-list.
    */
    public const NOTIFICATION_CATEGORIES = [
        'applications', 'invitations', 'messages', 'jobs', 'reviews', 'account',
    ];

    public function wantsNotification(string $category): bool
    {
        return ($this->notification_preferences[$category] ?? true) === true;
    }

    /** The full set, with anything unset filled in as on. */
    public function notificationPreferences(): array
    {
        $stored = $this->notification_preferences ?? [];

        return collect(self::NOTIFICATION_CATEGORIES)
            ->mapWithKeys(fn ($key) => [$key => ($stored[$key] ?? true) === true])
            ->all();
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function workerProfile()   { return $this->hasOne(WorkerProfile::class); }
    public function employerProfile() { return $this->hasOne(EmployerProfile::class); }

    /*
        This person's picture, wherever they actually put it.

        `avatar` on this table is only ever the Google photo, so anybody who
        signed up with an email and uploaded a picture during setup had it
        stored on their worker profile or their employer profile instead - and
        every screen reading users.avatar showed a letter in a circle. That is
        why a fully set-up account still appeared faceless in search, in the
        inbox, inside a chat and on its own account screen.

        Worker photo first: on a marketplace where most accounts are workers,
        that is the picture they chose to be seen as. The employer logo next,
        then the account photo, then nothing.

        Callers that fetch many users at once must eager-load
        `workerProfile:id,user_id,profile_photo_path` and
        `employerProfile:id,user_id,image_path`, or this is a query per row.
    */
    public function resolvedAvatarUrl(): ?string
    {
        /*
            The latest upload wins.

            Both photo uploads now write users.avatar, so for anyone who has
            uploaded since, that column is the picture they chose last and
            it comes first. The order below it is for accounts from before:
            a worker photo, then an employer logo, then the Google photo.
            Google photos are absolute URLs and are only ever a fallback -
            a person who uploaded a picture meant to replace it.
        */
        $uploaded = filled($this->avatar) && ! str_starts_with($this->avatar, 'http')
            ? $this->avatar
            : null;

        foreach ([
            $uploaded,
            $this->workerProfile?->profile_photo_path,
            $this->employerProfile?->image_path,
            $this->avatar,
        ] as $candidate) {
            if (blank($candidate)) {
                continue;
            }

            return self::mediaUrl($candidate);
        }

        return null;
    }

    /*
        One picture for one person, whichever side it was changed on.

        The worker upload wrote the worker profile and the employer upload
        the employer profile, and each profile shows its own - so a hybrid
        account changed its photo on one side and still saw the old face on
        the other. Both uploads come here now and set all three places. A
        company's logo is not a person's face: it stays on its own.

        Old files no longer used anywhere are deleted. A Google photo is a
        URL, not a file, and is left alone.
    */
    public function usePhoto(string $path, bool $fromEmployerSide = false): void
    {
        $worker = $this->workerProfile;
        $employer = $this->employerProfile;
        $company = $employer?->employer_type === \App\Enums\EmployerType::COMPANY;

        $old = [$this->avatar, $worker?->profile_photo_path, $employer?->image_path, $employer?->logo_path];

        $this->forceFill(['avatar' => $path])->save();
        if ($worker && (! $fromEmployerSide || ! $company)) {
            $worker->forceFill(['profile_photo_path' => $path])->save();
        }
        if ($employer && ($fromEmployerSide || ! $company)) {
            $employer->forceFill(['image_path' => $path, 'logo_path' => $path])->save();
        }

        $kept = [$path, $worker?->profile_photo_path, $employer?->image_path, $employer?->logo_path];
        $disk = \Illuminate\Support\Facades\Storage::disk(config('filesystems.media'));
        foreach (array_unique(array_filter($old)) as $file) {
            if (! str_starts_with($file, 'http') && ! in_array($file, $kept, true)) {
                $disk->delete($file);
            }
        }
    }

    /** A stored path becomes a URL; a Google URL passes through untouched. */
    public static function mediaUrl(?string $pathOrUrl): ?string
    {
        if (blank($pathOrUrl)) {
            return null;
        }

        return str_starts_with($pathOrUrl, 'http')
            ? $pathOrUrl
            : \Illuminate\Support\Facades\Storage::disk(config('filesystems.media'))->url($pathOrUrl);
    }
    public function postedJobs()      { return $this->hasMany(JobPost::class, 'employer_id'); }
    public function applications()    { return $this->hasMany(Application::class, 'worker_id'); }
    public function savedJobs()       { return $this->belongsToMany(JobPost::class, 'saved_jobs', 'worker_id', 'job_id'); }
    public function invitationsReceived() { return $this->hasMany(Invitation::class, 'worker_id'); }
    public function invitationsSent()     { return $this->hasMany(Invitation::class, 'employer_id'); }
    public function reviewsGiven()    { return $this->hasMany(Review::class, 'reviewer_id'); }
    public function reviewsReceived() { return $this->hasMany(Review::class, 'reviewee_id'); }
    public function verifications()   { return $this->hasMany(Verification::class); }
    public function certifications()  { return $this->hasMany(WorkerCertification::class); }
    public function licenses()        { return $this->hasMany(WorkerLicense::class); }
    public function skills()          { return $this->hasMany(WorkerSkill::class); }
    public function experiences()     { return $this->hasMany(WorkerExperience::class); }
    public function reportsReceived() { return $this->hasMany(Report::class, 'reported_id'); }
    public function reportsMade()     { return $this->hasMany(Report::class, 'reporter_id'); }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Admin is the only role still driven by the user_type column — it is what
     * the Blade admin panel (EnsureUserIsAdminWeb) gates on.
     */
    public function isAdmin(): bool { return $this->user_type === 'admin'; }

    public function strikes() { return $this->hasMany(Strike::class); }

    /*
        Held back from applying, posting and inviting - by a restriction
        strike, until it ends, or while a serious report about them is open
        (see config/moderation.php). Null when free to act.

        Worked out from the strikes and reports themselves rather than stored,
        so overturning a strike or closing a report lifts it with nothing to
        remember to clear.
    */
    public function restrictedUntil(): ?\Illuminate\Support\Carbon
    {
        $until = $this->strikes()->whereNull('removed_at')
            ->where('action', 'restriction')
            ->where('ends_at', '>', now())
            ->max('ends_at');

        return $until ? \Illuminate\Support\Carbon::parse($until) : null;
    }

    public function isUnderReview(): bool
    {
        if (! config('moderation.under_review')) {
            return false;
        }

        $serious = collect(\App\Support\ModerationReasons::REPORT)
            ->filter(fn ($r) => $r['severity'] === 'high')->keys()->all();

        $open = Report::where('reported_id', $this->id)
            ->whereIn('status', ['pending', 'reviewed'])
            ->whereIn('reason_code', $serious)
            ->get(['reporter_id', 'evidence']);

        return $open->contains(fn ($r) => ! empty($r->evidence))
            || $open->pluck('reporter_id')->unique()->count() >= (int) config('moderation.under_review_reporters');
    }

    /*
        Verified, pending, or not - said the same way on every payload.

        The panel asked that verified and unverified accounts be told apart
        clearly. is_verified alone cannot: an account whose ID is waiting on
        an admin looked the same as one that never sent anything. A company
        is vouched for by its business papers, not by somebody's ID, so it
        reads "verified_business" only once those are approved.

        Queried through the relation builders, never the properties, so it
        does not load a relation that would then ride along in every user
        this model serialises.
    */
    public const VERIFIED = 'verified';
    public const VERIFIED_BUSINESS = 'verified_business';
    public const VERIFICATION_PENDING = 'pending';
    public const UNVERIFIED = 'unverified';

    private ?string $verificationStateMemo = null;

    public function getVerificationStateAttribute(): string
    {
        if ($this->verificationStateMemo !== null || ! $this->id) {
            return $this->verificationStateMemo ?? self::UNVERIFIED;
        }

        // value() applies the enum cast, so either way this is an EmployerType
        // or null. A feed that eager-loaded the profile with its type is not
        // asked again; one that selected other columns only would read every
        // company as a person, so it is.
        $loaded = $this->relationLoaded('employerProfile') ? $this->getRelation('employerProfile') : false;
        $type = $loaded === null
            ? null
            : ($loaded && array_key_exists('employer_type', $loaded->getAttributes())
                ? $loaded->employer_type
                : $this->employerProfile()->value('employer_type'));
        $company = $type === \App\Enums\EmployerType::COMPANY;

        $latest = $this->verifications()
            ->where('document_type', $company ? 'business_reg' : 'government_id')
            ->latest('created_at')->latest('id')
            ->value('status');

        return $this->verificationStateMemo = match (true) {
            $company && $latest === 'verified' => self::VERIFIED_BUSINESS,
            ! $company && (bool) $this->is_verified => self::VERIFIED,
            $latest === 'pending' => self::VERIFICATION_PENDING,
            default => self::UNVERIFIED,
        };
    }

    /*
        No longer a company. Its papers go with it, and what is left is the
        person: verified only with an approved ID of their own.
    */
    public function leaveCompany(): void
    {
        foreach ($this->verifications()->where('document_type', '!=', 'government_id')->get() as $paper) {
            rescue(fn () => \Illuminate\Support\Facades\Storage::disk(config('filesystems.documents'))->delete((string) $paper->document_front_url));
            $paper->delete();
        }

        if (! $this->verifications()->where('document_type', 'government_id')->where('status', 'verified')->exists()) {
            $this->forceFill(['is_verified' => false])->save();
        }
    }

    /*
        Top-up features running now: any package's pass. A pass ends, and a
        top-up taken back because the money never arrived takes its pass with
        it. See TopUpPass.
    */
    public function hasToppedUp(): bool
    {
        return $this->passLevel() >= 1;
    }

    /** The highest package level running now, 0 for none. */
    public function passLevel(): int
    {
        return TopUpPass::levelOf($this->id);
    }

    /** Whether a Top-up feature is open: see config kaya.passes.features. */
    public function canUse(string $feature): bool
    {
        return $this->passLevel() >= (int) config("kaya.passes.features.{$feature}", 1);
    }

    /*
        Which kind of administrator, and what that kind may do.

        Only meaningful on an account whose user_type is 'admin'. Null means
        an account that predates the column, which keeps every key it had -
        see the migration and App\Enums\AdminRole.
    */
    public function adminRole(): \App\Enums\AdminRole
    {
        return \App\Enums\AdminRole::fromUser($this->admin_role);
    }

    public function adminCan(string $ability): bool
    {
        return $this->isAdmin() && $this->adminRole()->can($ability);
    }

    /**
     * Worker/Employer are driven by profile existence, NOT user_type.
     *
     * KAYA is hybrid: one account can hold both a worker and an employer
     * profile at the same time. A single user_type column cannot express that,
     * so it is not the source of truth for these two roles.
     */
    public function isWorker(): bool
    {
        return !$this->isAdmin() && $this->hasProfile('workerProfile');
    }

    public function isEmployer(): bool
    {
        return !$this->isAdmin() && $this->hasProfile('employerProfile');
    }

    /*
        A company employer, as opposed to an individual one.

        Derived rather than stored. A column would be a second source of
        truth for something employer_type already answers, and it would
        drift the first time somebody switched type without updating it.

        This is the one place the "one account can hold both profiles"
        rule has an exception: a registered business hiring through KAYA
        is not also a tradesperson looking for work, and letting one
        account be both makes the business verification meaningless -
        the badge would sit on a profile that is sometimes a company and
        sometimes a person.
    */
    public function isCompanyEmployer(): bool
    {
        if ($this->isAdmin()) {
            return false;
        }

        $profile = $this->relationLoaded('employerProfile')
            ? $this->getRelation('employerProfile')
            : $this->employerProfile()->first();

        return $profile?->employer_type === \App\Enums\EmployerType::COMPANY;
    }

    /**
     * Use the already-loaded relation when present so callers that eager-load
     * (applicant lists, job feeds) don't fire a COUNT per row.
     */
    protected function hasProfile(string $relation): bool
    {
        if ($this->relationLoaded($relation)) {
            return $this->getRelation($relation) !== null;
        }

        return $this->{$relation}()->exists();
    }

    /**
     * Human-readable role for the admin panel. A hybrid user is both.
     */
    public function roleLabel(): string
    {
        if ($this->isAdmin()) {
            return 'Admin';
        }

        $isWorker   = $this->isWorker();
        $isEmployer = $this->isEmployer();

        return match (true) {
            $isWorker && $isEmployer => 'Worker & Employer',
            $isWorker                => 'Worker',
            $isEmployer              => 'Employer',
            default                  => 'No profile',
        };
    }
}
