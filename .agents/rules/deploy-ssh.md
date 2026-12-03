---
trigger: always_on
---

# Server & Deployment (SSH)

- **SSH host alias**: `emailer` (configured in `~/.ssh/config`: `pagesjaunes-emailer@102.207.216.153`, key `~/.ssh/emailer_ed25519`).
- **Remote application root**: `/home/pagesjaunes-emailer/htdocs/emailer.pagesjaunes-dz.com`.
- **Automatic deployment**: Always use `ssh emailer` to check server status, inspect logs, or deploy changes on this project.
- **Deploy command**: After pushing commits to `origin/main` (note: `public/build` is committed in git, so run `npm run build` locally before committing if frontend files changed), deploy via:
  ```bash
  ssh emailer "cd ~/htdocs/emailer.pagesjaunes-dz.com && bash scripts/deploy.sh"
  ```
