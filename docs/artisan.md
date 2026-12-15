# Artisan commands

[← README](../README.md)

The site page has an **Artisan** button. Type a command after `php artisan`, or pick one of the common ones, and press **Run**:

- The command starts at once, without waiting for the cron run. It runs as your account in the live release (`current/` resolved, so a deployment that switches `current` does not move it), with the site's PHP version, and the same clean environment and `PATH` as deploy scripts.
- The output is shown live, like a deployment log. **Stop** ends the command and everything it started. A command also stops after the admin's deploy timeout.
- One command runs per site at a time, and not while the site is deploying. The other way round too: while a command runs, a queued deployment or rollback waits (the site page says for which command), and automatic deployments wait for the next check. The last 20 commands and their output are kept.
- The arguments are split like a shell would (quotes group words, `\` escapes), but nothing is expanded: `$HOME`, `;` and `|` arrive as typed. `--no-interaction` and `--no-ansi` are added, so a command that asks a question takes its default answer. Laravel's own *"Are you sure?"* in production then cancels the command: add `--force`, as in `migrate --force`.
- Commands that wait for input or never end are refused: `tinker`, `db`, `serve`, `pail`, `horizon`, `queue:work`, `queue:listen`, `schedule:work`, `octane:start` and `reverb:start`. Use SSH for those. Queue workers can run under the server's process manager instead; see [Queue workers](queue-workers.md).
- `migrate:fresh`, `migrate:reset`, `migrate:refresh`, `migrate:rollback`, `db:wipe`, `db:seed`, `key:generate`, `queue:clear` and `queue:flush` delete or change data (a new `APP_KEY` makes encrypted data and sessions unreadable). They ask for confirmation first, and on production sites you must type the hostname. Once confirmed they run with `--force` (except `queue:flush`, which has no such option), so Laravel does not ask again. Abbreviations such as `m:f` count as the full command.

After saving the `.env` on the **Edit .env** page, **Refresh config cache** runs `php artisan optimize` this way, so the live release picks up the new values without a deployment (Laravel reads `.env` only when it builds its config cache). Its output is on the Artisan page. Queue workers keep the old values until they restart: run `queue:restart` as well if the site has them, or press **Restart workers** on the site page.

Technically, the user API (which DirectAdmin runs as the user) records the command and starts `bin/command.php` in its own session with `setsid`, with no file descriptor of the request left open, so the request returns while the command runs on. Root is not involved.

If a command ends as *Failed* with *The command was interrupted*, the process stopped without recording a result, for example because the server restarted or DirectAdmin ended it when the request finished (see the [first checks](../README.md#first-checks)).
