<?php

use App\Http\Controllers\Api\BrandBriefFormController;
use App\Http\Controllers\Api\BriefSubmissionController;
use App\Http\Controllers\Api\ClientBriefController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\Intake\LeadIntakeController;
use App\Http\Controllers\Api\LeadController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\Service\ServiceAfterCallController;
use App\Http\Controllers\Api\Service\ServiceDataController;
use App\Http\Controllers\Api\Service\ServiceEventController;
use App\Http\Controllers\Api\Service\ServiceLeadController;
use App\Http\Controllers\Api\Service\ServiceLeadStatsController;
use App\Http\Controllers\Api\Service\ServiceSalesTeamController;
use App\Http\Controllers\Api\Service\ServiceSocialChatController;
use App\Http\Controllers\Api\Service\ServiceSocialController;
use App\Http\Controllers\Api\Service\ServiceTrelloController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\Webhooks\MetaWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// Orbit brief form submissions (Bearer / X-Orbit-Api-Key)
Route::middleware('orbit.brief.api')->prefix('v1')->group(function () {
    Route::get('clients/{client}/brief-forms', [ClientBriefController::class, 'index'])
        ->whereNumber('client')
        ->name('api.clients.brief-forms.index');
    Route::get('sales/{sale}/client-brief-forms', [ClientBriefController::class, 'indexForLegacySale'])
        ->whereNumber('sale')
        ->name('api.sales.client-brief-forms.index');
    Route::get('clients/{client}/brief-submissions/{submission}/files/{file}', [ClientBriefController::class, 'downloadAttachment'])
        ->whereNumber(['client', 'submission', 'file'])
        ->name('api.clients.brief-files.download');
    Route::get('clients/{client}/brief-forms/{form}/document', [ClientBriefController::class, 'downloadDocument'])
        ->whereNumber(['client', 'form'])
        ->name('api.clients.brief-documents.download');
    Route::get('brand-brief-forms/resolve', [BrandBriefFormController::class, 'resolve']);
    Route::get('brand-brief-forms/{form}/schema', [BrandBriefFormController::class, 'schema'])
        ->whereNumber('form');
    Route::get('sales/{sale}/brief-submission', [BriefSubmissionController::class, 'showForSale']);
    Route::get('sales/{sale}/brief-submissions/{briefType}', [BriefSubmissionController::class, 'show'])
        ->where('briefType', '[a-z0-9_-]+');
    Route::post('sales/{sale}/brief-submissions', [BriefSubmissionController::class, 'store']);
    Route::post('sales/{sale}/brief-upload', [BriefSubmissionController::class, 'upload']);
});

// CompanyOS hub — read-only service API (X-Service-Key). See docs/companyos-service-api.md
Route::middleware(['service.key', 'throttle:120,1'])->prefix('v1/service')->group(function () {
    Route::get('summary', [ServiceDataController::class, 'summary']);
    Route::get('sales', [ServiceDataController::class, 'sales']);
    Route::get('leads', [ServiceDataController::class, 'leads']);
    Route::get('leads/stats', ServiceLeadStatsController::class);
    Route::get('leads/{lead}', [ServiceLeadController::class, 'show'])->whereNumber('lead');
    Route::get('invoices', [ServiceDataController::class, 'invoices']);
    Route::get('expenses', [ServiceDataController::class, 'expenses']);
    Route::get('users', [ServiceDataController::class, 'users']);
    Route::get('brands', [ServiceDataController::class, 'brands']);
    Route::get('sales-team', ServiceSalesTeamController::class);
    Route::get('lead-activities', [ServiceAfterCallController::class, 'activities']);
    Route::get('suggestions/outbox', [ServiceAfterCallController::class, 'outbox']);
    Route::get('events', [ServiceEventController::class, 'index']);
    Route::get('social-messages', [ServiceSocialController::class, 'messages']);
    Route::get('social-chats/pending', [ServiceSocialChatController::class, 'pending']);
    Route::get('social-chats/outbox', [ServiceSocialChatController::class, 'outbox']);
    Route::get('trello/boards', [ServiceTrelloController::class, 'boards']);
    Route::get('trello/boards/{boardId}', [ServiceTrelloController::class, 'board']);
    Route::get('trello/search', [ServiceTrelloController::class, 'search']);
});

