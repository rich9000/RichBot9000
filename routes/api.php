<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\ApiAuthController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\EventLogController;
use App\Http\Controllers\ContentController;
use App\Http\Controllers\AssistantFunctionController;
use App\Http\Controllers\Auth\RegisteredUserController;
//use App\Http\Controllers\ChatController;
use App\Http\Controllers\RoleController;

use App\Http\Controllers\ApiAssistantsController;
use App\Http\Controllers\OpenAiApiController;
use App\Http\Controllers\WebRTCController;
use App\Http\Controllers\BareWebsocketServerController;
use App\Http\Controllers\AdminStatusController;
use App\Http\Controllers\UsageController;
use App\Http\Controllers\TokenBudgetController;
use App\Http\Controllers\MailPortalController;
use App\Http\Controllers\SignalServerController;
use App\Http\Controllers\VideoUploadController;

use App\Http\Controllers\BambooHRProxyController;

use App\Http\Controllers\SmsVerificationController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\ApiFileController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\SmsController;
use App\Http\Controllers\PhoneNumberController;
use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\PageNoteController;
use App\Http\Controllers\SkillController;
use App\Http\Controllers\FeedController;
use App\Http\Controllers\OllamaStatusController;
use App\Http\Controllers\RemoteRichbotController;
use App\Http\Controllers\MediaTriggerController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\ToolController;
use App\Http\Controllers\ToolApprovalController;
use App\Http\Controllers\EasyModeController;
use App\Http\Controllers\TeleprompterController;
use App\Http\Controllers\PipelineController;
use App\Http\Controllers\StageController;
use App\Http\Controllers\AudioController;
use App\Http\Controllers\ModelController;
use App\Http\Controllers\FileBrowserController;
use App\Http\Controllers\FileChangeRequestController;
use App\Http\Controllers\CodingController;
use App\Http\Controllers\SqlRequestController;
use App\Http\Controllers\CliRequestController;
use App\Models\ScheduledCronbot;
use App\Http\Controllers\ScheduledCronbotController;
use App\Http\Controllers\QueueController;
use App\Http\Controllers\QueueWebhookController;
use App\Http\Controllers\ApiExecutorController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\ContactListController;
use App\Http\Controllers\TwilioVoiceController;
use App\Http\Middleware\TwilioVerify;
use App\Http\Middleware\ValidateTwilioRequest;
use App\Http\Controllers\AiEasyFormController;
use App\Http\Controllers\SurveyController;
use App\Http\Controllers\SurveyQuestionController;
use App\Http\Controllers\SurveyCampaignController;
use App\Http\Controllers\SurveyResponseController;
use App\Http\Controllers\SurveyTakeController;
use App\Http\Controllers\MeetingController;
use App\Http\Controllers\MeetingJoinController;
use App\Http\Controllers\PhoneTreeController;
use App\Http\Controllers\PhoneTreeNumberController;
use App\Http\Controllers\PhoneTreeMenuController;
use App\Http\Controllers\PhoneTreeOptionController;
use App\Http\Controllers\PhoneTreeWebsocketController;
use App\Http\Controllers\PhoneTreeCallController;
use App\Http\Controllers\PhoneTreeRecordingController;
use App\Http\Controllers\PhoneTreeTranscriptionController;
use App\Http\Controllers\AudioManagerController;
use App\Http\Controllers\DisplayController;
use App\Http\Controllers\PhoneTreeScriptController;
use App\Http\Controllers\ToolGroupController;
use App\Http\Controllers\ConversationPathController;
use App\Http\Controllers\ScriptController;
use App\Http\Controllers\ConversationPathCallController;
use App\Http\Controllers\OpenAIImageController;
use App\Http\Controllers\UserToolGroupController;
use App\Http\Controllers\MeCatalogController;
use App\Http\Controllers\AdminCatalogController;
use App\Http\Controllers\McpInboundController;
use App\Http\Controllers\McpOAuthController;
use App\Http\Controllers\McpServerController;



// Phone Tree Routes
Route::post('/voice/phone-tree/call', [TwilioVoiceController::class, 'handlePhoneTreeCall'])->middleware('twilio.verify')->name('phone-tree-call');
Route::post('/voice/phone-tree/{phoneTreeId}/call', [TwilioVoiceController::class, 'handlePhoneTreeCall'])->middleware('twilio.verify')->name('phone-tree-call-by-id');
Route::post('/voice/phone-tree/menu-response', [TwilioVoiceController::class, 'handlePhoneTreeMenuResponse'])->middleware('twilio.verify')->name('phone-tree-menu-response');
Route::post('/voice/phone-tree/menu/{callSid}/response', [TwilioVoiceController::class, 'handlePhoneTreeMenuResponseBySid'])->middleware('twilio.verify')->name('phone-tree-menu-response-by-id');
Route::post('/voice/phone-tree/timeout', [TwilioVoiceController::class, 'handlePhoneTreeTimeout'])->middleware('twilio.verify')->name('phone-tree-timeout');
Route::post('/voice/phone-tree/websocket/{callSid}', [TwilioVoiceController::class, 'handlePhoneTreeWebsocket'])->middleware('twilio.verify')->name('phone-tree-websocket');
Route::post('/voice/phone-tree/option', [TwilioVoiceController::class, 'handlePhoneTreeOption'])->middleware('twilio.verify')->name('phone-tree-option');
Route::post('/voice/phone-tree/menu/{callSid}', [TwilioVoiceController::class, 'handlePhoneTreeMenu'])->middleware('twilio.verify')->name('phone-tree-menu');


// Twilio Voice Routes - group them together
Route::prefix('voice')->middleware('twilio.verify')->group(function () {
    
    Route::post('/incoming', [TwilioVoiceController::class, 'handleCall'])->name('voice');
    Route::post('/websocket-call/{room}', [TwilioVoiceController::class, 'handleWebSocketCall'])->name('voice.websocket');
    Route::post('/menu-response', [TwilioVoiceController::class, 'handleMenuResponse'])->name('menu-response');
    Route::post('/recording', [TwilioVoiceController::class, 'handleRecording'])->name('handle-recording');
    Route::post('/transcription', [TwilioVoiceController::class, 'handleTranscription'])->name('handle-transcription');
    Route::post('/voicemail', [TwilioVoiceController::class, 'handleVoicemail'])->name('handle-voicemail');
    Route::post('/tech-support', [TwilioVoiceController::class, 'techSupportOptions'])->name('tech-support-options');
    Route::post('/recording-status', [TwilioVoiceController::class, 'recordingStatus'])->name('recording-status');
    Route::post('/stream-status', [TwilioVoiceController::class, 'streamStatus'])->name('stream-status');
    // Browser token route, not a Twilio webhook.
    Route::get('/token', [TwilioVoiceController::class, 'generateToken'])->middleware('auth:sanctum')->withoutMiddleware('twilio.verify')->name('voice.token');
});

Route::get('/displays/shared/{display}', [DisplayController::class, 'shared']);
Route::get('/display/{id}', [DisplayController::class, 'legacy']);

Route::get('/survey-take/{token}', [SurveyTakeController::class, 'show']);
Route::post('/survey-take/{token}', [SurveyTakeController::class, 'store']);
Route::get('/queues/hooks/{token}', [QueueWebhookController::class, 'show'])->middleware('throttle:60,1');
Route::post('/queues/hooks/{token}', [QueueWebhookController::class, 'store'])->middleware('throttle:60,1');
Route::get('/queues/hooks/{token}/items/{id}', [QueueWebhookController::class, 'item'])
    ->middleware('throttle:60,1')
    ->where('id', '[^/]+');

Route::get('/meetings/join/{token}', [MeetingJoinController::class, 'show']);
Route::post('/meetings/join/{token}/heartbeat', [MeetingJoinController::class, 'heartbeat']);
Route::post('/meetings/join/{token}/recordings', [MeetingJoinController::class, 'startRecording']);
Route::post('/meetings/join/{token}/recordings/{recording}/chunks', [MeetingJoinController::class, 'chunk']);

