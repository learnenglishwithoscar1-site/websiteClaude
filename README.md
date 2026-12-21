# Learn English with Oscar website

The `site/` folder is the website. Changes to `site/` are uploaded to Tophost by
`.github/workflows/deploy.yml`. For now the upload only runs when started by hand
(Actions > Run workflow); automatic uploads on every change will be switched on
after the first successful test.

## One-time setup (GitHub secrets)

In this repository open Settings > Secrets and variables > Actions and add:

| Secret | What to put in it |
| --- | --- |
| `FTP_SERVER` | FTP server name from your Tophost control panel |
| `FTP_USERNAME` | FTP username from Tophost |
| `FTP_PASSWORD` | FTP password from Tophost |
| `FTP_SERVER_DIR` | Folder on the server for this page, ending in `/` (for example `.../htdocs/learn-english/`) |
| `FTP_PROTOCOL` | Optional. `ftp` (default) or `ftps` |

Until `FTP_SERVER` and `FTP_SERVER_DIR` are set, the workflow does nothing.
Never write these values in a file or in a chat message.

## Updating the page

Ask Claude for the change. After you approve it, it is committed to `main`
and the workflow uploads it, usually within a minute or two.

## How the site gets updated (Tophost blocks GitHub's IP addresses)

Uploading from GitHub Actions over FTP does not work, because Tophost's firewall blocks GitHub's addresses.
Instead, `deploy/site-updater.php` sits in `htdocs` on the Tophost server and is opened every 10 minutes by an outside scheduler (cron-job.org; Tophost has no built-in cron). It asks GitHub if `main` has changed
and, if so, downloads the `site/` folder and copies it into `htdocs`. The file in the repo has a placeholder key; the real key only lives in the copy on the server.
The workflow in `.github/workflows/deploy.yml` is paused (manual start only).
