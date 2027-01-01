<?php

use App\Http\Controllers\AgentController;
use App\Http\Controllers\AiReelController;
use App\Http\Controllers\AiReelMediaController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\CommerceAttributionController;
use App\Http\Controllers\CommerceConnectionController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\KnowledgeController;
use App\Http\Controllers\LinkedInConnectionController;
use App\Http\Controllers\MerchandisingController;
use App\Http\Controllers\MetaConnectionController;
use App\Http\Controllers\MetaWebhookController;
use App\Http\Controllers\PaddleWebhookController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\ShopifyConnectionController;
use App\Http\Controllers\ShopifyWebhookController;
use App\Http\Controllers\SocialMediaController;
use App\Http\Controllers\SocialMediaImageController;
use App\Http\Controllers\SocialMediaTemplateController;
use App\Http\Controllers\SuperAdminController;
use App\Http\Controllers\ThreadsConnectionController;
use App\Http\Controllers\UiLocaleController;
use App\Http\Controllers\WhatsAppConnectionController;
use App\Http\Controllers\WhatsAppWebhookController;
use App\Http\Controllers\WidgetController;
use App\Http\Controllers\WooCommerceConnectionController;
use App\Http\Controllers\WooCommerceWebhookController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Controllers\WriterAnniversaryController;
use App\Http\Middleware\RequireSuperAdmin;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', [AgentController::class, 'landing'])->name('landing');
Route::post('/language', [UiLocaleController::class, 'update'])->name('ui-locale.update');
Route::view('/privacy', 'privacy')->name('privacy');
Route::view('/terms', 'terms')->name('terms');
Route::view('/refund-policy', 'refund-policy')->name('refund-policy');
Route::view('/data-deletion', 'data-deletion')->name('data-deletion');
Route::get('/media/social/{filename}', [SocialMediaImageController::class, 'show'])
    ->where('filename', '[a-f0-9]{64}\\.jpg')->name('social-media.image');
Route::get('/media/reels/{filename}', [AiReelMediaController::class, 'show'])
    ->where('filename', '[a-f0-9]{64}\\.mp4')->name('ai-reels.media');
Route::get('/media/reel-inputs/{filename}', [AiReelMediaController::class, 'input'])
    ->where('filename', '[a-f0-9]{64}\\.(?:jpg|png|webp)')->name('ai-reels.input');
