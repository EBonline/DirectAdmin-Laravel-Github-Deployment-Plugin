# Laravel Github deploy: update channel

Published by the Release workflow from `v0.9.0` (commit `194df78c2e419568d9daf5da94c8901f91911d92`). Do not commit here:
every stable release replaces this branch.

DirectAdmin's Plugin Manager reads `version.txt` (`version_url` in plugin.conf) and
downloads `laravel_github_deploy.tar.gz` (`update_url`) from this branch.
