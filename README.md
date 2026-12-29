# noCAPTCHA

![A frustrated lime-green robot](docs/frustrated-robot.svg)

Self-hosted spam filtering for contact forms. PHP makes the decision before your handler delivers the message. Optional JavaScript adds first-edit timing, an inverted checkbox trap, and browser-reported automation signals without requiring visitors to solve a puzzle or perform an extra step.

[Try the Term 13 demo](https://term13.com/demos/nocaptcha/). The [original prototype](https://github.com/jdmdigital/nocaptcha/tree/5ea753bc0c102e571cc5e97efce0fda7cca02b81) is in the repository history.

## Try the demo

Requirements: PHP 8.1 or later with PDO SQLite and ctype. Run these commands from this directory. Use a fresh random secret for each installation and keep it stable between requests.

```sh
export NOCAPTCHA_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
export NOCAPTCHA_DB="$(mktemp -d)/nocaptcha.sqlite"
php -S 127.0.0.1:8853 -t public
```

PowerShell:

```powershell
$env:NOCAPTCHA_SECRET = php -r 'echo bin2hex(random_bytes(32));'
$demoState = Join-Path ([IO.Path]::GetTempPath()) ('nocaptcha-' + [guid]::NewGuid())
New-Item -ItemType Directory -Path $demoState | Out-Null
$env:NOCAPTCHA_DB = Join-Path $demoState 'nocaptcha.sqlite'
php -S 127.0.0.1:8853 -t public
```

Open [localhost:8853](http://127.0.0.1:8853/). Use a made-up name and message. The visible switch demonstrates the inverted checkbox. The red position is checked, and flipping it to green unchecks it. The canned bot examples use the same PHP verifier with isolated state, so they can be run repeatedly.

For a public demo, map only `public/` to the URL in a PHP-capable host. Keep `src/`, the SQLite directory, and the secret outside the public document root. Exclude the demo’s dynamic page from CDN and page caches. Set `NOCAPTCHA_REPO_URL` to override the upstream contributor link for a fork. Use a separate secret and database for each real application.

On hosts that do not pass environment variables to PHP, create a private `config.local.php` alongside this README that returns an array with `secret`, `database`, `repoUrl`, and `publicUrl`. The last two keys control the GitHub link and the canonical URL. This file is ignored by Git.

## Install in WordPress

1. Install the repository ZIP through **Plugins → Add New → Upload Plugin**, or place its extracted directory under `wp-content/plugins/`. Activate **noCAPTCHA**. It requires WordPress 6.6+, PHP 8.1+, PDO SQLite, and ctype.
2. Create a private directory outside the web root that PHP can read and write. Add the absolute path to a SQLite file in that directory to `wp-config.php`, above the line that loads WordPress. The verifier creates the database on first use. WordPress authentication salts provide the signing secret.

   ```php
   define('TERM13_NOCAPTCHA_DB', '/var/lib/wordpress/nocaptcha.sqlite');
   ```

3. Install a compatible version of [Term 13 Bubble](https://github.com/jdmdigital/term13-bubble) or [Term 13 Tab](https://github.com/jdmdigital/term13-tab). Bubble protects the contact, support, and beer forms. Tab protects guest comments on private proposals and invoices. Purge cached Bubble pages and scripts after activation. Keep Tab’s private document pages excluded from caches.
4. Test a normal submission and a repeated message before going live. Use Bubble’s existing form controls and Tab’s built-in guest comment template, or follow the compatibility instructions in those repositories for overrides.

The plugin loads the verifier for compatible callers. For a custom WordPress form, check `term13_nocaptcha_enabled()`, get a verifier from `term13_nocaptcha_guard()`, and follow the PHP integration below. Pass your form key through `term13_nocaptcha_form_key()` in both the render and submit handlers to scope it to the current site. Call `term13_nocaptcha_enqueue()` when rendering `data-nocaptcha` forms with browser signals. For cached markup, render `Guard::controls()` and populate its empty token from an uncached, form-scoped endpoint. Use a separate SQLite file for each WordPress installation.

## Install on an existing PHP contact form

1. Put `src/Guard.php` in your application code. Copy `public/assets/nocaptcha.js` into your public assets if you want the optional browser signals.
2. Set `NOCAPTCHA_SECRET` to a random value of at least 32 bytes. The generation command above produces a suitable value. Set `NOCAPTCHA_DB` to an absolute path to a SQLite file in an existing directory outside the web root. Give the PHP worker read and write access to that directory and restrict access to the service account. The verifier creates its tables on first use.
3. Choose a stable form key for each form, such as `contact`. Initialize the verifier in both the rendering route and the POST handler. Keep the same key, secret, database and thresholds on both routes.

```php
require_once __DIR__ . '/lib/Guard.php';

$guard = new \NoCaptcha\Guard(
    secret: getenv('NOCAPTCHA_SECRET') ?: '',
    database: getenv('NOCAPTCHA_DB') ?: '',
);
$formKey = 'contact';
```

4. Add the fields when PHP renders the form. Serve that form page with `Cache-Control: no-store`, or exclude it from page caches and CDNs, so each visitor gets their own token. Sites with cached HTML can render the form through an uncached server endpoint. Keep your usual CSRF protection and validation in place.

```php
<form method="post" action="/contact" data-nocaptcha>
  <?= $guard->fields($formKey) ?>
  <label for="email">Email</label>
  <input id="email" type="email" name="email" autocomplete="email" required>
  <label for="message">Message</label>
  <textarea id="message" name="message" maxlength="4000" data-nc-message required></textarea>
  <button type="submit">Send</button>
</form>
<script defer src="/assets/nocaptcha.js"></script>
```

5. On POST, validate your application fields first. Then call the verifier before sending mail, creating a ticket, or writing to your application database. Pass the message field explicitly and use the source address your server trusts. `REMOTE_ADDR` is the socket peer. Behind a reverse proxy, configure trusted proxy handling at your server or framework before using a forwarded address. Do not trust an arbitrary request header.

```php
// This runs inside your validated POST handler.
$verdict = $guard->verify($formKey, $_POST, $message, $_SERVER['REMOTE_ADDR'] ?? '');

switch ($verdict['decision']) {
    case 'allow':
        // Deliver using your existing handler. Use your normal success response.
        break;
    case 'review':
        // Save the inquiry in your own private moderation queue if you use one.
        // For a first rollout, you can log the reason codes and deliver as usual.
        break;
    case 'reject':
        // Do not deliver. Render a fresh token, preserving the visitor's draft.
        // Use HTTP 429 with Retry-After for rate_limited if appropriate.
        break;
}
```

The guard returns a decision and a list of machine-readable reason codes. Your handler owns delivery, moderation, errors, and message retention. Avoid showing exact rule outcomes on a real contact form. Catch storage or initialization errors at your application boundary and handle them explicitly. A temporary service error is a reasonable default if you require filtering before delivery.

## Default decisions

| Check | Default |
| --- | --- |
| Missing, altered, expired, or already-used token | Reject |
| Invalid or oversized message, or filled text honeypot | Reject |
| Above the per-client or per-form submission limit | Reject |
| Checked checkbox trap or repeated message | Review |
| Under 5 seconds from form issue and a late first message edit | Review |
| Fast submission alone, late edit alone, slow submission, or WebDriver report | Allow, with the corresponding reasons included |

Tokens expire after 30 minutes and are consumed atomically with recording the attempt. The rolling limit defaults to 10 attempts per client and 120 per form in 60 seconds. The constructor accepts named arguments `fastSeconds`, `slowSeconds`, `perClient`, and `perForm`. Submissions before 5 seconds or at or after 5 minutes raise timing signals by default. The upper threshold must be greater than the lower threshold and shorter than the token lifetime. JavaScript is optional for token, text honeypot, server timing, repeat, and rate checks.

The optional browser script reports `navigator.webdriver` when the browser exposes it. This can indicate browser automation, including ordinary testing tools. The value can be omitted or forged and cannot establish AI involvement. The verifier records `webdriver_reported` as a signal without blocking on it.

The repeat check matches the same message within 15 minutes on the same form, including from another address. It normalizes whitespace and ASCII case. SQLite stores timestamps, form keys, random nonces, and keyed fingerprints of client addresses and messages. The guard stores neither raw messages nor raw addresses. Expired rows are pruned on verification after token and message validation. For an inactive form, schedule cleanup if you need a strict retention period.

SQLite is suited to a single application server with a local disk and multiple PHP workers. Use an equivalent shared atomic store before running independent instances. This is a contact-form filter. Keep server-level request-size limits and ingress throttling in place for traffic that never presents a valid token.

## Score the ones that get through

`Guard` answers a yes or no question. `Score` answers a better one: how likely is this to be spam? Everyone starts at 50, because a stranger is a coin toss. Good signs, like typing at a human pace and writing real sentences, pull the number down. Bad signs push it up.

Under the hood it's a bell curve. A stranger stands in the middle, each clue moves them a number of standard deviations, and the score is the share of the curve behind them. The first bad sign matters a lot. The fifth hardly moves a score that was already bad. [The math behind the score](docs/scoring.md) explains every choice and lists the ones we'd like you to argue with.

```php
use NoCaptcha\Score; // src/Score.php, which reads config/score.php

$result = Score::judge($verdict, $_POST, $name, $message, $email);
// ['decision' => 'ham', 'score' => 53, 'steps' => [...], 'clues' => [...]]
```

`allow` means deliver it. `ham` means suspected spam: hold it for a person. `spam` means it is past the line. `steps` shows the running total, so you can see why a message landed where it did.

### Make the rules yours

The rules live in [`config/score.php`](config/score.php): how strict to be, what each clue is worth, words and phrases, email providers, and address endings such as `.ru`. Each number is how likely spam would be if that were all you knew. 50 changes nothing, 83 is suspicious, 25 is reassuring. They are starting estimates, not measurements, so keep what you hold back and adjust.

**A static site or a small script:** create `config/score.local.php`, which Git ignores, and return only what you want to change.

```php
<?php
return [
    'tolerance' => -0.5, // Strict is -1.5, balanced is 0, loose is 1.5.
    'addresses' => ['.??' => 92, '.us' => 50, 'gmail.com' => 60], // Local customers only.
];
```

**An app with a database:** pass your saved settings in the same shape. They win over both files.

```php
$result = Score::judge($verdict, $_POST, $name, $message, $email, $settingsFromYourDatabase);
```

**WordPress:** return them from the `term13_nocaptcha_score_config` filter, and read the final rules with `term13_nocaptcha_score_config()`. Term 13 Bubble does this, and also adjusts the numbers as you mark messages.

`tolerance` is one number, so a settings screen can be a slider from strict to loose. `Score::lines()` turns it into the two scores where ham and spam start.

Clues merge one by one. Phrases and addresses replace the whole list, so removing a line really removes it. `Score::parseRules()` and `Score::formatRules()` convert a list to and from `viagra = 95` lines for a settings screen. Keep your own word list out of a public repository.

Run the checks with `php tests/score.php`.

## Before you open a pull request

**Change the version number** in `nocaptcha-wordpress.php`, in both places: the comment at the top and `TERM13_NOCAPTCHA_VERSION` below it. This goes for people and AI tools alike. Add one to the last number for most changes (0.2.0 → 0.2.1), or to the middle one for something a site owner would call new.

Browsers keep an old script until its address changes, and WordPress ends the address with this number. Load any new script or stylesheet with `TERM13_NOCAPTCHA_VERSION` as its version. Never type a number there.

`.github/workflows/ez-deploy.yml` is how Term 13 updates its own site. It only works for this repository's owner. If you copied the repo, you can delete it.

## Add a layer

Run application-specific rules after the verifier and before delivery. Preserve rejections, and move allowed submissions to review when an additional rule fires. Use stable reason codes, describe what can trigger a false positive, and include a demo case or regression test when contributing a rule. Browser signals should be optional, since callers can omit or forge them.

Run the verifier checks with `php tests/guard.php`.