Route::middleware('auth:sanctum')->group(function () {


    Route::prefix('surveys')->group(function () {
        Route::get('/', [SurveyController::class, 'index']);
        Route::post('/', [SurveyController::class, 'store']);
        Route::get('/{survey}', [SurveyController::class, 'show']);
        Route::put('/{survey}', [SurveyController::class, 'update']);
        Route::delete('/{survey}', [SurveyController::class, 'destroy']);
        Route::post('/bulk-delete', [SurveyController::class, 'bulkDelete']);

        // Question routes
        Route::post('/{survey}/questions', [SurveyQuestionController::class, 'store']);
        Route::put('/{survey}/questions/{question}', [SurveyQuestionController::class, 'update']);
        Route::delete('/{survey}/questions/{question}', [SurveyQuestionController::class, 'destroy']);
        Route::post('/{survey}/questions/reorder', [SurveyQuestionController::class, 'updateOrder']);

        // Campaign routes
        Route::get('/{survey}/campaigns', [SurveyCampaignController::class, 'index']);
        Route::post('/{survey}/campaigns', [SurveyCampaignController::class, 'store']);
        Route::post('/{survey}/oneshot', [SurveyCampaignController::class, 'oneshot']);
    });

    // Standalone campaign routes
    Route::prefix('survey-campaigns')->group(function () {
        Route::get('/{campaign}', [SurveyCampaignController::class, 'show']);
        Route::put('/{campaign}', [SurveyCampaignController::class, 'update']);
        Route::post('/{campaign}/completion-run', [SurveyCampaignController::class, 'runCompletion']);
        Route::delete('/{campaign}', [SurveyCampaignController::class, 'destroy']);
        Route::get('/{campaign}/contacts', [SurveyCampaignController::class, 'getContacts']);
        Route::post('/{campaign}/contacts', [SurveyCampaignController::class, 'addContacts']);
        Route::delete('/{campaign}/contacts/{surveyContact}', [SurveyCampaignController::class, 'removeContact']);
        Route::post('/{campaign}/contacts/{surveyContact}/start-survey', [SurveyCampaignController::class, 'startSurvey']);
        Route::post('/{campaign}/contacts/{surveyContact}/take-link', [SurveyCampaignController::class, 'issueTakeLink']);
        Route::get('/{campaign}/responses', [SurveyResponseController::class, 'getResponses']);
    });

    Route::prefix('survey-responses')->group(function () {
        Route::get('/{response}', [SurveyResponseController::class, 'show']);
    });

    Route::get('/page-notes', [PageNoteController::class, 'index']);
    Route::post('/page-notes', [PageNoteController::class, 'store']);
    Route::get('/page-notes/{pageNote}', [PageNoteController::class, 'show']);
    Route::put('/page-notes/{pageNote}', [PageNoteController::class, 'update']);

    Route::get('/skills', [SkillController::class, 'index']);
    Route::post('/skills', [SkillController::class, 'store']);
    Route::get('/skills/{skill}', [SkillController::class, 'show']);
    Route::put('/skills/{skill}', [SkillController::class, 'update']);
    Route::get('/skill-groups', [SkillController::class, 'groups']);
    Route::post('/skill-groups', [SkillController::class, 'storeGroup']);
    Route::put('/skill-groups/{skillGroup}', [SkillController::class, 'updateGroup']);
    Route::get('/memories', [\App\Http\Controllers\MemoryController::class, 'index']);
    Route::post('/memories', [\App\Http\Controllers\MemoryController::class, 'store']);
    Route::put('/memories/{memory}', [\App\Http\Controllers\MemoryController::class, 'update']);
    Route::delete('/memories/{memory}', [\App\Http\Controllers\MemoryController::class, 'destroy']);

    Route::get('/displays', [DisplayController::class, 'index']);
    Route::get('/displays/named/{name}', [DisplayController::class, 'named']);
    Route::get('/displays/{display}', [DisplayController::class, 'show']);

    Route::get('/feeds', [FeedController::class, 'index']);
    Route::post('/feeds', [FeedController::class, 'store']);
    Route::get('/feeds/{slug}', [FeedController::class, 'show']);
    Route::put('/feeds/{slug}', [FeedController::class, 'update']);
    Route::get('/feeds/{slug}/posts', [FeedController::class, 'posts']);
    Route::post('/feeds/{slug}/posts', [FeedController::class, 'storePost']);
    Route::put('/feeds/{slug}/posts/{post}', [FeedController::class, 'updatePost']);
    Route::delete('/feeds/{slug}/posts/{post}', [FeedController::class, 'destroyPost']);


    Route::prefix('webrtc')->group(function () {
        Route::get('/status', [WebRTCController::class, 'status']);
        Route::get('/rooms', [WebRTCController::class, 'getRooms']);
        Route::post('/services/{service}/start', [WebRTCController::class, 'startService']);
        Route::post('/services/{service}/stop', [WebRTCController::class, 'stopService']);
        Route::post('/services/{service}/restart', [WebRTCController::class, 'restartService']);
        Route::get('/turn-credentials', [WebRTCController::class, 'getTurnCredentials']);
    });

    Route::prefix('bare-websocket')->group(function () {
        Route::get('/status', [BareWebsocketServerController::class, 'status']);
        Route::post('/start', [BareWebsocketServerController::class, 'start']);
        Route::post('/stop', [BareWebsocketServerController::class, 'stop']);
        Route::post('/restart', [BareWebsocketServerController::class, 'restart']);
    });

    Route::get('/admin/twilio-status', [AdminStatusController::class, 'twilio']);
    Route::get('/admin/openai-status', [AdminStatusController::class, 'openai']);
    Route::get('/admin/openai-logs', [AdminStatusController::class, 'openaiLogs']);
    Route::get('/admin/usage', [UsageController::class, 'admin']);
    Route::get('/usage', [UsageController::class, 'mine']);
    Route::get('/token-packs', [TokenBudgetController::class, 'packs']);
    Route::post('/token-purchases', [TokenBudgetController::class, 'createPurchase']);
    Route::post('/token-purchases/confirm', [TokenBudgetController::class, 'confirmPurchase']);
    Route::put('/admin/users/{user}/token-budget', [TokenBudgetController::class, 'update']);
    Route::post('/admin/users/{user}/token-grants', [TokenBudgetController::class, 'grant']);
    Route::get('/admin/signal-servers', [SignalServerController::class, 'index']);
    Route::post('/admin/signal-servers', [SignalServerController::class, 'store']);
    Route::put('/admin/signal-servers/{signalServer}', [SignalServerController::class, 'update']);
    Route::delete('/admin/signal-servers/{signalServer}', [SignalServerController::class, 'destroy']);
    Route::get('/admin/mail', [MailPortalController::class, 'overview']);
    Route::post('/admin/mail/mailboxes', [MailPortalController::class, 'storeMailbox']);
    Route::patch('/admin/mail/mailboxes', [MailPortalController::class, 'updateMailbox']);
    Route::post('/admin/mail/mailboxes/reset-password', [MailPortalController::class, 'resetPassword']);
    Route::delete('/admin/mail/mailboxes', [MailPortalController::class, 'destroyMailbox']);
    Route::post('/admin/mail/messages', [MailPortalController::class, 'messages']);
    



    Route::resource('integrations', IntegrationController::class);
    Route::prefix('sql-requests')->group(function () {
        Route::get('/', [SqlRequestController::class, 'index']);
        Route::patch('/approve/{id}', [SqlRequestController::class, 'approve']);
        Route::patch('/reject/{id}', [SqlRequestController::class, 'reject']);
    });

    Route::prefix('cli-requests')->group(function () {
        Route::get('/', [CliRequestController::class, 'index']);
        Route::patch('/approve/{id}', [CliRequestController::class, 'approve']);
        Route::patch('/reject/{id}', [CliRequestController::class, 'reject']);
    });


    Route::post('scheduled-cronbots/{scheduledCronbot}/trigger', [ScheduledCronbotController::class, 'trigger']);

        Route::get('/file-change-requests', [FileChangeRequestController::class, 'index']);
        Route::post('/file-change-requests/{id}/approve', [FileChangeRequestController::class, 'approve']);
        Route::post('/file-change-requests/{id}/reject', [FileChangeRequestController::class, 'reject']);







    Route::get('files', [FileBrowserController::class, 'browse']);
    Route::get('download', [FileBrowserController::class, 'download']);
    Route::get('conversations', [FileBrowserController::class, 'listConversations']);
    Route::get('conversations/{conversationId}/files', [FileBrowserController::class, 'listConversationFiles']);


    Route::post('/coding/session/create', [CodingController::class, 'createSession']);
    Route::post('/coding/start', [CodingController::class, 'startCoding']);

    Route::apiResource('pipelines', PipelineController::class);

    Route::delete('stages/{stage}', [StageController::class, 'destroy']);
    Route::put('stages/{stage}', [StageController::class, 'update']);
    Route::post('stages/{stage}/update_files', [StageController::class, 'update']);
    Route::delete('/stages/{stage}/files/{file}', [StageController::class, 'deleteFileFromStage']);
    Route::get('stages/{stage}', [StageController::class, 'show']);

    Route::prefix('pipelines/{pipeline}')->group(function () {

        Route::post('stages', [StageController::class, 'store']);
        Route::put('stage_assistants/{stage}', [StageController::class, 'update']);
        Route::put('stages/{stage}', [StageController::class, 'update']);
        //Route::put('stages/{stage}', [StageController::class, 'update']);
        //
        Route::delete('stages/{stage}', [StageController::class, 'destroy']);
        Route::get('stages/{stage}', [StageController::class, 'show']);
        
    });

    Route::post('pipelines/{pipeline}/stages/reorder', [PipelineController::class, 'updateOrder']);


    Route::post('/download-audio-stream', [AudioController::class, 'downloadAudioStream']);
    Route::post('/download-audio-stream/{id}', [AudioController::class, 'downloadAudioStream']);
    Route::post('/upload-audio-stream', [AudioController::class, 'uploadAudioStream']);
    Route::post('/upload-audio-stream/{id}', [AudioController::class, 'uploadAudioStream']);



    Route::apiResource('tools', ToolController::class);
    Route::delete('tools/{tool}/parameters/{parameter}', [ToolController::class, 'deleteParameter']);
    Route::get('/tools', [ToolController::class, 'index'])->name('tools.index');
    Route::post('/tools/{id}/test', [ToolController::class, 'testTool'])->name('tools.test');
    Route::get('/tool-approvals', [ToolApprovalController::class, 'index']);
    Route::get('/tool-approvals/summary', [ToolApprovalController::class, 'summary']);
    Route::get('/tool-approvals/{id}', [ToolApprovalController::class, 'show']);
    Route::post('/tool-approvals/{id}/approve', [ToolApprovalController::class, 'approve']);
    Route::post('/tool-approvals/{id}/reject', [ToolApprovalController::class, 'reject']);

    Route::get('/ollama_assistants', [AssistantController::class, 'index']);
    Route::get('/assistants', [AssistantController::class, 'index'])->name('assistants.index');
    Route::get('/user_assistants', [MeCatalogController::class, 'assistants']);

    Route::get('/me/assistants', [MeCatalogController::class, 'assistants']);
    Route::get('/me/tools', [MeCatalogController::class, 'tools']);
    Route::get('/me/tool-groups', [MeCatalogController::class, 'toolGroups']);
    Route::post('/me/assistants/{assistant}/mcp-token', [MeCatalogController::class, 'mintMcpToken']);
    Route::get('/me/mcp-servers', [McpServerController::class, 'index']);
    Route::post('/me/mcp-servers', [McpServerController::class, 'store']);
    Route::get('/me/mcp-servers/notes', [McpServerController::class, 'notes']);
    Route::get('/me/mcp-servers/media', [McpServerController::class, 'media']);
    Route::get('/documents', [\App\Http\Controllers\DocumentController::class, 'index']);
    Route::post('/documents', [\App\Http\Controllers\DocumentController::class, 'store']);
    Route::get('/documents/{document}', [\App\Http\Controllers\DocumentController::class, 'show']);
    Route::put('/documents/{document}', [\App\Http\Controllers\DocumentController::class, 'update']);
    Route::delete('/documents/{document}', [\App\Http\Controllers\DocumentController::class, 'destroy']);
    Route::get('/documents/{document}/serve', [\App\Http\Controllers\DocumentController::class, 'serve']);
    Route::get('/me/mcp-servers/{mcpServer}', [McpServerController::class, 'show']);
    Route::put('/me/mcp-servers/{mcpServer}', [McpServerController::class, 'update']);
    Route::delete('/me/mcp-servers/{mcpServer}', [McpServerController::class, 'destroy']);
    Route::post('/me/mcp-servers/{mcpServer}/sync-tools', [McpServerController::class, 'syncTools']);
    Route::post('/me/mcp-servers/{mcpServer}/tokens', [McpServerController::class, 'mintToken']);
    Route::post('/me/mcp-servers/{mcpServer}/resources', [McpServerController::class, 'storeResource']);
    Route::delete('/me/mcp-servers/{mcpServer}/resources/{mcpServerResource}', [McpServerController::class, 'destroyResource']);
    Route::get('/me/mcp-connections', [MeCatalogController::class, 'mcpConnections']);
    Route::post('/me/mcp-connections', [MeCatalogController::class, 'storeMcpConnection']);
    Route::post('/me/mcp-connections/{mcpConnection}/sync', [MeCatalogController::class, 'syncMcpConnection']);
    Route::post('/me/mcp-connections/{mcpConnection}/oauth-start', [MeCatalogController::class, 'oauthStart']);
    Route::delete('/me/mcp-connections/{mcpConnection}', [MeCatalogController::class, 'destroyMcpConnection']);
    Route::post('/me/mcp-oauth/complete', [MeCatalogController::class, 'completeInboundOAuth']);

    Route::get('/admin/catalog/users', [AdminCatalogController::class, 'users']);
    Route::get('/admin/catalog/assistants', [AdminCatalogController::class, 'assistants']);
    Route::put('/admin/catalog/assistants/{assistant}/assign', [AdminCatalogController::class, 'assignAssistant']);
    Route::get('/admin/mcp-connections', [AdminCatalogController::class, 'mcpConnections']);
    Route::post('/admin/mcp-connections', [AdminCatalogController::class, 'storeMcpConnection']);
    Route::post('/admin/mcp-connections/{mcpConnection}/sync', [AdminCatalogController::class, 'syncMcpConnection']);
    Route::post('/admin/mcp-connections/{mcpConnection}/oauth-start', [AdminCatalogController::class, 'oauthStart']);
    Route::delete('/admin/mcp-connections/{mcpConnection}', [AdminCatalogController::class, 'destroyMcpConnection']);
    Route::put('/tool-groups/{toolGroup}/users', [ToolGroupController::class, 'assignUsers']);

    Route::get('/assistants/{id}', [AssistantController::class, 'show']);
    Route::post('/assistants', [AssistantController::class, 'store']);
    Route::put('/assistants/{id}', [AssistantController::class, 'update']);
    Route::post('/assistants/{id}/tools', [AssistantController::class, 'updateTools']);
    Route::delete('/assistants/{id}', [AssistantController::class, 'destroy']);

    Route::prefix('dashboard')->group(function () {
        Route::get('/stats', [DashboardController::class, 'getStats']);
        Route::get('/activity', [DashboardController::class, 'getActivity']);
        Route::get('/upcoming-cronbots', [DashboardController::class, 'getUpcomingCronbots']);
        Route::get('/admin', [DashboardController::class, 'adminOverview']);
    });

    Route::apiResource('contacts', ContactController::class);
    Route::post('contacts/{contact}/opt-in', [ContactController::class, 'optIn']);
    Route::post('/contacts/{contact}/start-opt-in', [ContactController::class, 'startOptInProcess']);
    Route::post('/contacts/{contact}/opt-out', [ContactController::class, 'optOut']);
    Route::get('/contact-groups', [ContactListController::class, 'index']);
    Route::post('/contact-groups', [ContactListController::class, 'store']);
    Route::get('/contact-groups/{contactList}', [ContactListController::class, 'show']);
    Route::put('/contact-groups/{contactList}', [ContactListController::class, 'update']);
    Route::delete('/contact-groups/{contactList}', [ContactListController::class, 'destroy']);
    Route::post('/contact-groups/{contactList}/members', [ContactListController::class, 'addMember']);
    Route::delete('/contact-groups/{contactList}/members/{contact}', [ContactListController::class, 'removeMember']);

    // Conversation Paths
    Route::prefix('conversation-paths')->group(function () {
        Route::get('/', [ConversationPathController::class, 'index']);
        Route::post('/', [ConversationPathController::class, 'store']);
        Route::get('/{id}', [ConversationPathController::class, 'show']);
        Route::put('/{id}', [ConversationPathController::class, 'update']);
        Route::delete('/{id}', [ConversationPathController::class, 'destroy']);
    });

});
Route::post('/remote-richbots/login', [RemoteRichbotController::class, 'login'])->middleware('throttle:10,1');
// Headless devices: enroll with no account, then log in with their own secret.
Route::post('/remote-richbots/enroll', [RemoteRichbotController::class, 'enroll'])->middleware('throttle:5,1');
Route::post('/remote-richbots/device/speech', [RemoteRichbotController::class, 'deviceSpeech'])->middleware('throttle:30,1');
Route::post('/remote-richbots/device/recordings', [RemoteRichbotController::class, 'deviceRecording'])->middleware('throttle:240,1');
Route::post('/remote-richbots/claim', [RemoteRichbotController::class, 'claim'])->middleware(['auth:sanctum', 'throttle:10,1']);

