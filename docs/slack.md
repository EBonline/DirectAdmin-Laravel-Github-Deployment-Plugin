# Slack notifications

[← README](../README.md)

The plugin can post a message in Slack when a deployment or rollback finishes. It uses a Slack *incoming webhook*: a secret URL that posts in one channel.

## Setting it up

1. Open [api.slack.com/apps](https://api.slack.com/apps) and create an app from scratch in your workspace.
2. Under **Incoming Webhooks**, turn them on, press **Add New Webhook to Workspace** and choose a channel.
3. Copy the webhook URL (`https://hooks.slack.com/services/…`) and paste it in the plugin under **Settings → Slack notifications**.
4. Check the **DirectAdmin address**. It is filled in with the address your browser uses, such as `https://server.example.com:2222`. Change it if your colleagues open DirectAdmin at another address.
5. Save, then press **Send test message**.

## Which webhook is used

The webhook under **Settings** is used by all your sites. A site can have its own in its site settings, which **replaces** the global one for that site: a message goes to one channel, never both. When you remove the site's webhook, the site uses the global one again.

## What is sent

Each site's settings choose **All results** (the default), **Failures only** or **Off**. Results are: deployed, failed, failed after the release went live, interrupted, rolled back, and rollback failed.

A message names the site, environment, version, commit, author, duration and, when it failed, the error. The error can quote a line from your deploy script's output. **View log in DirectAdmin** opens the deployment log, for someone logged in to DirectAdmin as the site's owner.

Not sent: the start of a deployment, failed GitHub checks, Artisan commands and queue workers.

## When Slack cannot be reached

A deployment never fails because of Slack. The plugin tries once, for at most 5 seconds, and shows the reason on the site page until a message is delivered.

## Storage

Webhooks are stored in `~/.laravel-github-deploy/credentials.json` (mode 0600). They are never passed to deploy scripts and the interface shows only their last four characters. The server needs outbound HTTPS to `hooks.slack.com`.