// Meta webhook (Messenger + Instagram). Signed by Meta; see docs/meta-webhook.md
Route::withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class.':api')->prefix('v1/webhooks')->group(function () {
    Route::get('meta', [MetaWebhookController::class, 'verify']);
    Route::post('meta', [MetaWebhookController::class, 'receive']);
});

// Brand websites → CRM: form leads (X-Brand-Key per brand). See docs/lead-intake.md
Route::middleware('throttle:60,1')->post('v1/intake/lead', [LeadIntakeController::class, 'store']);

// CompanyOS approved agent actions — separate key (COMPANYOS_ACTION_KEY). Every call is audited in CompanyOS.
Route::middleware(['service.key:action', 'throttle:60,1'])->prefix('v1/service/actions')->group(function () {
    Route::post('leads/{lead}/activity', [ServiceLeadController::class, 'addActivity'])->whereNumber('lead');
    Route::post('leads/{lead}/ai-insight', [ServiceLeadController::class, 'aiInsight'])->whereNumber('lead');
    Route::post('leads/{lead}/assign', [ServiceLeadController::class, 'assign'])->whereNumber('lead');
    Route::post('leads/{lead}/suggestions', [ServiceAfterCallController::class, 'storeSuggestion'])->whereNumber('lead');
    Route::post('suggestions/{suggestion}/email-result', [ServiceAfterCallController::class, 'emailResult'])->whereNumber('suggestion');
    Route::post('leads', [ServiceLeadController::class, 'storeFromEmail']);
    Route::post('social-accounts', [ServiceSocialChatController::class, 'setAccounts']);
    Route::post('social-chats/{chat}/draft', [ServiceSocialChatController::class, 'storeDraft'])->whereNumber('chat');
    Route::post('social-chats/{chat}/send-result', [ServiceSocialChatController::class, 'sendResult'])->whereNumber('chat');
});

// Public API - no token required
Route::prefix('v1')->group(function () {
    // Teams - read only
    Route::get('teams', [TeamController::class, 'index']);
    Route::get('teams/{team}', [TeamController::class, 'show']);

    // Roles - dropdown
    Route::get('roles', [RoleController::class, 'index']);

    // Companies - dropdown
    Route::get('companies', [CompanyController::class, 'index']);

    // User registration - public
    Route::post('users', [UserController::class, 'store']);
});

// Protected API - token required
// Admin tokens only: these can edit any user (role included) and read every lead
Route::middleware(['auth:sanctum', 'role:Admin'])->prefix('v1')->group(function () {

    // Teams CRUD
    Route::post('teams', [TeamController::class, 'store']);
    Route::put('teams/{team}', [TeamController::class, 'update']);
    Route::patch('teams/{team}', [TeamController::class, 'update']);
    Route::delete('teams/{team}', [TeamController::class, 'destroy']);

    // Users CRUD
    Route::get('users', [UserController::class, 'index']);
    Route::get('users/{user}', [UserController::class, 'show']);
    Route::put('users/{user}', [UserController::class, 'update']);
    Route::patch('users/{user}', [UserController::class, 'update']);
    Route::delete('users/{user}', [UserController::class, 'destroy']);

    // Leads CRUD
    Route::get('leads', [LeadController::class, 'index']);
    Route::post('leads', [LeadController::class, 'store']);
    Route::get('leads/{lead}', [LeadController::class, 'show']);
    Route::put('leads/{lead}', [LeadController::class, 'update']);
    Route::patch('leads/{lead}', [LeadController::class, 'update']);
    Route::delete('leads/{lead}', [LeadController::class, 'destroy']);
    Route::patch('leads/{lead}/assign', [LeadController::class, 'assign']);
});