// Remote-Richbot Management
Route::middleware('auth:sanctum')->group(function () {


    Route::post('/remote-richbots/register', [RemoteRichbotController::class, 'registerDevice']);
    Route::get('/remote-richbots/{remote_richbot_id}/commands', [RemoteRichbotController::class, 'pollCommands']);
    Route::post('/remote-richbots/{remote_richbot_id}/media', [RemoteRichbotController::class, 'uploadMedia']);
    Route::post('/remote-richbots/{remote_richbot_id}/events', [RemoteRichbotController::class, 'receiveEvent']);

        Route::get('/remote-richbots', [RemoteRichbotController::class, 'index']);
        Route::get('/remote-richbots/{id}', [RemoteRichbotController::class, 'show']);
        Route::get('/remote-richbot/{id}', [RemoteRichbotController::class, 'show']);
        Route::put('/remote-richbot/command/{command}', [RemoteRichbotController::class, 'updateCommand']);
        Route::post('/remote-richbot/command/{command}', [RemoteRichbotController::class, 'updateCommand']);
        Route::post('/remote-richbots/{id}/command', [RemoteRichbotController::class, 'sendCommand']);
        Route::post('/remote-richbot/{id}/send-command', [RemoteRichbotController::class, 'sendCommand']);
        Route::post('/remote-richbots/{id}/attach', [RemoteRichbotController::class, 'attachAssistant']);
        Route::patch('/remote-richbots/{id}/settings', [RemoteRichbotController::class, 'updateSettings']);
        Route::get('/remote-richbots/{id}/recordings', [RemoteRichbotController::class, 'recordings']);
        Route::get('/remote-richbots/{id}/recordings/{recording}/audio', [RemoteRichbotController::class, 'recordingAudio']);
        Route::delete('/remote-richbots/{id}/recordings/{recording}', [RemoteRichbotController::class, 'destroyRecording']);



        // Media Trigger Routes
        Route::get('/remote-richbot/{richbotId}/triggers', [MediaTriggerController::class, 'index']);
        Route::post('/remote-richbot/{richbotId}/triggers', [MediaTriggerController::class, 'store']);
        Route::get('/remote-richbot/{richbotId}/triggers/{triggerId}', [MediaTriggerController::class, 'show']);
        Route::put('/remote-richbot/{richbotId}/triggers/{triggerId}', [MediaTriggerController::class, 'update']);
        Route::delete('/remote-richbot/{richbotId}/triggers/{triggerId}', [MediaTriggerController::class, 'destroy']);


    // Admin routes can be grouped and protected with additional middleware
});

