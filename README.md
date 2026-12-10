# Laravel Github deploy: update channel

Published by the Release workflow from `v0.7.0` (commit `51ad3acb3b2da97e230de31d078db1e1af5c3169`). Do not commit here:
every stable release replaces this branch.

DirectAdmin's Plugin Manager reads `version.txt` (`version_url` in plugin.conf) and
downloads `laravel_github_deploy.tar.gz` (`update_url`) from this branch.
