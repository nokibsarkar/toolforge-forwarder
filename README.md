# toolforge-forwarder

Relays MediaWiki Action API calls to Wikimedia for callers whose IP addresses Wikimedia blocks
(for example cloud hosts). It runs on Toolforge as `https://forwarder.toolforge.org`.

## Calling it

```
https://forwarder.toolforge.org/<site>/api.php?action=...
```

| `<site>` | Goes to |
| --- | --- |
| `commons` | `https://commons.wikimedia.org/w/api.php` |
| `meta` | `https://meta.wikimedia.org/w/api.php` |
| a language code (`bn`, `hi`, `zh-yue` ...) | `https://<code>.wikipedia.org/w/api.php` |

`/api.php` (no site) still works and means `commons`, for callers written before sites existed.
Any other path answers 404. GET, HEAD and POST are relayed (bodies up to 8 MB).

Every call must carry the shared secret:

```
X-Nokib-Auth: <FORWARDER_KEY>
```

Missing or wrong: `401`. The forwarder has no key configured: `503` (it refuses everyone rather than
act as an open proxy). The `Authorization` header (the OAuth bearer token) is passed to Wikimedia
unchanged; the `X-Nokib-Auth` header and headers that reveal the caller's address (`X-Forwarded-For`,
`Via`, ...) are removed.

```sh
curl -H "X-Nokib-Auth: $FORWARDER_KEY" -A "MyBot/1.0 (contact)" \
  "https://forwarder.toolforge.org/meta/api.php?action=query&meta=siteinfo&format=json"
```

## Setting the secret

```sh
toolforge envvars create FORWARDER_KEY          # prompts for the value; use a long random string
toolforge webservice buildservice restart --mount all --buildservice-image tool-forwarder/forwarder-fake-nginx:latest
```

Use the same value as `Wikimedia.FORWARDER_KEY` in OrganizeIT's `.env` and as `FORWARDER_KEY` in the
categorizer's environment. **Roll out in this order**: (1) set the secret in the forwarder's
environment, (2) deploy the callers (they send the header; the old forwarder ignores it), (3) deploy
this version of the forwarder. Deploying the forwarder first would lock out callers that do not send
the key yet.

## Layout

- `api.php`: the entry point (`Procfile` runs it with PHP's built-in server).
- `lib.php`: routing, the secret check and header rules, without I/O.
- `tests/run.php`: `composer test` (or `php tests/run.php`).
- `nginx.conf`: an older nginx-only variant that relays `/commons/` with **no secret check**. It is not
  what `Procfile` runs; do not deploy it as the front end.
