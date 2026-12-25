#!/usr/bin/env bash
# Prepare a fresh worktree: Composer dependencies (only development tools).
# Called by bin/worktree.sh after a new worktree is created.
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

composer install --no-interaction --prefer-dist
