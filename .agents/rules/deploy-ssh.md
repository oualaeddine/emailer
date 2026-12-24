---
trigger: always_on
---

# Server & Deployment (SSH)

- **SSH host alias**: `pj-emailer` (address, user and key are in `~/.ssh/config`; this repository is public, so do not write them here).
- **Remote application root**: `/home/pagesjaunes-emailer/htdocs/emailer.pagesjaunes-dz.com`.
- **Automatic deployment**: Always use `ssh pj-emailer` to check server status, inspect logs, or deploy changes on this project.
- **Deploy command**: After pushing commits to `origin/main` (note: `public/build` is committed in git, so run `npm run build` locally before committing if frontend files changed), deploy via:
  ```bash
  ssh pj-emailer "cd ~/htdocs/emailer.pagesjaunes-dz.com && bash scripts/deploy.sh"
  ```
