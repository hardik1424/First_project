# TM Perfume House: store + admin

A self-hosted, Shopify-style shop: customer storefront (runs the Shopify theme), checkout with COD and Easebuzz,
payment links, bundle deals, and the **TM Admin** panel.

## Folders

```
site/                 = the website folder on the server (_shopifyclone)
├── index.php         storefront entry
├── admin/            TM Admin panel (static HTML/CSS/JS, talks to backend/api.php)
├── public/
└── backend/
    ├── api.php       the admin API (JSON)
    ├── store.php     the storefront
    ├── app/          PHP code (Api, Core, Services, Theme)
    ├── config/       config.sample.php here; the real config.php lives ONLY on the server
    └── database/     schema.sql (table layout, no data)
deploy/               server settings (nginx-protect.conf)
```

**Only on the server, never in GitHub:** `backend/config/config.php` (passwords), `uploads/` (photos),
`backend/storage/` (cache, sessions, logs), `cdn/`. See `.gitignore`.

## Making a change (auto-deploy)

1. Change the code on a branch and open a pull request. GitHub checks the PHP syntax of every file.
2. Merge it into `main`. GitHub then (`.github/workflows/deploy.yml`):
   - makes a backup of the code on the server in `~/backups/deploy/` (last 10 kept),
   - copies `site/admin`, `site/backend`, `site/public` and `site/index.php` to
     `/home/fourpirates-shopifyclone/htdocs/shopifyclone.fourpirates.space/_shopifyclone/`,
   - clears the saved shop pages and checks that the admin login page answers.
3. Never touched on the server: `config.php`, `.env`, keys, `backend/storage/`, `uploads/`, `cdn/`, `config/`,
   zip/tgz files, `.well-known/`, `admin_backup_*`.
4. When CSS or JS in `site/admin/assets/` changes, change the `?v=` number in every admin page
   (search and replace), so browsers load the new files.

Undo a bad deploy: revert the merge in GitHub (it deploys again), or on the server
`tar -xzf ~/backups/deploy/code-<date>.tgz -C <site folder>`.

Needs one GitHub secret, `VPS_SSH_KEY`: the private key whose public part is in the server's
`~/.ssh/authorized_keys` for the user `fourpirates-shopifyclone`.

## Server safety (nginx)

CloudPanel runs nginx, which ignores `.htaccess`. Add `deploy/nginx-protect.conf` to the site's Vhost once.
Check: `https://<site>/backend/database/schema.sql` must answer 404.
