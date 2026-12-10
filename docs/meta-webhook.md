# Meta webhook (Messenger + Instagram)

The CRM receives messages sent to a brand's Facebook Page or Instagram account and stores them in
`social_messages`. It never replies. CompanyOS reads them from `GET /api/v1/service/social-messages`.

## CRM `.env`

    META_APP_SECRET=      # App Dashboard → App settings → Basic → App secret
    META_VERIFY_TOKEN=    # any long random text; type the same value in the App Dashboard

Without `META_APP_SECRET` the webhook answers 503 and stores nothing.

## Meta setup (one brand: Orbit)

1. developers.facebook.com → My Apps → Create app, connected to the company's Business portfolio.
2. Add the Messenger product, then Instagram messaging.
3. Webhook callback URL: `https://crm.staffshaw.com/api/v1/webhooks/meta`, verify token = `META_VERIFY_TOKEN`.
4. Subscribe the fields `messages`, `messaging_postbacks`, `message_echoes`.
5. Connect the Orbit Facebook Page (and its Instagram professional account).
6. While the app is not reviewed, test with accounts that have a role on the app.
7. Business verification + App Review before messages from the public are delivered.

Check Meta's current documentation for exact menu names and permissions.

## Deploy

`git pull`, `php artisan migrate --force`, add the two `.env` values, `php artisan config:cache` if config is cached.

## Auto mode

Off by default. In CompanyOS open the brand's settings (AI Sales → Brands) and set Social chats to Automatic. The CRM queues an AI draft by itself only when it
is not marked for a person, no person has stepped into the chat (CRM Send or Meta inbox), fewer than 15 automatic
replies were sent, and no newer message arrived. The first automatic reply says it is from a virtual assistant.

## Brand accounts

In CompanyOS: AI Sales -> Brands -> the brand -> Social chats -> paste the Page access token -> Connect.
CompanyOS reads the Page and Instagram ids from Meta and sends them here (`social_accounts`).
