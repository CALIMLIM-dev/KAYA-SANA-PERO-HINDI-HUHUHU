<?php

use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminTeamController;
use App\Http\Controllers\Admin\AnnouncementController;
use App\Http\Controllers\Admin\PulseController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\CommunityController as AdminCommunityController;
use App\Http\Controllers\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Admin\CreditController as AdminCreditController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\JobController as AdminJobController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Admin\AnalyticsController;
use App\Http\Controllers\Admin\ReportExportController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SupportController as AdminSupportController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\Admin\VerificationController;
use App\Http\Controllers\LegalController;
use Illuminate\Support\Facades\Route;

// Redirect root to admin login
Route::get('/', fn () => redirect()->route('admin.login'));

// Public legal pages. These have to resolve for the Google sign-in consent
// screen, which links to them by URL — see LegalController.
Route::get('/terms', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('/privacy', [LegalController::class, 'privacy'])->name('legal.privacy');
// Google Play asks for this address: how to delete an account without the app.
Route::get('/delete-account', [LegalController::class, 'deleteAccount'])->name('legal.delete-account');

// Fallback login route (Laravel's default redirect)
Route::get('/login', fn () => redirect()->route('admin.login'))->name('login');

Route::prefix('admin')->name('admin.')->group(function () {

    // Public — login
    Route::get('/login', [AdminAuthController::class, 'showLogin'])->name('login');
    // Ten a minute per email and address, like the API's sign-in. This
    // account can read government IDs; it was the one door with no lock
    // on guessing.
    Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:auth');

    // Protected — everything else
    Route::middleware(['auth', 'admin.web'])->group(function () {
        Route::post('/logout', [AdminAuthController::class, 'logout'])->name('logout');

        // Any admin, and the only page open to one who has not yet replaced
        // a password somebody else generated (see EnsureUserIsAdminWeb).
        Route::get('/password', [\App\Http\Controllers\Admin\AdminPasswordController::class, 'edit'])->name('password.edit');
        Route::post('/password', [\App\Http\Controllers\Admin\AdminPasswordController::class, 'update'])->name('password.update');

        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::get('/pulse', [PulseController::class, 'index'])->name('pulse');

        /*
            Each block is gated on the ability it needs, on the route rather
            than inside the controller - a page added to a group is covered by
            the line that registers it. See App\Enums\AdminRole.
        */
        Route::middleware('admin.can:users')->group(function () {
        Route::get('/users', [UserManagementController::class, 'index'])->name('users.index');
        Route::get('/users/{user}', [UserManagementController::class, 'show'])->name('users.show');
        // Certificate and licence scans, streamed rather than linked - see the
        // controller for why asset('storage/...') was the wrong shape.
        Route::get('/users/{user}/document/{kind}/{id}', [UserManagementController::class, 'document'])
            ->whereIn('kind', ['certification', 'licence'])
            ->whereNumber('id')
            ->name('users.document');
        });

        // Reading an account and closing it are different keys: a support
        // agent looks people up all day and suspends nobody.
        Route::middleware('admin.can:suspend')->group(function () {
        Route::post('/users/{user}/suspend', [UserManagementController::class, 'suspend'])->name('users.suspend');
        Route::post('/users/{user}/activate', [UserManagementController::class, 'activate'])->name('users.activate');
        });

        // For good: job posts that are not real. Accounts are not deleted
        // from the panel; their owner deletes them in the app.
        Route::middleware('admin.can:destroy')->group(function () {
            Route::post('/jobs/{job}/delete', [AdminJobController::class, 'destroy'])->name('jobs.destroy');
        });

        Route::middleware('admin.can:verify')->group(function () {
        Route::get('/verifications', [VerificationController::class, 'index'])->name('verifications.index');
        Route::get('/verifications/{verification}', [VerificationController::class, 'show'])->name('verifications.show');
        // Government IDs moved to private storage, so the panel can no longer
        // link straight at /storage/... — it streams them through here instead.
        Route::get('/verifications/{verification}/document/{side}', [VerificationController::class, 'document'])
            ->whereIn('side', ['front', 'back', 'selfie'])
            ->name('verifications.document');
        Route::post('/verifications/{verification}/approve', [VerificationController::class, 'approve'])->name('verifications.approve');
        Route::post('/verifications/{verification}/reject', [VerificationController::class, 'reject'])->name('verifications.reject');
        });

        Route::get("/analytics", [AnalyticsController::class, "index"])->name("analytics.index");
        // What is lacking where: the map, any place, any trade.
        Route::get('/supply-demand', [\App\Http\Controllers\Admin\SupplyDemandController::class, 'index'])->name('supply.index');
        Route::get('/supply-demand/export', [\App\Http\Controllers\Admin\SupplyDemandController::class, 'export'])->name('supply.export');

        // Report generation. Separate from /reports, which is the moderation
        // queue for abuse reports — a different feature that happens to share
        // the word.
        Route::prefix('exports')->name('exports.')->group(function () {
            Route::get('/', [ReportExportController::class, 'index'])->name('index');
            Route::get('/users', [ReportExportController::class, 'users'])->name('users');
            Route::get('/jobs', [ReportExportController::class, 'jobs'])->name('jobs');
            Route::get('/applicants', [ReportExportController::class, 'applicants'])->name('applicants');
            Route::get('/hires', [ReportExportController::class, 'hires'])->name('hires');
            Route::get('/verifications', [ReportExportController::class, 'verifications'])->name('verifications');
            Route::get('/top-workers', [ReportExportController::class, 'topWorkers'])->name('top-workers');
            Route::get('/skill-demand', [ReportExportController::class, 'skillDemand'])->name('skill-demand');
            Route::get('/categories', [ReportExportController::class, 'categories'])->name('categories');
        });

        Route::middleware('admin.can:support')->group(function () {
        Route::get('/support', [AdminSupportController::class, 'index'])->name('support.index');
        // Message someone from their account or offense page: their thread, opened if new.
        Route::get('/support/user/{user}', [AdminSupportController::class, 'forUser'])->name('support.user');
        // KAYA Assistant on or off: a platform switch, not a support one.
        Route::post('/support-assistant', [AdminSupportController::class, 'toggleAssistant'])
            ->name('support.assistant')->middleware('admin.can:platform');

        // KAYA Assistant and the Safety Check: one page each, platform admins.
        Route::middleware('admin.can:platform')->group(function () {
            $a = \App\Http\Controllers\Admin\AssistantController::class;
            Route::get('/assistant', [$a, 'index'])->name('assistant.index');
            Route::post('/assistant/toggle', [$a, 'toggle'])->name('assistant.toggle');
            Route::post('/assistant/settings', [$a, 'saveSettings'])->name('assistant.settings');
            Route::post('/assistant/knowledge', [$a, 'saveKnowledge'])->name('assistant.knowledge');
            Route::post('/assistant/menu', [$a, 'saveMenu'])->name('assistant.menu');
            Route::post('/assistant/issues', [$a, 'postIssue'])->name('assistant.issues.post');
            Route::post('/assistant/issues/draft', [$a, 'draftIssue'])->name('assistant.issues.draft');
            Route::post('/assistant/issues/{issue}/end', [$a, 'endIssue'])->name('assistant.issues.end');
            Route::post('/assistant/answers/{feedback}/teach', [$a, 'teach'])->name('assistant.teach');
            Route::post('/assistant/lessons/{lesson}/forget', [$a, 'forgetLesson'])->name('assistant.lessons.forget');

            $s = \App\Http\Controllers\Admin\SafetyController::class;
            Route::get('/safety', [$s, 'index'])->name('safety.index');
            Route::post('/safety/settings', [$s, 'saveSettings'])->name('safety.settings');
            Route::post('/safety/words', [$s, 'saveWords'])->name('safety.words');
            Route::post('/safety/try', [$s, 'tryMessage'])->name('safety.try');
        });
        Route::get('/support/{thread}', [AdminSupportController::class, 'show'])->name('support.show');
        Route::get('/support/{thread}/since', [AdminSupportController::class, 'since'])->name('support.since');
        Route::post('/support/{thread}/reply', [AdminSupportController::class, 'reply'])->name('support.reply');
        Route::post('/support/{thread}/take', [AdminSupportController::class, 'take'])->name('support.take');
        Route::post('/support/{thread}/hand-back', [AdminSupportController::class, 'handBack'])->name('support.handback');
        Route::post('/support/{thread}/put-back', [AdminSupportController::class, 'putBack'])->name('support.putback');
        Route::post('/support-next', [AdminSupportController::class, 'takeNext'])->name('support.next');
        // Something's Broken reports from the app.
        Route::get('/bugs', [\App\Http\Controllers\Admin\BugReportController::class, 'index'])->name('bugs.index');
        Route::get('/bugs/{bug}/screenshot', [\App\Http\Controllers\Admin\BugReportController::class, 'screenshot'])->name('bugs.screenshot');
        Route::post('/bugs/{bug}/fix', [\App\Http\Controllers\Admin\BugReportController::class, 'fix'])->name('bugs.fix');
        Route::post('/support-available', [AdminSupportController::class, 'toggleAvailable'])->name('support.available');
        Route::post('/support-feedback/{feedback}/dismiss', [AdminSupportController::class, 'dismissFeedback'])->name('support.feedback.dismiss');
        Route::post('/support/{thread}/close', [AdminSupportController::class, 'close'])->name('support.close');
        });

        Route::middleware('admin.can:content')->group(function () {
        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        // The AI safety check on or off: a platform switch.
        Route::post('/safety-check', [ReportController::class, 'toggleSafetyCheck'])
            ->name('reports.safety')->middleware('admin.can:platform');
        Route::get('/reports/{report}', [ReportController::class, 'show'])->name('reports.show');
        Route::post('/reports/{report}/resolve', [ReportController::class, 'resolve'])->name('reports.resolve');
        Route::get('/reports/{report}/evidence/{index}', [ReportController::class, 'evidence'])
            ->whereNumber('index')->name('reports.evidence');
        Route::get('/reports/{report}/reply-evidence/{index}', [ReportController::class, 'replyEvidence'])
            ->whereNumber('index')->name('reports.reply-evidence');
        Route::get('/reports/{report}/proof/{side}/{index}', [ReportController::class, 'proof'])
            ->whereIn('side', ['worker', 'employer'])->whereNumber('index')->name('reports.proof');

        // Offenses and review requests ("strikes" in the code).
        Route::get('/strikes', [\App\Http\Controllers\Admin\StrikeController::class, 'index'])->name('strikes.index');
        Route::get('/strikes/{strike}', [\App\Http\Controllers\Admin\StrikeController::class, 'show'])->name('strikes.show');
        Route::get('/strikes/{strike}/appeal-evidence/{index}', [\App\Http\Controllers\Admin\StrikeController::class, 'appealEvidence'])
            ->whereNumber('index')->name('strikes.appeal-evidence');
        Route::post('/strikes/{strike}/appeal', [\App\Http\Controllers\Admin\StrikeController::class, 'decideAppeal'])->name('strikes.appeal');
        Route::post('/strikes/{strike}/remove', [\App\Http\Controllers\Admin\StrikeController::class, 'remove'])->name('strikes.remove');

        Route::get('/jobs', [AdminJobController::class, 'index'])->name('jobs.index');
        Route::get('/jobs/{job}', [AdminJobController::class, 'show'])->name('jobs.show');
        Route::post('/jobs/{job}/close', [AdminJobController::class, 'close'])->name('jobs.close');
        });

        Route::get('/credits', [AdminCreditController::class, 'index'])->name('credits.index')
            ->middleware('admin.can:finance');
        Route::post('/credits/adjust', [AdminCreditController::class, 'adjust'])->name('credits.adjust')
            ->middleware('admin.can:finance.adjust');

        // Top-ups: the GCash ones to check against the GCash history.
        Route::middleware('admin.can:finance')->group(function () {
            Route::get('/payments', [\App\Http\Controllers\Admin\PaymentController::class, 'index'])->name('payments.index');
            Route::get('/payments/export', [\App\Http\Controllers\Admin\PaymentController::class, 'export'])->name('payments.export');
            Route::get('/payments/{payment}', [\App\Http\Controllers\Admin\PaymentController::class, 'show'])->name('payments.show');
            Route::get('/payments/{payment}/proof', [\App\Http\Controllers\Admin\PaymentController::class, 'proof'])->name('payments.proof');
            // Not Received moves Barya, so the controller also asks for finance.adjust.
            Route::post('/payments/{payment}/check', [\App\Http\Controllers\Admin\PaymentController::class, 'check'])->name('payments.check');
        });
        Route::post('/payments-settings', [\App\Http\Controllers\Admin\PaymentController::class, 'settings'])->name('payments.settings')
            ->middleware('admin.can:finance.adjust');

        // Adding and renaming. What removes or hides something is below.
        Route::middleware('admin.can:catalogue')->group(function () {
        Route::get('/categories', [AdminCategoryController::class, 'index'])->name('categories.index');
        Route::post('/categories', [AdminCategoryController::class, 'store'])->name('categories.store');
        Route::post('/categories/{category}', [AdminCategoryController::class, 'update'])->name('categories.update');
        Route::post('/categories/{category}/skills', [AdminCategoryController::class, 'storeSkill'])->name('categories.skills.store');
        Route::post('/skills/{skill}', [AdminCategoryController::class, 'updateSkill'])->name('skills.update');
        Route::post('/skill-aliases', [AdminCategoryController::class, 'storeAlias'])->name('skill-aliases.store');
        Route::post('/skill-aliases/{alias}/delete', [AdminCategoryController::class, 'destroyAlias'])->name('skill-aliases.destroy');
        Route::post('/skill-links/unlink', [AdminCategoryController::class, 'unlinkWord'])->name('skill-links.unlink');
        Route::post('/skill-pairs/{pair}/unlink', [AdminCategoryController::class, 'unlinkPair'])->name('skill-pairs.unlink');
        Route::post('/skill-links/mark', [AdminCategoryController::class, 'markWord'])->name('skill-links.mark');
        });

        Route::middleware('admin.can:catalogue.destroy')->group(function () {
        Route::post('/categories/{category}/toggle', [AdminCategoryController::class, 'toggle'])->name('categories.toggle');
        Route::post('/categories/{category}/merge', [AdminCategoryController::class, 'merge'])->name('categories.merge');
        Route::post('/categories/{category}/delete', [AdminCategoryController::class, 'destroy'])->name('categories.destroy');
        Route::post('/skills/{skill}/delete', [AdminCategoryController::class, 'destroySkill'])->name('skills.destroy');
        });

        Route::middleware('admin.can:content')->group(function () {
        Route::get('/community', [AdminCommunityController::class, 'index'])->name('community.index');
        Route::post('/community/{post}/remove', [AdminCommunityController::class, 'remove'])->name('community.remove');
        Route::post('/community/{post}/approve', [AdminCommunityController::class, 'approve'])->name('community.approve');
        Route::post('/community/{post}/reject', [AdminCommunityController::class, 'reject'])->name('community.reject');
        Route::post('/community/comments/{comment}/remove', [AdminCommunityController::class, 'removeComment'])->name('community.comment.remove');

        Route::get('/reviews', [AdminReviewController::class, 'index'])->name('reviews.index');
        Route::post('/reviews/{id}/hide', [AdminReviewController::class, 'hide'])->whereNumber('id')->name('reviews.hide');
        Route::post('/reviews/{id}/restore', [AdminReviewController::class, 'restore'])->whereNumber('id')->name('reviews.restore');
        });

        Route::middleware('admin.can:platform')->group(function () {
            Route::get('/announcements', [AnnouncementController::class, 'index'])->name('announcements.index');
            Route::post('/announcements', [AnnouncementController::class, 'send'])->name('announcements.send');

            // The photo banners on the home screen.
            Route::get('/banners', [\App\Http\Controllers\Admin\BannerController::class, 'index'])->name('banners.index');
            Route::post('/banners', [\App\Http\Controllers\Admin\BannerController::class, 'store'])->name('banners.store');
            Route::post('/banners/{banner}/toggle', [\App\Http\Controllers\Admin\BannerController::class, 'toggle'])->name('banners.toggle');
            Route::delete('/banners/{banner}', [\App\Http\Controllers\Admin\BannerController::class, 'destroy'])->name('banners.destroy');

            // The top-up packages: price, Barya, sale, and the features they open.
            Route::get('/packages', [\App\Http\Controllers\Admin\PackageController::class, 'index'])->name('packages.index');
            Route::post('/packages', [\App\Http\Controllers\Admin\PackageController::class, 'store'])->name('packages.store');
            Route::post('/packages/{package}', [\App\Http\Controllers\Admin\PackageController::class, 'update'])->name('packages.update');

            Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
            Route::post('/settings', [SettingsController::class, 'update'])->name('settings.update');
        });

        Route::get('/audit', [AuditController::class, 'index'])->name('audit.index')
            ->middleware('admin.can:audit');
        Route::get('/errors', [AuditController::class, 'errors'])->name('audit.errors')
            ->middleware('admin.can:audit');

        // Who the administrators are, and what each of them may do.
        Route::middleware('admin.can:admins')->group(function () {
            Route::get('/admins', [AdminTeamController::class, 'index'])->name('admins.index');
            Route::post('/admins', [AdminTeamController::class, 'store'])->name('admins.store');
            Route::post('/admins/{user}/role', [AdminTeamController::class, 'setRole'])->name('admins.role');
            Route::post('/admins/{user}/name', [AdminTeamController::class, 'rename'])->name('admins.rename');
            Route::post('/admins/{user}/remove', [AdminTeamController::class, 'remove'])->name('admins.remove');
        });
    });
});

/*
    Where the version dialog sends people.

    A stable URL the app can be built against, pointing at wherever the APK
    actually lives. That indirection is the whole point: the app has this
    address compiled in, and the one place you cannot fix a bad download link
    is a build that is already on somebody's phone. Repointing it is an .env
    change and a config:clear.

    Falls back to the admin login rather than a 404 - an out-of-date user
    following this link should land somewhere that exists, not on an error
    that looks like the server is broken.
*/
Route::get('/download', function () {
    $target = config('kaya.app.download_file_url');

    if (blank($target)) {
        return redirect()->route('admin.login')
            ->with('error', 'No download has been published yet.');
    }

    return redirect()->away($target);
})->name('app.download');
