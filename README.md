# Laravel Github deploy: update channel

Published by the Release workflow from `v0.8.0` (commit `6bbddfe829e13134c885eb1710d0b0fd2fbd8d93`). Do not commit here:
every stable release replaces this branch.

DirectAdmin's Plugin Manager reads `version.txt` (`version_url` in plugin.conf) and
downloads `laravel_github_deploy.tar.gz` (`update_url`) from this branch.