Route::middleware('auth:sanctum')->group(function () {

    //Route::put('/scheduled-cronbots/{cronbot}', [ScheduledCronbotController::class, 'update']);

    Route::get('scheduled-cronbots', [ScheduledCronbotController::class, 'index'])->name('scheduled-cronbots.index');
    Route::post('scheduled-cronbots', [ScheduledCronbotController::class, 'store'])->name('scheduled-cronbots.store');
    Route::get('scheduled-cronbots/{scheduled_cronbot}', [ScheduledCronbotController::class, 'show'])->name('scheduled-cronbots.show');
    Route::put('scheduled-cronbots/{scheduled_cronbot}', [ScheduledCronbotController::class, 'update'])->name('scheduled-cronbots.update');
    Route::delete('scheduled-cronbots/{scheduled_cronbot}', [ScheduledCronbotController::class, 'destroy'])->name('scheduled-cronbots.destroy');

    Route::get('queues', [QueueController::class, 'index']);
    Route::post('queues', [QueueController::class, 'store']);
    Route::get('queues/{queue}', [QueueController::class, 'show']);
    Route::put('queues/{queue}', [QueueController::class, 'update']);
    Route::delete('queues/{queue}', [QueueController::class, 'destroy']);
    Route::post('queues/{queue}/step', [QueueController::class, 'step']);
    Route::post('queues/{queue}/webhook-token', [QueueController::class, 'rotateWebhook']);
    Route::post('queues/{queue}/callback-token', [QueueController::class, 'rotateCallbackToken']);


    Route::apiResource('appointments', AppointmentController::class);
    Route::get('/meeting-takeaway-presets', [MeetingController::class, 'presets']);
    Route::get('/meetings', [MeetingController::class, 'index']);
    Route::post('/meetings', [MeetingController::class, 'store']);
    Route::get('/meetings/{meeting}', [MeetingController::class, 'show']);
    Route::put('/meetings/{meeting}', [MeetingController::class, 'update']);
    Route::delete('/meetings/{meeting}', [MeetingController::class, 'destroy']);
    Route::post('/meetings/{meeting}/members', [MeetingController::class, 'addMember']);
    Route::post('/meetings/{meeting}/members/{member}/invite', [MeetingController::class, 'inviteMember']);
    Route::delete('/meetings/{meeting}/members/{member}', [MeetingController::class, 'destroyMember']);
    Route::post('/meetings/{meeting}/agenda', [MeetingController::class, 'storeAgenda']);
    Route::put('/meetings/{meeting}/agenda/{item}', [MeetingController::class, 'updateAgenda']);
    Route::delete('/meetings/{meeting}/agenda/{item}', [MeetingController::class, 'destroyAgenda']);
    Route::post('/meetings/{meeting}/agenda/{item}/slides', [MeetingController::class, 'storeSlide']);
    Route::put('/meetings/{meeting}/agenda/{item}/slides/{slide}', [MeetingController::class, 'updateSlide']);
    Route::delete('/meetings/{meeting}/agenda/{item}/slides/{slide}', [MeetingController::class, 'destroySlide']);
    Route::post('/meetings/{meeting}/start', [MeetingController::class, 'start']);
    Route::post('/meetings/{meeting}/cursor', [MeetingController::class, 'cursor']);
    Route::post('/meetings/{meeting}/end', [MeetingController::class, 'end']);
    Route::post('/meetings/{meeting}/process', [MeetingController::class, 'process']);
    Route::post('/meetings/{meeting}/recordings', [MeetingController::class, 'storeRecording']);
    Route::post('/meetings/{meeting}/recordings/{recording}/chunks', [MeetingController::class, 'storeChunk']);
    Route::post('/meetings/{meeting}/action-items', [MeetingController::class, 'storeActionItem']);
    Route::put('/meetings/{meeting}/action-items/{item}', [MeetingController::class, 'updateActionItem']);
    Route::delete('/meetings/{meeting}/action-items/{item}', [MeetingController::class, 'destroyActionItem']);
    Route::get('/ollama/status', [OllamaStatusController::class, 'getStatus'])->name('ollama.status');

// Existing status route
    Route::post('/ollama/pull-model', [OllamaStatusController::class, 'pullModel']);

    Route::get('/models/default', [ModelController::class, 'defaults']);
    Route::get('/models', [ModelController::class, 'index']);
    Route::post('/models', [ModelController::class, 'store']);
    Route::get('/models/{id}', [ModelController::class, 'show']);
    Route::put('/models/{id}', [ModelController::class, 'update']);
    Route::delete('/models/{id}', [ModelController::class, 'destroy']);


    Route::post('/conversations/assistant/{assistant}/start',[ConversationController::class, 'createAssistantConversation']);
    Route::post('/assistants/{assistant}/ask', [\App\Http\Controllers\AssistantAskController::class, 'ask'])->middleware('throttle:30,1');
    Route::post('/conversations/path/{id}/start',[ConversationController::class, 'createPathConversation']);
    Route::post('/conversations/orchestrator/{orchestrator}/start', [\App\Http\Controllers\OrchestratorController::class, 'start']);
    Route::get('/orchestrators', [\App\Http\Controllers\OrchestratorController::class, 'index']);
    Route::get('/orchestrators/{orchestrator}', [\App\Http\Controllers\OrchestratorController::class, 'show']);
    Route::get('/admin/orchestrators', [\App\Http\Controllers\OrchestratorController::class, 'adminIndex']);
    Route::post('/admin/orchestrators', [\App\Http\Controllers\OrchestratorController::class, 'store']);
    Route::get('/admin/orchestrators/{orchestrator}', [\App\Http\Controllers\OrchestratorController::class, 'adminShow']);
    Route::put('/admin/orchestrators/{orchestrator}', [\App\Http\Controllers\OrchestratorController::class, 'update']);
    Route::delete('/admin/orchestrators/{orchestrator}', [\App\Http\Controllers\OrchestratorController::class, 'destroy']);
    Route::put('/admin/orchestrators/{orchestrator}/assistants', [\App\Http\Controllers\OrchestratorController::class, 'syncAssistants']);
    Route::get('/admin/playbooks', [\App\Http\Controllers\PlaybookController::class, 'adminIndex']);
    Route::post('/admin/playbooks', [\App\Http\Controllers\PlaybookController::class, 'store']);
    Route::get('/admin/playbooks/{playbook}', [\App\Http\Controllers\PlaybookController::class, 'adminShow']);
    Route::put('/admin/playbooks/{playbook}', [\App\Http\Controllers\PlaybookController::class, 'update']);
    Route::delete('/admin/playbooks/{playbook}', [\App\Http\Controllers\PlaybookController::class, 'destroy']);
    Route::put('/admin/playbooks/{playbook}/steps', [\App\Http\Controllers\PlaybookController::class, 'syncSteps']);
    Route::post('/playbooks/run', [\App\Http\Controllers\PlaybookRunController::class, 'store']);
    Route::get('/jobs/{job}', [\App\Http\Controllers\PlaybookRunController::class, 'show']);
    Route::post('/jobs/{job}/cancel', [\App\Http\Controllers\PlaybookRunController::class, 'cancel']);
    Route::post('/conversations/create', [ConversationController::class, 'createConversation']);
    Route::post('/conversations/pipeline_create/{pipeline}', [ConversationController::class, 'createPipelineConversation']);
    Route::post('/conversations', [ConversationController::class, 'store']);
    Route::post('/conversations/send-message', [ConversationController::class, 'sendMessage']);
    Route::get('/conversations/get-messages', [ConversationController::class, 'getMessages']);

    Route::post('/conversations/{id}/signal-relay', [ConversationController::class, 'signalRelay']);
    Route::get('/conversations/{id}', [ConversationController::class, 'show']);
    Route::get('/conversations/{id}/messages', [ConversationController::class, 'getMessages']);
    Route::post('/conversations/{id}/messages', [ConversationController::class, 'sendMessage']);
    Route::post('/conversations/{id}/messages/stream', [ConversationController::class, 'sendMessageStream']);
    Route::post('/conversations/{id}/ai-jobs/{job}/cancel', [\App\Http\Controllers\PlaybookController::class, 'cancelJob']);
    Route::post('/conversations/{id}/voice/session', [ConversationController::class, 'startVoiceSession']);
    Route::post('/conversations/{id}/audio', [ConversationController::class, 'postAudio']);
    Route::get('/conversations/{id}/audio', [ConversationController::class, 'getAudio']);

    Route::post('/conversations/switch-assistant', [ConversationController::class, 'switchAssistant']);

    Route::get('/easy-mode/{page}', [EasyModeController::class, 'show']);
    Route::post('/easy-mode', [EasyModeController::class, 'start']);
    Route::post('/easy-mode/transcribe', [EasyModeController::class, 'transcribe']);
    Route::post('/easy-mode/confirm-delete', [EasyModeController::class, 'confirmDelete']);
    Route::post('/teleprompter/session', [TeleprompterController::class, 'session']);
    Route::post('/teleprompter/session/{conversation}/hear', [TeleprompterController::class, 'hear']);
    Route::post('/teleprompter/session/{conversation}/stop', [TeleprompterController::class, 'stop']);
    Route::get('/teleprompter/rooms', [TeleprompterController::class, 'rooms']);
    Route::post('/teleprompter/room', [TeleprompterController::class, 'room']);
    Route::post('/teleprompter/join', [TeleprompterController::class, 'join'])->middleware('throttle:teleprompter-join');

    Route::post('/ollama/stable-diffusion/generate-image', [OllamaStatusController::class, 'generateImageStableDiffusion']);

    Route::delete('/ollama/delete-model', [OllamaStatusController::class, 'deleteModel']);
// New routes for additional functionalities
    Route::post('/ollama/create-model', [OllamaStatusController::class, 'createModel']);
    Route::post('/ollama/run-chat', [OllamaStatusController::class, 'runChat']);
    Route::post('/ollama/run-completion', [OllamaStatusController::class, 'runCompletion']);
    Route::post('/ollama/generate-image', [OllamaStatusController::class, 'generateImage']);
    Route::post('/ollama/vision-model', [OllamaStatusController::class, 'imageVision']);
    Route::post('/ollama/image-vision', [OllamaStatusController::class, 'imageVision']);
    Route::post('/ollama/generate-embeddings', [OllamaStatusController::class, 'generateEmbeddings']);
    Route::resource('projects', ProjectController::class)->except(['create', 'edit']);
    Route::post('projects/{project}/tasks', [ProjectController::class, 'storeTask']);
    Route::put('projects/{project}/tasks/{task}', [ProjectController::class, 'updateTask']);
    Route::delete('projects/{project}/tasks/{task}', [ProjectController::class, 'destroyTask']);
    Route::resource('tasks', TaskController::class);

    // Route to display SMS messages (supports view and JSON)
    Route::get('/sms', [SmsController::class, 'index'])->name('sms.index');
    Route::post('/sms/send', [SmsController::class, 'send']);
    Route::get('/sms/status', [SmsController::class, 'status']);
    Route::get('/sms/twilio', [SmsController::class, 'twilioLog']);

    // File Uploads
    Route::post('/upload', [ApiFileController::class, 'upload'])->name('uploadFile');
    Route::post('/upload/image', [ApiFileController::class, 'uploadImage'])->name('uploadImage');
    Route::post('/upload/url', [ApiFileController::class, 'uploadFromUrl'])->name('uploadFileFromUrl');

    Route::post('/file-transfer', [ApiFileController::class, 'transfer']);

    Route::get('/list/files', [ApiFileController::class, 'listFiles'])->name('listFiles');
    Route::post('/list/files', [ApiFileController::class, 'listFiles'])->name('listFilesPath');


    // File Download
    Route::get('/download', [ApiFileController::class, 'download'])->name('downloadFile');

    // File Deletion
    Route::delete('/delete', [ApiFileController::class, 'delete'])->name('deleteFile');

    // List Files and Folders

    Route::get('/list/folders', [ApiFileController::class, 'listFolders'])->name('listFolders');

    // List File and Folder Tree
    Route::get('/list/tree', [ApiFileController::class, 'listTree'])->name('listTree');
    Route::post('/list/tree', [ApiFileController::class, 'listTree'])->name('postlistTree');

    // Directory Creation and Deletion
    Route::post('/directory/create', [ApiFileController::class, 'createDirectory'])->name('createDirectory');
    Route::delete('/directory/delete', [ApiFileController::class, 'deleteDirectory'])->name('deleteDirectory');

    // Text Writing and Appending to Files
    Route::post('/putText', [ApiFileController::class, 'putText'])->name('putText');
    Route::post('/appendText', [ApiFileController::class, 'appendText'])->name('appendText');

    // Send Email
    Route::post('/sendEmail', [ApiFileController::class, 'sendEmail'])->name('sendEmail');

});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/resend-email-verification', [EmailVerificationController::class, 'requestEmailVerificationToken']);
    Route::post('/verify-email', [EmailVerificationController::class, 'verifyEmailToken']);
});

