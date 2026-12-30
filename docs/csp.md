# Content-Security-Policy (OPS-17)

A Content-Security-Policy (CSP) tells the browser which scripts, styles, images and
forms the site may use, so an injected script cannot run or send data out. It is sent
in **report-only** mode: browsers report what the policy would have blocked to
`POST /csp-report`, but nothing is blocked. The plan is to read the reports, fix what
they show, then enforce.

## What the policy allows

Built in `app/Http/Middleware/SecurityHeaders.php`, extended from `config/csp.php`:

| Directive | Allowed | Why |
|---|---|---|
| `default-src` | `'self'` | Everything else falls back to this site only. |
| `script-src` | `'self'` + a per-request `'nonce-...'` | Vite bundles and the inline `<script nonce="{{ Vite::cspNonce() }}">` blocks. No CDN scripts. |
| `style-src` | `'self' 'unsafe-inline'` | Inline `style=""` attributes are used in the views; styles are lower risk than scripts. |
| `img-src`, `font-src` | `'self' data:` | Bundled images and fonts, small inline data images. |
| `connect-src` | `'self'` | AJAX to this site only. |
| `frame-ancestors` | `'none'` | Nobody may frame the site (same as `X-Frame-Options: DENY`). Browsers ignore this directive in report-only mode; it only takes effect when enforcing. |
| `form-action` | `'self'` | Forms may only post back to this site. |
| `base-uri`, `object-src` | `'self'`, `'none'` | Blocks `<base>` hijacking and plugins. |
| `report-uri`, `report-to` | `/csp-report`, group `csp` | Where reports go (`Reporting-Endpoints` header names the group). |

**App extras (student-registration).** Google Analytics loads only on the allowlisted
public pages (`custom.tracking.analytics_routes`): `script-src https://www.googletagmanager.com`;
`connect-src https://*.google-analytics.com https://*.analytics.google.com https://www.googletagmanager.com`;
`img-src https://*.google-analytics.com https://www.googletagmanager.com`.
Stripe Checkout is reached by a redirect after the POST on the pay button, and Chrome applies
`form-action` to redirects, so `form-action` also allows `https://checkout.stripe.com`.
No other external host is loaded by the views (the codiphisolutions.com.au footer is a plain link).

Extra hosts can be added without a code change, per directive, in `.env`
(comma separated): `CSP_EXTRA_SCRIPT_SRC`, `CSP_EXTRA_STYLE_SRC`, `CSP_EXTRA_IMG_SRC`,
`CSP_EXTRA_FONT_SRC`, `CSP_EXTRA_CONNECT_SRC`, `CSP_EXTRA_FORM_ACTION`.
`CSP_ENABLED=false` turns the whole thing off; `CSP_MODE=report-only|enforce` picks the mode.
Only one of `Content-Security-Policy-Report-Only` / `Content-Security-Policy` is ever sent.

## Where the reports go

`POST /csp-report` (`CspReportController`): no CSRF token, no session or cookie,
throttled to 30 per minute per IP, bodies over 16 KB get 413, non-JSON gets 400, reply
is 204. It accepts the legacy `{"csp-report": ...}` body and the Reporting API array.
Each report becomes **one line** in the `csp` log channel
(`storage/logs/csp-YYYY-MM-DD.log`, daily, 14 days kept) with only: page path (no query
string), violated directive, blocked source reduced to `scheme://host` (or `inline`,
`eval`, `data`), source file path and line, and disposition. Control characters are
stripped and each field is cut to 200 characters. Query strings, cookies and script
samples are never logged.

## How to read them

On the server (shared hosting has no browser console to watch):

```
php-8.4 artisan csp:summary            # last 7 days
php-8.4 artisan csp:summary --days=1
```

It prints the top violations grouped by directive, blocked source and page, with counts.

## Inline event handlers: the main source of reports

Inline `<script>` blocks all carry the nonce (6 of them). Inline **event
handler attributes** (`onclick=`, `onchange=`, `onsubmit=`) cannot take a nonce and are
reported as `script-src-attr` violations. There are **6** in the views:

- `onchange="this.form.submit()"` on three filter selects (`admin/audit`, `admin/parent_child_list`, `admin/users/index`)
- `onsubmit="return confirm(...)"` on two forms (`admin/roles/index`, `admin/users/index`)
- `onclick` on the logout link (`layouts/app`)

Each needs rewriting as an `addEventListener` call in the Vite bundle (or a nonced
script) before enforcing, otherwise that control stops working.

## Steps to enforce later

1. Run `php-8.4 artisan csp:summary --days=14` after a few weeks of normal use
   (include an admin session and, where relevant, a payment).
2. Fix every reported item: rewrite the inline handlers, add a missing vendor via the
   `CSP_EXTRA_*` settings, or remove the thing that is blocked.
3. Set `CSP_MODE=enforce` in the live `.env` and run `php-8.4 artisan optimize`.
4. Watch `csp:summary` for a few days; set `CSP_MODE=report-only` and `optimize` again to roll back.
