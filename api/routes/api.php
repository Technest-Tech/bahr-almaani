<?php

use App\Http\Controllers\Api\V1\ActivityLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ClientAuthController;
use App\Http\Controllers\Api\V1\ClientController;
use App\Http\Controllers\Api\V1\ClientPortalController;
use App\Http\Controllers\Api\V1\DailyWordLogController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DocumentFontController;
use App\Http\Controllers\Api\V1\DocumentRequestController;
use App\Http\Controllers\Api\V1\FeedbackReportController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\LanguageController;
use App\Http\Controllers\Api\V1\LetterheadController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\NotificationPreferenceController;
use App\Http\Controllers\Api\V1\PortalController;
use App\Http\Controllers\Api\V1\PortalDocumentRequestController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\ProjectFileController;
use App\Http\Controllers\Api\V1\ProjectNoteController;
use App\Http\Controllers\Api\V1\PublicQuoteRequestController;
use App\Http\Controllers\Api\V1\QuoteRequestController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ReviewController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\UserLanguagePairController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:5,1');

    /*
     * M13 — the public website. No authentication: these four routes are what an
     * anonymous visitor reaches. Submission is throttled hard because it writes
     * files, and the lookup is throttled because the reference is the only secret.
     */
    Route::prefix('public')->group(function (): void {
        Route::get('/languages', [PublicQuoteRequestController::class, 'languages']);
        Route::get('/quote-requests/limits', [PublicQuoteRequestController::class, 'limits']);

        Route::post('/quote-requests', [PublicQuoteRequestController::class, 'store'])
            ->middleware('throttle:quote-submissions');

        Route::get('/quote-requests/{reference}', [PublicQuoteRequestController::class, 'show'])
            ->middleware('throttle:quote-lookups');
    });

    /*
     * M15 — the client's own area on the website. A separate guard on a separate
     * table (see config/auth.php): a client token can never reach the operations
     * app above, and a staff token can never reach anything below.
     */
    Route::prefix('client')->group(function (): void {
        Route::post('/auth/register', [ClientAuthController::class, 'register'])
            ->middleware('throttle:5,1');
        Route::post('/auth/login', [ClientAuthController::class, 'login'])
            ->middleware('throttle:5,1');

        Route::middleware(['auth:client', 'active'])->group(function (): void {
            Route::post('/auth/logout', [ClientAuthController::class, 'logout']);
            Route::get('/auth/me', [ClientAuthController::class, 'me']);
            Route::put('/auth/me', [ClientAuthController::class, 'updateProfile']);
            Route::put('/auth/me/password', [ClientAuthController::class, 'updatePassword']);

            Route::get('/overview', [ClientPortalController::class, 'overview']);
            Route::get('/projects', [ClientPortalController::class, 'projects']);
            // A new project from the client's own area — a draft the office publishes.
            // Writes files, so it shares the upload limiter.
            Route::post('/projects', [ClientPortalController::class, 'storeProject'])
                ->middleware('throttle:client-uploads');
            Route::get('/projects/{project}', [ClientPortalController::class, 'project']);
            Route::get('/projects/{project}/files/{file}/download', [ClientPortalController::class, 'downloadFile']);
            // Answering a document request, sending a file unasked, or adding pages to
            // their own unpublished draft. Throttled like every other route on the
            // site that puts bytes on our disk.
            Route::post('/projects/{project}/files', [ClientPortalController::class, 'uploadFile'])
                ->middleware('throttle:client-uploads');
            // Withdrawing their own upload — how "I sent the wrong photo" gets fixed.
            Route::delete('/projects/{project}/files/{file}', [ClientPortalController::class, 'destroyFile']);
            Route::get('/projects/{project}/final-files', [ClientPortalController::class, 'finalArchive']);
            Route::get('/invoices', [ClientPortalController::class, 'invoices']);
            Route::get('/invoices/{invoice}/download', [ClientPortalController::class, 'downloadInvoice']);
        });
    });

    Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
        // Auth
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::put('/auth/me/password', [AuthController::class, 'updatePassword']);

        // Lookups
        Route::get('/languages', [LanguageController::class, 'index']);

        // Team feedback — anyone signed in reports and follows their own;
        // feedback.manage sees everyone's and triages.
        Route::get('/feedback', [FeedbackReportController::class, 'index']);
        Route::post('/feedback', [FeedbackReportController::class, 'store'])->middleware('throttle:20,1');
        Route::middleware('permission:feedback.manage')->group(function (): void {
            Route::get('/feedback/export', [FeedbackReportController::class, 'export']);
            Route::patch('/feedback/{report}', [FeedbackReportController::class, 'update']);
            Route::delete('/feedback/{report}', [FeedbackReportController::class, 'destroy']);
        });
        Route::get('/feedback/{report}', [FeedbackReportController::class, 'show'])->whereNumber('report');
        Route::get('/feedback/{report}/attachments/{index}', [FeedbackReportController::class, 'attachment'])
            ->whereNumber(['report', 'index']);

        // Users & roles (M2)
        Route::middleware('permission:users.view|users.manage')->group(function (): void {
            Route::get('/users', [UserController::class, 'index']);
            Route::get('/users/{user}', [UserController::class, 'show']);
        });

        Route::middleware('permission:users.manage')->group(function (): void {
            Route::post('/users', [UserController::class, 'store']);
            Route::put('/users/{user}', [UserController::class, 'update']);
            Route::delete('/users/{user}', [UserController::class, 'destroy']);
            Route::put('/users/{user}/status', [UserController::class, 'updateStatus']);
            Route::get('/users/{user}/language-pairs', [UserLanguagePairController::class, 'index']);
            Route::put('/users/{user}/language-pairs', [UserLanguagePairController::class, 'sync']);
        });

        Route::middleware('permission:roles.manage')->group(function (): void {
            Route::get('/roles', [RoleController::class, 'index']);
            Route::get('/permissions', [RoleController::class, 'permissions']);
            Route::put('/roles/{role}/permissions', [RoleController::class, 'syncPermissions']);
        });

        // Clients (M3)
        Route::middleware('permission:clients.view|clients.manage')->group(function (): void {
            Route::get('/clients', [ClientController::class, 'index']);
            Route::get('/clients/{client}', [ClientController::class, 'show']);
            // The client file: history, page counts, invoices and quote requests.
            Route::get('/clients/{client}/overview', [ClientController::class, 'overview']);
        });

        Route::middleware('permission:clients.manage')->group(function (): void {
            Route::post('/clients', [ClientController::class, 'store']);
            Route::put('/clients/{client}', [ClientController::class, 'update']);
            Route::delete('/clients/{client}', [ClientController::class, 'destroy']);
            Route::delete('/clients/{client}/account', [ClientController::class, 'revokeAccount']);
        });

        // Projects (M3 + M5). `project.visible`: a PM reaches only their own
        // projects; the list is scoped the same way in ProjectController::index.
        Route::middleware(['permission:projects.view|projects.manage', 'project.visible'])->group(function (): void {
            Route::get('/projects', [ProjectController::class, 'index']);
            // Before {project}: "filter-options" must not be captured as an id.
            Route::get('/projects/filter-options', [ProjectController::class, 'filterOptions']);
            Route::get('/projects/{project}', [ProjectController::class, 'show']);
            Route::get('/projects/{project}/timeline', [ProjectController::class, 'timeline']);
            Route::get('/projects/{project}/notes', [ProjectNoteController::class, 'index']);
            Route::get('/projects/{project}/files/{file}/download', [ProjectFileController::class, 'download']);
            Route::get('/projects/{project}/final-file', [ProjectFileController::class, 'finalFile']);
            Route::get('/projects/{project}/final-files', [ProjectFileController::class, 'finalArchive']);
        });

        Route::middleware(['permission:projects.manage', 'project.visible'])->group(function (): void {
            Route::post('/projects', [ProjectController::class, 'store']);
            Route::put('/projects/{project}', [ProjectController::class, 'update']);
            // Only a project no translator ever claimed — see ProjectController::destroy.
            Route::delete('/projects/{project}', [ProjectController::class, 'destroy']);
            Route::post('/projects/{project}/publish', [ProjectController::class, 'publish']);
            Route::post('/projects/{project}/cancel', [ProjectController::class, 'cancel']);
            Route::post('/projects/{project}/archive', [ProjectController::class, 'archive']);
            Route::post('/projects/{project}/withdraw', [ProjectController::class, 'withdraw']);
            Route::post('/projects/{project}/files', [ProjectFileController::class, 'store']);
            Route::delete('/projects/{project}/files/{file}', [ProjectFileController::class, 'destroy']);
            Route::put('/projects/{project}/files/{file}/manual-count', [ProjectFileController::class, 'manualCount']);
            // A note to the translator working on the file (2026-11-25).
            Route::post('/projects/{project}/notes', [ProjectNoteController::class, 'store'])->middleware('throttle:30,1');

            // Asking the client for a missing document (identity papers and the like).
            Route::post('/projects/{project}/document-requests', [DocumentRequestController::class, 'store']);
            // Ask again — what arrived was the wrong document.
            Route::post(
                '/projects/{project}/document-requests/{documentRequest}/reopen',
                [DocumentRequestController::class, 'reopen'],
            );
            Route::delete(
                '/projects/{project}/document-requests/{documentRequest}',
                [DocumentRequestController::class, 'cancel'],
            );
            // A translator's ask that reached the office, passed on to the client.
            Route::post(
                '/projects/{project}/document-requests/{documentRequest}/forward',
                [DocumentRequestController::class, 'forward'],
            );
        });

        // Quote requests from the public site (M13)
        Route::middleware('permission:quotes.view|quotes.manage')->group(function (): void {
            Route::get('/quote-requests', [QuoteRequestController::class, 'index']);
            Route::get('/quote-requests/{quoteRequest}', [QuoteRequestController::class, 'show']);
            Route::get('/quote-requests/{quoteRequest}/files/{fileId}', [QuoteRequestController::class, 'downloadFile']);
        });

        Route::middleware('permission:quotes.manage')->group(function (): void {
            Route::put('/quote-requests/{quoteRequest}/status', [QuoteRequestController::class, 'updateStatus']);
            Route::post('/quote-requests/{quoteRequest}/respond', [QuoteRequestController::class, 'respond']);
            Route::delete('/quote-requests/{quoteRequest}', [QuoteRequestController::class, 'destroy']);
        });

        // Separate gate: this one creates a project and schedules translators.
        Route::middleware('permission:quotes.convert')->group(function (): void {
            Route::post('/quote-requests/{quoteRequest}/convert', [QuoteRequestController::class, 'convert']);
        });

        // Invoices — client billing (change request agreed 2026-09-05)
        Route::middleware('permission:invoices.view|invoices.manage')->group(function (): void {
            Route::get('/invoices', [InvoiceController::class, 'index']);
            // Before {invoice}: "billable" and "clients" must not be captured as an id.
            Route::get('/invoices/billable', [InvoiceController::class, 'billable']);
            Route::get('/invoices/clients', [InvoiceController::class, 'clients']);
            Route::get('/invoices/{invoice}', [InvoiceController::class, 'show']);
            Route::get('/invoices/{invoice}/download', [InvoiceController::class, 'download']);
        });

        Route::middleware('permission:invoices.manage')->group(function (): void {
            Route::post('/invoices', [InvoiceController::class, 'store']);
            // Correct an issued invoice. The number and issue date never change.
            Route::put('/invoices/{invoice}', [InvoiceController::class, 'update']);
        });

        // Review flow (M5)
        Route::middleware(['permission:projects.review', 'project.visible'])->group(function (): void {
            Route::post('/projects/{project}/review/open', [ReviewController::class, 'open']);
            Route::post('/projects/{project}/review/request-revision', [ReviewController::class, 'requestRevision']);
            Route::post('/projects/{project}/review/approve', [ReviewController::class, 'approve']);
            Route::post('/projects/{project}/merge/retry', [ReviewController::class, 'retryMerge']);

            // The page image the PM drags the seal on, for a delivered file. Costs a
            // conversion and a render, so it is throttled like the portal's.
            Route::get('/projects/{project}/files/{file}/stamp-surface', [ReviewController::class, 'stampSurface'])
                ->middleware('throttle:portal-previews');
            // That file rendered as approval would certify it — nothing is written.
            Route::post('/projects/{project}/files/{file}/preview', [ReviewController::class, 'preview'])
                ->middleware('throttle:portal-previews');
        });

        // Translator portal (M4)
        Route::middleware('permission:portal.access')->prefix('portal')->group(function (): void {
            Route::get('/queue', [PortalController::class, 'queue']);
            Route::post('/claim/{project}', [PortalController::class, 'claim'])
                ->middleware('throttle:10,1');
            Route::get('/current', [PortalController::class, 'current']);
            Route::post('/deliver', [PortalController::class, 'deliver']);
            // Correcting a delivery until the PM opens the review (docs/02 rule 6):
            // swap a wrong file, add a forgotten one, take out an extra one.
            Route::get('/deliveries', [PortalController::class, 'awaitingReview']);
            Route::post('/deliveries/{project}/files', [PortalController::class, 'amendDelivery']);
            Route::delete('/deliveries/{project}/files/{file}', [PortalController::class, 'removeDeliveredFile']);
            Route::get('/history', [PortalController::class, 'history']);
            Route::get('/files/{fileId}/download', [PortalController::class, 'downloadFile']);

            // Asking for a document the file needs (the holder's ID): it goes to
            // whoever uploaded the file — see PortalDocumentRequestController.
            Route::post('/document-requests', [PortalDocumentRequestController::class, 'store'])
                ->middleware('throttle:10,1');
            Route::delete('/document-requests/{documentRequest}', [PortalDocumentRequestController::class, 'cancel']);

            // Draft preview with a letterhead/stamp — never a certified file (see
            // PortalController::previewMerge). Named limiter, never inline.
            Route::get('/templates', [PortalController::class, 'templates']);
            Route::get('/templates/{letterhead}/asset', [PortalController::class, 'templateAsset']);
            Route::post('/preview', [PortalController::class, 'previewMerge'])
                ->middleware('throttle:portal-previews');

            // The page image the stamp is dragged onto. Same cost as a preview (a
            // Gotenberg conversion plus a ghostscript render), so the same limiter.
            Route::post('/stamp-surface', [PortalController::class, 'stampSurface'])
                ->middleware('throttle:portal-previews');

            // The translator's own daily word log — personal, no extra permission.
            Route::get('/daily-words', [DailyWordLogController::class, 'index']);
            Route::post('/daily-words', [DailyWordLogController::class, 'store']);
        });

        // Dashboard (M6)
        Route::middleware('permission:dashboard.view')->prefix('dashboard')->group(function (): void {
            Route::get('/summary', [DashboardController::class, 'summary']);
            Route::get('/throughput', [DashboardController::class, 'throughput']);
            Route::get('/workload', [DashboardController::class, 'workload']);
            Route::get('/late', [DashboardController::class, 'late']);
        });

        // Reports (M7)
        Route::prefix('reports')->group(function (): void {
            Route::middleware('permission:reports.export')->group(function (): void {
                Route::post('/export', [ReportController::class, 'export']);
                Route::get('/exports', [ReportController::class, 'exports']);
                Route::get('/exports/{export}/download', [ReportController::class, 'download']);
            });
            Route::get('/{type}', [ReportController::class, 'show'])
                ->middleware('permission:reports.view');
        });

        // The fonts the preview offers — the PM and the translator both open it.
        Route::get('/document-fonts', [DocumentFontController::class, 'names']);

        // Letterheads & stamps (M9)
        Route::middleware('permission:letterheads.view|letterheads.manage')->group(function (): void {
            Route::get('/letterheads', [LetterheadController::class, 'index']);
            Route::get('/letterheads/{letterhead}/asset', [LetterheadController::class, 'asset']);
        });

        Route::middleware('permission:letterheads.manage')->group(function (): void {
            Route::get('/fonts', [DocumentFontController::class, 'index']);
            Route::post('/fonts', [DocumentFontController::class, 'store']);
            Route::delete('/fonts/{font}', [DocumentFontController::class, 'destroy']);
            Route::post('/letterheads/{letterhead}/preview', [LetterheadController::class, 'preview']);
            Route::post('/letterheads', [LetterheadController::class, 'store']);
            Route::put('/letterheads/{letterhead}', [LetterheadController::class, 'update']);
            Route::delete('/letterheads/{letterhead}', [LetterheadController::class, 'destroy']);
        });

        // Activity log (M8)
        Route::get('/activity-log', [ActivityLogController::class, 'index'])
            ->middleware('permission:activity-log.view');

        // Notifications (M10)
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::put('/notifications/read', [NotificationController::class, 'markRead']);
        Route::put('/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::get('/notification-preferences', [NotificationPreferenceController::class, 'show']);
        Route::put('/notification-preferences', [NotificationPreferenceController::class, 'update']);
    });
});
