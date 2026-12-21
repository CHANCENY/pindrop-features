# Client portal (`/portal`)

Public website for API clients, served by `FrontController`.

| Page | Path |
|---|---|
| Landing | `/portal` |
| About | `/portal/about` |
| Support form | `/portal/support` |
| Register | `/portal/register` (email verification required) |
| Verify email | `/portal/verify/{token}` |
| Sign in / out | `/portal/login`, `POST /portal/logout` |
| API keys panel | `/portal/keys` |

## Before you enable it

1. **Run `migrations/001_allow_developer_role.sql` once.** Core `users` has a CHECK that rejects the `developer` role,
   so registration fails (with a friendly error) until it is dropped.
2. Enable the plugin. It depends on `admin` and `api_auth`.
3. Set these in `.env`:

| Variable | Purpose |
|---|---|
| `SUPPORT_EMAIL` | Where support messages go. Falls back to `ADMIN_EMAIL` (the shipped placeholder `example@gmail.com` is ignored). Without either, the form answers 503. |
| `PORTAL_BASE_URL` | e.g. `https://api.example.com`. Used in verification emails. Set it in production so a forged `Host` header cannot poison the link. |
| `PORTAL_NAME` | Brand shown in the header and emails. Default `Xvideos API`. |
| `MAIL_VERIFICATION_SUBJECT` | Optional subject of the verification email. |

## How access works

- Self-registered accounts get the `developer` role, the only role the Xvideos API accepts.
- Portal sign-in is for client accounts only. Staff use `/user/login`.
- Keys are managed through `api_auth` (hashed at rest, shown once). Keys cannot manage keys.
- "Forgot password" links to the framework's `/user/forgot-password`.

## Security notes

CSRF token on every POST; state-changing routes are POST-only; session id regenerated at sign-in; account lockout via the
framework (5 failures); per-IP rate limits (sign-in 15, sign-up 5, support 3 per 10 minutes, stored in the temp dir, single
server); identical response whether or not an email is already registered; 2FA fails closed; passwords are never logged;
pages are not frameable; `next` redirects are limited to `/portal/*`.
