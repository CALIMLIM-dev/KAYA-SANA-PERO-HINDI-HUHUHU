<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Admin account
    |--------------------------------------------------------------------------
    | Credentials for the seeded admin user. Required in production — AdminSeeder
    | refuses to run without them rather than falling back to a known default.
    */

    'admin' => [
        'name'     => env('ADMIN_NAME', 'Admin'),
        'email'    => env('ADMIN_EMAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Credits
    |--------------------------------------------------------------------------
    | What actions cost, and what every account is given each month.
    |
    | These numbers are set for Philippine local service work, not copied from
    | a marketplace priced in dollars. The anchor is that a worker here is
    | pricing a day of labour at roughly 400 to 650 pesos, and buys prepaid
    | load in 20 to 100 peso steps. A fee only works if it feels like sending
    | a few texts.
    |
    | At two credits an application and roughly two pesos a credit, applying
    | costs about four pesos against a job worth several hundred — under one
    | percent of a day's pay. That is high enough to stop someone applying to
    | everything without reading it, and far too low to stop someone applying
    | to work they actually want, which is the only balance that matters.
    |
    | Posting a job, receiving applications, and messaging after a hire are
    | free on purpose and are not listed here. Charging for access is how a
    | two sided marketplace dies: if employers cannot reach workers the
    | workers leave, and then the employers leave. Only advantage is charged.
    */

    /*
        Completion and reviewing, in days.

        Neither had a limit. A hire sat in 'accepted' forever if one side
        never confirmed - the worker could not be reviewed, the employer's
        card never cleared, and nothing on screen said why. And a review
        could be left at any point in the future, which is both untrue to
        the work and a way to hold somebody's rating hostage.

        Seven days to confirm: long enough for a job that ran over or a
        person who was off the app for a week, short enough that the other
        side is not stuck for a month. Past it the hire is closed as
        unsuccessful rather than assumed done - see CloseUnconfirmedHires.

        Seven to review as well, counted from completion. Thirty was picked
        off the top of my head and is out of step with what people actually
        use: Shopee gives seven days from delivery, Grab and foodpanda want
        it in the moment, Upwork and Airbnb allow fourteen for engagements
        that run for weeks. A KAYA job is one visit that ends the same day,
        so it belongs at the short end - and a rating written a month later
        is memory, not observation.
    */
    'completion' => [
        /*
            How long after the deadline a hire waits for both confirmations.
            Then: one side confirmed and the other stayed silent - completed,
            silence counting as agreement; neither - unsuccessful. A side that
            says "it didn't happen" stops this and an administrator decides.
            See kaya:close-unconfirmed-hires.
        */
        'auto_confirm_after_days' => (int) env('COMPLETION_AUTO_CONFIRM_DAYS', 7),

        // The reminder before that happens, this many days ahead of it.
        'remind_before_days' => (int) env('COMPLETION_REMIND_BEFORE_DAYS', 2),

        // How long the other side has to answer a request to cancel a hire
        // before it is cancelled anyway. Nobody can be held to a job.
        'cancel_answer_hours' => (int) env('HIRE_CANCEL_ANSWER_HOURS', 48),
    ],

    'reviews' => [
        'window_days' => (int) env('REVIEW_WINDOW_DAYS', 7),
    ],

    /*
        How long a job post stays up.

        A post runs from its start date to its end date and closes itself on
        the last day. That span is the post's life, and the employer chooses
        it when posting. The first week is free, so a short job costs nothing
        to put up; past that the price is per day - see credits below.

        There used to be a second clock: thirty listing days from posting,
        with paid blocks to extend. Two clocks on one post confused everyone
        who had to explain it, and the employer never chose the thirty.

        Nothing renews on its own. Barya is a prepaid balance somebody topped
        up with real money, and drawing from it on a timer with no fresh
        confirmation is exactly the charge people describe as an app taking
        their money. The post ends on the day the employer picked; if they
        want longer they move the end date and pay the difference, on a tap.
    */
    /*
        Evidence with a report. The panel: video evidence "with a file size
        limit to ensure efficient storage and system performance". One video,
        this many megabytes; the server's own upload limit has to allow it.
    */
    /*
        What each package level opens, and the words for it in the app.

        A feature opens at its level and every level above. A package's level
        and its pass days are set on the admin Packages page.
    */
    'passes' => [
        'features' => [
            'boost' => 1,       // boosting a job post or a profile
            'post_days' => 1,   // a job post past its free days
            'matches' => 1,     // suggested workers for a job
            'resume' => 2,      // the full profile shown when applying
            'board_posts' => 2, // more than one community board post at once
            'views' => 3,       // who viewed the profile, and when
        ],
        'perks' => [
            1 => ['Boost your job posts and your profile', 'Keep a job post up longer', 'See suggested workers for your jobs'],
            2 => ['Your full profile shown to employers when you apply', 'More community board posts at once'],
            3 => ['See who viewed your profile and how your weeks went', 'Know when an employer viewed your profile after you applied'],
            4 => [],
        ],
    ],

    'reports' => [
        'video_max_mb' => (int) env('REPORT_VIDEO_MAX_MB', 25),
    ],

    'jobs' => [
        'free_days' => (int) env('JOB_FREE_DAYS', 7),

        // How far ahead of the end date the employer is told.
        'warn_days'  => (int) env('JOB_EXPIRY_WARN_DAYS', 7),
    ],

    /*
        The community board.

        A post runs this many days, paid up front at the thread_ad prices
        under credits. A week: long enough for a notice to be seen, short
        enough that the board is never a wall of stale ones.
    */
    'community' => [
        'days' => (int) env('COMMUNITY_POST_DAYS', 7),
    ],

    'credits' => [

        /*
            How Barya is bought: 'free' credits a package at once (testing,
            and the APK outside the Play Store); 'play' sells it through
            Google Play Billing, verified on the server with the Play
            Console service account before anything is credited; 'gcash'
            is paid to KAYA's GCash QR with the receipt's reference number,
            added at once and checked by an admin (GcashTopUp).
        */
        'billing' => env('BILLING_MODE', 'free'),
        'play' => [
            'package_name'    => env('PLAY_PACKAGE_NAME', 'com.alphatech.kaya_app'),
            // Path to the service account's JSON key file. Never committed.
            'service_account' => env('PLAY_SERVICE_ACCOUNT_JSON'),
        ],

        /*
            What the currency is called on screen. A placeholder.

            Every identifier in the code — tables, columns, classes, routes —
            uses the neutral word "credit" on purpose, so this is the only
            place in the backend the display name appears, and the Flutter side
            has exactly one matching constant. Renaming is a two line change
            rather than a migration, which is why it was safe to pick one at
            all before anybody had decided.

            "Barya" is Filipino for loose change. It reads as a token rather
            than as money, which is the position to hold: these are not
            redeemable for cash and should never look like they are. Swap it
            for anything — the plural and the icon live here too.
        */
        'currency_name'        => env('CREDIT_NAME', 'Barya'),
        'currency_name_plural' => env('CREDIT_NAME_PLURAL', 'Barya'),

        // Applying to a job. Paid by the worker.
        'apply' => (int) env('CREDIT_COST_APPLY', 2),

        /*
            Inviting a worker directly. Paid by the employer.

            Matched to the application fee rather than set higher. An invite is
            the action that gets a quiet worker hired, so taxing it heavily
            works against the thing the marketplace exists to produce — and the
            employer is already about to pay that worker several hundred pesos.
        */
        'invite' => (int) env('CREDIT_COST_INVITE', 2),

        // Unlocking a worker's contact details, once, forever.
        'unlock' => (int) env('CREDIT_COST_UNLOCK', 10),

        /*
            The rest of the ladder.

            One unit is an application: 2 credits, about 4 pesos at the entry
            tier. The three prices above already sit on that scale - unlock is
            five applications - and everything below is placed on the same
            one rather than picked per feature.

            What keeps them honest is the share of a day's pay. Against the
            400 to 650 pesos a worker prices a day at, these run from 0.3% for
            a rehire to 7.5% for a business advert, with the actions that
            should stay frictionless at the bottom and real advantage at the
            top. A fee that costs more than a fraction of the job stops being
            a fee and starts being a reason not to bother.
        */

        /*
            Re-inviting somebody already worked with. Half of a normal invite.

            A repeat hire is the outcome the marketplace exists to produce and
            carries none of the risk of a first one, so charging full price for
            it taxes the thing worth encouraging.
        */
        'rehire_invite' => (int) env('CREDIT_COST_REHIRE_INVITE', 1),

        /*
            Three days at the top of the feed, for a job post or a worker
            profile. Four applications' worth.

            Attention is the one thing here genuinely worth paying for, and it
            is zero sum in a way nothing else is: being seen first never stops
            anyone else being seen at all.
        */
        'boost'      => (int) env('CREDIT_COST_BOOST', 8),
        'boost_days' => (int) env('CREDIT_BOOST_DAYS', 3),
        // A worker profile's, priced apart from a job's.
        'profile_boost'      => (int) env('CREDIT_COST_PROFILE_BOOST', env('CREDIT_COST_BOOST', 8)),
        'profile_boost_days' => (int) env('CREDIT_PROFILE_BOOST_DAYS', env('CREDIT_BOOST_DAYS', 3)),

        /*
            A post's days past the free week, per barya.

            Four means one barya buys four more days: a fortnight is 2, a
            month 6, ninety days 21. Per day and not in bands, because a
            band lets 61 days cost what 90 does and then everybody picks 90.
        */
        'post_days_per_barya' => (int) env('CREDIT_POST_DAYS_PER_BARYA', 4),

        // A week in the community threads. A business pays three times what a
        // worker does - commercial reach on a commercial surface.
        'thread_ad_worker'   => (int) env('CREDIT_COST_THREAD_AD_WORKER', 5),
        'thread_ad_business' => (int) env('CREDIT_COST_THREAD_AD_BUSINESS', 15),

        /*
            The free monthly grant, and the floor under the whole design.

            Twenty credits is ten applications a month at no cost. A worker who
            runs dry and cannot afford to top up stops opening the app, and
            enough of those and there is nobody left to hire — so this is not
            generosity, it is the supply side staying alive.

            One grant per ACCOUNT, not per profile, or creating a second
            profile becomes worth free money.
        */
        'monthly_grant' => (int) env('CREDIT_MONTHLY_GRANT', 20),

        // Given once when an account first gets a wallet, so a new user can
        // act immediately instead of meeting a paywall on their first day.
        'signup_grant' => (int) env('CREDIT_SIGNUP_GRANT', 20),

        /*
            What each badge pays, once, the first time it is earned.

            Priced from the same ladder as everything else: an application is
            2 barya, so 'First Job' at 5 is two and a half applications and
            '50 Jobs' at 60 is a month's worth of them. The shape is
            deliberate - the early ones are small and easy, the late ones are
            large and slow, because the point is to carry somebody through the
            first week rather than to be farmable.

            The two reputation badges pay the most because they are the ones
            that cannot be manufactured cheaply: BadgeService will not award
            either until three separately verified people have finished work
            with the account.

            Paid once, ever. Losing a badge and earning it back pays nothing
            the second time - see the badge_rewards migration.
        */
        'badge_rewards' => [
            'verified'          => (int) env('CREDIT_BADGE_VERIFIED', 10),
            'verified_business' => (int) env('CREDIT_BADGE_VERIFIED_BUSINESS', 20),
            'first_job'         => (int) env('CREDIT_BADGE_FIRST_JOB', 5),
            'jobs_10'           => (int) env('CREDIT_BADGE_JOBS_10', 20),
            'jobs_50'           => (int) env('CREDIT_BADGE_JOBS_50', 60),
            'highly_rated'      => (int) env('CREDIT_BADGE_HIGHLY_RATED', 30),
            'reliable'          => (int) env('CREDIT_BADGE_RELIABLE', 30),
            'repeat_hire'       => (int) env('CREDIT_BADGE_REPEAT_HIRE', 15),
            'veteran'           => (int) env('CREDIT_BADGE_VETERAN', 15),
        ],

        /*
            How long after applying a withdrawal still refunds.

            Beyond this window, "apply, get seen, withdraw" would be a free
            application. Within it, an honest misclick is not punished.
        */
        'withdraw_refund_minutes' => (int) env('CREDIT_WITHDRAW_REFUND_MINUTES', 60),
    ],

    /*
        Which build of the app the server expects to be talking to.

        There is no store to push an update through - the APK is handed out
        directly - so a tester can sit on a build from three fixes ago and
        report bugs that were fixed hours earlier, or hit an endpoint whose
        shape has changed. Neither side can tell, because nothing ever asked.

        Two numbers, on purpose:

        - `minimum` is the oldest build still allowed to run. Below it the app
          refuses to continue and sends the user to the download. Raise this
          only for a change that genuinely breaks an older client, because it
          locks people out until they install something.
        - `latest` is the newest build available. Between minimum and latest
          the app says an update exists and lets the user carry on. That is
          the setting for "please update", which is almost always what is
          actually meant.

        Both live in .env so a release does not need a deploy of this file.
    */
    'app' => [
        'minimum_version' => env('APP_MIN_VERSION', '1.0.0'),
        'latest_version'  => env('APP_LATEST_VERSION', '1.2.1'),
        'download_url'    => env('APP_DOWNLOAD_URL', 'https://kayaadmin.ucucite.tech/download'),

        /*
            Where /download actually sends people.

            Two settings rather than one, on purpose. `download_url` is the
            address compiled into the app and must never change, because the
            builds that need it most are the ones already installed. This is
            the target behind it - a Drive link, a GitHub release, anything -
            and changing it is an .env edit rather than a release.
        */
        'download_file_url' => env('APP_DOWNLOAD_FILE_URL'),

        /*
            The off switch for the update prompt.

            From 1.27.0 the app no longer installs anything itself: Update Now
            opens the download address outside the app (set APP_DOWNLOAD_FILE_URL
            to the Play Store listing once KAYA is on Play). Builds before
            1.27.0 still download the APK in the app, which Google Play forbids;
            APP_UPDATE_CHECK=false reports every client as current, so no
            prompt is shown at all.
        */
        'update_check' => filter_var(env('APP_UPDATE_CHECK', true), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
        KAYA Assistant: the first answer in a support thread.

        It goes to OmniRoute (the owner's own AI router, reached through a
        tunnel) and asks for the `kaya-chat` combo: Claude Sonnet 4.5 first,
        Gemini behind it, chosen there. When OmniRoute cannot be reached it
        asks Gemini directly with the matching key, and with neither it says
        a person will answer. The rules it keeps are in KayaAssistant and
        AssistantGuard; this is only where and how long.
    */
    'assistant' => [
        // The switch on the admin Settings page overrides this.
        'enabled'        => filter_var(env('ASSISTANT_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'url'            => env('OMNIROUTE_URL'),
        'key'            => env('OMNIROUTE_KEY'),
        'model'          => env('ASSISTANT_MODEL', 'kaya-chat'),
        // Gemini, asked directly when OmniRoute is down. The same key and
        // endpoint as matching.
        'fallback_model' => env('ASSISTANT_FALLBACK_MODEL', 'gemini-3.5-flash-lite'),
        'timeout'        => (int) env('ASSISTANT_TIMEOUT', 25),
        // Answers per account per day, so one person cannot run it all day.
        'daily_limit'    => (int) env('ASSISTANT_DAILY_LIMIT', 20),
        // How much of the thread it reads back.
        'history'        => 10,
        'max_reply'      => 1200,
        // How long it stays quiet after a person from KAYA has answered.
        'quiet_hours'    => 24,
        // The rest are set on the admin's KAYA Assistant page; these are the
        // starting values. Null knowledge and menu read the files in
        // resources/assistant.
        'greeting'       => 'Hi, I am KAYA Assistant. What do you need help with? Pick one below or type your question.',
        'knowledge'      => null,
        'menu'           => null,
        // The same issue picked by this many people in an hour suggests a known issue.
        'alert_after'    => 5,
    ],

    /*
    |---------------------------------------------------------------------
    | Skill matching
    |---------------------------------------------------------------------
    |
    | Two workers describing the same trade differently have to match, and
    | they cannot be listed in advance - somebody types a word nobody
    | anticipated and it still has to work. So a skill name is turned into
    | a vector once, when it is first saved, and two names are compared by
    | how close those vectors sit.
    |
    | Measured against the live API on 3 Oct 2026: gemini-embedding-001
    | returns 768 values when outputDimensionality asks for it, and the
    | body comes back as embedding.values.
    |
    | 768 and not the 3072 default: a vector is stored as JSON and the
    | cosine is computed in PHP, so four times the numbers is four times
    | the storage and four times the arithmetic, for no accuracy worth
    | having on a two word trade name.
    */

    /*
        How many rows the job feed and worker browse score per request.

        Both read every live row and ranked them in PHP on every request,
        which grows with the whole country's listings. They now take the
        boosted and newest jobs, and the most recently updated workers, up
        to this many, and rank only those.
    */
    'feed' => [
        'max_candidates' => (int) env('FEED_MAX_CANDIDATES', 500),

        // The newest this many rows of a post's comments, a worker's
        // applications and saved jobs: none of them came back bounded.
        'list_limit' => (int) env('LIST_LIMIT', 200),
    ],

    'matching' => [
        /*
            No key, no semantic matching - and nothing breaks.

            Every path falls back to SkillMatcher's string layers, which
            are what run offline and what explain themselves. The semantic
            layer is an improvement on top, never a dependency.
        */
        'embeddings_enabled' => filter_var(
            env('EMBEDDINGS_ENABLED', true),
            FILTER_VALIDATE_BOOLEAN,
        ),

        'api_key' => env('EMBEDDING_API_KEY'),

        /*
            Linking typed words to the catalogue (SkillLinker), with the same
            key. A text model, because meaning scores could not tell Tagalog
            apart. The model is a setting: when Google retires one (as it
            did 2.5-flash-lite), change this line, no release needed.
        */
        'linking_enabled' => filter_var(env('SKILL_LINKING_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // -lite: the free tier gives 3.5-flash only 20 requests a day per project.
        'link_model'      => env('SKILL_LINK_MODEL', 'gemini-3.5-flash-lite'),
        // Asked first, through OmniRoute; link_model above is the direct fallback.
        'link_combo'      => env('SKILL_LINK_COMBO', 'kaya-link'),
        // The prompt lists every skill, so a thinking model needs a while.
        'link_timeout'    => (int) env('SKILL_LINK_TIMEOUT', 40),

        // Pinned deliberately. A provider silently moving the model would
        // make every stored vector incomparable with every new one, and
        // the failure would be silent - scores quietly going wrong.
        'model' => env('EMBEDDING_MODEL', 'gemini-embedding-001'),

        'endpoint' => env(
            'EMBEDDING_ENDPOINT',
            'https://generativelanguage.googleapis.com/v1beta/models',
        ),

        'dimensions' => (int) env('EMBEDDING_DIMENSIONS', 768),

        /*
            How Gemini is asked, measured on live 22 Nov 2026 on the twelve
            KAYA pairs: plain, "tubero" and "Plumbing" scored 0.55 and only 5 of
            12 same-meaning pairs cleared the different-trade pairs. Told the
            vectors are for comparing meaning, with a line saying these are
            Philippine job skills, all 12 did (0.961-0.987 against at most
            0.911). Changing either makes new vectors that cannot be compared
            with old ones, so they are stored under their own label (see
            Embeddings::model) and kaya:embed-skills fills them.
        */
        'task_type' => env('EMBEDDING_TASK_TYPE', 'SEMANTIC_SIMILARITY'),
        'context'   => env('EMBEDDING_CONTEXT', 'Job skill or trade in the Philippines: '),
        /*
            The backup model, through OmniRoute, stored beside Gemini's.

            Gemini stays the main one. When Gemini has no vector for a word
            (its limit was hit, or it was down when the word was saved) the
            pair is compared on this model's vectors instead - never one
            model against the other. Its scores sit on a different scale, so
            backup_similarity_threshold is this model's own "close enough",
            measured with kaya:embedding-test on KAYA's own pairs (0.62 on 10 Nov 2026:
            the highest "must not match" pair was tubero / karpintero at 0.614).
        */
        'backup_model' => env('EMBEDDING_BACKUP_MODEL', 'jina-ai/jina-embeddings-v5-text-small'),
        'backup_similarity_threshold' => (float) env('EMBEDDING_BACKUP_THRESHOLD', 0.62),

        /*
            The second backup, tried when Jina has no vector: Voyage, a
            different company, so one provider's outage does not take both.
            It refuses a dimensions setting and answers 1024 numbers, which
            is fine: pairs are only ever compared within one model.
            Threshold measured on kaya:embedding-test's pairs on 19 Nov 2026:
            0.44, the highest "must not match" pair being Plumbing / Carpentry
            and Welding / Cooking at 0.429; 8 of 12 "should match" pairs clear
            it. Without a payment method on the Voyage account it allows only
            3 requests a minute, and a 429 rests it like any other model.
        */
        'backup2_model' => env('EMBEDDING_BACKUP2_MODEL', 'voyage-ai/voyage-multilingual-2'),
        'backup2_similarity_threshold' => (float) env('EMBEDDING_BACKUP2_THRESHOLD', 0.44),

        // A model that failed is skipped for this long: quota, then anything else.
        'rest_minutes_quota' => (int) env('EMBEDDING_REST_QUOTA_MINUTES', 60),
        'rest_minutes_error' => (int) env('EMBEDDING_REST_ERROR_MINUTES', 5),

        /*
            Two seconds, on a save the user is already waiting through.

            Short on purpose. A new skill has to match immediately or the
            feature looks broken to the person who just typed it, so the
            call happens while they wait - but a slow provider must never
            be able to hold up saving a profile. Past the timeout the
            vector is left null and kaya:embed-skills picks it up later;
            the save itself always succeeds.
        */
        'timeout_seconds' => (int) env('EMBEDDING_TIMEOUT', 2),

        /*
            How close two names have to sit to count as the same skill.

            Needs tuning against real pairs, including the ones that must
            NOT match: a carpenter is not a plumber. Starting at 0.80,
            which is conservative - it will miss some true pairs before it
            invents a false one, and a missed match costs less than a
            wrong one.
        */
        // Only for a pair the System has not read yet (SkillPair). 0.94 was
        // measured on trades far apart; on live 25 Nov it connected 107 pairs,
        // many of them wrong, up to "Maintenance / Repair" at 0.9727. The four
        // above that were right. The plain vectors needed 0.80.
        'similarity_threshold' => (float) env('EMBEDDING_THRESHOLD', filled(env('EMBEDDING_TASK_TYPE', 'SEMANTIC_SIMILARITY')) ? 0.973 : 0.80),

        // Close enough to be worth reading. Right pairs were found down to
        // 0.938 ("Laba at Plantsa / Weekly laundry").
        'pair_floor' => (float) env('EMBEDDING_PAIR_FLOOR', 0.92),

        // A semantic match is real but inferred, so it scores below an id
        // or a shared stem. See SkillMatcher.
        'semantic_confidence' => (float) env('EMBEDDING_CONFIDENCE', 0.85),

        /*
            What people call the trade, to the word the catalogue uses.

            A post titled "tubero" said plumbing to every reader and to
            nothing in matching, which only read the trade and skills picked
            on the form. These are read from a job's title (TitleTrades) and
            from a skill a worker typed in their own words. The right-hand
            side is compared to category and skill names, so a word whose
            trade is not in the catalogue simply finds nothing.

            Tagalog first, then the English for the person, because an
            English title says "plumber" while the catalogue says
            "Plumbing". Admin-confirmed synonyms (skill_aliases) still apply
            on top of this.
        */
        'trade_words' => [
            'tubero' => 'plumbing', 'tubera' => 'plumbing', 'plomero' => 'plumbing',
            'plumber' => 'plumbing',
            'elektrisyan' => 'electrical', 'elektrisista' => 'electrical',
            'electrician' => 'electrical', 'kuryente' => 'electrical',
            'pintor' => 'painting', 'pintura' => 'painting', 'painter' => 'painting',
            'karpintero' => 'carpentry', 'karpentero' => 'carpentry',
            'anluwage' => 'carpentry', 'carpenter' => 'carpentry',
            'mason' => 'masonry', 'kantero' => 'masonry', 'masonero' => 'masonry',
            'welder' => 'welding', 'hinang' => 'welding', 'manghihinang' => 'welding',
            'bubong' => 'roofing', 'roofer' => 'roofing',
            'hardinero' => 'landscaping', 'hardin' => 'landscaping', 'gardener' => 'landscaping',
            'tagalinis' => 'cleaning', 'linis' => 'cleaning', 'maglinis' => 'cleaning',
            'cleaner' => 'cleaning', 'kasambahay' => 'cleaning',
            'mekaniko' => 'automotive', 'mechanic' => 'automotive',
            'aircon' => 'hvac', 'aircondition' => 'hvac',
            'kargador' => 'moving', 'hakot' => 'moving', 'lipat' => 'moving', 'mover' => 'moving',
            'rider' => 'delivery', 'padala' => 'delivery',
            'anay' => 'pest control', 'peste' => 'pest control',
            'drayber' => 'driving', 'tsuper' => 'driving', 'driver' => 'driving',
            'labandera' => 'laundry', 'labandero' => 'laundry',
            'yaya' => 'childcare',
            'kusinero' => 'cooking', 'kusinera' => 'cooking', 'cook' => 'cooking',
            'mananahi' => 'sewing', 'sastre' => 'sewing', 'modista' => 'sewing',
            'barbero' => 'barber',
        ],
    ],

];