// Public email verification endpoint (no authentication required)
Route::post('/verify-email-public', [EmailVerificationController::class, 'verifyEmailTokenPublic']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/resend-sms-verification', [SmsVerificationController::class, 'requestSmsVerificationToken']);
    Route::post('/verify-sms', [SmsVerificationController::class, 'verifySmsToken']);
});

//Route::post('/upload-video', [VideoUploadController::class, 'upload'])->name('upload.video');
Route::post('/upload-video', [VideoUploadController::class, 'upload'])->middleware('auth:sanctum')->name('api.upload.video');
Route::post('/signal', [WebRTCController::class, 'signal']);
Route::post('/ice-candidate', [WebRTCController::class, 'handleIceCandidate']);

Route::middleware('auth:sanctum')->match(['get', 'post'], '/proxy/bamboohr/{endpoint}', [BambooHRProxyController::class, 'proxyRequest'])
    ->where('endpoint', '.*'); // Use a regular expression to allow any endpoint path

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user/tokens', [ApiAuthController::class, 'getTokens']);
    Route::delete('/user/tokens/{tokenId}', [ApiAuthController::class, 'revokeToken']);
    Route::delete('/user/tokens', [ApiAuthController::class, 'revokeAllTokens']);
});

Route::middleware('auth:sanctum')->get('/user',[UserController::class, 'show']);

