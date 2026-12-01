# Laravel Github deploy: update channel

Published by the Release workflow from `v0.6.0` (commit `5786b02b7c5afffc15747f25c3a4d023949ddb18`). Do not commit here:
every stable release replaces this branch.

DirectAdmin's Plugin Manager reads `version.txt` (`version_url` in plugin.conf) and
downloads `laravel_github_deploy.tar.gz` (`update_url`) from this branch.
