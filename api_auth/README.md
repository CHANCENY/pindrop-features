# api_auth

Bearer-token authentication for REST API requests, plus a panel to manage tokens.

## Install
1. Copy `modules/api_auth/` and `tests/Unit/ApiAuthBearerTokenTest.php` into the project.
2. Install and enable the plugin (admin > Plugins), then create the table: `./pindro` schema/table command, which picks up `mysql/api_tokens.sql`.
3. Give a user the `developer` role (see "Known issue" below).

## Panel
`/admin/api-tokens`. Only `super_admin` and `developer`. Developers manage their own tokens; super_admin can also use `?scope=all`.
Token management is refused for requests authenticated by an API token.

## Calling the API
Both headers are required. Without `X-Pindrop-API` the request is treated as a normal browser request and the token is ignored.

    curl -H "X-Pindrop-API: 1" -H "Authorization: Bearer pdt_..." https://site/endpoint

401 responses follow RFC 6750 (`WWW-Authenticate: Bearer ...`). On success the token owner is the current user, so route permissions
apply as for that user. Controllers can read `api_auth.token_id` and `api_auth.user_id` from `$request->attributes`.

## Known issue
`pindrop/Mysql/schema/users.sql` has `CHECK (role IN ('super_admin','admin','moderator','user','guest'))`, which rejects `developer`
(and other plugin roles). Drop or extend `chk_role` on `users` before assigning the role.