Route::middleware('auth:sanctum')->put('/profile', [ProfileController::class, 'updateProfile']);
Route::middleware('auth:sanctum')->post('/notification-preferences', [ProfileController::class, 'updateNotificationPreferences']);

// Auth routes
Route::post('/login', [ApiAuthController::class, 'login'])->middleware('throttle:10,1')->name('api.login');
Route::post('/register', [RegisteredUserController::class, 'store'])->middleware('throttle:6,1')->name('api.register');

Route::middleware('auth:sanctum')->post('/logout', [ApiAuthController::class, 'logout'])->name('api.logout');
// Content routes
Route::middleware('auth:sanctum')->get('/content/{section}', [ContentController::class, 'getContent'])->name('api.content.get');

// User management routes
Route::middleware(['auth:sanctum'])->prefix('users')->group(function () {
    Route::post('/', [UserController::class, 'store'])->name('api.users.store');
    Route::put('/{user}', [UserController::class, 'update'])->name('api.users.update');
    Route::delete('/{user}', [UserController::class, 'destroy'])->name('api.users.destroy');
});
Route::middleware('auth:sanctum')->group(function () {

    Route::get('/roles', [RoleController::class, 'index']); // Get list of all roles
    Route::post('/users/{user}/roles', [RoleController::class, 'updateUserRoles']);

    Route::get('/users', [UserController::class, 'getUsers'])->name('api.users.index');
    Route::get('/users/{user}', [UserController::class, 'show'])->name('api.users.show');
});

// Event log routes
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/eventlogs', [EventLogController::class, 'index'])->name('api.eventlogs.index');
    Route::get('/eventlogs/{eventLog}', [EventLogController::class, 'show'])->name('api.eventlogs.show');
});

// Password and email verification routes
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/email/verification-notification', [EmailVerificationNotificationController::class, 'store'])->name('api.verification.send');
    Route::put('/password/update', [ProfileController::class, 'updatePassword'])->name('api.password.update');
});

// Assistant functions routes
Route::middleware('auth:sanctum')->get('/assistant_functions', [AssistantFunctionController::class, 'index'])->name('api.assistant_functions.index');

// Assistant management routes
Route::middleware('auth:sanctum')->prefix('openai_assistants')->group(function () {
    Route::get('/', [ApiAssistantsController::class, 'index'])->name('api.assistants.index');
   // Route::post('/', [ApiAssistantsController::class, 'store'])->name('api.assistants.store');
    Route::delete('/{assistant}', [ApiAssistantsController::class, 'destroy'])->name('api.assistants.destroy');
});

// OpenAI API interaction routes

Route::middleware('auth:sanctum')->prefix('openai')->group(function () {

        Route::get('/thread-info', [OpenAiApiController::class, 'getThreadInfo']);

        Route::post('/easy-mode', [OpenAiApiController::class, 'easyMode'])->name('api.openai.easy-mode');

    Route::get('/list-files', [OpenAiApiController::class, 'listFiles'])->name('api.openai.listFiles');

        Route::post('/create-thread', [OpenAiApiController::class, 'createThread'])->name('api.openai.createThread');
        Route::post('/generate-image', [OpenAiApiController::class, 'generateAndStoreImage']);

        Route::post('/send-request', [OpenAiApiController::class, 'sendMessage'])->name('api.openai.sendRequest');

    Route::get('/list-assistants', [ApiAssistantsController::class, 'listAssistants'])->name('api.openai.listAssistants');
    Route::post('/send-message', [OpenAiApiController::class, 'sendMessage'])->name('api.openai.sendMessage');
    Route::get('/get-updates/{thread_id}', [OpenAiApiController::class, 'getUpdates'])->name('api.openai.getUpdates');

});



// Catch-all route for executors
//Route::get('/api_ex/get_weather', [ApiExecutorController::class, 'execute']);
//Route::get('/get_weather', [ApiExecutorController::class, 'execute']);
//
    //->middleware('auth:sanctum');



Route::middleware('auth:sanctum')->get('/conversation-list', [ConversationController::class, 'index']);
Route::middleware('auth:sanctum')->post('/admin/call-records/purge', [\App\Http\Controllers\CallRecordController::class, 'purge']);
Route::middleware('auth:sanctum')->put('/admin/call-records/retention', [\App\Http\Controllers\CallRecordController::class, 'retention']);

/*
Route::post('/login', [ApiAuthController::class, 'login']);
Route::post('/register', [RegisteredUserController::class, 'store'])->name('api.register');

Route::middleware('auth:sanctum')->post('/logout', [ApiAuthController::class, 'logout']);

Route::middleware('auth:sanctum')->get('/content/{section}', [ContentController::class, 'getContent'])->name('api.content.get');

// Add more API routes as needed
Route::middleware('auth:sanctum')->get('/user',[UserController::class, 'show']);
Route::middleware('auth:sanctum')->get('/assistant_functions',[AssistantFunctionController::class, 'index'])->name('api.assistant_functions.index');
//Route::middleware('auth:sanctum')->resource('assistant_functions', AssistantFunctionController::class);



Route::middleware('auth:sanctum')->group(function () {
    //Route::resource('assistant_functions', AssistantFunctionController::class);
    //Route::apiResource('assistant_functions', AssistantFunctionController::class);
    Route::get('/chat/list-files', [ChatController::class, 'listFiles'])->name('api.chat.listFiles');

// Route to list available assistants
    Route::get('/chat/list-assistants', [ChatController::class, 'listAssistants'])->name('api.chat.listAssistants');

// Route to handle the submission of the selected data
    Route::post('/chat/send-request', [ChatController::class, 'sendRequest'])->name('api.chat.sendRequest');



});


Route::middleware(['auth:sanctum', 'role:Admin'])->prefix('users')->group(function () {

    Route::post('/', [UserController::class, 'store']);
    Route::put('/{user}', [UserController::class, 'update']);
    Route::delete('/{user}', [UserController::class, 'destroy']);

});







Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/eventlogs', [EventLogController::class, 'index'])->name('api.eventlogs.index');
    Route::get('/eventlogs/{eventLog}', [EventLogController::class, 'show'])->name('api.eventlogs.show');
    Route::get('/users', [UserController::class, 'getUsers'])->name('api.users.index');

});

Route::middleware('auth:sanctum')->group(function () {

    Route::post('/email/verification-notification', [EmailVerificationNotificationController::class, 'store'])->name('api.verification.send');
    Route::put('/password/update', [ProfileController::class, 'updatePassword'])->name('api.password.update');

});
Route::middleware(['auth:sanctum'])->prefix('users')->group(function () {

   // Route::get('/', [UserController::class, 'index']);
    Route::get('/{user}', [UserController::class, 'show']);


});

*/

