<?php

use Illuminate\\Support\\Facades\\Route;
use App\\Http\\Controllers\\AuthController;
use App\\Http\\Controllers\\AdminController;
use App\\Http\\Controllers\\LandingController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

// --- MARKETING & PUBLIC ROUTES ---
Route::get('/', [LandingController::class, 'index'])->name('landing');
Route::get('/sitemap.xml', [App\\Http\\Controllers\\SitemapController::class, 'index']);

// Platform-specific landing pages (e.g., /instagram-promotion, /tiktok-promotion)
Route::get('/{platform}-promotion', [LandingController::class, 'platform'])
    ->where('platform', 'instagram|tiktok|youtube|facebook|x|telegram|spotify|audiomack')
    ->name('platform');

Route::get('/buy-virtual-numbers', [LandingController::class, 'virtualNumbers'])->name('services.vn-marketing');
Route::get('/ai-tools-subscriptions', [LandingController::class, 'aiToolsLanding'])->name('services.ai-tools-marketing');
Route::get('/digital-products-marketplace', [LandingController::class, 'digitalProductsLanding'])->name('services.marketplace-marketing');
Route::redirect('/services/sms', '/orders/virtual-numbers');
Route::redirect('/services/virtual-numbers', '/orders/virtual-numbers');
Route::redirect('/virtual-numbers', '/buy-virtual-numbers');

// Specialized Instagram SEO Pages
Route::get('/buy-instagram-followers', [LandingController::class, 'instagramFollowers'])->name('services.ig-followers');
Route::get('/buy-instagram-comments', [LandingController::class, 'instagramComments'])->name('services.ig-comments');
Route::get('/buy-instagram-likes', [LandingController::class, 'instagramLikes'])->name('services.ig-likes');

// Specialized TikTok SEO Pages
Route::get('/buy-tiktok-followers', [LandingController::class, 'tiktokFollowers'])->name('services.tk-followers');
Route::get('/buy-tiktok-likes', [LandingController::class, 'tiktokLikes'])->name('services.tk-likes');
Route::get('/buy-tiktok-views', [LandingController::class, 'tiktokViews'])->name('services.tk-views');

// Specialized YouTube SEO Pages
Route::get('/buy-youtube-subscribers', [LandingController::class, 'youtubeSubscribers'])->name('services.yt-subscribers');
Route::get('/buy-youtube-views', [LandingController::class, 'youtubeViews'])->name('services.yt-views');
Route::get('/buy-youtube-watch-time', [LandingController::class, 'youtubeWatchTime'])->name('services.yt-watchtime');

// Specialized X SEO Pages
Route::get('/buy-x-followers', [LandingController::class, 'xFollowers'])->name('services.x-followers');
Route::get('/buy-x-likes', [LandingController::class, 'xLikes'])->name('services.x-likes');
Route::get('/buy-x-reposts', [LandingController::class, 'xReposts'])->name('services.x-reposts');

// Specialized Facebook SEO Pages
Route::get('/buy-facebook-page-likes', [LandingController::class, 'facebookPageLikes'])->name('services.fb-page-likes');
Route::get('/buy-facebook-post-likes', [LandingController::class, 'facebookPostLikes'])->name('services.fb-post-likes');
Route::get('/buy-facebook-followers', [LandingController::class, 'facebookFollowers'])->name('services.fb-followers');

// Specialized Telegram SEO Pages
Route::get('/buy-telegram-members', [LandingController::class, 'telegramMembers'])->name('services.tg-members');
Route::get('/buy-telegram-views', [LandingController::class, 'telegramViews'])->name('services.tg-views');

// Specialized Spotify SEO Pages
Route::get('/buy-spotify-followers', [LandingController::class, 'spotifyFollowers'])->name('services.sp-followers');
Route::get('/buy-spotify-plays', [LandingController::class, 'spotifyPlays'])->name('services.sp-plays');
Route::get('/buy-spotify-monthly-listeners', [LandingController::class, 'spotifyListeners'])->name('services.sp-listeners');

// Specialized Audiomack SEO Pages
Route::get('/buy-audiomack-followers', [LandingController::class, 'audiomackFollowers'])->name('services.am-followers');
Route::get('/buy-audiomack-plays', [LandingController::class, 'audiomackPlays'])->name('services.am-plays');

// Legal & Info Pages
Route::get('/about', function() { return view('info.about'); })->name('info.about');
Route::get('/faq', function() { return view('info.faq'); })->name('info.faq');
Route::get('/contact', function() { return view('info.contact'); })->name('info.contact');
Route::redirect('/support', '/contact')->name('support');

// Blog Routes
Route::get('/blog', [\\App\\Http\\Controllers\\BlogController::class, 'index'])->name('info.blog');
Route::get('/blog/{slug}', [\\App\\Http\\Controllers\\BlogController::class, 'show'])->name('info.blog.show');

Route::get('/terms', function() { return view('legal.terms'); })->name('legal.terms');
Route::get('/privacy', function() { return view('legal.terms'); })->name('legal.privacy');

// Public API Documentation
Route::get('/api/docs', function() {
    return view('api.docs');
})->name('api.docs');
Route::get('/docs', function() {
    return redirect()->route('api.docs');
});

// Retired direct legacy SMM reseller endpoint.
Route::match(['get', 'post', 'options'], '/v1', function () {
    return response()->json([
        'success' => false,
        'error' => [
            'code' => 'API_VERSION_RETIRED',
            'message' => 'The legacy SMM reseller API has been retired. Use the unified Linkocial API at /api/v2.',
            'migration' => 'https://github.com/honeyloaded24/Linkocial/blob/main/docs/public-api-v2.md',
        ],
    ], 410);
})->name('api.legacy-direct-v1-retired');

// Fallback
Route::fallback(function () {
    return redirect()->route('landing');
});
