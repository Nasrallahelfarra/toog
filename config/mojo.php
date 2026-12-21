<?php

return [

    // Temporary dashboard action; disable both the button and its web endpoint.
    'demo_catalog_cleanup_enabled' => env('DEMO_CATALOG_CLEANUP_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Background workers
    |--------------------------------------------------------------------------
    |
    | One queue worker runs one job at a time: a second person's design would
    | wait for the first to finish. `php artisan dev` therefore starts this
    | many workers. On a server, run the same number of `queue:work`
    | processes from the process manager (see the README).
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Store pages in use
    |--------------------------------------------------------------------------
    |
    | The store dashboard pages switched on for every store, as section keys
    | of App\Support\StoreSections, comma separated; "all" switches every
    | page on. A page that is off disappears from the sidebar and cannot be
    | opened by anyone, owner included, and is not offered when the owner
    | sets a member's access. A member's access to it is kept, so switching
    | it back on restores it as it was. The Zid connection, notifications
    | and "My products" are not sections and stay as they are.
    |
    */

    'store_sections' => env('MOJO_STORE_SECTIONS', 'studio,library,competitors,team,team_report'),

    /*
    | The design studio's tabs in use, in order: idea (free idea), designer
    | (the AI designer) and modify (modify a product); "all" for every tab.
    | For now the studio runs with the free idea alone (store manager,
    | 2026-11-26); the others come back by changing this, no code needed.
    */

    'studio_modes' => env('MOJO_STUDIO_MODES', 'idea'),

    /*
    | How the studio opens: "chat" (a conversation with the design
    | assistant, the default since 2026-11-29) or "classic" (the form it was
    | before). The classic studio is still there either way: editing a
    | design from the library, modifying a product and the links that name
    | a tab open it, and /store/studio?classic=1 opens it directly.
    */

    'studio_ui' => env('MOJO_STUDIO_UI', 'chat'),

    /*
    | Whether the studio chat has an assistant that speaks: notes, questions,
    | suggestions and a design brief. Off (the owner's choice, 2026-12-21):
    | what is written is made at once, exactly as written, and nothing is
    | said back.
    */

    'chat_advice' => (bool) env('MOJO_CHAT_ADVICE', false),

    /*
    | Whether the design assistant tells staff what the store's own sales
    | say (best sellers, the traits that sell), in words and never in
    | figures. On for now (store manager, 2026-11-29); false keeps it for
    | the owner, and staff get the market, the seasons and craft.
    */

    'chat_staff_sales' => (bool) env('MOJO_CHAT_STAFF_SALES', true),

    'queue' => [
        'dev_workers' => max(1, (int) env('QUEUE_DEV_WORKERS', 3)),
    ],

    /*
    |--------------------------------------------------------------------------
    | AI provider
    |--------------------------------------------------------------------------
    |
    | "gemini" calls the Gemini API. "fake" returns deterministic demo output
    | and placeholder images, so the platform works locally without a key.
    | When no GEMINI_API_KEY is set the platform falls back to "fake".
    |
    */

    'ai' => [
        'provider' => env('AI_PROVIDER', 'gemini'),

        'gemini' => [
            'api_key' => env('GEMINI_API_KEY'),
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
            'text_model' => env('GEMINI_TEXT_MODEL', 'gemini-3.8-flash'),
            'image_model' => env('GEMINI_IMAGE_MODEL', 'gemini-nano-banana-2.1'),
            'timeout' => (int) env('GEMINI_TIMEOUT', 120),
            // How hard the model thinks before a studio chat reply: "low"
            // answers in about half the time; empty leaves the model's default.
            'chat_thinking' => env('GEMINI_CHAT_THINKING', 'low'),
        ],

        // USD per 1M tokens, and per generated image. Used for the AI cost
        // dashboard; update when Google changes prices.
        'pricing' => [
            'gemini-4-argon' => ['input' => 2.00, 'output' => 10.00],
            'gemini-3.8-flash' => ['input' => 0.75, 'output' => 3.75],
            'gemini-3.6-flash' => ['input' => 0.75, 'output' => 3.75],
            'gemini-3.5-flash-lite' => ['input' => 0.30, 'output' => 2.50],
            'gemini-3.1-flash-lite' => ['input' => 0.25, 'output' => 1.50],
            'gemini-3.1-pro-preview' => ['input' => 2.00, 'output' => 12.00],
            'gemini-2.5-pro' => ['input' => 1.25, 'output' => 10.00],
            'gemini-2.5-flash' => ['input' => 0.30, 'output' => 2.50],
            'gemini-nano-banana-2.1' => ['input' => 1.50, 'output' => 7.50, 'image' => 0.0336],
            'gemini-3.1-flash-image' => ['input' => 0.50, 'output' => 3.00, 'image' => 0.067],
            'gemini-3.1-flash-lite-image' => ['input' => 0.25, 'output' => 1.50, 'image' => 0.0336],
            'gemini-3-pro-image' => ['input' => 2.00, 'output' => 12.00, 'image' => 0.134],
            'fake' => ['input' => 0, 'output' => 0, 'image' => 0],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Zid integration (FR-1.1)
    |--------------------------------------------------------------------------
    */

    'zid' => [
        'client_id' => env('ZID_CLIENT_ID'),
        'client_secret' => env('ZID_CLIENT_SECRET'),
        'redirect_uri' => env('ZID_REDIRECT_URI', env('APP_URL').'/store/integrations/zid/callback'),
        'oauth_url' => env('ZID_OAUTH_URL', 'https://oauth.zid.sa'),
        'api_url' => env('ZID_API_URL', 'https://api.zid.sa/v1'),
        // Zid sends order times in UTC; sales months follow the store's clock.
        'timezone' => env('ZID_STORE_TIMEZONE', 'Asia/Riyadh'),
        // Revenue is kept in this currency when an order does not name the store's.
        'currency' => env('ZID_STORE_CURRENCY', 'SAR'),
        // Zid's exchange rates are per US dollar; the riyal uses its 3.75 peg when unset.
        'currency_per_usd' => env('ZID_STORE_CURRENCY_PER_USD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Apify: competitors' public social posts (FR-2.3)
    |--------------------------------------------------------------------------
    |
    | Instagram, TikTok and Facebook competitors are read through Apify
    | actors; storefront websites keep their own crawler. Without a token
    | social competitors stay listed but are not scanned. Each scan reads at
    | most the latest posts_limit posts from the last `days` days, and Apify
    | bills only that many results. A store can choose its own count, from 1
    | to max_posts_limit, on the competitors page.
    |
    */

    'apify' => [
        'token' => env('APIFY_TOKEN'),
        'base_url' => env('APIFY_BASE_URL', 'https://api.apify.com/v2'),
        // Seconds an actor may run; Apify's synchronous calls stop at 300.
        'timeout' => (int) env('APIFY_TIMEOUT', 180),
        'posts_limit' => (int) env('APIFY_POSTS_LIMIT', 15),
        'max_posts_limit' => 100,
        'days' => (int) env('APIFY_POSTS_DAYS', 90),
        'actors' => [
            'instagram' => env('APIFY_INSTAGRAM_ACTOR', 'apify~instagram-post-scraper'),
            'instagram_profile' => env('APIFY_INSTAGRAM_PROFILE_ACTOR', 'apify~instagram-profile-scraper'),
            'tiktok' => env('APIFY_TIKTOK_ACTOR', 'clockworks~tiktok-scraper'),
            'facebook' => env('APIFY_FACEBOOK_ACTOR', 'apify~facebook-posts-scraper'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Store defaults (FR-3.11, FR-5.2)
    |--------------------------------------------------------------------------
    |
    | New stores copy these values; the platform admin can change the
    | defaults and each store can override its own copy.
    |
    */

    'defaults' => [
        'accept_threshold' => 75,
        'reject_threshold' => 50,
        'proven_ratio' => 70,
        'sync_frequency' => 'daily',
        'weights' => [
            'success_similarity' => 25,
            'trend_fit' => 20,
            'saudi_fit' => 15,
            'failure_risk' => 15,
            'saturation' => 10,
            'price_fit' => 15,
        ],
    ],

];