Route::middleware('auth:sanctum')->group(function () {
    // AI Easy Form routes
    Route::post('/ai-easy-form/store-form', [AiEasyFormController::class, 'storeForm']);
    Route::post('/ai-easy-form/update-element', [AiEasyFormController::class, 'updateElement']);
    Route::get('/ai-easy-form/get-element-value/{formId}/{elementId}', [AiEasyFormController::class, 'getElementValue']);
    Route::get('/ai-easy-form/get-form-values/{formId}', [AiEasyFormController::class, 'getAllFormValues']);
});

// Text to Speech Routes
// Text to speech spends OpenAI credit, so it needs a signed-in user.
Route::post('/text-to-speech', [AudioController::class, 'textToSpeech'])->middleware(['auth:sanctum', 'throttle:60,1']);
Route::post('/text-to-speech/stream', [AudioController::class, 'streamTextToSpeech'])->middleware(['auth:sanctum', 'throttle:60,1']);

Route::middleware('auth:sanctum')->group(function () {
    // Bulk campaign operations
    Route::post('/campaigns/bulk-start', [SurveyCampaignController::class, 'bulkStartCampaign']);
    Route::post('/surveys/{survey}/start-campaign', [SurveyCampaignController::class, 'startSurveyCampaign']);

    // Phone Tree routes
    Route::prefix('phone-trees')->group(function () {
        Route::get('/', [PhoneTreeController::class, 'index']);
        Route::post('/', [PhoneTreeController::class, 'store']);
        Route::get('/{phoneTree}', [PhoneTreeController::class, 'show']);
        Route::put('/{phoneTree}', [PhoneTreeController::class, 'update']);
        Route::delete('/{phoneTree}', [PhoneTreeController::class, 'destroy']);

        // Number routes
        Route::get('/{phoneTree}/numbers', [PhoneTreeNumberController::class, 'index']);
        Route::post('/{phoneTree}/numbers', [PhoneTreeNumberController::class, 'store']);
        Route::get('/{phoneTree}/numbers/{number}', [PhoneTreeNumberController::class, 'show']);
        Route::put('/{phoneTree}/numbers/{number}', [PhoneTreeNumberController::class, 'update']);
        Route::delete('/{phoneTree}/numbers/{number}', [PhoneTreeNumberController::class, 'destroy']);

        // Menu routes
        Route::get('/{phoneTree}/menus', [PhoneTreeMenuController::class, 'index']);
        Route::post('/{phoneTree}/menus', [PhoneTreeMenuController::class, 'store']);
        Route::get('/{phoneTree}/menus/{menu}', [PhoneTreeMenuController::class, 'show']);
        Route::put('/{phoneTree}/menus/{menu}', [PhoneTreeMenuController::class, 'update']);
        Route::delete('/{phoneTree}/menus/{menu}', [PhoneTreeMenuController::class, 'destroy']);

        // Option routes
        Route::get('/{phoneTree}/menus/{menu}/options', [PhoneTreeOptionController::class, 'index']);
        Route::post('/{phoneTree}/menus/{menu}/options', [PhoneTreeOptionController::class, 'store']);
        Route::get('/{phoneTree}/options/{option}', [PhoneTreeOptionController::class, 'show']);
        Route::put('/{phoneTree}/menus/{menu}/options/{option}', [PhoneTreeOptionController::class, 'update']);
        Route::put('/{phoneTree}/options/{option}', [PhoneTreeOptionController::class, 'update'])->where('option', '[0-9]+');
        Route::delete('/{phoneTree}/options/{option}', [PhoneTreeOptionController::class, 'destroy']);
        Route::delete('/{phoneTree}/menus/{menu}/options/{option}', [PhoneTreeOptionController::class, 'destroy']);

        // WebSocket routes
        Route::get('/{phoneTree}/websockets', [PhoneTreeWebsocketController::class, 'index']);
        Route::post('/{phoneTree}/websockets', [PhoneTreeWebsocketController::class, 'store']);
        Route::get('/{phoneTree}/websockets/{websocket}', [PhoneTreeWebsocketController::class, 'show']);
        Route::put('/{phoneTree}/websockets/{websocket}', [PhoneTreeWebsocketController::class, 'update']);
        Route::delete('/{phoneTree}/websockets/{websocket}', [PhoneTreeWebsocketController::class, 'destroy']);

        // Call routes
        Route::get('/{phoneTree}/calls', [PhoneTreeCallController::class, 'index']);
        Route::get('/{phoneTree}/calls/{call}', [PhoneTreeCallController::class, 'show']);
        Route::put('/{phoneTree}/calls/{call}', [PhoneTreeCallController::class, 'update']);
        Route::delete('/{phoneTree}/calls/{call}', [PhoneTreeCallController::class, 'destroy']);

        // Recording routes
        Route::get('/{phoneTree}/calls/{call}/recordings', [PhoneTreeRecordingController::class, 'index']);
        Route::post('/{phoneTree}/calls/{call}/recordings', [PhoneTreeRecordingController::class, 'store']);
        Route::get('/{phoneTree}/calls/{call}/recordings/{recording}', [PhoneTreeRecordingController::class, 'show']);
        Route::put('/{phoneTree}/calls/{call}/recordings/{recording}', [PhoneTreeRecordingController::class, 'update']);
        Route::delete('/{phoneTree}/calls/{call}/recordings/{recording}', [PhoneTreeRecordingController::class, 'destroy']);

        // Transcription routes
        Route::get('/{phoneTree}/calls/{call}/transcriptions', [PhoneTreeTranscriptionController::class, 'index']);
        Route::post('/{phoneTree}/calls/{call}/transcriptions', [PhoneTreeTranscriptionController::class, 'store']);
        Route::get('/{phoneTree}/calls/{call}/transcriptions/{transcription}', [PhoneTreeTranscriptionController::class, 'show']);
        Route::put('/{phoneTree}/calls/{call}/transcriptions/{transcription}', [PhoneTreeTranscriptionController::class, 'update']);
        Route::delete('/{phoneTree}/calls/{call}/transcriptions/{transcription}', [PhoneTreeTranscriptionController::class, 'destroy']);
    });

    // Audio Manager Routes
    Route::get('audio-files', [AudioManagerController::class, 'index']);
    Route::post('audio-files', [AudioManagerController::class, 'store']);
    Route::get('audio-files/{audioFile}', [AudioManagerController::class, 'show']);
    Route::put('audio-files/{audioFile}', [AudioManagerController::class, 'update']);
    Route::delete('audio-files/{audioFile}', [AudioManagerController::class, 'destroy']);
    
    // Streaming routes
    Route::post('audio-files/stream/create', [AudioManagerController::class, 'createStream']);
    Route::post('audio-files/{audioFile}/stream/chunk', [AudioManagerController::class, 'streamChunk']);
    Route::delete('audio-files/{audioFile}/stream', [AudioManagerController::class, 'cancelStream']);
    
    // Conversion route
    Route::post('audio-files/convert', [AudioManagerController::class, 'convert']);
});

