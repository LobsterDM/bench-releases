# Trusted certificate authorities (Mozilla list)

`cacert.pem` is Mozilla's list of trusted certificate authorities, as packaged by
[certifi](https://github.com/certifi/python-certifi) 2026.11.20 (MPL-2.0).

Bench only uses it when the server's own PHP can't verify HTTPS certificates
(e.g. Windows/IIS hosting with no `curl.cainfo` set): `bench_http_get()` in
`core/updater.php` retries the download with this list. Certificates are still
fully checked.

To refresh it: `pip download certifi --no-deps`, unzip the wheel and copy
`certifi/cacert.pem` here.
