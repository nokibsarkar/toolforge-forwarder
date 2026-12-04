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

No secret is needed. The `Authorization` header (the OAuth bearer token) is passed to Wikimedia
unchanged; headers that reveal the caller's address (`X-Forwarded-For`, `Via`, ...) are removed.

```sh
curl -A "MyBot/1.0 (contact)" \
  "https://forwarder.toolforge.org/meta/api.php?action=query&meta=siteinfo&format=json"
```

## Layout

- `api.php`: the entry point (`Procfile` runs it with PHP's built-in server).
- `lib.php`: routing and header rules, without I/O.
- `tests/run.php`: `composer test` (or `php tests/run.php`).
- `nginx.conf`: an older nginx-only variant that relays `/commons/` only. It is not what `Procfile`
  runs, and it does not relay Meta or Wikipedia.