Route::withoutMiddleware([
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    ValidateCsrfToken::class,
])->group(function (): void {
    Route::get('/l/{attribution:token}', [CommerceAttributionController::class, 'visit'])
        ->middleware('throttle:240,1')
        ->name('attribution.visit');
    Route::get('/webhooks/meta', [MetaWebhookController::class, 'verify'])
        ->middleware('throttle:120,1')
        ->name('webhooks.meta.verify');
    Route::post('/webhooks/meta', [MetaWebhookController::class, 'receive'])
        ->middleware('throttle:600,1')
        ->name('webhooks.meta.receive');
    Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])
        ->middleware('throttle:120,1')->name('webhooks.whatsapp.verify');
    Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])
        ->middleware('throttle:600,1')->name('webhooks.whatsapp.receive');
    Route::post('/webhooks/paddle', PaddleWebhookController::class)
        ->middleware('throttle:600,1')
        ->name('webhooks.paddle');
    Route::post('/webhooks/commerce/woocommerce/authorize', [WooCommerceConnectionController::class, 'authorize'])
        ->middleware('throttle:30,1')
        ->name('webhooks.commerce.woocommerce.authorize');
    Route::post('/webhooks/commerce/woocommerce/{connection:webhook_token}', WooCommerceWebhookController::class)
        ->middleware('throttle:600,1')
        ->name('webhooks.commerce.woocommerce');
    Route::post('/webhooks/commerce/shopify/{connection:webhook_token}', ShopifyWebhookController::class)
        ->middleware('throttle:600,1')
        ->name('webhooks.commerce.shopify');
});
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'login'])->name('login');
    Route::post('/login', [AuthController::class, 'authenticate'])->middleware('throttle:10,1')->name('login.store');
    Route::get('/register', [AuthController::class, 'register'])->name('register');
    Route::post('/register', [AuthController::class, 'store'])->middleware('throttle:5,1')->name('register.store');
});
Route::get('/demo/{agent:slug}', [ChatController::class, 'show'])->name('chat.show');
Route::withoutMiddleware([
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    ValidateCsrfToken::class,
])->group(function (): void {
    Route::post('/demo/{agent:slug}/message', [ChatController::class, 'message'])->middleware('throttle:public-chat')->name('chat.message');
    Route::post('/demo/{agent:slug}/image', [ChatController::class, 'image'])->middleware('throttle:10,1')->name('chat.image');
    Route::get('/demo/{agent:slug}/history', [ChatController::class, 'history'])->middleware('throttle:public-history')->name('chat.history');
    Route::post('/demo/{agent:slug}/messages/{message}/feedback', [ChatController::class, 'feedback'])->middleware('throttle:30,1')->name('chat.feedback');
});
Route::withoutMiddleware([
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    ValidateCsrfToken::class,
])->group(function (): void {
    Route::get('/widget/install/{agent}.js', [WidgetController::class, 'script'])
        ->middleware('signed')
        ->name('widget.install.script');
    Route::get('/integrations/shopify/widget.js', [WidgetController::class, 'shopify'])
        ->middleware('throttle:240,1')
        ->name('widget.shopify');
    Route::get('/widget/{agent:slug}.js', [WidgetController::class, 'script'])->name('widget.script');
    Route::get('/widget/{agent:slug}', [WidgetController::class, 'frame'])->name('widget.frame');
    Route::post('/widget/{agent:slug}/context', [WidgetController::class, 'context'])
        ->middleware('throttle:60,1')->name('widget.context');
});
Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/super-admin', [SuperAdminController::class, 'index'])
        ->middleware(RequireSuperAdmin::class)
        ->name('super-admin.index');
    Route::get('/super-admin/support-conversations', [SuperAdminController::class, 'supportConversations'])
        ->middleware(RequireSuperAdmin::class)
        ->name('super-admin.support-conversations');
    Route::post('/super-admin/businesses/{organization}/complimentary-access', [SuperAdminController::class, 'grantAccess'])
        ->middleware([RequireSuperAdmin::class, 'throttle:30,1'])
        ->name('super-admin.access.grant');
    Route::delete('/super-admin/businesses/{organization}/complimentary-access', [SuperAdminController::class, 'revokeAccess'])
        ->middleware([RequireSuperAdmin::class, 'throttle:30,1'])
        ->name('super-admin.access.revoke');
    Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
    Route::middleware('subscribed')->group(function () {
        Route::get('/app/workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');
        Route::post('/app/workspaces', [WorkspaceController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('workspaces.store');
        Route::post('/app/workspaces/{workspace}/switch', [WorkspaceController::class, 'switch'])
            ->whereNumber('workspace')
            ->middleware('throttle:30,1')
            ->name('workspaces.switch');
        Route::delete('/app/workspaces/{workspace}', [WorkspaceController::class, 'destroy'])
            ->whereNumber('workspace')
            ->middleware('throttle:10,1')
            ->name('workspaces.destroy');
        Route::get('/app', [AgentController::class, 'dashboard'])->name('dashboard');
        Route::get('/onboarding', [AgentController::class, 'onboarding'])->name('onboarding');
        Route::post('/onboarding', [AgentController::class, 'store'])->name('onboarding.store');
        Route::post('/conversations/{conversation}/handoff', [ChatController::class, 'handoff'])->name('chat.handoff');
        Route::get('/app/knowledge', [KnowledgeController::class, 'index'])->name('knowledge.index');
        Route::get('/app/knowledge/status', [KnowledgeController::class, 'status'])
            ->middleware('throttle:60,1')
            ->name('knowledge.status');
        Route::post('/app/knowledge', [KnowledgeController::class, 'store'])->name('knowledge.store');
        Route::post('/app/knowledge/{source}/sync', [KnowledgeController::class, 'sync'])->name('knowledge.sync');
        Route::delete('/app/knowledge/{source}', [KnowledgeController::class, 'destroy'])->name('knowledge.destroy');
        Route::get('/app/inbox', [InboxController::class, 'index'])->name('inbox.index');
        Route::post('/app/inbox/{conversation}/take-over', [InboxController::class, 'takeOver'])->name('inbox.take-over');
        Route::post('/app/inbox/{conversation}/reply', [InboxController::class, 'reply'])->name('inbox.reply');
        Route::post('/app/inbox/{conversation}/release', [InboxController::class, 'release'])->name('inbox.release');
        Route::post('/app/inbox/{conversation}/close', [InboxController::class, 'close'])->name('inbox.close');
        Route::get('/app/inbox/{conversation}/poll', [InboxController::class, 'poll'])->name('inbox.poll');
        Route::get('/app/channels', [ChannelController::class, 'index'])->name('channels.index');
        Route::get('/app/channels/gmail/connect', [\App\Http\Controllers\GmailConnectionController::class, 'connect'])->name('channels.gmail.connect');
        Route::get('/auth/gmail/callback', [\App\Http\Controllers\GmailConnectionController::class, 'callback'])->name('channels.gmail.callback');
        Route::get('/app/channels/gmail', [\App\Http\Controllers\GmailConnectionController::class, 'manage'])->name('channels.gmail.manage');
        Route::post('/app/channels/gmail/approvals/{call}', [\App\Http\Controllers\GmailConnectionController::class, 'approve'])->middleware('throttle:20,1')->name('channels.gmail.approve');
        Route::delete('/app/channels/gmail/{account}', [\App\Http\Controllers\GmailConnectionController::class, 'disconnect'])->name('channels.gmail.disconnect');
        Route::patch('/app/channels/widget', [ChannelController::class, 'updateWidget'])
            ->middleware('throttle:30,1')
            ->name('channels.widget.update');
        Route::post('/app/channels/widget/detect-platform', [ChannelController::class, 'detectWidgetPlatform'])
            ->middleware('throttle:10,1')
            ->name('channels.widget.detect-platform');
        Route::patch('/app/channels/widget/platform', [ChannelController::class, 'updateWidgetPlatform'])
            ->middleware('throttle:30,1')
            ->name('channels.widget.platform');
        Route::post('/app/channels/widget/verify', [ChannelController::class, 'verifyWidgetInstallation'])
            ->middleware('throttle:10,1')
            ->name('channels.widget.verify');
        Route::get('/app/channels/widget/wordpress-plugin', [ChannelController::class, 'downloadWordPressPlugin'])
            ->middleware('throttle:10,1')
            ->name('channels.widget.wordpress-plugin');
        Route::post('/app/channels/commerce', [CommerceConnectionController::class, 'connect'])
            ->middleware('throttle:10,1')
            ->name('channels.commerce.connect');
        Route::post('/app/channels/commerce/woocommerce/connect', [WooCommerceConnectionController::class, 'connect'])
            ->middleware('throttle:10,1')
            ->name('channels.commerce.woocommerce.connect');
        Route::get('/app/channels/commerce/woocommerce/wordpress', [WooCommerceConnectionController::class, 'connectWordPress'])
            ->middleware('throttle:10,1')
            ->name('channels.commerce.woocommerce.wordpress');
        Route::get('/app/channels/commerce/woocommerce/complete', [WooCommerceConnectionController::class, 'complete'])
            ->middleware('throttle:10,1')
            ->name('channels.commerce.woocommerce.complete');
        Route::post('/app/channels/commerce/shopify/connect', [ShopifyConnectionController::class, 'connect'])
            ->middleware('throttle:10,1')
            ->name('channels.commerce.shopify.connect');
        Route::get('/app/channels/commerce/shopify/callback', [ShopifyConnectionController::class, 'callback'])
            ->middleware('throttle:10,1')
            ->name('channels.commerce.shopify.callback');
        Route::post('/app/channels/commerce/sync', [CommerceConnectionController::class, 'sync'])
            ->middleware('throttle:10,1')
            ->name('channels.commerce.sync');
        Route::delete('/app/channels/commerce', [CommerceConnectionController::class, 'disconnect'])
            ->middleware('throttle:10,1')
            ->name('channels.commerce.disconnect');
        Route::get('/app/channels/meta/{provider}/connect', [MetaConnectionController::class, 'connect'])
            ->whereIn('provider', ['meta', 'facebook', 'instagram'])
            ->name('channels.meta.connect');
        Route::get('/auth/meta/{provider}/callback', [MetaConnectionController::class, 'callback'])
            ->whereIn('provider', ['meta', 'facebook', 'instagram'])
            ->name('channels.meta.callback');
        Route::get('/app/channels/meta/{provider}/select/{selection}', [MetaConnectionController::class, 'selection'])
            ->whereIn('provider', ['meta', 'facebook', 'instagram'])
            ->name('channels.meta.selection');
        Route::post('/app/channels/meta/{provider}/select/{selection}', [MetaConnectionController::class, 'select'])
            ->whereIn('provider', ['meta', 'facebook', 'instagram'])
            ->middleware('throttle:20,1')
            ->name('channels.meta.select');
        Route::delete('/app/channels/meta/{connection}', [MetaConnectionController::class, 'disconnect'])
            ->name('channels.meta.disconnect');
        Route::get('/app/channels/linkedin/connect', [LinkedInConnectionController::class, 'connect'])->name('channels.linkedin.connect');
        Route::get('/auth/linkedin/callback', [LinkedInConnectionController::class, 'callback'])->name('channels.linkedin.callback');
        Route::get('/app/channels/linkedin/select/{selection}', [LinkedInConnectionController::class, 'selection'])->name('channels.linkedin.selection');
        Route::post('/app/channels/linkedin/select/{selection}', [LinkedInConnectionController::class, 'select'])->middleware('throttle:20,1')->name('channels.linkedin.select');
        Route::delete('/app/channels/linkedin/{connection}', [LinkedInConnectionController::class, 'disconnect'])->name('channels.linkedin.disconnect');
        Route::get('/app/channels/threads/connect', [ThreadsConnectionController::class, 'connect'])->name('channels.threads.connect');
        Route::get('/auth/threads/callback', [ThreadsConnectionController::class, 'callback'])->name('channels.threads.callback');
        Route::delete('/app/channels/threads/{connection}', [ThreadsConnectionController::class, 'disconnect'])->name('channels.threads.disconnect');
        Route::get('/app/channels/whatsapp/connect', [WhatsAppConnectionController::class, 'connect'])->name('channels.whatsapp.connect');
        Route::post('/app/channels/whatsapp/connect', [WhatsAppConnectionController::class, 'store'])->middleware('throttle:10,1')->name('channels.whatsapp.store');
        Route::delete('/app/channels/whatsapp/{connection}', [WhatsAppConnectionController::class, 'disconnect'])->name('channels.whatsapp.disconnect');
        Route::get('/app/social-media', [SocialMediaController::class, 'index'])->name('social-media.index');
        Route::put('/app/social-media/writer-anniversary', [WriterAnniversaryController::class, 'update'])
            ->middleware('throttle:20,1')->name('social-media.writer-anniversary.update');
        Route::put('/app/social-media/templates', [SocialMediaTemplateController::class, 'update'])
            ->middleware('throttle:30,1')->name('social-media.templates.update');
        Route::post('/app/social-media/schedules', [SocialMediaController::class, 'store'])
            ->middleware('throttle:10,1')->name('social-media.store');
        Route::match(['post', 'put'], '/app/social-media/schedules/{schedule}', [SocialMediaController::class, 'update'])
            ->middleware('throttle:20,1')->name('social-media.update');
        Route::patch('/app/social-media/schedules/{schedule}/pause', [SocialMediaController::class, 'pause'])
            ->name('social-media.pause');
        Route::delete('/app/social-media/schedules/{schedule}', [SocialMediaController::class, 'destroy'])
            ->name('social-media.destroy');
        Route::put('/app/social-media/facebook-posts/{post}', [SocialMediaController::class, 'updateFacebookPost'])
            ->middleware('throttle:20,1')->name('social-media.facebook-posts.update');
        Route::delete('/app/social-media/facebook-posts/{post}', [SocialMediaController::class, 'deleteFacebookPost'])
            ->middleware('throttle:10,1')->name('social-media.facebook-posts.destroy');
        Route::get('/app/ai-reels', [AiReelController::class, 'index'])->name('ai-reels.index');
        Route::get('/app/ai-reels/capacity', [AiReelController::class, 'capacity'])
            ->middleware('throttle:30,1')->name('ai-reels.capacity');
        Route::post('/app/ai-reels/schedules', [AiReelController::class, 'storeSchedule'])
            ->middleware('throttle:10,1')->name('ai-reels.schedules.store');
        Route::patch('/app/ai-reels/schedules/{schedule}/pause', [AiReelController::class, 'pause'])
            ->name('ai-reels.schedules.pause');
        Route::post('/app/ai-reels/custom', [AiReelController::class, 'storeCustom'])
            ->middleware('throttle:10,1')->name('ai-reels.custom.store');
        Route::get('/app/ai-reels/music/{trackId}', [AiReelController::class, 'music'])
            ->middleware('throttle:60,1')->name('ai-reels.music');
        Route::get('/app/ai-reels/{reel}/status', [AiReelController::class, 'status'])
            ->middleware('throttle:60,1')->name('ai-reels.status');
        Route::post('/app/ai-reels/{reel}/approve', [AiReelController::class, 'approve'])
            ->middleware('throttle:20,1')->name('ai-reels.approve');
        Route::post('/app/ai-reels/{reel}/save', [AiReelController::class, 'save'])
            ->middleware('throttle:20,1')->name('ai-reels.save');
        Route::post('/app/ai-reels/{reel}/trim', [AiReelController::class, 'trim'])
            ->middleware('throttle:20,1')->name('ai-reels.trim');
        Route::post('/app/ai-reels/{reel}/restore', [AiReelController::class, 'restore'])
            ->middleware('throttle:20,1')->name('ai-reels.restore');
        Route::post('/app/ai-reels/{reel}/cancel', [AiReelController::class, 'cancel'])
            ->middleware('throttle:20,1')->name('ai-reels.cancel');
        Route::delete('/app/ai-reels/{reel}', [AiReelController::class, 'destroy'])
            ->middleware('throttle:20,1')->name('ai-reels.destroy');
        Route::get('/app/analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
        Route::get('/app/merchandising', [MerchandisingController::class, 'index'])->name('merchandising.index');
        Route::put('/app/merchandising/{product}', [MerchandisingController::class, 'update'])->name('merchandising.update');
        Route::delete('/app/merchandising/{product}', [MerchandisingController::class, 'destroy'])->name('merchandising.destroy');
        Route::get('/app/settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::put('/app/settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::post('/app/team', [SettingsController::class, 'addMember'])->name('team.add');
        Route::delete('/app/team/{user}', [SettingsController::class, 'removeMember'])->name('team.remove');
    });
});
