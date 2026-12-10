# Changing the document root

[← README](../README.md)

**The plugin does not touch `public_html`.** After the first deploy, the domain's document root in DirectAdmin must point to `<base>/current/<web dir>`, for example `~/domains/example.com/current/public`. The site page shows the exact path and has a **Check document root** button. The check places a one-time file in `current/public` and requests it over HTTPS (falling back to HTTP).

The site page also shows the lines for this, ready to copy, with the site's own path. An administrator pastes them into **Admin Level → Custom HTTPD Configurations → *domain* → httpd.conf**, in the top text box (the `|CUSTOM|` token), and saves. That text goes into every VirtualHost of the domain, so one rule covers HTTP and HTTPS (`private_html`). The `|*if ...|` line limits it to the site's hostname.

For a domain (`example.com`), the rule leaves the domain's subdomains alone:

```
|*if !SUB|
|?DOCROOT=/home/alice/domains/example.com/current/public|
|*endif|
```

For a subdomain (`app.example.com`), the rule goes in the configuration of the parent domain `example.com`, and the subdomain must exist in DirectAdmin:

```
|*if SUB="app"|
|?DOCROOT=/home/alice/domains/example.com/apps/app/current/public|
|*endif|
```

- On DirectAdmin 1.61 or newer, the user can set a subdomain's document root without an administrator: **Sub-Domains Setup**, then the pencil icon next to the subdomain.
- If the server runs nginx, paste the same lines into **nginx.conf** on the Custom HTTPD Configurations page as well.
- Do not edit `/etc/httpd/conf/httpd.conf` directly. CustomBuild overwrites it.
- If the change does not show up, queue a rewrite as root: `echo "action=rewrite&value=httpd" >> /usr/local/directadmin/data/task.queue`. DirectAdmin picks it up within a minute.