// Public route for serving audio files (no authentication required)
Route::get('audio-files/{audioFile}/serve', [AudioManagerController::class, 'serveAudio']);

// Phone Tree Scripts
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/phone-trees/{phoneTree}/scripts', [PhoneTreeScriptController::class, 'index'])->name('phone-tree-scripts.index');
    Route::post('/phone-trees/{phoneTree}/scripts', [PhoneTreeScriptController::class, 'store'])->name('phone-tree-scripts.store');
    Route::get('/phone-trees/{phoneTree}/scripts/{script}', [PhoneTreeScriptController::class, 'show'])->name('phone-tree-scripts.show');
    Route::put('/phone-trees/{phoneTree}/scripts/{script}', [PhoneTreeScriptController::class, 'update'])->name('phone-tree-scripts.update');
    Route::delete('/phone-trees/{phoneTree}/scripts/{script}', [PhoneTreeScriptController::class, 'destroy'])->name('phone-tree-scripts.destroy');
});

Route::middleware('auth:sanctum')->group(function () {
    // Tool Groups API
    Route::get('/tool-groups', [ToolGroupController::class, 'index']);
    Route::post('/tool-groups', [ToolGroupController::class, 'store']);
    Route::get('/tool-groups/{toolGroup}', [ToolGroupController::class, 'show']);
    Route::put('/tool-groups/{toolGroup}', [ToolGroupController::class, 'update']);
    Route::delete('/tool-groups/{toolGroup}', [ToolGroupController::class, 'destroy']);

    
});

Route::middleware('auth:sanctum')->prefix('phone-numbers')->group(function () {
    Route::get('/', [PhoneNumberController::class, 'index']);
    Route::post('/', [PhoneNumberController::class, 'store']);
    Route::get('/{phoneNumber}', [PhoneNumberController::class, 'show']);
    Route::put('/{phoneNumber}', [PhoneNumberController::class, 'update']);
    Route::post('/{phoneNumber}/active', [PhoneNumberController::class, 'setActive']);
    Route::post('/{phoneNumber}/default', [PhoneNumberController::class, 'setDefault']);
    Route::post('/{phoneNumber}/test', [PhoneNumberController::class, 'test']);
    Route::post('/{phoneNumber}/assign', [PhoneNumberController::class, 'assign']);
    Route::post('/{phoneNumber}/unassign', [PhoneNumberController::class, 'unassign']);
    Route::delete('/{phoneNumber}', [PhoneNumberController::class, 'destroy']);
});

// Conversation Path Routes
Route::middleware('auth:sanctum')->prefix('conversation-paths')->group(function () {
    Route::get('/', [ConversationPathController::class, 'index']);
    Route::get('/{id}', [ConversationPathController::class, 'show']);
    Route::post('/', [ConversationPathController::class, 'store']);
    Route::put('/{id}', [ConversationPathController::class, 'update']);
    Route::delete('/{id}', [ConversationPathController::class, 'destroy']);
    
    // Conversation specific routes
    Route::get('/{pathId}/conversations/{conversationId}/current-step', [ConversationPathController::class, 'getCurrentStep']);
    Route::post('/{pathId}/conversations/{conversationId}/answer', [ConversationPathController::class, 'submitAnswer']);
});

// Script Management Routes
Route::middleware('auth:sanctum')->group(function () {
    Route::apiResource('scripts', ScriptController::class);
    Route::get('scripts/{script}', [ScriptController::class, 'show']);
    Route::put('scripts/{script}', [ScriptController::class, 'update']);
    Route::delete('scripts/{script}', [ScriptController::class, 'destroy']);
    Route::post('scripts/{script}/execute', [ScriptController::class, 'execute']);
    Route::get('scripts/{script}/content', [ScriptController::class, 'getContent']);
});

// Conversation Path Call API (no auth)
Route::post('/conversation-path-call/start/{conversationPathId}', [ConversationPathCallController::class, 'startCall'])->middleware('twilio.verify');
Route::post('/conversation-path-call/continue/{conversationId}', [ConversationPathCallController::class, 'continueCall'])->middleware('twilio.verify');

// Conversation Path Call API (no auth)
Route::get('/conversation-path-call/start/{conversationPathId}', [ConversationPathCallController::class, 'startCall'])->middleware('twilio.verify');
Route::get('/conversation-path-call/continue/{conversationId}', [ConversationPathCallController::class, 'continueCall'])->middleware('twilio.verify');

Route::post('/conversation-path-call/dtmf/{conversationId}', [\App\Http\Controllers\ConversationPathCallController::class, 'handleDtmfSelection'])->middleware('twilio.verify');

// Admin callback answer (Twilio, no auth; one-time token + CallSid check)
Route::post('/admin-callback/{conversationId}/answer', [\App\Http\Controllers\AdminCallbackController::class, 'answer'])->middleware('twilio.verify');

// OpenAI Image Generation Routes
Route::middleware('auth:sanctum')->prefix('openai/images')->group(function () {
    Route::post('/generate', [OpenAIImageController::class, 'generateImage']);
    Route::post('/edit', [OpenAIImageController::class, 'editImage']);
    Route::post('/variation', [OpenAIImageController::class, 'createVariation']);
});

// Bare Call Routes
Route::prefix('bare/call')->group(function () {
    // Placing a call costs money and picks an assistant, so it needs a signed-in user.
    Route::post('/start', [App\Http\Controllers\BareCallController::class, 'startCall'])->middleware('auth:sanctum');
    Route::post('/{callId}/end', [App\Http\Controllers\BareCallController::class, 'endCall']);
    Route::get('/{callId}/status', [App\Http\Controllers\BareCallController::class, 'getCallStatus']);
    Route::post('/conversation/{conversationId}/handle', [App\Http\Controllers\BareCallController::class, 'handleCall'])->middleware('twilio.verify');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/assistant/call', [App\Http\Controllers\BareCallController::class, 'startCall']);
    Route::delete('/assistant/call/{callId}', [App\Http\Controllers\BareCallController::class, 'endCall']);
    Route::get('/assistant/call/{callId}/status', [App\Http\Controllers\BareCallController::class, 'getCallStatus']);
});

// File Browser Routes
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/conversations/files', [FileBrowserController::class, 'listConversations']);
    Route::get('/conversations/files/{conversationId}', [FileBrowserController::class, 'listConversationFiles']);
});

Route::post('/alexa', [App\Http\Controllers\AlexaController::class, 'handle']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/screen/output', [App\Http\Controllers\Api\ScreenOutputController::class, 'getOutput']);
    Route::get('/screen/stream', [App\Http\Controllers\Api\ScreenOutputController::class, 'stream']);
});



// Tool Group Management Routes
Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/users/{user}/tool-groups', [UserToolGroupController::class, 'getUserToolGroups']);
    Route::put('/users/{user}/tool-groups', [UserToolGroupController::class, 'updateUserToolGroups']);
});

Route::options('/mcp', [McpOAuthController::class, 'preflight']);
Route::options('/mcp/{any}', [McpOAuthController::class, 'preflight'])->where('any', '.*');
Route::post('/mcp/oauth/register', [McpOAuthController::class, 'register']);
Route::post('/mcp/oauth/login', [McpOAuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/mcp/oauth/token', [McpOAuthController::class, 'token']);
Route::match(['GET', 'POST'], '/mcp', [McpInboundController::class, 'handle']);
Route::match(['GET', 'POST'], '/mcp/{slug}', [McpInboundController::class, 'handle']);
Route::get('/me/mcp-connections/oauth/callback', [McpOAuthController::class, 'outboundCallback'])->middleware('web');
Route::get('/admin/mcp-connections/oauth/callback', [McpOAuthController::class, 'adminOutboundCallback'])->middleware('web');

// Catch-all route for executors
Route::any('/{executor}/{method}', [ApiExecutorController::class, 'execute'])
    ->where('executor', '[a-zA-Z0-9]+')
    ->where('method', '[a-zA-Z0-9_]+')
    ->middleware('auth:sanctum');
