# Kiosk tokens and the web server access log

The Windows kiosk-mode start URL is `/kiosk/?d=<device token>` and the MDM fleet link is `/kiosk/?e=<fleet token>&sn=<serial>`.
Both tokens are credentials. A query string is written to the web server's access log, so these URLs must not be logged.

## What the app does

* `kiosk/index.php` accepts the token **without** a query string:
  * `POST /kiosk/` with a form body `d=<token>` or `e=<fleet token>[&sn=<serial>]`, or
  * a request header `X-Kiosk-Device-Token: <token>` or `X-Kiosk-Fleet-Token: <fleet token>` (optionally `X-Kiosk-Serial: <serial>`),
  
  and answers with the same bare redirect to the fragment form (`/kiosk/#d=...`, `/kiosk/#e=...`), which no server sees. A POST gets a 303.
  The header is for enrolling a browser that has no device yet: the answer is a single redirect to `/kiosk/?hdr=1#d=...`, and once the browser holds
  a device (or the request already carries `?hdr=1`) the header is ignored, so a client that adds it to every request does not loop.
* The query form keeps working for tablets that were enrolled with it. Each use writes one line to the PHP error log starting with
  `RivetIT kiosk: DEPRECATED token in the query string` (never the token itself). Re-issue the start URL as the fragment form
  (`https://<host>/kiosk/#d=<token>`) when you can; the generator still hands out `?d=` because Windows kiosk mode needs a plain URL.
* On nginx, `deploy/templates/rivetit-locations.conf` answers the exact start URLs with `access_log off`.

That nginx rule only matches a query string that is exactly `d=<token>` (or `e=...`). A start URL with any extra parameter, and every
Apache install, still reaches PHP and is logged with its query string, so also do the following.

## nginx: log without the query string on /kiosk/

```
sudo install -m 0644 deploy/templates/nginx-kiosk-log.conf /etc/nginx/conf.d/rivetit-kiosk-log.conf
# in each RivetIT server{} block use the new format:
#   access_log /var/log/nginx/<site>.access.log rivetit_kiosk_safe;
sudo nginx -t && sudo systemctl reload nginx
```

The file defines a `map` on `$uri` and `log_format rivetit_kiosk_safe`, which writes `"GET /kiosk/ HTTP/1.1"` for any `/kiosk/` request and the normal
request line for everything else. The Docker image (`docker/nginx.conf`) already does this.

Check: `curl -sk -o /dev/null "https://<host>/kiosk/?d=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA&x=1"; sudo tail -n1 /var/log/nginx/<site>.access.log`
must show `/kiosk/` with no `d=`.

## Apache: log without the query string on /kiosk/

```
sudo install -m 0644 deploy/templates/apache-kiosk-log.conf /etc/apache2/conf-available/rivetit-kiosk-log.conf
sudo a2enconf rivetit-kiosk-log
# in each RivetIT <VirtualHost>, replace  CustomLog ${APACHE_LOG_DIR}/<site>-access.log combined  with:
#   CustomLog ${APACHE_LOG_DIR}/<site>-access.log combined          env=!rivetit_kiosk
#   CustomLog ${APACHE_LOG_DIR}/<site>-access.log rivetit_noquery   env=rivetit_kiosk
sudo apachectl configtest && sudo systemctl reload apache2
```

`%U` is the URL path without the query string. Do not leave a second unconditional `CustomLog` for the same file: it would still write the token.

Check: `curl -sk -o /dev/null "https://<host>/kiosk/?d=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA"; sudo tail -n1 /var/log/apache2/<site>-access.log`.

## Other places a query string can be logged

A reverse proxy or CDN in front (its own access log), a log shipper that reads those logs, and `Referer` headers (none: the fragment form is
never sent). Apply the same rule there, or exclude `^/kiosk/` query strings. Tokens that were already logged should be treated as exposed:
re-enrol the device (Training > Devices) to rotate its token, and expire the fleet link.
