# Testing locally before pushing to live

Everything here runs on your own machine against a local database. Nothing
talks to production.

## One-time setup

Backend (`rg_ahaz_be`):

1. `composer install` (on PHP 8.5 add `--ignore-platform-req=php`; the lock file targets PHP 8.4 or lower).
2. Create `.env` from `.env.example`. It needs a local database, `APP_ENV=local`,
   a Reverb key/secret/app id of your choosing, and `AUTH_ALLOW_PHONE_SUFFIX_OTP=true`.
   For the browser to be allowed to call the API it also needs
   `CORS_ALLOWED_ORIGINS=http://localhost:3000`, `CORS_SUPPORTS_CREDENTIALS=true`
   and `REFRESH_TOKEN_COOKIE_SECURE=false`.
3. Create the empty database named in `DB_DATABASE`.

Frontend (`rg_ahaz_fe`):

1. `npm install`
2. Create `.env.local` pointing at the local backend:

   ```
   NODE_ENV=development
   NUXT_PUBLIC_API_BASE=http://localhost:8000/api
   NUXT_PUBLIC_WEBSOCKET_HOST=localhost
   NUXT_PUBLIC_WEBSOCKET_PORT=8080
   NUXT_PUBLIC_WEBSOCKET_KEY=<REVERB_APP_KEY from the backend .env>
   NUXT_PUBLIC_WEBSOCKET_APP_ID=<REVERB_APP_ID from the backend .env>
   NUXT_PUBLIC_WEBSOCKET_SCHEME=ws
   ```

   The regular `.env` in the frontend points at production. Leave it alone and
   always use `npm run dev:local` for testing.

## Every day

Terminal 1, backend (API on :8000, realtime on :8080, scheduler):

```
cd rg_ahaz_be
scripts/local/dev.sh            # add --fresh to rebuild the database with test data
```

Terminal 2, frontend (http://localhost:3000):

```
cd rg_ahaz_fe
npm run dev:local
```

`dev:local` clears old build output first. If the frontend ever shows a 500
mentioning `#internal/nuxt/paths`, that is stale build output: stop it and run
`npm run dev:local` again.

## Signing in

`--fresh` creates four subscribed players with 500 tokens each:

| Player | Phone      | Code   |
|--------|------------|--------|
| Abebe  | 0911000001 | 000001 |
| Sara   | 0911000002 | 000002 |
| Dawit  | 0911000003 | 000003 |
| Hana   | 0911000004 | 000004 |

The code is the last six digits of the phone number. This shortcut exists only
when `AUTH_ALLOW_PHONE_SUFFIX_OTP=true` and is ignored in production.

With `SUBSCRIPTION_GATE_DISABLED=true` in the backend `.env`, no subscription is
needed: any valid Ethiopian number (for example 0912345678, code 345678) can
sign up and play, and new accounts start with 500 tokens. Production ignores
this setting and always requires a subscription.

To test multiplayer, sign in as different players in separate browser profiles
(or one normal window and one private window). The app allows one session per
player, so the same player cannot be signed in twice.

## Checks to run before pushing

With `scripts/local/dev.sh --fresh` running:

```
cd rg_ahaz_be
PHP_INI_SCAN_DIR=":$(pwd)/scripts/local/php" vendor/bin/phpunit tests/Feature/MultiplayerIntegrityTest.php tests/Feature/LeaderboardIntegrityTest.php tests/Feature/QuestionBankTest.php tests/Feature/ArenaGamesTest.php tests/Feature/BoardGamesTest.php tests/Feature/LudoTest.php tests/Feature/DailyProgressTest.php tests/Feature/SoloRoundGiveUpTest.php tests/Feature/WordRaceTest.php tests/Feature/WordRoundTest.php tests/Feature/NumberMergeReplayTest.php tests/Feature/MathSprintReplayTest.php tests/Feature/RapidRecallReplayTest.php tests/Feature/PixelRevealReplayTest.php tests/Feature/TestPhonesTest.php tests/Feature/HangmanRaceTest.php tests/Feature/SoloWordRaceTest.php tests/Feature/FourInARowTest.php tests/Feature/AyaJiboTest.php tests/Feature/AksumiteTest.php
python3 scripts/local/smoke-api.py        # real HTTP + MySQL: rooms, bets, scoring, leaderboards
node scripts/local/smoke-realtime.cjs     # real websockets through Reverb
node scripts/local/smoke-arena.cjs        # Quiz Duel and Mind Duel end to end
```

The PHPUnit tests use an in-memory database and never touch the one in `.env`.
The two smoke scripts do use the local database, so run them against `--fresh`
data, not data you care about.

Frontend: `npm run build` must finish without errors. Run `npx nuxt cleanup`
afterwards before going back to `npm run dev:local`.

## Useful commands

- `php artisan multiplayer:sweep` resolves timed-out turns and closes abandoned rooms (the scheduler runs it every minute).
- `php artisan leaderboards:rebuild` rebuilds every leaderboard from finished rounds.
- Logs: `storage/logs/laravel.log`. Locally, login codes are written there too.
